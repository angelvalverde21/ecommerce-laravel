<?php
namespace App\Services\Collections;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Database adapters. Both sources yield the same order envelope; no Shopify requests. */
class CollectionSalesSources
{
    public function ordersReady(): bool
    {
        return Schema::hasTable('orders') && Schema::hasColumns('orders', ['store_id', 'status', 'currency_code', 'variants']);
    }

    public function importedReady(): bool
    {
        return Schema::hasTable('import_shopify_runs') && Schema::hasTable('import_shopify_orders') && Schema::hasTable('import_shopify_order_items');
    }

    public function definitive(int $store): iterable
    {
        if (!$this->ordersReady()) return;
        $hasDetails = Schema::hasTable('order_shopify_details'); $hasItems = Schema::hasTable('order_items');
        $last = 0;
        do {
          $batch = DB::table('orders')->where('store_id', $store)->where('id', '>', $last)->orderBy('id')->limit(200)->get();
          $details = $hasDetails ? DB::table('order_shopify_details')->whereIn('order_id', $batch->pluck('id'))->get()->keyBy('order_id') : collect();
          $lines = $hasItems ? DB::table('order_items')->whereIn('order_id', $batch->pluck('id'))->get()->groupBy('order_id') : collect();
          foreach ($batch as $order) {
            $last = $order->id;
            $payload = $this->decode($details->get($order->id)?->source_payload ?? null);
            $items = $lines->get($order->id, collect())->map(function ($item) {
                $line = $this->decode($item->source_payload ?? null);
                return array_replace(['quantity' => $item->quantity, 'name' => $item->name, 'sku' => $item->sku ?? '',
                    'discountedTotalSet' => ['shopMoney' => ['amount' => $item->line_total]],
                    'variant' => ['id' => $item->shopify_variant_id ?? null]], $line,
                    ['local_variant_id' => $item->variant_id ?? null, 'line_key' => 'item:'.$item->id]);
            })->all();
            if (!$items) foreach ($this->decode($order->variants) as $index => $line) $items[] = [
                'local_variant_id' => $line['id'] ?? null, 'variant' => ['id' => $line['shopify_variant_id'] ?? null],
                'name' => $line['name'] ?? '', 'sku' => $line['sku'] ?? '', 'quantity' => $line['quantity'] ?? 0,
                'discountedUnitPriceSet' => ['shopMoney' => ['amount' => $line['price'] ?? 0]], 'line_key' => 'snapshot:'.$index];
            yield ['id' => $order->id, 'source' => 'orders', 'shopify_id' => $order->shopify_order_id ?? $payload['id'] ?? null,
                'name' => $order->shopify_order_name ?? $payload['name'] ?? '#'.$order->id,
                'customer_name' => $this->customerName($payload) ?: ($order->customer_name ?? ''),
                'date' => $payload['createdAt'] ?? $order->created_at ?? null, 'currency' => $order->currency_code ?? 'PEN',
                'cancelled' => !empty($payload['cancelledAt']) || in_array(strtolower($order->status), ['cancelled', 'canceled', 'cancelado', 'anulado', 'refunded']),
                'test' => $payload['test'] ?? false, 'items' => $items];
          }
        } while ($batch->count() === 200);
    }

    public function imported(int $store, array $shopifyVariantIds): iterable
    {
        if (!$shopifyVariantIds || !$this->importedReady()) return;
        // Select candidate orders by variant, then read every candidate line from that exact run.
        $ids = [];
        foreach ($shopifyVariantIds as $id) { $ids[] = $id; $ids[] = 'gid://shopify/ProductVariant/'.$id; }
        $candidates = DB::table('import_shopify_order_items as i')->join('import_shopify_runs as r', 'r.id', '=', 'i.run_id')
            ->where('r.store_id', $store)->whereIn('i.payload->variant->id', $ids)
            ->distinct()->get(['i.run_id', 'i.parent_shopify_id']);
        $seen = [];
        foreach ($candidates as $candidate) {
            $numericId = preg_replace('~^.*/~', '', $candidate->parent_shopify_id ?? '');
            if (!$numericId || isset($seen[$numericId])) continue;
            $seen[$numericId] = true;
            $order = DB::table('import_shopify_orders as o')->join('import_shopify_runs as r', 'r.id', '=', 'o.run_id')
                ->where('r.store_id', $store)->whereIn('o.shopify_id', [$numericId, 'gid://shopify/Order/'.$numericId])
                ->orderByDesc('o.payload->updatedAt')->orderByDesc('o.updated_at')->orderByDesc('o.id')->first(['o.*']);
            if (!$order) continue;
            $payload = $this->decode($order->payload);
            $items = DB::table('import_shopify_order_items')->where('run_id', $order->run_id)->where('parent_shopify_id', $order->shopify_id)
                ->get(['id', 'payload'])->map(fn ($item) => [...$this->decode($item->payload), 'line_key' => 'import:'.$item->id])->all();
            if (Schema::hasTable('import_shopify_variants') && Schema::hasTable('import_shopify_products') && Schema::hasTable('import_shopify_images')) {
                $items = app(\App\Services\Shopify\InitialImport\InitialImportOrderItemImages::class)->enrich($order->run_id, $items);
            }
            yield ['id' => $order->id, 'source' => 'imports', 'shopify_id' => $payload['id'] ?? $order->shopify_id,
                'name' => $payload['name'] ?? $order->shopify_id, 'date' => $payload['createdAt'] ?? null,
                'customer_name' => $this->customerName($payload),
                'updated' => $payload['updatedAt'] ?? $order->updated_at, 'currency' => $payload['currencyCode'] ?? '',
                'cancelled' => !empty($payload['cancelledAt']), 'test' => $payload['test'] ?? false, 'items' => $items];
        }
    }

    private function decode($value): array { return is_array($value) ? $value : (json_decode($value ?? '[]', true) ?: []); }

    private function customerName(array $payload): string
    {
        $customer = $payload['customer'] ?? [];
        return trim($customer['displayName'] ?? '')
            ?: trim(($customer['firstName'] ?? '').' '.($customer['lastName'] ?? ''))
            ?: trim($payload['shippingAddress']['name'] ?? '')
            ?: trim($payload['billingAddress']['name'] ?? '');
    }
}
