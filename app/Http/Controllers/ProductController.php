<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Catalog\DeleteOrthogonalAttributeAction;
use App\Actions\Catalog\DeleteProductTypeAction;
use App\Actions\Catalog\SyncProductAttributeConfigsAction;
use App\Actions\Catalog\UpdateOrthogonalAttributeAction;
use App\Actions\Catalog\UpdateProductTypeAction;
use App\Models\OrthogonalAttribute;
use App\Models\OrthogonalAttributeOption;
use App\Models\Product;
use App\Models\ProductMaterialRequirement;
use App\Models\ProductType;
use App\Models\ProductVariant;
use App\Models\ProductionTask;
use App\Models\RawMaterial;
use App\Models\Tenant;
use App\Models\UnitOfMeasure;
use App\Models\Workflow;
use App\Support\ProductionTimeConverter;
use App\Traits\BelongsToTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ProductController extends Controller
{
    /**
     * Display a listing of products, types and orthogonal axes.
     */
    public function index(Request $request): Response
    {
        $tenant = auth()->user()?->currentTenant();
        if ($tenant) {
            Tenant::ensureDefaultData($tenant->id);
        }

        $search = $request->string('search')->trim()->value();
        $typeId = $request->input('product_type_id');
        $wfId = $request->input('workflow_id');

        $products = Product::query()
            ->when(!empty($search), function ($query) use ($search): void {
                $query->where(fn ($sub) => $sub->where('name', 'like', "%{$search}%")->orWhere('barcode', 'like', "%{$search}%"));
            })
            ->when(!empty($typeId), fn ($q) => $q->where('product_type_id', (int) $typeId))
            ->when(!empty($wfId), fn ($q) => $q->where('workflow_id', (int) $wfId))
            ->with([
                'productType',
                'workflow',
                'materialRequirements.rawMaterial',
                'attributeConfigs.attribute',
                'optionConfigs.option',
            ])
            ->orderBy('name')
            ->paginate(12)
            ->withQueryString();

        $productTypes = ProductType::query()
            ->withCount(['products' => fn ($q) => $q->withTrashed()])
            ->orderBy('name', 'asc')
            ->get(['id', 'name']);

        $orthogonalAttributes = OrthogonalAttribute::query()
            ->with(['options' => fn ($q) => $q->withCount('variants')->orderBy('id')])
            ->orderBy('name', 'asc')
            ->get();

        $attributeIds = $orthogonalAttributes->pluck('id');
        $usageByAttr = [];
        if ($attributeIds->isNotEmpty()) {
            $configRows = DB::table('product_attribute_configs')
                ->whereIn('orthogonal_attribute_id', $attributeIds)
                ->select('orthogonal_attribute_id as attribute_id', 'product_id')
                ->get();

            $legacyRows = DB::table('product_variant_options as pvo')
                ->join('orthogonal_attribute_options as oao', 'oao.id', '=', 'pvo.orthogonal_attribute_option_id')
                ->join('product_variants as pv', 'pv.id', '=', 'pvo.product_variant_id')
                ->whereIn('oao.orthogonal_attribute_id', $attributeIds)
                ->select('oao.orthogonal_attribute_id as attribute_id', 'pv.product_id')
                ->get();

            $productsByAttr = [];
            foreach ($configRows->concat($legacyRows) as $row) {
                $productsByAttr[(int) $row->attribute_id][(int) $row->product_id] = true;
            }
            foreach ($productsByAttr as $attrId => $prodSet) {
                $usageByAttr[$attrId] = count($prodSet);
            }
        }

        $orthogonalAttributes->each(function (OrthogonalAttribute $attr) use ($usageByAttr): void {
            $count = (int) ($usageByAttr[$attr->id] ?? 0);
            $attr->setAttribute('usage_count', $count);
            $attr->setAttribute('products_count', $count);
        });

        return Inertia::render('Products/Index', [
            'products' => $products,
            'productTypes' => $productTypes,
            'workflows' => Workflow::orderBy('name', 'asc')->get(['id', 'name']),
            'rawMaterials' => RawMaterial::orderBy('name', 'asc')->get(['id', 'name', 'unit_of_measure', 'current_stock', 'reserved_stock']),
            'orthogonalAttributes' => $orthogonalAttributes,
            'unitsOfMeasure' => UnitOfMeasure::orderBy('name', 'asc')->get(['id', 'name', 'abbreviation']),
            'filters' => [
                'search' => $search,
                'product_type_id' => $typeId ? (int) $typeId : '',
                'workflow_id' => $wfId ? (int) $wfId : '',
            ],
        ]);
    }

    /**
     * Store a newly created base product with BOM requirements and configured attributes.
     */
    public function store(Request $request, SyncProductAttributeConfigsAction $syncAttributesAction): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'product_type_id' => ['nullable', 'integer', 'exists:product_types,id'],
            'workflow_id' => ['required', 'integer', 'exists:workflows,id'],
            'barcode' => ['nullable', 'string', 'max:100'],
            'barcode_format' => ['nullable', 'string', 'in:CODE128,CODE39,EAN13,UPC,EAN8,ITF14'],
            'time_value' => ['required', 'numeric', 'min:0.1'],
            'production_time_unit' => ['required', 'in:minutes,hours,days'],
            'buffer_percentage' => ['required', 'integer', 'min:0', 'max:100'],
            'base_price' => ['required', 'numeric', 'min:0'],
            'is_active' => ['boolean'],
            'materials' => ['nullable', 'array'],
            'materials.*.raw_material_id' => ['required', 'integer', 'exists:raw_materials,id'],
            'materials.*.quantity_required' => ['required', 'numeric', 'min:0.001'],
            'materials.*.waste_percent' => ['nullable', 'numeric', 'min:0'],
            'attribute_configs' => ['nullable', 'array'],
            'attribute_configs.*.attribute_id' => ['required', 'integer', 'exists:orthogonal_attributes,id'],
            'attribute_configs.*.sort_order' => ['nullable', 'integer', 'min:0'],
            'attribute_configs.*.is_required' => ['nullable', 'boolean'],
            'attribute_configs.*.options' => ['nullable', 'array'],
            'attribute_configs.*.options.*.option_id' => ['required', 'integer', 'exists:orthogonal_attribute_options,id'],
            'attribute_configs.*.options.*.price_adjustment' => ['nullable', 'numeric'],
        ]);

        $product = DB::transaction(function () use ($validated, $syncAttributesAction): Product {
            $tenant = Tenant::find(session('tenant_id')) ?? auth()->user()?->currentTenant();
            $dailyMinutes = $tenant?->daily_productive_minutes ?? 480;

            $baseMinutes = ProductionTimeConverter::toMinutes(
                (float) $validated['time_value'],
                $validated['production_time_unit'],
                $dailyMinutes
            );

            /** @var Product $product */
            $product = Product::create([
                'name' => Str::title(trim($validated['name'])),
                'product_type_id' => $validated['product_type_id'] ?? null,
                'workflow_id' => $validated['workflow_id'],
                'barcode' => $validated['barcode'] ?? null,
                'barcode_format' => $validated['barcode_format'] ?? 'CODE128',
                'base_production_minutes' => $baseMinutes,
                'production_time_unit' => $validated['production_time_unit'],
                'buffer_percentage' => $validated['buffer_percentage'],
                'base_price' => $validated['base_price'],
                'is_active' => $validated['is_active'] ?? true,
            ]);

            foreach ($validated['materials'] ?? [] as $mat) {
                ProductMaterialRequirement::create([
                    'product_id' => $product->id,
                    'raw_material_id' => $mat['raw_material_id'],
                    'quantity_required' => $mat['quantity_required'],
                    'waste_percent' => $mat['waste_percent'] ?? 0,
                ]);
            }

            $syncAttributesAction->execute($product, $validated['attribute_configs'] ?? []);

            return $product;
        });

        if ($request->wantsJson() || $request->is('quick/*')) {
            return response()->json([
                'product' => $product->load([
                    'productType',
                    'workflow',
                    'materials',
                    'materialRequirements.rawMaterial',
                    'attributeConfigs.attribute',
                    'optionConfigs.option',
                ]),
            ], 201);
        }

        return redirect()->back()->with('success', 'Producto base guardado con éxito.');
    }

    /**
     * Update an existing base product and its configured attributes.
     */
    public function update(Request $request, Product $product, SyncProductAttributeConfigsAction $syncAttributesAction): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'product_type_id' => ['nullable', 'integer', 'exists:product_types,id'],
            'workflow_id' => ['required', 'integer', 'exists:workflows,id'],
            'barcode' => ['nullable', 'string', 'max:100'],
            'barcode_format' => ['nullable', 'string', 'in:CODE128,CODE39,EAN13,UPC,EAN8,ITF14'],
            'time_value' => ['required', 'numeric', 'min:0.1'],
            'production_time_unit' => ['required', 'in:minutes,hours,days'],
            'buffer_percentage' => ['required', 'integer', 'min:0', 'max:100'],
            'base_price' => ['required', 'numeric', 'min:0'],
            'is_active' => ['boolean'],
            'materials' => ['nullable', 'array'],
            'materials.*.raw_material_id' => ['required', 'integer', 'exists:raw_materials,id'],
            'materials.*.quantity_required' => ['required', 'numeric', 'min:0.001'],
            'materials.*.waste_percent' => ['nullable', 'numeric', 'min:0'],
            'attribute_configs' => ['nullable', 'array'],
            'attribute_configs.*.attribute_id' => ['required', 'integer', 'exists:orthogonal_attributes,id'],
            'attribute_configs.*.sort_order' => ['nullable', 'integer', 'min:0'],
            'attribute_configs.*.is_required' => ['nullable', 'boolean'],
            'attribute_configs.*.options' => ['nullable', 'array'],
            'attribute_configs.*.options.*.option_id' => ['required', 'integer', 'exists:orthogonal_attribute_options,id'],
            'attribute_configs.*.options.*.price_adjustment' => ['nullable', 'numeric'],
        ]);

        DB::transaction(function () use ($product, $validated, $syncAttributesAction): void {
            $dailyMinutes = $product->tenant?->daily_productive_minutes ?? 480;

            $baseMinutes = ProductionTimeConverter::toMinutes(
                (float) $validated['time_value'],
                $validated['production_time_unit'],
                $dailyMinutes
            );

            $product->update([
                'name' => Str::title(trim($validated['name'])),
                'product_type_id' => $validated['product_type_id'] ?? null,
                'workflow_id' => $validated['workflow_id'],
                'barcode' => $validated['barcode'] ?? null,
                'barcode_format' => $validated['barcode_format'] ?? 'CODE128',
                'base_production_minutes' => $baseMinutes,
                'production_time_unit' => $validated['production_time_unit'],
                'buffer_percentage' => $validated['buffer_percentage'],
                'base_price' => $validated['base_price'],
                'is_active' => $validated['is_active'] ?? true,
            ]);

            $product->materialRequirements()->delete();
            foreach ($validated['materials'] ?? [] as $mat) {
                ProductMaterialRequirement::create([
                    'product_id' => $product->id,
                    'raw_material_id' => $mat['raw_material_id'],
                    'quantity_required' => $mat['quantity_required'],
                    'waste_percent' => $mat['waste_percent'] ?? 0,
                ]);
            }

            $syncAttributesAction->execute($product, $validated['attribute_configs'] ?? []);
        });

        return redirect()->back()->with('success', 'Producto actualizado correctamente.');
    }

    /**
     * Remove the specified product.
     */
    public function destroy(Product $product): RedirectResponse
    {
        $variantIds = $product->variants()->pluck('id');

        $hasActiveTasks = ProductionTask::whereHas('order')
            ->where(function ($query) use ($product, $variantIds): void {
                $query->where('product_id', $product->id);
                if ($variantIds->isNotEmpty()) {
                    $query->orWhereIn('product_variant_id', $variantIds);
                }
            })
            ->exists();

        if ($hasActiveTasks) {
            return redirect()->back()->with('error', 'No se puede eliminar el producto porque tiene tareas registradas en pedidos.');
        }

        $product->delete();

        return redirect()->back()
            ->with('success', 'Elemento enviado a la Papelera de Reciclaje. Estará disponible para recuperación durante 8 días calendario.')
            ->with('trashed', true);
    }

    /**
     * Store a product type.
     */
    public function storeType(Request $request): RedirectResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:100',
                Rule::unique('product_types', 'name')->where('tenant_id', $tenantId),
            ],
        ]);

        ProductType::create([
            'name' => trim($validated['name']),
        ]);

        return redirect()->back()->with('success', 'Tipo de producto creado.');
    }

    /**
     * Update an existing product type.
     */
    public function updateType(Request $request, ProductType $productType, UpdateProductTypeAction $action): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        abort_if((int) $productType->tenant_id !== $tenantId, 403);

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:100',
                Rule::unique('product_types', 'name')->where('tenant_id', $tenantId)->ignore($productType->id),
            ],
        ]);

        $updated = $action->execute($productType, $tenantId, $validated['name']);

        return response()->json([
            'success' => true,
            'message' => 'Tipo de producto actualizado.',
            'product_type' => $updated,
        ]);
    }

    /**
     * Delete a product type if it is not referenced by any product.
     */
    public function destroyType(Request $request, ProductType $productType, DeleteProductTypeAction $action): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $result = $action->execute($productType, $tenantId);

        if (!$result['deleted']) {
            return response()->json([
                'success' => false,
                'message' => $result['message'],
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $result['message'],
        ]);
    }

    /**
     * Store an orthogonal attribute.
     */
    public function storeAttribute(Request $request): RedirectResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:100',
                Rule::unique('orthogonal_attributes', 'name')->where('tenant_id', $tenantId),
            ],
        ]);

        OrthogonalAttribute::create([
            'name' => trim($validated['name']),
        ]);

        return redirect()->back()->with('success', 'Eje de atributo ortogonal creado.');
    }

    /**
     * Update an orthogonal attribute and its options.
     */
    public function updateAttribute(
        Request $request,
        OrthogonalAttribute $orthogonalAttribute,
        UpdateOrthogonalAttributeAction $action
    ): JsonResponse {
        $tenantId = $this->resolveTenantId($request);
        abort_if((int) $orthogonalAttribute->tenant_id !== $tenantId, 403);

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:100',
                Rule::unique('orthogonal_attributes', 'name')->where('tenant_id', $tenantId)->ignore($orthogonalAttribute->id),
            ],
            'options' => ['nullable', 'array'],
            'options.*.id' => ['nullable', 'integer'],
            'options.*.value' => ['required', 'string', 'max:100'],
            'options.*.sku_suffix' => ['nullable', 'string', 'max:20'],
        ]);

        $options = $request->has('options') ? ($validated['options'] ?? []) : null;
        $result = $action->execute($orthogonalAttribute, $tenantId, $validated['name'], $options);

        if (!$result['success']) {
            return response()->json([
                'success' => false,
                'message' => $result['message'],
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $result['message'],
            'attribute' => $result['attribute'],
        ]);
    }

    /**
     * Delete an orthogonal attribute if it is not used by any product variant.
     */
    public function destroyAttribute(
        Request $request,
        OrthogonalAttribute $orthogonalAttribute,
        DeleteOrthogonalAttributeAction $action
    ): JsonResponse {
        $tenantId = $this->resolveTenantId($request);
        $result = $action->execute($orthogonalAttribute, $tenantId);

        if (!$result['deleted']) {
            return response()->json([
                'success' => false,
                'message' => $result['message'],
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $result['message'],
        ]);
    }

    /**
     * Resolve the active tenant ID for the authenticated request.
     */
    private function resolveTenantId(Request $request): int
    {
        $tenantId = $request->user()?->currentTenant()?->id ?? BelongsToTenant::resolveCurrentTenantId();
        abort_if($tenantId === null, 403);

        return (int) $tenantId;
    }

    /**
     * Store an option in an orthogonal attribute.
     */
    public function storeOption(Request $request, OrthogonalAttribute $orthogonalAttribute): RedirectResponse
    {
        $rawValues = explode(',', (string) $request->input('value', ''));
        $values = array_values(array_filter(array_map('trim', $rawValues)));

        if (count($values) > 1) {
            foreach ($values as $val) {
                $cleaned = preg_replace('/[^a-zA-Z0-9]/', '', $val);
                $suffix = strtoupper(substr($cleaned !== '' ? $cleaned : 'OPT', 0, 4));
                $orthogonalAttribute->options()->create([
                    'value' => $val,
                    'sku_suffix' => $suffix,
                ]);
            }
            return redirect()->back()->with('success', 'Opciones agregadas al atributo.');
        }

        $validated = $request->validate([
            'value' => ['required', 'string', 'max:100'],
            'sku_suffix' => ['nullable', 'string', 'max:20'],
        ]);

        $val = trim($validated['value']);
        $cleaned = preg_replace('/[^a-zA-Z0-9]/', '', $val);
        $defaultSuffix = strtoupper(substr($cleaned !== '' ? $cleaned : 'OPT', 0, 4));

        $orthogonalAttribute->options()->create([
            'value' => $val,
            'sku_suffix' => !empty($validated['sku_suffix']) ? trim($validated['sku_suffix']) : $defaultSuffix,
        ]);

        return redirect()->back()->with('success', 'Opción agregada al atributo.');
    }

    /**
     * Quick create a base product, or process full creation if detailed payload is provided.
     */
    public function quickStore(Request $request, SyncProductAttributeConfigsAction $syncAttributesAction): JsonResponse
    {
        if ($request->has('time_value') || $request->has('materials') || $request->has('attribute_configs')) {
            /** @var JsonResponse $response */
            $response = $this->store($request, $syncAttributesAction);
            return $response;
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'product_type_id' => ['nullable', 'integer', 'exists:product_types,id'],
            'workflow_id' => ['nullable', 'integer', 'exists:workflows,id'],
            'base_price' => ['required', 'numeric', 'min:0'],
            'production_time_minutes' => ['nullable', 'numeric', 'min:1'],
        ]);

        $product = DB::transaction(function () use ($validated): Product {
            $workflowId = !empty($validated['workflow_id'])
                ? (int) $validated['workflow_id']
                : Workflow::first()?->id;

            if (!$workflowId) {
                abort(422, 'No hay flujos de trabajo configurados en el taller.');
            }

            $baseMinutes = (int) ($validated['production_time_minutes'] ?? 30);

            /** @var Product $product */
            return Product::create([
                'name' => Str::title(trim($validated['name'])),
                'product_type_id' => $validated['product_type_id'] ?? null,
                'workflow_id' => $workflowId,
                'base_production_minutes' => $baseMinutes,
                'production_time_unit' => 'minutes',
                'buffer_percentage' => 20,
                'base_price' => $validated['base_price'],
                'is_active' => true,
            ]);
        });

        return response()->json([
            'product' => $product->load([
                'productType',
                'workflow',
                'materialRequirements.rawMaterial',
                'materials',
                'attributeConfigs.attribute',
                'optionConfigs.option',
            ]),
        ], 201);
    }
}
