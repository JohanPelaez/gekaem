<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Kanban\MoveProductionTaskAction;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\OrthogonalAttribute;
use App\Models\Product;
use App\Models\ProductType;
use App\Models\ProductionTask;
use App\Models\RawMaterial;
use App\Models\Tenant;
use App\Models\UnitOfMeasure;
use App\Models\Workflow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class KanbanController extends Controller
{
    /**
     * Display the Kanban Board with Swimlanes (US = Orders, Tasks = Products).
     */
    public function index(Request $request): Response
    {
        $selectedOrderId = $request->integer('order_id') ?: null;
        $tenant = auth()->user()?->currentTenant();
        if ($tenant) {
            Tenant::ensureDefaultData($tenant->id);
        }

        $workflows = Workflow::with(['stages' => fn ($q) => $q->orderBy('position')])->orderBy('name')->get();
        if ($workflows->isNotEmpty()) {
            $this->repairTasksIfNeeded($workflows);
        }

        $orderStatuses = OrderStatus::orderBy('position')->get();
        $shippedOrdersCount = Order::inHistory()->count();

        $orders = Order::activeOnBoard()
            ->with([
                'customer',
                'orderStatus',
                'payments.creator',
                'paymentSchedules' => fn ($q) => $q->orderBy('scheduled_date')->orderBy('id'),
                'productionTasks.product.productType',
                'productionTasks.product.materials.rawMaterial',
                'productionTasks.product.materialRequirements.rawMaterial',
                'productionTasks.productVariant.product.productType',
                'productionTasks.productVariant.product.materials.rawMaterial',
                'productionTasks.productVariant.attributeOptions.attribute',
                'productionTasks.productVariant.materialRequirements.rawMaterial',
                'productionTasks.workflow.stages' => fn ($q) => $q->orderBy('position'),
                'productionTasks.currentStage',
            ])
            ->orderBy('kanban_swimlane_position')
            ->orderBy('committed_delivery_at')
            ->get();

        $allScheduledOrders = Order::activeOnBoard()
            ->where(function ($q): void {
                $q->whereNotNull('committed_delivery_at')->orWhereNotNull('predicted_delivery_at');
            })
            ->with([
                'customer:id,name',
                'orderStatus',
                'productionTasks:id,order_id,product_id,quantity,item_name_snapshot,variant_summary,current_stage_id',
                'productionTasks.currentStage:id,name,color,stage_category',
            ])
            ->select('id', 'order_number', 'customer_id', 'order_status_id', 'committed_delivery_at', 'predicted_delivery_at', 'derived_status', 'shipping_type')
            ->orderByRaw('COALESCE(committed_delivery_at, predicted_delivery_at) ASC')
            ->get();

        $ordersCountByDate = Order::activeOnBoard()
            ->where(function ($q): void {
                $q->whereNotNull('committed_delivery_at')->orWhereNotNull('predicted_delivery_at');
            })
            ->selectRaw('DATE(COALESCE(committed_delivery_at, predicted_delivery_at)) as date_key, COUNT(*) as aggregate_count')
            ->groupBy('date_key')
            ->pluck('aggregate_count', 'date_key')
            ->all();

        return Inertia::render('Kanban/Index', [
            'workflows' => $workflows,
            'orders' => $orders,
            'orderStatuses' => $orderStatuses,
            'shippedOrdersCount' => $shippedOrdersCount,
            'allScheduledOrders' => $allScheduledOrders,
            'ordersCountByDate' => $ordersCountByDate,
            'customers' => Customer::orderBy('name')->get(['id', 'name', 'phone', 'email', 'document_number', 'tax_id', 'department', 'city', 'neighborhood', 'address']),
            'products' => Product::where('is_active', true)
                ->with([
                    'attributeConfigs.attribute',
                    'optionConfigs.option',
                    'variants.attributeOptions.attribute',
                    'workflow',
                    'materialRequirements.rawMaterial',
                    'productType',
                ])
                ->orderBy('name')
                ->get(),
            'productTypes' => ProductType::orderBy('name')->get(['id', 'name']),
            'rawMaterials' => RawMaterial::orderBy('name')->get(['id', 'name', 'unit_of_measure', 'current_stock', 'reserved_stock']),
            'orthogonalAttributes' => OrthogonalAttribute::with('options')->orderBy('name')->get(),
            'attributes' => OrthogonalAttribute::with('options')->orderBy('name')->get(),
            'unitsOfMeasure' => UnitOfMeasure::orderBy('name')->get(['id', 'name', 'abbreviation']),
            'selectedOrderId' => $selectedOrderId,
            'currentView' => $request->string('view')->value() ?: null,
        ]);
    }

    /**
     * Auto-repair tasks missing workflow or valid current stage.
     */
    private function repairTasksIfNeeded($workflows): void
    {
        $defaultWorkflow = $workflows->firstWhere('is_default', true) ?? $workflows->first();
        if (!$defaultWorkflow) {
            return;
        }

        $tasks = ProductionTask::whereHas('order')
            ->with(['product', 'productVariant.product', 'workflow.stages'])
            ->get();
        foreach ($tasks as $task) {
            $wf = $task->workflow
                ?? $workflows->firstWhere('id', $task->product?->workflow_id ?? $task->productVariant?->product?->workflow_id)
                ?? $defaultWorkflow;
            $stageIds = $wf->stages->pluck('id')->all();
            if (!$task->workflow_id || !in_array($task->current_stage_id, $stageIds, true)) {
                $firstStageId = $wf->stages->first()?->id;
                if ($firstStageId) {
                    $task->update([
                        'workflow_id' => $wf->id,
                        'current_stage_id' => $firstStageId,
                    ]);
                }
            }
        }
    }

    /**
     * Seed default statuses if none exist for tenant.
     */
    private function seedDefaultStatuses(int $tenantId)
    {
        $defaults = [
            ['name' => 'Pendiente', 'system_key' => 'pending', 'color' => '#64748b', 'position' => 1],
            ['name' => 'En Producción', 'system_key' => 'in_progress', 'color' => '#3b82f6', 'position' => 2],
            ['name' => 'Bloqueado', 'system_key' => 'blocked', 'color' => '#ef4444', 'position' => 3],
            ['name' => 'Listo para Entrega', 'system_key' => 'ready', 'color' => '#10b981', 'position' => 4],
        ];

        foreach ($defaults as $def) {
            OrderStatus::create([
                'tenant_id' => $tenantId,
                'name' => $def['name'],
                'system_key' => $def['system_key'],
                'color' => $def['color'],
                'position' => $def['position'],
            ]);
        }

        return OrderStatus::orderBy('position')->get();
    }

    /**
     * Move or update a Kanban production task to a new stage.
     */
    public function moveTask(
        Request $request,
        ProductionTask $productionTask,
        MoveProductionTaskAction $moveAction
    ): JsonResponse|RedirectResponse {
        $validated = $request->validate([
            'target_stage_id' => ['nullable', 'integer', 'exists:workflow_stages,id'],
            'stage_id' => ['nullable', 'integer', 'exists:workflow_stages,id'],
            'column_position' => ['nullable', 'integer'],
        ]);

        $stageId = (int) ($validated['stage_id'] ?? $validated['target_stage_id']);
        if (!$stageId) {
            return response()->json(['error' => 'Se requiere el campo stage_id o target_stage_id.'], 422);
        }

        $updatedTask = $moveAction->execute(
            $productionTask,
            $stageId,
            (int) ($validated['column_position'] ?? 0)
        );

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Etapa actualizada correctamente.',
                'task' => $updatedTask->load(['currentStage', 'workflow']),
                'order' => $updatedTask->order->fresh([
                    'orderStatus',
                    'customer',
                    'payments.creator',
                    'paymentSchedules' => fn ($q) => $q->orderBy('scheduled_date')->orderBy('id'),
                ]),
            ]);
        }

        return redirect()->back()->with('success', 'Tarea actualizada correctamente en el tablero Kanban.');
    }

    /**
     * Update an order's status without modifying its underlying production tasks.
     */
    public function updateOrderStatus(
        Request $request,
        Order $order
    ): JsonResponse|RedirectResponse {
        abort_if($request->user()?->currentRole() === 'worker', 403, 'Los trabajadores no pueden modificar el estado del pedido.');

        $validated = $request->validate([
            'order_status_id' => ['nullable', 'integer', 'exists:order_statuses,id'],
            'status_id' => ['nullable', 'integer', 'exists:order_statuses,id'],
            'status' => ['nullable', 'string'],
        ]);

        $statusId = $validated['order_status_id'] ?? $validated['status_id'] ?? null;
        /** @var OrderStatus|null $orderStatus */
        $orderStatus = null;

        if ($statusId) {
            $orderStatus = OrderStatus::find($statusId);
        } elseif (!empty($validated['status'])) {
            $orderStatus = OrderStatus::where('system_key', $validated['status'])->first();
        }

        if (!$orderStatus) {
            return response()->json(['error' => 'Estado de pedido no encontrado.'], 422);
        }

        DB::transaction(function () use ($order, $orderStatus): void {
            $order->order_status_id = $orderStatus->id;

            if ($orderStatus->is_history_status) {
                $now = now();
                $order->derived_status = 'delivered';
                $order->shipped_at = $now;
                $order->delivered_at = $order->delivered_at ?? $now;
            } else {
                $order->shipped_at = null;
                $order->delivered_at = null;

                if ($orderStatus->system_key && in_array($orderStatus->system_key, ['pending', 'in_progress', 'blocked', 'ready'], true)) {
                    $order->derived_status = $orderStatus->system_key;
                } elseif ($order->derived_status === 'delivered') {
                    $order->derived_status = 'in_progress';
                }
            }

            $order->save();
        });

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'moved_to_history' => (bool) $orderStatus->is_history_status,
                'message' => $orderStatus->is_history_status
                    ? "Pedido #{$order->order_number} enviado al Historial de Pedidos."
                    : "Estado del pedido #{$order->order_number} actualizado.",
                'order' => $order->fresh([
                    'orderStatus',
                    'customer',
                    'payments.creator',
                    'paymentSchedules' => fn ($q) => $q->orderBy('scheduled_date')->orderBy('id'),
                    'productionTasks.product.productType',
                    'productionTasks.product.materials.rawMaterial',
                    'productionTasks.product.materialRequirements.rawMaterial',
                    'productionTasks.productVariant.product.productType',
                    'productionTasks.productVariant.product.materials.rawMaterial',
                    'productionTasks.productVariant.attributeOptions.attribute',
                    'productionTasks.productVariant.materialRequirements.rawMaterial',
                    'productionTasks.workflow.stages' => fn ($q) => $q->orderBy('position'),
                    'productionTasks.currentStage',
                ]),
            ]);
        }

        return redirect()->back()->with('success', "Estado del pedido #{$order->order_number} actualizado.");
    }

    /**
     * Legacy helper to update an order's macro status.
     */
    public function macroStatus(
        Request $request,
        Order $order
    ): RedirectResponse|JsonResponse {
        return $this->updateOrderStatus($request, $order);
    }
}
