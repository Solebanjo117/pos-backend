<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\AssignAttributesRequest;
use App\Http\Requests\CheckProductCodeRequest;
use App\Http\Requests\IndexProductRequest;
use App\Http\Requests\ProductProfileRequest;
use App\Http\Requests\RegenerateProductNameRequest;
use App\Http\Requests\StoreProductRequest;
use App\Http\Requests\UpdateProductRequest;
use App\Http\Resources\ProductDetailResource;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use App\Models\ProductPricing;
use App\Models\ProductVariant;
use App\Models\ProductVehicleCompatibility;
use App\Services\InventoryFifoService;
use App\Services\ProductCodeService;
use App\Services\ProductProfileService;
use App\Services\ProductService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class ProductController extends Controller
{
    public function __construct(
        private readonly ProductService $productService,
        private readonly ProductProfileService $productProfileService,
        private readonly ProductCodeService $productCodeService,
    ) {}

    /**
     * Display a listing of products.
     */
    public function index(IndexProductRequest $request): AnonymousResourceCollection
    {
        $perPage = min($request->get('per_page', 20), 50);

        // Archive filter: 'true' = only trashed, 'all' = withTrashed, default = active only
        $archived = $request->get('archived', 'false');
        if ($archived === 'true') {
            $query = Product::onlyTrashed()->with(['pricing', 'productLine', 'category', 'extraCategories', 'attributes', 'engine', 'media']);
        } elseif ($archived === 'all') {
            $query = Product::withTrashed()->with(['pricing', 'productLine', 'category', 'extraCategories', 'attributes', 'engine', 'media']);
        } else {
            $query = Product::query()->with(['pricing', 'productLine', 'category', 'extraCategories', 'attributes', 'engine', 'media']);
        }

        // Filters
        if ($request->has('status')) {
            $query->where('status', $request->get('status'));
        }

        if ($request->has('brand_id')) {
            $brandIds = $request->get('brand_id');
            // Support both single value and array
            if (is_array($brandIds)) {
                $query->whereHas('variants', function ($q) use ($brandIds) {
                    $q->whereIn('brand_id', $brandIds);
                });
            } else {
                $query->whereHas('variants', function ($q) use ($brandIds) {
                    $q->where('brand_id', $brandIds);
                });
            }
        }

        if ($request->has('category_id')) {
            $categoryIds = $request->get('category_id');
            // Support both single value and array
            if (is_array($categoryIds)) {
                $query->where(function ($categoryQuery) use ($categoryIds) {
                    $categoryQuery->whereIn('category_id', $categoryIds)
                        ->orWhereHas('extraCategories', function ($extraQuery) use ($categoryIds) {
                            $extraQuery->whereIn('categories.id', $categoryIds);
                        });
                });
            } else {
                $query->where(function ($categoryQuery) use ($categoryIds) {
                    $categoryQuery->where('category_id', $categoryIds)
                        ->orWhereHas('extraCategories', function ($extraQuery) use ($categoryIds) {
                            $extraQuery->where('categories.id', $categoryIds);
                        });
                });
            }
        }

        // Eager load ALL variant relationships together to avoid overwriting
        $warehouseId = $request->get('warehouse_id') ?? $request->user()?->current_warehouse_id;

        // For archived products, variants are also soft-deleted — must withTrashed
        $query->with([
            'defaultVariant.brand',
            'variants' => function ($q) use ($archived) {
                if ($archived === 'true' || $archived === 'all') {
                    $q->withTrashed();
                }
            },
            'variants.brand',
            'variants.codes',
            'variants.pricing',
            'variants.suppliers',
            'variants.inventory' => function ($q) use ($warehouseId) {
                if ($warehouseId) {
                    $q->where('warehouse_id', $warehouseId);
                }
            },
            'variants.inventory.warehouse',
            'inventory' => function ($q) use ($warehouseId) {
                if ($warehouseId) {
                    $q->where('warehouse_id', $warehouseId);
                }
            },
            'codes',
            'vehicleCompatibility.make',
            'vehicleCompatibility.model.make',
            'vehicleCompatibility.engine.model.make',
            'vehicleCompatibility.chassis.model.make',
        ]);

        // ProductLine Filter
        if ($request->has('product_line_id')) {
            $query->where('product_line_id', $request->get('product_line_id'));
        }

        // Explicit VIN Filter
        if ($request->has('vin')) {
            $vinValue = $request->get('vin');
            $query->whereHas('vins', function ($q) use ($vinValue) {
                $q->where('vin', 'ilike', "%{$vinValue}%");
            });
        }

        $searchTerm = $request->filled('search')
            ? $request->get('search')
            : ($request->filled('sku') ? $request->get('sku') : null);

        $normalizedSearchTokens = collect();
        if (! empty($searchTerm)) {
            $normalizedSearchTokens = collect(preg_split('/\s+/', mb_strtolower(trim((string) $searchTerm))))
                ->filter(fn ($token) => $token !== '');
        }

        if (! empty($searchTerm)) {
            $query->search($searchTerm);
        }

        $exactCodeMatch = ! empty($searchTerm)
            ? $this->productCodeService->findActive((string) $searchTerm)
            : null;

        // Attribute Filter (format: "Value" or "Name:Value")
        if ($request->has('attribute_value')) {
            $attrValue = $request->get('attribute_value');
            if (str_contains($attrValue, ':')) {
                [$name, $value] = explode(':', $attrValue, 2);
                $query->whereHas('attributes', function ($q) use ($name, $value) {
                    $q->whereNull('variant_id')
                        ->where('name', $name)
                        ->where('value', $value);
                });
            } else {
                $query->whereHas('attributes', function ($q) use ($attrValue) {
                    $q->whereNull('variant_id')
                        ->where('value', $attrValue);
                });
            }
        }

        // Vehicle Context Filter
        $engineId = $request->has('vehicle_engine_id') ? (int) $request->get('vehicle_engine_id') : null;
        $chassisId = $request->has('vehicle_chassis_id') ? (int) $request->get('vehicle_chassis_id') : null;
        $vehicleModelId = $request->filled('vehicle_model_id') ? (int) $request->get('vehicle_model_id') : null;

        // Coincidencia por motor: un vehículo exacto (modelo + motor) solo cuenta si el modelo también coincide.
        $matchesEngine = function ($q) use ($engineId, $vehicleModelId): void {
            $q->where('engine_id', $engineId);
            if ($vehicleModelId) {
                $q->where(function ($scope) use ($vehicleModelId): void {
                    $scope->whereNull('scope_type')
                        ->orWhere('scope_type', '!=', 'vehicle')
                        ->orWhere('model_id', $vehicleModelId);
                });
            }
        };

        if ($engineId || $chassisId) {
            // Mark exact fit by context (engine and/or chassis).
            if ($engineId) {
                $query->withExists(['vehicleCompatibility as is_exact_fit_engine' => $matchesEngine]);
            }

            if ($chassisId) {
                $query->withExists(['compatibleChassis as is_exact_fit_chassis' => function ($q) use ($chassisId) {
                    $q->where('vehicle_chassis.id', $chassisId);
                }]);
            }

            // Mark if product has ANY explicit fitment constraints (engine and/or chassis).
            $query->withExists('vehicleCompatibility as has_any_compatibility');

            // Strict filter (default true): exact fit OR universal.
            $strictFitment = $request->boolean('strict_fitment', true);
            if ($strictFitment) {
                $query->where(function ($q) use ($engineId, $chassisId, $matchesEngine) {
                    if ($engineId) {
                        $q->whereHas('vehicleCompatibility', $matchesEngine);
                    }

                    if ($chassisId) {
                        if ($engineId) {
                            $q->orWhereHas('compatibleChassis', function ($sub) use ($chassisId) {
                                $sub->where('vehicle_chassis.id', $chassisId);
                            });
                        } else {
                            $q->whereHas('compatibleChassis', function ($sub) use ($chassisId) {
                                $sub->where('vehicle_chassis.id', $chassisId);
                            });
                        }
                    }

                    // Universal product: no explicit compatibility records.
                    $q->orWhereDoesntHave('vehicleCompatibility');
                });
            }
        }

        // Existencia (2026-12-02): "with" = artículos con inventario, "without" = sin inventario.
        // Con las dos casillas marcadas, el frontend no envía nada (se ven todos).
        $hasStock = function ($q) use ($warehouseId): void {
            $q->where('quantity_available', '>', 0)
                ->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId));
        };
        $stockFilter = $request->get('stock');
        if ($stockFilter === 'with' || $request->boolean('has_stock') || $request->boolean('in_stock')) {
            $query->whereHas('variants.inventory', $hasStock);
        } elseif ($stockFilter === 'without') {
            $query->whereDoesntHave('variants.inventory', $hasStock);
        }

        // Proveedor predeterminado: alguna marca del producto tiene a ese proveedor por defecto (el más barato).
        if ($request->filled('supplier_id')) {
            $supplierId = (int) $request->get('supplier_id');
            $query->whereHas('productSuppliers', fn ($q) => $q->where('supplier_id', $supplierId)->where('is_preferred', true));
        }

        if ($request->filled('inventory_type')) {
            $query->where('inventory_type', $request->get('inventory_type'));
        }

        if ($request->get('vehicle') === 'with') {
            $query->whereHas('vehicleCompatibility');
        } elseif ($request->get('vehicle') === 'without') {
            $query->whereDoesntHave('vehicleCompatibility');
        }

        if ($request->filled('min_price') || $request->filled('max_price')) {
            $query->where(function ($query) use ($request): void {
                $applyPriceRange = function ($pricingQuery) use ($request): void {
                    $pricingQuery
                        ->when($request->filled('min_price'), fn ($query) => $query->where('base_price', '>=', $request->float('min_price')))
                        ->when($request->filled('max_price'), fn ($query) => $query->where('base_price', '<=', $request->float('max_price')));
                };

                $query->whereHas('pricing', $applyPriceRange)
                    ->orWhereHas('variants.pricing', $applyPriceRange);
            });
        }

        // Dynamic sorting
        $allowedSortFields = ['name', 'sku_base', 'status', 'created_at', 'updated_at'];
        $requestedSort = $request->get('sort');
        [$sortField, $sortDirection] = match ($requestedSort) {
            'name_asc' => ['name', 'asc'],
            'sku_asc' => ['sku_base', 'asc'],
            'newest' => ['created_at', 'desc'],
            'price_asc' => ['pos_sort_price', 'asc'],
            'price_desc' => ['pos_sort_price', 'desc'],
            default => [$request->get('sortField', 'created_at'), $request->get('sortDirection', 'desc')],
        };
        if (in_array($requestedSort, ['price_asc', 'price_desc'], true)) {
            $query->addSelect([
                'pos_sort_price' => ProductPricing::query()
                    ->selectRaw('MIN(base_price)')
                    ->whereColumn('product_id', 'products.id'),
            ]);
            $allowedSortFields[] = 'pos_sort_price';
        }
        // Map legacy 'sku' sort to 'sku_base'
        if ($sortField === 'sku') {
            $sortField = 'sku_base';
        }
        if (! in_array(strtolower((string) $sortDirection), ['asc', 'desc'])) {
            $sortDirection = 'desc';
        }
        $sortDirection = strtolower((string) $sortDirection);
        if ($exactCodeMatch) {
            $query->orderByRaw('CASE WHEN products.id = ? THEN 0 ELSE 1 END', [$exactCodeMatch->product_id]);
        }

        // Orden por columna de la tabla (2026-12-02). Los productos sin valor van siempre al final.
        $columnSort = $this->columnSortSubquery((string) $sortField, $warehouseId);
        if ($columnSort !== null) {
            $query->addSelect(['column_sort_value' => $columnSort]);
            $query->orderByRaw('column_sort_value '.($sortDirection === 'asc' ? 'asc' : 'desc').' nulls last');
        } else {
            if (! in_array($sortField, $allowedSortFields)) {
                $sortField = 'created_at';
            }
            $query->orderBy($sortField, $sortDirection);
        }
        $query->orderBy('products.id', $sortDirection);

        $products = $query->paginate($perPage);

        // Append fitment_status to resources
        $products->getCollection()->transform(function ($product) use ($normalizedSearchTokens) {
            $hasExactFitContext = isset($product->is_exact_fit)
                || isset($product->is_exact_fit_engine)
                || isset($product->is_exact_fit_chassis);

            if ($hasExactFitContext) {
                $isExactFit = (bool) ($product->is_exact_fit ?? false)
                    || (bool) ($product->is_exact_fit_engine ?? false)
                    || (bool) ($product->is_exact_fit_chassis ?? false);

                if ($isExactFit) {
                    $product->fitment_status = 'exact';
                } elseif (! ($product->has_any_compatibility ?? false)) {
                    $product->fitment_status = 'universal';
                } else {
                    $product->fitment_status = 'incompatible'; // Should be filtered out by strict query above
                }
            }

            if ($normalizedSearchTokens->isNotEmpty()) {
                $product->search_match_type = null;
                $product->search_match_system_id = null;
                $product->search_match_variant_id = null;

                $productSystemId = mb_strtolower((string) ($product->system_id ?? ''));
                if ($productSystemId !== '' && $normalizedSearchTokens->contains($productSystemId)) {
                    $product->search_match_type = 'product';
                    $product->search_match_system_id = $product->system_id;
                } else {
                    $matchedVariant = collect($product->variants ?? [])->first(function ($variant) use ($normalizedSearchTokens) {
                        $variantSystemId = mb_strtolower((string) ($variant->system_id ?? ''));

                        return $variantSystemId !== '' && $normalizedSearchTokens->contains($variantSystemId);
                    });

                    if ($matchedVariant) {
                        $product->search_match_type = 'variant';
                        $product->search_match_system_id = $matchedVariant->system_id;
                        $product->search_match_variant_id = $matchedVariant->id;
                    }
                }
            }

            return $product;
        });

        // Costo y precio FIFO de todas las variantes de la página en lote (antes: 2 consultas por variante).
        $fifoItems = collect($products->items())->flatMap(
            fn (Product $product) => $product->variants->flatMap(
                fn ($variant) => $variant->relationLoaded('inventory')
                    ? $variant->inventory->map(fn ($inventory): array => [
                        'product_id' => (int) $variant->product_id,
                        'variant_id' => (int) $variant->id,
                        'warehouse_id' => (int) $inventory->warehouse_id,
                    ])
                    : []
            )
        );
        // Se guarda en la petición base: el Form Request es otra instancia y el Resource recibe la base.
        app('request')->attributes->set(
            InventoryFifoService::PRICING_MAP_ATTRIBUTE,
            app(InventoryFifoService::class)->currentFifoPricingMany($fifoItems),
        );

        return ProductResource::collection($products);
    }

    /**
     * Check for potential duplicate products by SKU base (primary) or name.
     * GET /api/v1/products/check-duplicate?sku=xxx&name=yyy
     */
    public function checkDuplicate(CheckProductCodeRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $codeValue = (string) ($validated['code'] ?? $validated['sku'] ?? '');
        $match = $this->productCodeService->findActive($codeValue);

        if (! $match) {
            return response()->json(['data' => []]);
        }

        if (($validated['exclude_variant_id'] ?? null) === $match->variant_id) {
            return response()->json(['data' => []]);
        }
        // Una marca puede usar los números de parte de su propio producto: no es un duplicado.
        if ($match->variant_id === null && isset($validated['exclude_variant_id'])
            && (int) ProductVariant::query()->whereKey((int) $validated['exclude_variant_id'])->value('product_id') === (int) $match->product_id) {
            return response()->json(['data' => []]);
        }
        if (($validated['exclude_product_id'] ?? null) === $match->product_id) {
            return response()->json(['data' => []]);
        }

        return response()->json(['data' => [[
            'id' => $match->product_id,
            'variant_id' => $match->variant_id,
            'name' => $match->product->name,
            'sku_base' => $match->product->sku_base,
            'primary_code' => $match->variant?->codes->firstWhere('is_primary', true)?->code
                ?? $match->product->codes->firstWhere('is_primary', true)?->code,
            'matched_code' => $match->code,
            'normalized_code' => $match->normalized_code,
            'url' => '/products/'.$match->product_id.'/edit',
        ]]]);
    }

    /**
     * Store a newly created product.
     */
    public function store(StoreProductRequest $request): JsonResponse
    {
        $product = $this->productService->createProduct($request->validated());

        return response()->json([
            'data' => new ProductResource($product),
            'message' => 'Producto creado exitosamente',
        ], 201);
    }

    /**
     * Duplicate an existing product with its core relationships.
     */
    public function duplicate(Product $product): JsonResponse
    {
        $duplicatedProduct = $this->productService->duplicateProduct($product);

        return response()->json([
            'data' => new ProductResource($duplicatedProduct),
            'message' => 'Producto duplicado. Ajusta los campos necesarios.',
        ], 201);
    }

    /**
     * Kept temporarily so older clients receive an explicit deprecation response.
     */
    public function nextSku(Request $request): JsonResponse
    {
        return response()->json([
            'message' => 'La generación automática de códigos comerciales fue retirada.',
            'code' => 'PRODUCT_CODE_AUTO_GENERATION_REMOVED',
        ], 410);
    }

    /**
     * Display the specified product with detailed information.
     */
    public function show(Request $request, int $id): ProductDetailResource
    {
        $includes = $request->get('include', '');
        $includesArray = $includes ? explode(',', $includes) : [];

        $warehouseId = $request->input('warehouse_id');
        if (is_array($warehouseId)) {
            $warehouseId = reset($warehouseId);
        }
        $warehouseId = filter_var($warehouseId, FILTER_VALIDATE_INT) ?: null;

        // Fallback to user's current warehouse if not specified
        if (! $warehouseId) {
            $warehouseId = $request->user()?->current_warehouse_id;
        }

        $product = $this->productService->getProductDetail($id, $includesArray, $warehouseId);

        return new ProductDetailResource($product);
    }

    /**
     * Display the operational 360 profile for a product and its variants.
     */
    public function profile(ProductProfileRequest $request, Product $product): JsonResponse
    {
        return response()->json([
            'data' => $this->productProfileService->profile($product, $request->validated()),
        ]);
    }

    /**
     * Update the specified product.
     */
    public function update(UpdateProductRequest $request, Product $product): JsonResponse
    {
        $updatedProduct = $this->productService->updateProduct($product, $request->validated());

        return response()->json([
            'data' => new ProductResource($updatedProduct),
            'message' => 'Producto actualizado correctamente',
        ]);
    }

    /**
     * POST /api/v1/products/{product}/regenerate-name
     * Re-generate auto name from category + vehicle compatibility.
     */
    public function regenerateName(RegenerateProductNameRequest $request, Product $product): JsonResponse
    {
        $validated = $request->validated();

        if ($request->hasAny(['category_id', 'extra_category_ids'])) {
            $product = $this->productService->updateProduct($product, $validated);
        }

        $updated = $this->productService->updateProductNameWithVehicles($product);

        return response()->json([
            'data' => new ProductResource($updated),
            'message' => 'Descripción regenerada correctamente',
        ]);
    }

    /**
     * POST /api/v1/products/{product}/preview-name
     * Preview generated name without saving product metadata.
     */
    public function previewName(RegenerateProductNameRequest $request, Product $product): JsonResponse
    {
        return response()->json([
            'data' => [
                'name' => $this->productService->previewProductName($product, $request->validated()),
            ],
            'message' => 'Vista previa generada correctamente',
        ]);
    }

    /**
     * Remove the specified product (soft delete / archive).
     */
    public function destroy(Product $product): JsonResponse
    {
        $product->delete();

        return response()->json([
            'message' => 'Producto archivado correctamente',
        ]);
    }

    /**
     * Restore a soft-deleted (archived) product.
     */
    public function restore(int $id): JsonResponse
    {
        $product = Product::onlyTrashed()->findOrFail($id);
        $product->restore();

        return response()->json([
            'message' => 'Producto restaurado correctamente',
            'data' => new ProductResource($product),
        ]);
    }

    /**
     * Assign or update attributes for a product.
     */
    public function assignAttributes(AssignAttributesRequest $request, Product $product): JsonResponse
    {
        $this->productService->assignAttributes($product, $request->validated()['attributes']);

        return response()->json([
            'data' => [
                'product_id' => $product->id,
                'attributes_updated' => count($request->validated()['attributes']),
            ],
            'message' => 'Atributos asignados correctamente',
        ]);
    }

    /**
     * Delete a specific attribute from a product.
     */
    public function deleteAttribute(Product $product, int $attributeDefinitionId): JsonResponse
    {
        $deleted = $product->attributes()
            ->where('attribute_definition_id', $attributeDefinitionId)
            ->delete();

        if (! $deleted) {
            return response()->json([
                'message' => 'Atributo no encontrado',
            ], 404);
        }

        return response()->json([
            'message' => 'Atributo eliminado',
        ]);
    }

    /**
     * Assign a supplier to the product.
     */
    public function assignSupplier(Request $request, Product $product): JsonResponse
    {
        $validated = $request->validate([
            'supplier_id' => 'required|exists:suppliers,id',
            'supplier_cost' => 'required|numeric|min:0',
            'lead_time_days' => 'nullable|integer|min:0',
            'minimum_order_quantity' => 'nullable|integer|min:1',
            'is_preferred' => 'nullable|boolean',
        ]);

        $this->productService->assignSupplier(
            $product,
            $validated['supplier_id'],
            $validated
        );

        return response()->json([
            'message' => 'Proveedor asignado correctamente',
        ]);
    }

    /**
     * Remove a supplier from the product.
     */
    public function removeSupplier(Product $product, int $supplierId): JsonResponse
    {
        $product->suppliers()->detach($supplierId);

        return response()->json([
            'message' => 'Proveedor eliminado del producto',
        ]);
    }

    /**
     * Add vehicle compatibility.
     */
    public function addCompatibility(Request $request, Product $product): JsonResponse
    {
        $validated = $request->validate([
            'engine_id' => 'required|exists:vehicle_engines,id',
            'notes' => 'nullable|string',
        ]);

        $this->productService->addCompatibility(
            $product,
            $validated['engine_id'],
            $validated['notes'] ?? null
        );

        return response()->json([
            'message' => 'Compatibilidad agregada correctamente',
        ]);
    }

    /**
     * Remove vehicle compatibility.
     */
    public function removeCompatibility(Product $product, int $engineId): JsonResponse
    {
        $product->compatibleEngines()->detach($engineId);

        return response()->json([
            'message' => 'Compatibilidad eliminada',
        ]);
    }

    /**
     * Add alternative product.
     */
    public function addAlternative(Request $request, Product $product): JsonResponse
    {
        $validated = $request->validate([
            'alternative_product_id' => 'required|exists:products,id',
            'relationship_type' => 'required|in:compatible,substitute,upgrade',
        ]);

        $product->alternatives()->syncWithoutDetaching([
            $validated['alternative_product_id'] => [
                'relationship_type' => $validated['relationship_type'],
            ],
        ]);

        return response()->json([
            'message' => 'Producto alternativo agregado',
        ]);
    }

    /**
     * Remove alternative product.
     */
    public function removeAlternative(Product $product, int $alternativeId): JsonResponse
    {
        $product->alternatives()->detach($alternativeId);

        return response()->json([
            'message' => 'Producto alternativo eliminado',
        ]);
    }

    /**
     * Get all images for a product.
     */
    public function getImages(Product $product): JsonResponse
    {
        $product->loadMissing(['media', 'category.media', 'extraCategories.media']);

        $images = collect($product->all_images)
            ->values()
            ->map(fn (array $image, int $index) => [
                'id' => $image['id'] ?? null,
                'url' => $image['url'],
                'original_filename' => $image['original_filename']
                    ?? $image['category_name']
                    ?? 'Imagen',
                'display_order' => $image['display_order'] ?? $index,
                'source' => $image['source'] ?? 'media',
                'source_category_id' => $image['source_category_id'] ?? null,
                'category_name' => $image['category_name'] ?? null,
                'category_media_id' => $image['category_media_id'] ?? null,
            ]);

        return response()->json(['data' => $images]);
    }

    /**
     * Upload one or more product images.
     */
    public function uploadImage(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'images' => 'required',
            'images.*' => 'image|mimes:jpeg,png,jpg,webp|max:5120',
        ]);

        $product = Product::findOrFail($id);

        // Support both single 'image' field and multiple 'images' field
        $files = $request->file('images');
        if (! is_array($files)) {
            // Single file upload (backwards compat with 'image' field)
            $singleFile = $request->file('image') ?? $request->file('images');
            $files = $singleFile ? [$singleFile] : [];
        }

        $maxOrder = $product->media()
            ->where('media_type', 'image')
            ->max('display_order') ?? -1;

        $uploaded = [];

        foreach ($files as $file) {
            $path = $file->store('products', 'public');
            $maxOrder++;

            $media = $product->media()->create([
                'media_type' => 'image',
                'category' => 'photo',
                'file_path' => $path,
                'original_filename' => $file->getClientOriginalName(),
                'file_size' => $file->getSize(),
                'display_order' => $maxOrder,
            ]);

            $uploaded[] = [
                'id' => $media->id,
                'url' => $media->url,
                'original_filename' => $media->original_filename,
                'display_order' => $media->display_order,
            ];
        }

        // Set first image as product thumbnail if none exists
        if (! $product->image_url && count($uploaded) > 0) {
            $firstMedia = $product->media()
                ->where('media_type', 'image')
                ->orderBy('display_order')
                ->first();
            if ($firstMedia) {
                $product->update(['image_url' => $firstMedia->file_path]);
            }
        }

        return response()->json([
            'message' => count($uploaded).' image(s) uploaded successfully',
            'data' => $uploaded,
        ]);
    }

    /**
     * Delete a specific product image.
     */
    public function deleteImage(int $productId, int $mediaId): JsonResponse
    {
        $product = Product::findOrFail($productId);
        $media = $product->media()->where('id', $mediaId)->firstOrFail();

        // Delete file from storage
        if (\Illuminate\Support\Facades\Storage::disk('public')->exists($media->file_path)) {
            \Illuminate\Support\Facades\Storage::disk('public')->delete($media->file_path);
        }

        $wasThumb = ($product->image_url === $media->file_path);
        $media->delete();

        // If deleted image was the thumbnail, promote next one
        if ($wasThumb) {
            $nextImage = $product->media()
                ->where('media_type', 'image')
                ->orderBy('display_order')
                ->first();
            $product->update(['image_url' => $nextImage?->file_path]);
        }

        return response()->json([
            'message' => 'Image deleted successfully',
        ]);
    }

    // ==================== REFERENCES & ALTERNATIVES ====================

    /**
     * GET /api/v1/products/{id}/alternatives
     *
     * Returns upsale products (compatible, substitute, upgrade).
     * Excludes cross_reference and same_category types.
     */
    public function alternatives(Product $product): JsonResponse
    {
        $upsaleTypes = ['compatible', 'substitute', 'upgrade'];

        $alternatives = $product->alternatives()
            ->wherePivotIn('relationship_type', $upsaleTypes)
            ->get()
            ->map(function ($alt) {
                return [
                    'id' => $alt->id,
                    'sku' => $alt->sku_base,
                    'name' => $alt->name,
                    'relationship_type' => $alt->pivot->relationship_type,
                    'source' => 'manual',
                ];
            });

        return response()->json([
            'data' => $alternatives->values(),
        ]);
    }

    // ==================== VIN LINKING ====================

    /**
     * GET /api/v1/products/{id}/vins
     * List all VINs for a product
     */
    public function vins(Product $product): JsonResponse
    {
        return response()->json([
            'data' => $product->vins()->orderBy('vin')->get(),
        ]);
    }

    /**
     * POST /api/v1/products/{id}/vins
     * Add a VIN to a product
     */
    public function addVin(Request $request, Product $product): JsonResponse
    {
        $validated = $request->validate([
            'vin' => ['required', 'string', 'min:1', 'max:40', 'regex:/^[A-HJ-NPR-Z0-9]+$/i'],
            'notes' => 'nullable|string|max:255',
        ]);

        $vin = $product->vins()->firstOrCreate(
            ['vin' => strtoupper($validated['vin'])],
            ['notes' => $validated['notes'] ?? null]
        );

        // Regenerate product name with vehicle info from VIN
        $this->productService->updateProductNameWithVehicles($product);

        return response()->json([
            'message' => 'VIN vinculado correctamente',
            'data' => $vin,
        ], 201);
    }

    /**
     * DELETE /api/v1/products/{id}/vins/{vinId}
     * Remove a VIN from a product
     */
    public function removeVin(Product $product, int $vinId): JsonResponse
    {
        $vin = $product->vins()->findOrFail($vinId);
        $vin->delete();

        // Regenerate product name without the removed VIN's vehicle
        $this->productService->updateProductNameWithVehicles($product);

        return response()->json([
            'message' => 'VIN eliminado correctamente',
        ]);
    }

    /**
     * GET /api/v1/products/{id}/vehicle-compatibility
     * Cross-reference product VINs with vehicle_vins table to return
     * full vehicle compatibility info (make → model → engine → chassis).
     */
    public function vehicleCompatibility(Product $product): JsonResponse
    {
        // Get compatibility records with chassis data
        $compatibility = ProductVehicleCompatibility::where('product_id', $product->id)
            ->with(['make', 'model.make', 'engine.model.make', 'chassis.model.make'])
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get()
            ->map(function ($comp) {
                $makeName = $comp->make?->name
                    ?? $comp->model?->make?->name
                    ?? $comp->engine?->model?->make?->name
                    ?? $comp->chassis?->model?->make?->name;
                $modelName = $comp->model?->name
                    ?? $comp->engine?->model?->name
                    ?? $comp->chassis?->model?->name;

                $entry = [
                    'id' => $comp->id,
                    'scope_type' => $comp->scope_type,
                    'make_id' => $comp->make_id,
                    'model_id' => $comp->model_id,
                    'make' => $makeName,
                    'model' => $modelName,
                    'year_range' => $comp->model?->year_range ?? $comp->engine?->model?->year_range ?? ($comp->chassis?->model?->year_range ?? null),
                    'engine' => $comp->engine?->full_description,
                    'chassis' => null,
                    'all_engines' => (bool) $comp->all_engines,
                    'all_chassis' => (bool) $comp->all_chassis,
                    'is_default' => (bool) $comp->is_default,
                    'notes' => $comp->notes,
                ];

                if ($comp->chassis) {
                    $entry['chassis'] = [
                        'id' => $comp->chassis->id,
                        'code' => $comp->chassis->code,
                        'name' => $comp->chassis->name,
                        'full_description' => $comp->chassis->full_description,
                    ];
                }

                return $entry;
            });

        return response()->json(['data' => $compatibility]);
    }

    /**
     * Valor por el que se ordena una columna calculada de la tabla de Productos: categoría principal,
     * carro principal, existencia (en el almacén actual) o precio. Null si el campo no es de estos.
     */
    private function columnSortSubquery(string $field, mixed $warehouseId): ?\Illuminate\Database\Query\Builder
    {
        return match ($field) {
            'category' => DB::table('categories')
                ->select('categories.name')
                ->whereColumn('categories.id', 'products.category_id')
                ->limit(1),
            'vehicle' => DB::table('product_vehicle_compatibility as pvc')
                ->leftJoin('vehicle_models as vm', 'vm.id', '=', 'pvc.model_id')
                ->leftJoin('vehicle_makes as mk', 'mk.id', '=', DB::raw('COALESCE(pvc.make_id, vm.make_id)'))
                ->selectRaw("LOWER(COALESCE(pvc.raw_vehicle_text, TRIM(COALESCE(mk.name, '') || ' ' || COALESCE(vm.name, ''))))")
                ->whereColumn('pvc.product_id', 'products.id')
                ->orderByDesc('pvc.is_default')
                ->orderBy('pvc.id')
                ->limit(1),
            'stock' => DB::table('product_inventory')
                ->selectRaw('COALESCE(SUM(quantity_available), 0)')
                ->whereColumn('product_inventory.product_id', 'products.id')
                ->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId)),
            'price' => DB::table('product_pricing')
                ->selectRaw('MIN(base_price)')
                ->whereColumn('product_pricing.product_id', 'products.id'),
            default => null,
        };
    }
}
