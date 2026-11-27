<?php
namespace Tests\Feature;

use App\Services\Collections\CollectionSalesReport;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use Tests\TestCase;

class CollectionSalesReportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'collection_sales_test', 'database.connections.collection_sales_test' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        Schema::create('products', function (Blueprint $t) { $t->id(); $t->integer('store_id'); $t->string('name'); });
        Schema::create('variants', function (Blueprint $t) { $t->id(); $t->integer('product_id'); $t->string('title')->nullable(); $t->string('sku')->nullable(); $t->string('shopify_variant_id')->nullable(); });
        Schema::create('orders', function (Blueprint $t) { $t->id(); $t->timestamps(); });
        Schema::create('import_shopify_runs', function (Blueprint $t) { $t->string('id')->primary(); $t->integer('store_id'); });
        foreach (['orders', 'order_items'] as $entity) Schema::create('import_shopify_'.$entity, function (Blueprint $t) { $t->id(); $t->string('run_id'); $t->string('shopify_id'); $t->string('parent_shopify_id')->nullable(); $t->json('payload'); $t->timestamps(); });
        DB::table('products')->insert([['id' => 1, 'store_id' => 1, 'name' => 'Blusa'], ['id' => 2, 'store_id' => 1, 'name' => 'Ajeno'], ['id' => 3, 'store_id' => 2, 'name' => 'Otra tienda']]);
        DB::table('variants')->insert([['id' => 1, 'product_id' => 1, 'title' => 'S', 'sku' => 'BL-S', 'shopify_variant_id' => '101'], ['id' => 2, 'product_id' => 2, 'title' => 'M', 'sku' => 'AJ-M', 'shopify_variant_id' => '102'], ['id' => 3, 'product_id' => 3, 'title' => 'M', 'sku' => 'OT-M', 'shopify_variant_id' => '103']]);
        DB::table('import_shopify_runs')->insert([['id' => 'a', 'store_id' => 1], ['id' => 'b', 'store_id' => 1], ['id' => 'foreign', 'store_id' => 2]]);
    }
    private function stage(string $id = '500', array $payload = [], array $lines = [], string $run = 'a'): int
    {
        $order = DB::table('import_shopify_orders')->insertGetId(['run_id' => $run, 'shopify_id' => 'gid://shopify/Order/'.$id, 'payload' => json_encode(array_replace(['id' => 'gid://shopify/Order/'.$id, 'name' => '#'.$id, 'createdAt' => '2026-11-20T12:00:00Z', 'updatedAt' => '2026-11-20T12:00:00Z', 'currencyCode' => 'PEN'], $payload)), 'updated_at' => '2026-11-20 12:00:00']);
        foreach ($lines ?: [$this->line()] as $i => $line) DB::table('import_shopify_order_items')->insert(['run_id' => $run, 'shopify_id' => $id.'-'.$i, 'parent_shopify_id' => 'gid://shopify/Order/'.$id, 'payload' => json_encode($line)]);
        return $order;
    }
    private function line(array $overrides = []): array
    {
        return array_replace(['quantity' => 4, 'currentQuantity' => 4, 'sku' => 'BL-S', 'variantTitle' => 'S', 'variant' => ['id' => 'gid://shopify/ProductVariant/101'], 'originalTotalSet' => ['shopMoney' => ['amount' => '400']], 'discountedTotalSet' => ['shopMoney' => ['amount' => '360']], 'discountAllocations' => [['allocatedAmountSet' => ['shopMoney' => ['amount' => '40']]], ['allocatedAmountSet' => ['shopMoney' => ['amount' => '20']]]]], $overrides);
    }
    private function report(array $filters = []): array { return app(CollectionSalesReport::class)->report(1, [1], $filters); }
    private function readyOrders(): void
    {
        Schema::table('orders', function (Blueprint $t) { $t->integer('store_id')->default(1); $t->string('shopify_order_id')->nullable(); $t->string('shopify_order_name')->nullable(); $t->string('status')->default('registrado'); $t->string('currency_code')->default('PEN'); $t->json('variants')->nullable(); });
    }
    public function test_imports_count_only_collection_lines_with_all_discounts_and_current_quantity(): void
    {
        $this->stage(lines: [$this->line(['currentQuantity' => 2]), $this->line(['variant' => ['id' => '102']]), $this->line(['variant' => ['id' => '103']])]);
        $r = $this->report();
        $this->assertEquals(170, $r['summary']['total_sales']);
        $this->assertSame(1, $r['summary']['orders_count']);
        $this->assertSame(2, $r['summary']['units']);
        $this->assertEquals(85, $r['items'][0]['unit_price']);
        $this->assertSame('S', $r['items'][0]['variant']);
    }
    public function test_excludes_cancelled_test_refunded_foreign_store_and_foreign_currency(): void
    {
        $this->stage('1', ['cancelledAt' => '2026-11-21']); $this->stage('2', ['test' => true]);
        $this->stage('3', [], [$this->line(['currentQuantity' => 0])]); $this->stage('4', ['currencyCode' => 'USD']);
        $this->stage('5', run: 'foreign');
        $r = $this->report(); $this->assertEquals(0, $r['summary']['total_sales']); $this->assertSame(1, $r['coverage']['excluded_currency_lines']);
    }
    public function test_latest_snapshot_wins_even_if_updated_order_no_longer_contains_collection_products(): void
    {
        $this->stage(); $this->stage(payload: ['updatedAt' => '2026-11-22T00:00:00Z'], lines: [$this->line(['variant' => ['id' => '102']])], run: 'b');
        $this->assertEquals(0, $this->report()['summary']['total_sales']);
    }
    public function test_definitive_orders_replace_staging_during_migration_including_cancellations(): void
    {
        $this->stage(); $this->readyOrders();
        DB::table('orders')->insert(['shopify_order_id' => '500', 'shopify_order_name' => '#500', 'variants' => json_encode([['id' => 1, 'quantity' => 1, 'price' => 75]])]);
        $r = $this->report(); $this->assertEquals(75, $r['summary']['total_sales']); $this->assertCount(1, $r['items']); $this->assertSame('orders', $r['items'][0]['source']);
        DB::table('orders')->update(['status' => 'cancelado']); $this->assertEquals(0, $this->report()['summary']['total_sales']);
    }
    public function test_period_search_pagination_and_totals_apply_to_all_filtered_lines(): void
    {
        $this->stage('1', ['createdAt' => '2026-11-01T12:00:00Z']); $this->stage('2'); $this->stage('3', ['createdAt' => '2026-11-21T12:00:00Z']);
        $r = $this->report(['from' => '2026-11-16', 'q' => 'BL-S', 'per_page' => 1]);
        $this->assertEquals(680, $r['summary']['total_sales']); $this->assertSame(2, $r['summary']['orders_count']); $this->assertSame(8, $r['summary']['units']);
        $this->assertSame(2, $r['last_page']); $this->assertCount(1, $r['items']); $this->assertSame('#3', $r['items'][0]['order_name']);
        $this->assertEquals(0, $this->report(['from' => '2026-11-16', 'q' => 'missing'])['summary']['total_sales']);
    }
}
