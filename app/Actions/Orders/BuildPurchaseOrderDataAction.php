<?php

declare(strict_types=1);

namespace App\Actions\Orders;

use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\ProductionTask;
use App\Models\Tenant;

class BuildPurchaseOrderDataAction
{
    /**
     * Assemble all normalized data required to render the Purchase Order PDF or print view.
     *
     * @return array<string, mixed>
     */
    public function execute(Order $order, Tenant $tenant, bool $showLogo = true, bool $showPayments = true): array
    {
        $order->loadMissing([
            'customer',
            'orderStatus',
            'productionTasks.product',
            'productionTasks.productVariant.product',
            'payments',
        ]);

        $orderNumber = (string) ($order->order_number ?: $order->id);
        $logoDataUri = $showLogo ? $tenant->logoDataUri() : null;

        $tenantLocation = collect([$tenant->city, $tenant->department])
            ->map(fn ($v) => trim((string) $v))
            ->filter()
            ->implode(', ');

        $customer = $order->customer;
        $customerDocument = trim((string) ($customer?->document_number ?: $customer?->tax_id ?: ''));
        $customerLocation = collect([$customer?->neighborhood, $customer?->city, $customer?->department])
            ->map(fn ($v) => trim((string) $v))
            ->filter()
            ->implode(', ');

        $statusName = $order->orderStatus?->name ?? $this->fallbackStatusLabel((string) $order->derived_status);
        $statusColor = $order->orderStatus?->color ?? $this->fallbackStatusColor((string) $order->derived_status);

        $deliveryDate = $order->committed_delivery_at ?? $order->predicted_delivery_at;
        $shippingLabel = $order->shipping_type === 'envio_incluido'
            ? 'Envío Incluido'
            : 'Contraentrega';

        $items = [];
        $grossSubtotal = 0.0;
        $totalDiscount = 0.0;
        $hasDiscounts = false;

        foreach ($order->productionTasks as $index => $task) {
            $qty = (float) $task->quantity;
            $unitPrice = (float) $task->unit_price;
            $discountPct = max(0.0, min(100.0, (float) ($task->discount_percentage ?? 0)));

            $lineGross = $qty * $unitPrice;
            $lineDiscount = $lineGross * ($discountPct / 100.0);
            $lineSubtotal = round($lineGross - $lineDiscount, 2);

            $grossSubtotal += $lineGross;
            $totalDiscount += $lineDiscount;

            if ($discountPct > 0.0) {
                $hasDiscounts = true;
            }

            $items[] = [
                'index' => $index + 1,
                'name' => $this->resolveTaskProductName($task),
                'variant_summary' => $this->resolveTaskVariantSummary($task),
                'quantity' => $qty,
                'quantity_formatted' => $this->formatQuantity($qty),
                'unit_price' => $unitPrice,
                'unit_price_formatted' => $this->formatCop($unitPrice),
                'discount_percentage' => $discountPct,
                'discount_formatted' => $discountPct > 0 ? rtrim(rtrim(number_format($discountPct, 2, '.', ''), '0'), '.') . '%' : '—',
                'subtotal' => $lineSubtotal,
                'subtotal_formatted' => $this->formatCop($lineSubtotal),
            ];
        }

        $grossSubtotal = round($grossSubtotal, 2);
        $totalDiscount = round($totalDiscount, 2);
        $totalAmount = count($items) > 0
            ? round(max(0.0, $grossSubtotal - $totalDiscount), 2)
            : round((float) $order->total_amount, 2);

        if ($totalAmount <= 0.0 && (float) $order->total_amount > 0.0) {
            $totalAmount = round((float) $order->total_amount, 2);
            $grossSubtotal = $totalAmount;
        }

        $sortedPayments = $order->payments
            ->sortBy([
                ['payment_date', 'asc'],
                ['id', 'asc'],
            ])
            ->values();

        $payments = $sortedPayments->map(function (OrderPayment $payment): array {
            return [
                'date' => $payment->payment_date?->format('d/m/Y') ?? '—',
                'method' => $this->paymentMethodLabel((string) $payment->payment_method),
                'amount' => (float) $payment->amount,
                'amount_formatted' => $this->formatCop((float) $payment->amount),
                'notes' => trim((string) ($payment->notes ?? '')),
            ];
        })->all();

        $paidAmount = round((float) $sortedPayments->sum('amount'), 2);
        $pendingBalance = round(max(0.0, $totalAmount - $paidAmount), 2);

        return [
            'orderNumber' => $orderNumber,
            'showLogo' => $showLogo,
            'showPayments' => $showPayments,
            'logoDataUri' => $logoDataUri,
            'tenant' => [
                'name' => trim((string) ($tenant->name ?: 'Mi Taller')),
                'tax_id' => trim((string) ($tenant->tax_id ?? '')),
                'phone' => trim((string) ($tenant->phone ?? '')),
                'email' => trim((string) ($tenant->email ?? '')),
                'address' => trim((string) ($tenant->address ?? '')),
                'location' => $tenantLocation,
            ],
            'customer' => [
                'name' => trim((string) ($customer?->name ?: 'Cliente no registrado')),
                'document' => $customerDocument,
                'phone' => trim((string) ($customer?->phone ?? '')),
                'email' => trim((string) ($customer?->email ?? '')),
                'address' => trim((string) ($customer?->address ?? '')),
                'location' => $customerLocation,
            ],
            'orderMeta' => [
                'created_at' => $order->created_at?->timezone(config('app.timezone'))->format('d/m/Y h:i A') ?? now()->format('d/m/Y'),
                'delivery_at' => $deliveryDate ? $deliveryDate->timezone(config('app.timezone'))->format('d/m/Y h:i A') : 'Por confirmar',
                'status_name' => $statusName,
                'status_color' => $statusColor,
                'shipping_label' => $shippingLabel,
                'notes' => trim((string) ($order->notes ?? '')),
            ],
            'items' => $items,
            'hasDiscounts' => $hasDiscounts,
            'financials' => [
                'gross_subtotal' => $grossSubtotal,
                'gross_subtotal_formatted' => $this->formatCop($grossSubtotal),
                'total_discount' => $totalDiscount,
                'total_discount_formatted' => $this->formatCop($totalDiscount),
                'total_amount' => $totalAmount,
                'total_amount_formatted' => $this->formatCop($totalAmount),
                'paid_amount' => $paidAmount,
                'paid_amount_formatted' => $this->formatCop($paidAmount),
                'pending_balance' => $pendingBalance,
                'pending_balance_formatted' => $this->formatCop($pendingBalance),
            ],
            'payments' => $payments,
        ];
    }

    private function resolveTaskProductName(ProductionTask $task): string
    {
        $product = $task->product ?? $task->productVariant?->product;
        if ($product !== null && trim((string) $product->name) !== '') {
            return trim((string) $product->name);
        }

        $snapshot = trim((string) ($task->item_name_snapshot ?? ''));
        if ($snapshot === '') {
            return 'Producto';
        }

        $variantLabel = trim((string) ($task->productVariant?->name_label ?? ''));
        if ($variantLabel !== '') {
            $suffix = " - {$variantLabel}";
            if (str_ends_with($snapshot, $suffix)) {
                $trimmed = trim(substr($snapshot, 0, -strlen($suffix)));
                if ($trimmed !== '') {
                    return $trimmed;
                }
            }
        }

        return $snapshot;
    }

    private function resolveTaskVariantSummary(ProductionTask $task): ?string
    {
        $summary = trim((string) ($task->variant_summary ?? ''));
        if ($summary !== '') {
            return $summary;
        }

        $selected = is_array($task->selected_attributes) ? $task->selected_attributes : [];
        if (count($selected) > 0) {
            $parts = [];
            foreach ($selected as $attr) {
                if (!is_array($attr)) {
                    continue;
                }
                $attrName = trim((string) ($attr['attribute_name'] ?? ''));
                $optValue = trim((string) ($attr['option_value'] ?? ''));
                if ($attrName !== '' && $optValue !== '') {
                    $parts[] = "{$attrName}: {$optValue}";
                } elseif ($optValue !== '') {
                    $parts[] = $optValue;
                }
            }
            if (count($parts) > 0) {
                return implode(' · ', $parts);
            }
        }

        $variantLabel = trim((string) ($task->productVariant?->name_label ?? ''));
        if ($variantLabel !== '' && !in_array(mb_strtolower($variantLabel), ['estándar', 'estandar'], true)) {
            return $variantLabel;
        }

        return null;
    }

    private function formatCop(float $amount): string
    {
        return '$ ' . number_format($amount, 0, ',', '.');
    }

    private function formatQuantity(float $qty): string
    {
        if (abs($qty - round($qty)) < 0.001) {
            return number_format($qty, 0, ',', '.');
        }

        return rtrim(rtrim(number_format($qty, 2, ',', '.'), '0'), ',');
    }

    private function paymentMethodLabel(string $method): string
    {
        return match ($method) {
            'cash' => 'Efectivo',
            'transfer' => 'Transferencia',
            'card' => 'Tarjeta',
            default => 'Otro',
        };
    }

    private function fallbackStatusLabel(string $status): string
    {
        return match ($status) {
            'pending' => 'Pendiente',
            'in_progress' => 'En Producción',
            'blocked' => 'Bloqueado',
            'ready' => 'Listo para Entrega',
            'delivered' => 'Entregado',
            default => ucfirst($status ?: 'Pendiente'),
        };
    }

    private function fallbackStatusColor(string $status): string
    {
        return match ($status) {
            'pending' => '#64748b',
            'in_progress' => '#3b82f6',
            'blocked' => '#ef4444',
            'ready' => '#10b981',
            'delivered' => '#6366f1',
            default => '#64748b',
        };
    }
}
