<?php

declare(strict_types=1);

namespace App\Actions\Dashboard;

use App\Models\Customer;
use App\Models\Order;
use App\Models\OrthogonalAttribute;
use App\Models\Product;
use App\Models\ProductType;
use App\Models\ProductionTask;
use App\Models\RawMaterial;
use App\Models\Tenant;
use App\Models\UnitOfMeasure;
use App\Models\Workflow;

class GetDashboardStatsAction
{
    /**
     * Retrieve aggregated metrics, recent orders, and catalog collections for the dashboard.
     *
     * @return array<string, mixed>
     */
    public function execute(Tenant $tenant): array
    {
        $tenantId = $tenant->id;

        $totalOrdersCount = Order::withoutGlobalScope('tenant')->where('tenant_id', $tenantId)->count();
        $totalRevenue = (float) Order::withoutGlobalScope('tenant')->where('tenant_id', $tenantId)->sum('total_amount');
        $completedTasksCount = ProductionTask::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->whereHas('order', fn ($q) => $q->withoutGlobalScope('tenant')->where('tenant_id', $tenantId))
            ->whereHas('currentStage', fn ($q) => $q->where('stage_category', 'done'))
            ->count();
        $pendingOrdersCount = Order::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->whereIn('derived_status', ['pending', 'in_progress', 'blocked'])
            ->count();
        $activeCustomersCount = Customer::withoutGlobalScope('tenant')->where('tenant_id', $tenantId)->count();

        $recentOrders = Order::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->with([
                'customer' => fn ($q) => $q->withoutGlobalScope('tenant')->select('id', 'name', 'phone', 'email', 'document_number', 'tax_id'),
                'productionTasks' => fn ($q) => $q->withoutGlobalScope('tenant'),
                'productionTasks.productVariant.product' => fn ($q) => $q->withoutGlobalScope('tenant'),
                'productionTasks.currentStage',
                'orderStatus' => fn ($q) => $q->withoutGlobalScope('tenant'),
                'payments.creator',
                'paymentSchedules',
            ])
            ->withCount([
                'tasks' => fn ($q) => $q->withoutGlobalScope('tenant'),
                'tasks as completed_tasks_count' => fn ($q) => $q->withoutGlobalScope('tenant')->whereHas('currentStage', fn ($s) => $s->where('stage_category', 'done')),
            ])
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $allScheduledOrders = Order::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->where(function ($q): void {
                $q->whereNotNull('committed_delivery_at')
                    ->orWhereNotNull('predicted_delivery_at');
            })
            ->where('derived_status', '!=', 'delivered')
            ->with([
                'customer' => fn ($q) => $q->withoutGlobalScope('tenant')->select('id', 'name'),
                'productionTasks' => fn ($q) => $q->withoutGlobalScope('tenant')->select('id', 'order_id', 'quantity', 'item_name_snapshot', 'current_stage_id'),
                'productionTasks.currentStage:id,name,color,stage_category',
            ])
            ->select('id', 'order_number', 'customer_id', 'committed_delivery_at', 'predicted_delivery_at', 'derived_status', 'shipping_type')
            ->orderByRaw('COALESCE(committed_delivery_at, predicted_delivery_at) ASC')
            ->get();

        $ordersCountByDate = Order::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->where(function ($q): void {
                $q->whereNotNull('committed_delivery_at')
                    ->orWhereNotNull('predicted_delivery_at');
            })
            ->where('derived_status', '!=', 'delivered')
            ->selectRaw('DATE(COALESCE(committed_delivery_at, predicted_delivery_at)) as date_key, COUNT(*) as aggregate_count')
            ->groupBy('date_key')
            ->pluck('aggregate_count', 'date_key')
            ->all();

        $orthogonalAttributes = OrthogonalAttribute::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->with('options')
            ->orderBy('name')
            ->get();

        return [
            'totalOrdersCount' => $totalOrdersCount,
            'totalRevenue' => $totalRevenue,
            'completedTasksCount' => $completedTasksCount,
            'pendingOrdersCount' => $pendingOrdersCount,
            'activeCustomersCount' => $activeCustomersCount,
            'recentOrders' => $recentOrders,
            'customers' => Customer::withoutGlobalScope('tenant')->where('tenant_id', $tenantId)->orderBy('name')->get(['id', 'name', 'phone', 'document_number', 'tax_id']),
            'products' => Product::withoutGlobalScope('tenant')->where('tenant_id', $tenantId)->where('is_active', true)->with(['variants', 'workflow' => fn ($q) => $q->withoutGlobalScope('tenant'), 'materialRequirements.rawMaterial' => fn ($q) => $q->withoutGlobalScope('tenant')])->get(),
            'workflows' => Workflow::withoutGlobalScope('tenant')->where('tenant_id', $tenantId)->with('stages')->orderBy('name')->get(),
            'productTypes' => ProductType::withoutGlobalScope('tenant')->where('tenant_id', $tenantId)->orderBy('name')->get(['id', 'name']),
            'rawMaterials' => RawMaterial::withoutGlobalScope('tenant')->where('tenant_id', $tenantId)->orderBy('name')->get(['id', 'name', 'unit_of_measure', 'current_stock', 'reserved_stock']),
            'orthogonalAttributes' => $orthogonalAttributes,
            'attributes' => $orthogonalAttributes,
            'unitsOfMeasure' => UnitOfMeasure::orderBy('name')->get(['id', 'name', 'abbreviation']),
            'wipQueueMinutes' => (int) ProductionTask::withoutGlobalScope('tenant')->where('tenant_id', $tenantId)->whereHas('order', fn ($q) => $q->withoutGlobalScope('tenant')->where('tenant_id', $tenantId))->whereHas('currentStage', fn ($q) => $q->whereIn('stage_category', ['pending', 'in_progress']))->sum('estimated_minutes'),
            'dailyProductiveMinutes' => $tenant->daily_productive_minutes ?? 480,
            'defaultBufferPercent' => $tenant->default_buffer_percent ?? 20,
            'allScheduledOrders' => $allScheduledOrders,
            'ordersCountByDate' => $ordersCountByDate !== [] ? $ordersCountByDate : (object) [],
        ];
    }

    /**
     * Return a safe empty dashboard structure when no tenant is available.
     *
     * @return array<string, mixed>
     */
    public function emptyPayload(): array
    {
        return [
            'totalOrdersCount' => 0,
            'totalRevenue' => 0.0,
            'completedTasksCount' => 0,
            'pendingOrdersCount' => 0,
            'activeCustomersCount' => 0,
            'recentOrders' => [],
            'customers' => [],
            'products' => [],
            'workflows' => [],
            'productTypes' => [],
            'rawMaterials' => [],
            'orthogonalAttributes' => [],
            'attributes' => [],
            'unitsOfMeasure' => [],
            'wipQueueMinutes' => 0,
            'dailyProductiveMinutes' => 480,
            'defaultBufferPercent' => 20,
            'allScheduledOrders' => [],
            'ordersCountByDate' => (object) [],
        ];
    }
}
