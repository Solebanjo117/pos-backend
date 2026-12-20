<?php

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\ProductVariant;
use App\Models\ProductVehicleCompatibility;
use App\Models\User;
use App\Models\VehicleMake;
use App\Models\VehicleModel;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
 * Las opciones de filtros del listado de Productos se ajustan a los resultados
 * filtrados: al elegir una categoría, solo se muestran las marcas que tienen
 * productos en esa categoría, y viceversa. Lo mismo aplica para los carros.
 */
beforeEach(function () {
    $this->warehouse = Warehouse::create(['code' => 'W-OPT', 'name' => 'Almacén']);
    $user = User::factory()->create(['role' => 'admin', 'current_warehouse_id' => $this->warehouse->id, 'is_active' => true]);
    $user->warehouses()->attach($this->warehouse->id);
    $this->actingAs($user);

    $this->brandA = Brand::create(['name' => '555', 'status' => 'active']);
    $this->brandB = Brand::create(['name' => 'AISIN', 'status' => 'active']);

    $categoryTerminal = Category::firstOrCreate(['name' => 'TERMINAL EXTERNO']);
    $categoryBuje = Category::firstOrCreate(['name' => 'BUJE']);

    $this->toyota = VehicleMake::create(['name' => 'TOYOTA']);
    $this->nissan = VehicleMake::create(['name' => 'NISSAN']);
    $this->yaris = VehicleModel::create([
        'make_id' => $this->toyota->id,
        'name' => 'YARIS',
        'year_from' => 2000,
        'year_to' => 2005,
        'generation' => 'E110',
    ]);
    $this->sentra = VehicleModel::create([
        'make_id' => $this->nissan->id,
        'name' => 'SENTRA',
        'year_from' => 2007,
        'year_to' => 2012,
    ]);

    $make = function (string $sku, Category $category, Brand $brand, int $stock, array $vehicles = []) {
        $product = Product::create([
            'sku_base' => $sku,
            'name' => "Pieza {$sku}",
            'status' => 'active',
            'category_id' => $category->id,
        ]);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'brand_id' => $brand->id,
            'sku' => $sku,
            'status' => 'active',
            'is_default' => true,
        ]);
        ProductInventory::create([
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'warehouse_id' => $this->warehouse->id,
            'quantity_available' => $stock,
        ]);

        foreach ($vehicles as $vehicle) {
            ProductVehicleCompatibility::create([
                'product_id' => $product->id,
                'model_id' => $vehicle['model_id'],
                'is_default' => $vehicle['is_default'] ?? false,
            ]);
        }

        return $product;
    };

    // TERMINAL EXTERNO: 555 y AISIN, ambos con TOYOTA YARIS E110 2000-2005
    $make('TERM-001', $categoryTerminal, $this->brandA, 5, [['model_id' => $this->yaris->id, 'is_default' => true]]);
    $make('TERM-002', $categoryTerminal, $this->brandB, 3, [['model_id' => $this->yaris->id, 'is_default' => true]]);

    // BUJE: solo 555, con NISSAN SENTRA 2007-2012
    $make('BUJE-001', $categoryBuje, $this->brandA, 2, [['model_id' => $this->sentra->id, 'is_default' => true]]);
});

function filterOptions(string $query): array
{
    return test()->getJson('/api/v1/products?per_page=50&'.$query)->assertOk()->json('filter_options');
}

function names(array $items): array
{
    return collect($items)->pluck('name')->sort()->values()->all();
}

function vehicleLabels(array $items): array
{
    return collect($items)->pluck('label')->sort()->values()->all();
}

it('returns every category, brand and vehicle when no filters are applied', function () {
    $options = filterOptions('');

    expect(names($options['categories']))->toBe(['BUJE', 'TERMINAL EXTERNO'])
        ->and(names($options['brands']))->toBe(['555', 'AISIN'])
        ->and(vehicleLabels($options['vehicles']))->toBe(['NISSAN SENTRA 2007-2012', 'TOYOTA YARIS E110 2000-2005']);
});

it('narrows brands to the ones present in the selected category', function () {
    $categoryId = Category::where('name', 'TERMINAL EXTERNO')->value('id');
    $options = filterOptions("category_id={$categoryId}");

    expect(names($options['categories']))->toBe(['BUJE', 'TERMINAL EXTERNO'])
        ->and(names($options['brands']))->toBe(['555', 'AISIN'])
        ->and(vehicleLabels($options['vehicles']))->toBe(['TOYOTA YARIS E110 2000-2005']);
});

it('excludes brands that have no products in the selected category', function () {
    $categoryId = Category::where('name', 'BUJE')->value('id');
    $options = filterOptions("category_id={$categoryId}");

    expect(names($options['categories']))->toBe(['BUJE', 'TERMINAL EXTERNO'])
        ->and(names($options['brands']))->toBe(['555'])
        ->and(vehicleLabels($options['vehicles']))->toBe(['NISSAN SENTRA 2007-2012']);
});

it('narrows categories to the ones that contain the selected brand', function () {
    $options = filterOptions("brand_id={$this->brandB->id}");

    expect(names($options['categories']))->toBe(['TERMINAL EXTERNO'])
        ->and(names($options['brands']))->toBe(['555', 'AISIN'])
        ->and(vehicleLabels($options['vehicles']))->toBe(['TOYOTA YARIS E110 2000-2005']);
});

it('keeps options consistent when both category and brand filters are applied', function () {
    $categoryId = Category::where('name', 'TERMINAL EXTERNO')->value('id');
    $options = filterOptions("category_id={$categoryId}&brand_id={$this->brandA->id}");

    expect(names($options['categories']))->toBe(['BUJE', 'TERMINAL EXTERNO'])
        ->and(names($options['brands']))->toBe(['555', 'AISIN'])
        ->and(vehicleLabels($options['vehicles']))->toBe(['TOYOTA YARIS E110 2000-2005']);
});

it('includes categories from extra categories in filter options', function () {
    $categoryExtra = Category::firstOrCreate(['name' => 'SUSPENSIÓN']);
    $product = Product::where('sku_base', 'BUJE-001')->first();
    $product->extraCategories()->attach($categoryExtra->id);

    $options = filterOptions('');

    expect(names($options['categories']))->toBe(['BUJE', 'SUSPENSIÓN', 'TERMINAL EXTERNO']);
});

it('narrows categories and brands when a vehicle is selected', function () {
    $vehicleId = ProductVehicleCompatibility::whereHas('model', fn ($q) => $q->where('name', 'YARIS'))->value('id');
    $options = filterOptions("vehicle_id={$vehicleId}");

    // Las opciones del mismo eje (vehículos) mantienen todas las opciones disponibles
    // para permitir cambiar la selección; categorías y marcas sí se ajustan al carro.
    expect(vehicleLabels($options['vehicles']))->toBe(['NISSAN SENTRA 2007-2012', 'TOYOTA YARIS E110 2000-2005'])
        ->and(names($options['categories']))->toBe(['TERMINAL EXTERNO'])
        ->and(names($options['brands']))->toBe(['555', 'AISIN']);
});

it('excludes categories and brands that have no products for the selected vehicle', function () {
    $vehicleId = ProductVehicleCompatibility::whereHas('model', fn ($q) => $q->where('name', 'SENTRA'))->value('id');
    $options = filterOptions("vehicle_id={$vehicleId}");

    expect(vehicleLabels($options['vehicles']))->toBe(['NISSAN SENTRA 2007-2012', 'TOYOTA YARIS E110 2000-2005'])
        ->and(names($options['categories']))->toBe(['BUJE'])
        ->and(names($options['brands']))->toBe(['555']);
});

it('cascades vehicle and category together', function () {
    $categoryId = Category::where('name', 'TERMINAL EXTERNO')->value('id');
    $vehicleId = ProductVehicleCompatibility::whereHas('model', fn ($q) => $q->where('name', 'YARIS'))->value('id');
    $options = filterOptions("category_id={$categoryId}&vehicle_id={$vehicleId}");

    expect(vehicleLabels($options['vehicles']))->toBe(['TOYOTA YARIS E110 2000-2005'])
        ->and(names($options['categories']))->toBe(['TERMINAL EXTERNO'])
        ->and(names($options['brands']))->toBe(['555', 'AISIN']);
});

it('filters products by selected vehicle', function () {
    $vehicleId = ProductVehicleCompatibility::whereHas('model', fn ($q) => $q->where('name', 'SENTRA'))->value('id');
    $skus = collect(test()->getJson('/api/v1/products?per_page=50&vehicle_id='.$vehicleId)->assertOk()->json('data'))
        ->pluck('sku_base')
        ->filter(fn ($sku) => str_starts_with($sku, 'TERM-') || str_starts_with($sku, 'BUJE-'))
        ->values()
        ->all();

    expect($skus)->toBe(['BUJE-001']);
});
