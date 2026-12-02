<?php

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\ProductSupplier;
use App\Models\ProductVariant;
use App\Models\ProductVehicleCompatibility;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
 * Pedido de Luis (2026-12-02): la barra de Productos filtra por artículos con o sin inventario,
 * archivados, proveedor predeterminado, tipo de artículo y carro; y cada columna se ordena al
 * hacer clic en su cabecera.
 */
beforeEach(function () {
    $this->warehouse = Warehouse::create(['code' => 'W-FIL', 'name' => 'Almacén']);
    $user = User::factory()->create(['role' => 'admin', 'current_warehouse_id' => $this->warehouse->id, 'is_active' => true]);
    $user->warehouses()->attach($this->warehouse->id);
    $this->actingAs($user);

    $brand = Brand::create(['name' => '555', 'status' => 'active']);
    $make = function (string $sku, string $category, int $stock, ?string $car) use ($brand): Product {
        $product = Product::create([
            'sku_base' => $sku,
            'name' => "Pieza {$sku}",
            'status' => 'active',
            'category_id' => Category::firstOrCreate(['name' => $category])->id,
        ]);
        $variant = ProductVariant::create(['product_id' => $product->id, 'brand_id' => $brand->id, 'sku' => $sku, 'status' => 'active', 'is_default' => true]);
        ProductInventory::create(['product_id' => $product->id, 'variant_id' => $variant->id, 'warehouse_id' => $this->warehouse->id, 'quantity_available' => $stock]);
        if ($car) {
            ProductVehicleCompatibility::create(['product_id' => $product->id, 'scope_type' => 'raw', 'raw_vehicle_text' => $car, 'raw_vehicle_key' => strtolower($car)]);
        }
        $product->setRelation('defaultVariantForTest', $variant);

        return $product;
    };

    $this->a = $make('FIL-A', 'Terminales', 5, 'Toyota HILUX');
    $this->b = $make('FIL-B', 'Bujes', 0, 'Nissan SENTRA');
    $this->c = $make('FIL-C', 'Rótulas', 2, null);
});

function listedSkus(string $query): array
{
    return collect(test()->getJson('/api/v1/products?per_page=50&'.$query)->assertOk()->json('data'))
        ->pluck('sku_base')->filter(fn ($sku) => str_starts_with($sku, 'FIL-'))->values()->all();
}

it('filters products with and without stock', function () {
    expect(listedSkus('stock=with&sortField=sku&sortDirection=asc'))->toBe(['FIL-A', 'FIL-C'])
        ->and(listedSkus('stock=without'))->toBe(['FIL-B']);
});

it('filters by default supplier, inventory type and car', function () {
    $supplier = Supplier::create(['name' => 'Proveedor Uno']);
    ProductSupplier::create(['product_id' => $this->b->id, 'variant_id' => $this->b->defaultVariantForTest->id, 'supplier_id' => $supplier->id, 'supplier_cost' => 3, 'is_preferred' => true]);
    $this->c->forceFill(['inventory_type' => Product::INVENTORY_TYPE_NON_INVENTORY])->save();

    expect(listedSkus("supplier_id={$supplier->id}"))->toBe(['FIL-B'])
        ->and(listedSkus('inventory_type=non_inventory'))->toBe(['FIL-C'])
        ->and(listedSkus('vehicle=without'))->toBe(['FIL-C'])
        ->and(listedSkus('vehicle=with&sortField=sku&sortDirection=asc'))->toBe(['FIL-A', 'FIL-B']);
});

it('sorts by each table column, both directions, with empty values last', function () {
    expect(listedSkus('sortField=category&sortDirection=asc'))->toBe(['FIL-B', 'FIL-C', 'FIL-A'])
        ->and(listedSkus('sortField=category&sortDirection=desc'))->toBe(['FIL-A', 'FIL-C', 'FIL-B'])
        ->and(listedSkus('sortField=vehicle&sortDirection=asc'))->toBe(['FIL-B', 'FIL-A', 'FIL-C'])
        ->and(listedSkus('sortField=vehicle&sortDirection=desc'))->toBe(['FIL-A', 'FIL-B', 'FIL-C'])
        ->and(listedSkus('sortField=stock&sortDirection=desc'))->toBe(['FIL-A', 'FIL-C', 'FIL-B'])
        ->and(listedSkus('sortField=sku&sortDirection=desc'))->toBe(['FIL-C', 'FIL-B', 'FIL-A'])
        ->and(listedSkus('sortField=name&sortDirection=asc'))->toBe(['FIL-A', 'FIL-B', 'FIL-C']);
});

it('lists archived products', function () {
    $this->b->delete();

    expect(listedSkus('archived=true'))->toBe(['FIL-B'])
        ->and(listedSkus('sortField=sku&sortDirection=asc'))->toBe(['FIL-A', 'FIL-C']);
});
