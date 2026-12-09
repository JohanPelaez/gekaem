<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\OrthogonalAttribute;
use App\Models\OrthogonalAttributeOption;
use App\Models\ProductType;
use App\Models\RawMaterial;
use App\Models\Supplier;
use App\Models\UnitOfMeasure;
use App\Models\Workflow;
use App\Models\WorkflowStage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class QuickCreateController extends Controller
{
    /**
     * Quick create a Product Type.
     */
    public function productType(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
        ]);

        $type = ProductType::create([
            'name' => Str::title(trim($validated['name'])),
        ]);

        return response()->json([
            'id' => $type->id,
            'name' => $type->name,
            'products_count' => 0,
        ], 201);
    }

    /**
     * Update an existing Product Type.
     */
    public function updateProductType(Request $request, ProductType $productType): JsonResponse
    {
        $tenantId = (int) ($request->user()?->currentTenant()?->id ?? 0);
        abort_if($tenantId === 0 || (int) $productType->tenant_id !== $tenantId, 403);

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:100',
                Rule::unique('product_types', 'name')->where('tenant_id', $tenantId)->ignore($productType->id),
            ],
        ]);

        $productType->update([
            'name' => trim($validated['name']),
        ]);

        $fresh = $productType->fresh()->loadCount([
            'products' => fn ($q) => $q->withTrashed(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Tipo de producto actualizado.',
            'id' => $fresh->id,
            'name' => $fresh->name,
            'products_count' => $fresh->products_count,
            'product_type' => $fresh,
        ]);
    }

    /**
     * Quick create a Workflow with basic default or custom stages.
     */
    public function workflow(Request $request): JsonResponse
    {
        $tenant = $request->user()?->currentTenant();
        if ($tenant !== null && !$tenant->canAddWorkflow()) {
            return response()->json([
                'limit_reached' => true,
                'addon_type' => 'workflow',
                'message' => 'Has alcanzado el límite de Flujos de Trabajo incluidos en tu plan.',
            ], 402);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:500'],
            'stages' => ['nullable', 'array'],
            'stages.*.name' => ['required', 'string', 'max:80'],
            'stages.*.color' => ['nullable', 'string', 'max:20'],
            'stages.*.stage_category' => ['nullable', 'string'],
            'stages.*.stage_type' => ['nullable', 'string'],
        ]);

        $workflow = DB::transaction(function () use ($validated): Workflow {
            $wf = Workflow::create([
                'name' => Str::title(trim($validated['name'])),
                'description' => $validated['description'] ?? null,
                'is_default' => false,
            ]);
            $this->createWorkflowStages($wf, $validated['stages'] ?? null);

            return $wf->load('stages');
        });

        return response()->json([
            'id' => $workflow->id,
            'name' => $workflow->name,
            'description' => $workflow->description,
            'stages' => $workflow->stages,
        ], 201);
    }

    /**
     * Create stages for a workflow.
     *
     * @param array<int, array<string, mixed>>|null $stagesInput
     */
    private function createWorkflowStages(Workflow $workflow, ?array $stagesInput): void
    {
        $stages = !empty($stagesInput) ? $stagesInput : [
            ['name' => 'Pendiente', 'color' => '#64748b', 'stage_category' => 'pending'],
            ['name' => 'En Proceso', 'color' => '#3b82f6', 'stage_category' => 'in_progress'],
            ['name' => 'Terminado', 'color' => '#10b981', 'stage_category' => 'done'],
        ];

        foreach ($stages as $index => $stageData) {
            $cat = $stageData['stage_category'] ?? $stageData['stage_type'] ?? 'in_progress';
            $category = in_array($cat === 'completed' ? 'done' : $cat, ['pending', 'in_progress', 'blocked', 'done'], true)
                ? ($cat === 'completed' ? 'done' : $cat)
                : 'in_progress';

            WorkflowStage::create([
                'workflow_id' => $workflow->id,
                'name' => trim((string) $stageData['name']),
                'color' => !empty($stageData['color']) ? $stageData['color'] : '#64748b',
                'position' => $index + 1,
                'stage_category' => $category,
            ]);
        }
    }

    /**
     * Quick create a Supplier.
     */
    public function supplier(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:100'],
            'lead_time_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'payment_methods' => ['nullable', 'string', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $supplier = Supplier::create([
            'name' => Str::title(trim($validated['name'])),
            'phone' => $validated['phone'] ?? null,
            'email' => $validated['email'] ?? null,
            'lead_time_days' => $validated['lead_time_days'] ?? 1,
            'payment_methods' => !empty($validated['payment_methods']) ? trim($validated['payment_methods']) : null,
            'notes' => !empty($validated['notes']) ? trim($validated['notes']) : null,
        ]);

        return response()->json([
            'id' => $supplier->id,
            'name' => $supplier->name,
            'phone' => $supplier->phone,
            'email' => $supplier->email,
            'lead_time_days' => $supplier->lead_time_days,
            'payment_methods' => $supplier->payment_methods,
            'notes' => $supplier->notes,
        ], 201);
    }

    /**
     * Quick create a Customer.
     */
    public function customer(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'document_number' => ['nullable', 'string', 'max:50'],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:100'],
            'tax_id' => ['nullable', 'string', 'max:50'],
            'department' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:100'],
            'neighborhood' => ['nullable', 'string', 'max:100'],
            'address' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $validated['name'] = Str::title(trim($validated['name']));
        if (!empty($validated['document_number'])) {
            $validated['document_number'] = trim($validated['document_number']);
        }
        foreach (['department', 'city', 'neighborhood'] as $field) {
            if (!empty($validated[$field])) {
                $validated[$field] = Str::title(trim($validated[$field]));
            }
        }

        $customer = Customer::create($validated);

        return response()->json($customer, 201);
    }

    /**
     * Quick create a Raw Material.
     */
    public function rawMaterial(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'unit_of_measure' => ['required', 'string', 'max:20'],
            'unit_cost' => ['nullable', 'numeric', 'min:0'],
            'current_stock' => ['nullable', 'numeric', 'min:0'],
            'min_stock_alert' => ['nullable', 'numeric', 'min:0'],
        ]);

        $material = RawMaterial::create([
            'name' => Str::title(trim($validated['name'])),
            'unit_of_measure' => $validated['unit_of_measure'],
            'unit_cost' => $validated['unit_cost'] ?? 0,
            'current_stock' => $validated['current_stock'] ?? 0,
            'reserved_stock' => 0,
            'min_stock_alert' => $validated['min_stock_alert'] ?? 0,
        ]);

        return response()->json([
            'id' => $material->id,
            'name' => $material->name,
            'unit_of_measure' => $material->unit_of_measure,
            'unit_cost' => (float) $material->unit_cost,
        ], 201);
    }

    /**
     * Quick create a Unit of Measure.
     */
    public function unitOfMeasure(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'abbreviation' => ['nullable', 'string', 'max:20'],
        ]);

        $unit = UnitOfMeasure::create([
            'name' => Str::title(trim($validated['name'])),
            'abbreviation' => !empty($validated['abbreviation']) ? trim($validated['abbreviation']) : null,
        ]);

        return response()->json([
            'id' => $unit->id,
            'name' => $unit->name,
            'abbreviation' => $unit->abbreviation,
        ], 201);
    }

    /**
     * Quick create an Orthogonal Attribute and optional initial options.
     */
    public function attribute(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'options' => ['nullable'],
        ]);

        $attribute = DB::transaction(function () use ($validated): OrthogonalAttribute {
            $attr = OrthogonalAttribute::create([
                'name' => Str::title(trim($validated['name'])),
            ]);

            $rawOptions = $validated['options'] ?? null;
            $optionValues = [];

            if (is_string($rawOptions)) {
                $optionValues = array_map('trim', explode(',', $rawOptions));
            } elseif (is_array($rawOptions)) {
                $optionValues = array_map(fn ($val) => trim((string) $val), $rawOptions);
            }

            foreach ($optionValues as $val) {
                if ($val !== '') {
                    $cleaned = preg_replace('/[^a-zA-Z0-9]/', '', $val);
                    $suffix = strtoupper(substr($cleaned !== '' ? $cleaned : 'OPT', 0, 4));
                    $attr->options()->create([
                        'value' => $val,
                        'sku_suffix' => $suffix,
                    ]);
                }
            }

            return $attr->load('options');
        });

        return response()->json([
            'id' => $attribute->id,
            'name' => $attribute->name,
            'options' => $attribute->options->map(fn ($opt) => [
                'id' => $opt->id,
                'orthogonal_attribute_id' => $opt->orthogonal_attribute_id,
                'value' => $opt->value,
                'sku_suffix' => $opt->sku_suffix,
                'variants_count' => 0,
            ]),
            'usage_count' => 0,
            'products_count' => 0,
        ], 201);
    }

    /**
     * Quick create an option for an Orthogonal Attribute.
     */
    public function attributeOption(Request $request, OrthogonalAttribute $orthogonalAttribute): JsonResponse
    {
        $validated = $request->validate([
            'value' => ['required', 'string', 'max:100'],
            'sku_suffix' => ['nullable', 'string', 'max:20'],
        ]);

        $val = trim($validated['value']);
        $cleaned = preg_replace('/[^a-zA-Z0-9]/', '', $val);
        $defaultSuffix = strtoupper(substr($cleaned !== '' ? $cleaned : 'OPT', 0, 4));
        $suffix = !empty($validated['sku_suffix']) ? trim($validated['sku_suffix']) : $defaultSuffix;

        $option = $orthogonalAttribute->options()->create([
            'value' => $val,
            'sku_suffix' => $suffix,
        ]);

        return response()->json([
            'id' => $option->id,
            'orthogonal_attribute_id' => $option->orthogonal_attribute_id,
            'value' => $option->value,
            'sku_suffix' => $option->sku_suffix,
            'variants_count' => 0,
        ], 201);
    }
}
