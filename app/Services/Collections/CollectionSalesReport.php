<?php
namespace App\Services\Collections;

use App\Models\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Reusable, read-only sales projection. Purchases/payments and manual allocations stay independent. */
class CollectionSalesReport
{
    public function __construct(private CollectionSalesSources $sources) {}

    public function forCollection(Collection $collection, array $filters = []): array
    {
        $products = DB::table('collections_processes as p')->join('manufactures as m', 'm.id', '=', 'p.source_id')
            ->join('manufacture_variant as mv', 'mv.manufacture_id', '=', 'm.id')->join('variants as v', 'v.id', '=', 'mv.variant_id')
            ->where('p.collection_id', $collection->id)->where('p.store_id', $collection->store_id)->where('p.source_type', 'manufacture')
            ->where('m.store_id', $collection->store_id)->distinct()->pluck('v.product_id')->all();
        if (!array_key_exists('from', $filters)) $filters['from'] = $collection->starts_on ? substr($collection->starts_on, 0, 10) : null;
        return $this->report($collection->store_id, $products, $filters);
    }

    public function report(int $store, array $products, array $filters = []): array
    {
        $variants = DB::table('variants as v')->join('products as p', 'p.id', '=', 'v.product_id')->where('p.store_id', $store)
            ->whereIn('p.id', $products)->get(['v.*', 'p.name as product_name'])->keyBy('id');
        $shopify = []; $ambiguous = [];
        foreach ($variants as $variant) if ($key = $this->shopifyId($variant->shopify_variant_id ?? null)) {
            if (isset($shopify[$key])) $ambiguous[$key] = true;
            $shopify[$key] = $variant;
        }
        foreach ($ambiguous as $key => $_) unset($shopify[$key]);
        $orders = [];
        // Most recent imported snapshot wins across runs; definitive orders always win over imports,
        // including cancelled orders so an obsolete staging copy cannot resurrect a sale.
        foreach ($this->sources->imported($store, array_keys($shopify)) as $order) {
            $key = 'shopify:'.$this->shopifyId($order['shopify_id']);
            if (!isset($orders[$key]) || strcmp($order['updated'] ?? '', $orders[$key]['updated'] ?? '') >= 0) $orders[$key] = $order;
        }
        foreach ($this->sources->definitive($store) as $order) {
            $key = ($id = $this->shopifyId($order['shopify_id'])) ? 'shopify:'.$id : 'local:'.$order['id'];
            $orders[$key] = $order;
        }
        $rows = []; $foreign = 0;
        foreach ($orders as $key => $order) {
            if ($order['cancelled'] || $order['test']) continue;
            $date = $order['date'] ? \Carbon\CarbonImmutable::parse($order['date'], 'UTC')->setTimezone('America/Lima')->toDateString() : null;
            if ((!empty($filters['from']) && (!$date || $date < $filters['from'])) || (!empty($filters['to']) && (!$date || $date > $filters['to']))) continue;
            foreach ($order['items'] as $line) {
                $variant = !empty($line['local_variant_id']) ? $variants->get($line['local_variant_id']) : ($shopify[$this->shopifyId($line['variant']['id'] ?? null)] ?? null);
                if (!$variant) continue;
                $originalQty = max(0, (int) ($line['quantity'] ?? 0));
                $qty = min($originalQty, max(0, (int) ($line['currentQuantity'] ?? $originalQty)));
                if (!$qty) continue;
                if ($order['currency'] !== 'PEN') { $foreign++; continue; }
                $original = $line['originalTotalSet']['shopMoney']['amount'] ?? null;
                if ($original === null && isset($line['originalUnitPriceSet']['shopMoney']['amount'])) $original = (float) $line['originalUnitPriceSet']['shopMoney']['amount'] * $originalQty;
                // Shopify allocations contain line AND order discounts. discountedTotalSet alone may omit order discounts.
                $discounts = array_sum(array_map(fn ($d) => (float) ($d['allocatedAmountSet']['shopMoney']['amount'] ?? 0), $line['discountAllocations'] ?? []));
                $full = $original !== null && array_key_exists('discountAllocations', $line) ? max(0, (float) $original - $discounts)
                    : (float) ($line['discountedTotalSet']['shopMoney']['amount'] ?? ((float) ($line['discountedUnitPriceSet']['shopMoney']['amount'] ?? $line['originalUnitPriceSet']['shopMoney']['amount'] ?? 0) * $originalQty));
                $cents = (int) round($full * 100 * $qty / max(1, $originalQty));
                $row = ['key' => $key.':'.$line['line_key'], 'order_key' => $key, 'order_id' => $order['id'], 'source' => $order['source'],
                    'order_name' => $order['name'], 'date' => $order['date'], 'product_id' => $variant->product_id, 'product' => $variant->product_name,
                    'variant_id' => $variant->id, 'variant' => $line['variantTitle'] ?? $line['variant']['title'] ?? $variant->title ?? '',
                    'sku' => $line['sku'] ?? $variant->sku ?? '', 'quantity' => $qty, 'unit_price' => round($cents / 100 / $qty, 6), 'amount' => $cents / 100];
                $query = mb_strtolower(trim($filters['q'] ?? ''));
                if ($query !== '' && !str_contains(mb_strtolower(implode(' ', [$row['order_name'], $row['product'], $row['variant'], $row['sku']])), $query)) continue;
                $rows[] = $row;
            }
        }
        usort($rows, fn ($a, $b) => strcmp($b['date'] ?? '', $a['date'] ?? '') ?: strcmp($b['key'], $a['key']));
        $available = $this->sources->ordersReady() || $this->sources->importedReady() || !Schema::hasTable('orders') || !DB::table('orders')->exists();
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 25))); $last = max(1, (int) ceil(count($rows) / $perPage)); $page = min($last, max(1, (int) ($filters['page'] ?? 1)));
        return ['summary' => ['total_sales' => $available ? round(array_sum(array_column($rows, 'amount')), 2) : null,
            'orders_count' => $available ? count(array_unique(array_column($rows, 'order_key'))) : null,
            'products_count' => count(array_unique(array_column($rows, 'product_id'))), 'variants_count' => count(array_unique(array_column($rows, 'variant_id'))),
            'units' => array_sum(array_column($rows, 'quantity')), 'sales_available' => $available],
            'coverage' => ['unlinked_variants' => $variants->filter(fn ($v) => !$this->shopifyId($v->shopify_variant_id ?? null))->count(), 'ambiguous_variants' => count($ambiguous), 'excluded_currency_lines' => $foreign],
            'filters' => ['from' => $filters['from'] ?? null, 'to' => $filters['to'] ?? null],
            'items' => array_slice($rows, ($page - 1) * $perPage, $perPage), 'total' => count($rows), 'current_page' => $page, 'last_page' => $last];
    }

    private function shopifyId($id): string { return $id ? preg_replace('~^.*/~', '', (string) $id) : ''; }
}
