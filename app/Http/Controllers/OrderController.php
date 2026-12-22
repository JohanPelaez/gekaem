<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Orders\BuildPurchaseOrderDataAction;
use App\Actions\Orders\CreateOrderAction;
use App\Actions\Orders\GetOrdersListAction;
use App\Actions\Orders\MarkOrderDeliveredAction;
use App\Actions\Orders\PredictDeliveryDateAction;
use App\Actions\Orders\UpdateOrderAction;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\OrderStatus;
use App\Models\OrthogonalAttribute;
use App\Models\Product;
use App\Models\ProductType;
use App\Models\ProductionTask;
use App\Models\RawMaterial;
use App\Models\Tenant;
use App\Models\UnitOfMeasure;
use App\Models\Workflow;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class OrderController extends Controller
{
    public function __construct(
        protected CreateOrderAction $createOrderAction,
        protected PredictDeliveryDateAction $predictDeliveryDateAction,
        protected MarkOrderDeliveredAction $markOrderDeliveredAction
    ) {}

    /**
     * Display a listing of orders with predictive metrics and filters.
     */
    public function index(Request $request, GetOrdersListAction $getOrdersListAction): Response
    {
        $tenant = $this->resolveTenant();
        if ($tenant) {
            Tenant::ensureDefaultData($tenant->id);
        }
        $listData = $getOrdersListAction->execute($request);

        return Inertia::render('Orders/Index', [
            ...$listData,
            'customers' => Customer::orderBy('name')->get(['id', 'name', 'phone', 'document_number', 'tax_id']),
            'products' => Product::where('is_active', true)
                ->with([
                    'productType',
                    'workflow',
                    'materialRequirements.rawMaterial',
                    'attributeConfigs.attribute',
                    'optionConfigs.option',
                    'variants',
                ])
                ->orderBy('name')
                ->get(),
            'workflows' => Workflow::with('stages')->orderBy('name')->get(),
            'productTypes' => ProductType::orderBy('name')->get(['id', 'name']),
            'rawMaterials' => RawMaterial::orderBy('name')->get(['id', 'name', 'unit_of_measure', 'current_stock', 'reserved_stock']),
            'orthogonalAttributes' => OrthogonalAttribute::with('options')->orderBy('name')->get(),
            'attributes' => OrthogonalAttribute::with('options')->orderBy('name')->get(),
            'unitsOfMeasure' => UnitOfMeasure::orderBy('name')->get(['id', 'name', 'abbreviation']),
            'wipQueueMinutes' => (int) ProductionTask::whereHas('order')->whereHas('currentStage', fn ($q) => $q->whereIn('stage_category', ['pending', 'in_progress']))->sum('estimated_minutes'),
            'dailyProductiveMinutes' => $tenant->daily_productive_minutes ?? 480,
            'defaultBufferPercent' => $tenant->default_buffer_percent ?? 20,
            'senderProfile' => $tenant ? $tenant->senderProfile() : null,
        ]);
    }

    /**
     * Predict delivery date, time metrics and material shortages in real-time.
     */
    public function predict(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required_without:items.*.product_variant_id', 'nullable', 'integer', 'exists:products,id'],
            'items.*.product_variant_id' => ['nullable', 'integer', 'exists:product_variants,id'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'buffer_percent' => ['nullable', 'integer', 'min:0', 'max:100'],
        ]);

        $prediction = $this->predictDeliveryDateAction->execute(
            $this->resolveTenant(),
            $validated['items'],
            isset($validated['buffer_percent']) ? (int) $validated['buffer_percent'] : null
        );

        return response()->json($prediction);
    }

    /**
     * Store a newly created order and generate its Kanban tasks.
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required_without:items.*.product_variant_id', 'nullable', 'integer', 'exists:products,id'],
            'items.*.product_variant_id' => ['nullable', 'integer', 'exists:product_variants,id'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.discount_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.selected_attributes' => ['nullable', 'array'],
            'items.*.selected_attributes.*.attribute_id' => ['required', 'integer', 'exists:orthogonal_attributes,id'],
            'items.*.selected_attributes.*.option_id' => ['required', 'integer', 'exists:orthogonal_attribute_options,id'],
            'custom_buffer_percent' => ['nullable', 'integer', 'min:0', 'max:100'],
            'committed_delivery_at' => ['nullable', 'date'],
            'shipping_type' => ['nullable', 'string', 'in:contraentrega,envio_incluido'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'initial_deposit' => ['nullable', 'numeric', 'min:0'],
            'payment_method' => ['nullable', 'string', 'in:cash,transfer,card,other'],
            'voucher' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ]);

        $tenant = $this->resolveTenant();
        Tenant::ensureDefaultData($tenant->id);

        $order = DB::transaction(function () use ($validated, $request, $tenant): Order {
            $order = $this->createOrderAction->execute($tenant, $validated);

            $depositAmount = isset($validated['initial_deposit']) ? (float) $validated['initial_deposit'] : 0.0;
            if ($depositAmount > 0) {
                $voucherPath = null;
                if ($request->hasFile('voucher')) {
                    $voucherPath = $request->file('voucher')->store('vouchers', 'public');
                }

                OrderPayment::create([
                    'tenant_id' => $order->tenant_id,
                    'order_id' => $order->id,
                    'amount' => $depositAmount,
                    'payment_date' => now()->toDateString(),
                    'payment_method' => $validated['payment_method'] ?? 'cash',
                    'voucher_path' => $voucherPath,
                    'notes' => 'Abono inicial al registrar el pedido',
                    'created_by' => auth()->id(),
                ]);
            }

            return $order;
        });

        return redirect()->route('orders.index')->with('success', "Pedido #{$order->order_number} registrado y tareas Kanban generadas.");
    }

    /**
     * Update an existing order and intelligently sync its Kanban tasks.
     */
    public function update(Request $request, Order $order, UpdateOrderAction $updateOrderAction): RedirectResponse
    {
        $validated = $request->validate([
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'committed_delivery_at' => ['required', 'date'],
            'shipping_type' => ['required', 'string', 'in:contraentrega,envio_incluido'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['nullable', 'integer'],
            'items.*.product_id' => ['required_without:items.*.product_variant_id', 'nullable', 'integer', 'exists:products,id'],
            'items.*.product_variant_id' => ['nullable', 'integer', 'exists:product_variants,id'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.discount_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.selected_attributes' => ['nullable', 'array'],
            'items.*.selected_attributes.*.attribute_id' => ['required', 'integer', 'exists:orthogonal_attributes,id'],
            'items.*.selected_attributes.*.option_id' => ['required', 'integer', 'exists:orthogonal_attribute_options,id'],
        ]);

        $updateOrderAction->execute($this->resolveTenant(), $order, $validated);

        return redirect()->back()->with('success', "Pedido #{$order->order_number} actualizado con éxito.");
    }

    /**
     * Mark an order as delivered and move it to Order History.
     */
    public function markDelivered(Request $request, Order $order): JsonResponse|RedirectResponse
    {
        $updatedOrder = $this->markOrderDeliveredAction->execute($order);
        $message = "📦 Pedido #{$order->order_number} marcado como entregado y movido a Historial de Pedidos.";

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'order' => $updatedOrder,
            ]);
        }

        return redirect()->back()->with('success', $message);
    }

    /**
     * Display the Order History module (shipped orders) for CEO (owner) and Super Admin.
     */
    public function history(Request $request): Response
    {
        $user = $request->user();
        $isAuthorized = $user !== null && ($user->isSuperAdmin() || $user->currentRole() === 'owner');
        abort_if(!$isAuthorized, 403, 'Acceso exclusivo para el rol CEO o Super Admin.');

        $tenant = $user->currentTenant() ?? $this->resolveTenant();
        if ($tenant) {
            Tenant::ensureDefaultData($tenant->id);
        }

        $orders = Order::inHistory()
            ->with([
                'customer',
                'orderStatus',
                'payments.creator',
                'paymentSchedules',
                'productionTasks.product',
                'productionTasks.productVariant.product',
            ])
            ->orderByDesc('shipped_at')
            ->orderByDesc('updated_at')
            ->get();

        $activeStatuses = OrderStatus::where('is_history_status', false)
            ->orderBy('position')
            ->get();

        return Inertia::render('Orders/History', [
            'orders' => $orders,
            'activeStatuses' => $activeStatuses,
            'customers' => Customer::orderBy('name')->get(['id', 'name', 'phone']),
        ]);
    }

    /**
     * Restore a shipped order from History back to an active board column (CEO or Super Admin).
     */
    public function restoreFromHistory(Request $request, Order $order): JsonResponse
    {
        $user = $request->user();
        $isAuthorized = $user !== null && ($user->isSuperAdmin() || $user->currentRole() === 'owner');
        abort_if(!$isAuthorized, 403, 'Acceso exclusivo para el rol CEO o Super Admin.');

        $tenant = $user->currentTenant() ?? $this->resolveTenant();
        abort_if(!$tenant || (int) $order->tenant_id !== (int) $tenant->id, 403, 'El pedido no pertenece a tu taller activo.');

        $validated = $request->validate([
            'order_status_id' => ['required', 'integer', 'exists:order_statuses,id'],
        ]);

        /** @var OrderStatus|null $targetStatus */
        $targetStatus = OrderStatus::where('tenant_id', $tenant->id)
            ->where('id', (int) $validated['order_status_id'])
            ->where('is_history_status', false)
            ->first();

        if (!$targetStatus) {
            return response()->json([
                'success' => false,
                'message' => 'El estado de destino seleccionado no es válido o pertenece al historial.',
            ], 422);
        }

        DB::transaction(function () use ($order, $targetStatus): void {
            $order->order_status_id = $targetStatus->id;
            $order->shipped_at = null;
            $order->delivered_at = null;

            $order->derived_status = ($targetStatus->system_key && in_array($targetStatus->system_key, ['pending', 'in_progress', 'blocked', 'ready'], true))
                ? $targetStatus->system_key
                : 'in_progress';

            $order->save();
        });

        return response()->json([
            'success' => true,
            'message' => "Pedido #{$order->order_number} devuelto a la columna \"{$targetStatus->name}\".",
            'order' => $order->fresh(['customer', 'orderStatus', 'productionTasks.currentStage']),
            'target_status' => $targetStatus,
        ]);
    }

    /**
     * Generate, preview, download or print the Purchase Order (Orden de Pedido) PDF.
     */
    public function purchaseOrder(Request $request, Order $order, BuildPurchaseOrderDataAction $buildData): HttpResponse|View
    {
        $tenant = $request->user()?->currentTenant() ?? $this->resolveTenant();
        abort_if(!$tenant || (int) $order->tenant_id !== (int) $tenant->id, 403, 'El pedido no pertenece a tu taller activo.');

        $showLogo = $request->query('show_logo', '1') !== '0';
        $showPayments = $request->query('show_payments', '1') !== '0';
        $data = $buildData->execute($order, $tenant, $showLogo, $showPayments);

        if ($request->query('format') === 'print') {
            return view('pdf.purchase-order', [...$data, 'isPrint' => true]);
        }

        $pdf = Pdf::loadView('pdf.purchase-order', [...$data, 'isPrint' => false])
            ->setPaper('letter', 'portrait')
            ->setOptions([
                'isHtml5ParserEnabled' => true,
                'isRemoteEnabled' => false,
                'defaultFont' => 'DejaVu Sans',
            ]);

        $filename = "Orden-Pedido-{$data['orderNumber']}.pdf";

        return $request->query('download', '0') === '1'
            ? $pdf->download($filename)
            : $pdf->stream($filename);
    }

    /**
     * Soft-delete an order and move it to the Recycle Bin for 8 calendar days.
     */
    public function destroy(Order $order): RedirectResponse
    {
        $orderNumber = $order->order_number;
        $order->delete();

        return redirect()->route('orders.index')
            ->with('success', "Pedido #{$orderNumber} enviado a la Papelera de Reciclaje. Estará disponible para recuperación durante 8 días calendario.")
            ->with('trashed', true);
    }

    /**
     * Resolve the active tenant.
     */
    protected function resolveTenant(): Tenant
    {
        /** @var Tenant $tenant */
        $tenant = auth()->user()?->tenants()->first()
            ?? (session('current_tenant_id') ? Tenant::find(session('current_tenant_id')) : null)
            ?? Tenant::first();

        return $tenant;
    }
}
