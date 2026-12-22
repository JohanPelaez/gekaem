<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Orden de Pedido #{{ $orderNumber }}</title>
    <style>
        @page {
            margin: 18mm 16mm;
        }

        * {
            box-sizing: border-box;
        }

        body {
            font-family: 'DejaVu Sans', Arial, sans-serif;
            font-size: 10.5px;
            line-height: 1.45;
            color: #0f172a;
            background-color: #ffffff;
            margin: 0;
            padding: 0;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        .doc-wrapper {
            width: 100%;
            background-color: #ffffff;
        }

        /* Encabezado */
        .header-table {
            width: 100%;
            border-bottom: 2px solid #0f172a;
            margin-bottom: 14px;
            padding-bottom: 10px;
        }

        .header-table td {
            vertical-align: top;
            padding-bottom: 10px;
        }

        .company-logo {
            max-height: 64px;
            max-width: 170px;
            margin-bottom: 6px;
            display: block;
        }

        .company-name {
            font-size: 16px;
            font-weight: bold;
            color: #0f172a;
            margin: 0 0 3px 0;
        }

        .company-meta {
            font-size: 9.5px;
            color: #475569;
            margin: 0;
            line-height: 1.45;
        }

        .order-box {
            border: 1.5px solid #cbd5e1;
            background-color: #f8fafc;
            border-radius: 6px;
            padding: 10px 12px;
            text-align: right;
        }

        .order-title {
            font-size: 11px;
            font-weight: bold;
            letter-spacing: 0.8px;
            color: #4f46e5;
            text-transform: uppercase;
            margin: 0 0 2px 0;
        }

        .order-number {
            font-size: 18px;
            font-weight: bold;
            color: #0f172a;
            margin: 0 0 6px 0;
        }

        .order-meta-line {
            font-size: 9px;
            color: #334155;
            margin: 2px 0;
        }

        .status-badge {
            display: inline-block;
            margin-top: 6px;
            padding: 2px 8px;
            font-size: 8.5px;
            font-weight: bold;
            border-radius: 10px;
            border: 1px solid #cbd5e1;
            background-color: #ffffff;
            color: #0f172a;
        }

        .status-dot {
            display: inline-block;
            width: 7px;
            height: 7px;
            border-radius: 50%;
            margin-right: 4px;
            vertical-align: middle;
        }

        /* Bloque Cliente y Envío */
        .section-card {
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            margin-bottom: 14px;
            background-color: #ffffff;
        }

        .section-header {
            background-color: #f1f5f9;
            border-bottom: 1px solid #cbd5e1;
            padding: 6px 10px;
            font-size: 9px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            color: #334155;
        }

        .info-table td {
            vertical-align: top;
            padding: 8px 10px;
            font-size: 9.8px;
        }

        .info-label {
            font-size: 8.5px;
            font-weight: bold;
            text-transform: uppercase;
            color: #64748b;
            margin-bottom: 1px;
        }

        .info-value {
            color: #0f172a;
            margin-bottom: 6px;
        }

        .info-value-last {
            color: #0f172a;
            margin-bottom: 0;
        }

        .shipping-pill {
            display: inline-block;
            padding: 2px 8px;
            font-size: 9px;
            font-weight: bold;
            border-radius: 4px;
            background-color: #eef2ff;
            color: #3730a3;
            border: 1px solid #c7d2fe;
        }

        /* Tabla de Productos */
        .items-table {
            width: 100%;
            border: 1px solid #cbd5e1;
            margin-bottom: 14px;
        }

        .items-table thead {
            display: table-header-group;
        }

        .items-table tr {
            page-break-inside: avoid;
        }

        .items-table th {
            background-color: #0f172a;
            color: #ffffff;
            font-size: 9px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            padding: 7px 8px;
            text-align: left;
            border-bottom: 1px solid #0f172a;
        }

        .items-table td {
            padding: 8px 8px;
            border-bottom: 1px solid #e2e8f0;
            vertical-align: top;
            font-size: 10px;
            color: #0f172a;
        }

        .items-table tbody tr:nth-child(even) {
            background-color: #f8fafc;
        }

        .text-center {
            text-align: center !important;
        }

        .text-right {
            text-align: right !important;
        }

        .item-name {
            font-weight: bold;
            color: #0f172a;
            font-size: 10.2px;
        }

        .item-variant {
            font-size: 9px;
            color: #475569;
            margin-top: 2px;
        }

        /* Bloque Inferior: Observaciones + Resumen Financiero */
        .bottom-block {
            width: 100%;
            margin-bottom: 18px;
            page-break-inside: avoid;
        }

        .bottom-block > tbody > tr > td {
            vertical-align: top;
        }

        .notes-box {
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            background-color: #f8fafc;
            padding: 9px 10px;
            margin-bottom: 10px;
        }

        .notes-title {
            font-size: 8.5px;
            font-weight: bold;
            text-transform: uppercase;
            color: #475569;
            margin: 0 0 4px 0;
        }

        .notes-text {
            font-size: 9.5px;
            color: #1e293b;
            margin: 0;
            white-space: pre-line;
        }

        .payments-mini-table {
            width: 100%;
            border: 1px solid #e2e8f0;
            margin-top: 4px;
        }

        .payments-mini-table th {
            background-color: #f1f5f9;
            color: #475569;
            font-size: 8px;
            text-transform: uppercase;
            padding: 4px 6px;
            text-align: left;
            border-bottom: 1px solid #cbd5e1;
        }

        .payments-mini-table td {
            font-size: 8.5px;
            color: #334155;
            padding: 4px 6px;
            border-bottom: 1px solid #f1f5f9;
        }

        .totals-table {
            width: 100%;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
        }

        .totals-table td {
            padding: 6px 10px;
            font-size: 10px;
            border-bottom: 1px solid #e2e8f0;
        }

        .totals-label {
            color: #475569;
            font-weight: normal;
        }

        .totals-value {
            text-align: right;
            font-weight: bold;
            color: #0f172a;
            white-space: nowrap;
        }

        .total-row td {
            background-color: #0f172a;
            color: #ffffff !important;
            font-size: 11px;
            font-weight: bold;
            padding: 8px 10px;
            border-bottom: none;
        }

        .paid-row td {
            background-color: #f8fafc;
            color: #047857 !important;
            font-weight: bold;
        }

        .balance-row td {
            background-color: #fef2f2;
            color: #b91c1c !important;
            font-size: 11px;
            font-weight: bold;
            padding: 8px 10px;
            border-bottom: none;
        }

        .balance-paid-row td {
            background-color: #ecfdf5;
            color: #047857 !important;
            font-size: 11px;
            font-weight: bold;
            padding: 8px 10px;
            border-bottom: none;
        }

        /* Firmas y Pie de Página */
        .signatures-block {
            width: 100%;
            margin-top: 24px;
            page-break-inside: avoid;
        }

        .signatures-block td {
            width: 46%;
            text-align: center;
            vertical-align: bottom;
            padding-top: 28px;
        }

        .signature-line {
            border-top: 1px solid #64748b;
            padding-top: 5px;
            font-size: 9px;
            font-weight: bold;
            color: #334155;
        }

        .signature-sub {
            font-size: 8px;
            color: #64748b;
            margin-top: 2px;
        }

        .legal-footer {
            margin-top: 18px;
            padding-top: 8px;
            border-top: 1px solid #e2e8f0;
            text-align: center;
            font-size: 8.5px;
            color: #64748b;
        }

        @if(!empty($isPrint))
            @media screen {
                body {
                    background-color: #e2e8f0;
                    padding: 20px;
                }

                .doc-wrapper {
                    max-width: 816px;
                    margin: 0 auto;
                    padding: 36px 40px;
                    box-shadow: 0 10px 25px rgba(15, 23, 42, 0.15);
                    border-radius: 6px;
                }
            }

            @media print {
                body {
                    background-color: #ffffff;
                    padding: 0;
                }

                .doc-wrapper {
                    max-width: 100%;
                    margin: 0;
                    padding: 0;
                    box-shadow: none;
                }
            }
        @endif
    </style>
</head>
<body>
    <div class="doc-wrapper">
        <!-- 1. ENCABEZADO -->
        <table class="header-table">
            <tr>
                <td style="width: 58%; padding-right: 14px;">
                    @if(!empty($logoDataUri))
                        <img src="{{ $logoDataUri }}" alt="Logo {{ $tenant['name'] }}" class="company-logo">
                    @endif
                    <div class="company-name">{{ $tenant['name'] }}</div>
                    <p class="company-meta">
                        @if($tenant['tax_id'] !== '')
                            <strong>NIT / Doc:</strong> {{ $tenant['tax_id'] }}<br>
                        @endif
                        @if($tenant['phone'] !== '' || $tenant['email'] !== '')
                            @if($tenant['phone'] !== '')
                                <strong>Tel:</strong> {{ $tenant['phone'] }}
                            @endif
                            @if($tenant['phone'] !== '' && $tenant['email'] !== '')
                                &nbsp;&middot;&nbsp;
                            @endif
                            @if($tenant['email'] !== '')
                                {{ $tenant['email'] }}
                            @endif
                            <br>
                        @endif
                        @if($tenant['address'] !== '' || $tenant['location'] !== '')
                            {{ trim($tenant['address'] . ($tenant['address'] !== '' && $tenant['location'] !== '' ? ' · ' : '') . $tenant['location']) }}
                        @endif
                    </p>
                </td>
                <td style="width: 42%;">
                    <div class="order-box">
                        <div class="order-title">Orden de Pedido</div>
                        <div class="order-number">#{{ $orderNumber }}</div>
                        <div class="order-meta-line">
                            <strong>Emisión:</strong> {{ $orderMeta['created_at'] }}
                        </div>
                        <div class="order-meta-line">
                            <strong>Entrega comprometida:</strong> {{ $orderMeta['delivery_at'] }}
                        </div>
                        <div>
                            <span class="status-badge">
                                <span class="status-dot" style="background-color: {{ $orderMeta['status_color'] }};"></span>
                                {{ $orderMeta['status_name'] }}
                            </span>
                        </div>
                    </div>
                </td>
            </tr>
        </table>

        <!-- 2. DATOS DEL CLIENTE Y ENVÍO -->
        <div class="section-card">
            <div class="section-header">Datos del Cliente y Envío</div>
            <table class="info-table">
                <tr>
                    <td style="width: 52%; border-right: 1px solid #e2e8f0;">
                        <div class="info-label">Cliente</div>
                        <div class="info-value"><strong>{{ $customer['name'] }}</strong></div>

                        @if($customer['document'] !== '')
                            <div class="info-label">Cédula / NIT</div>
                            <div class="info-value">{{ $customer['document'] }}</div>
                        @endif

                        <div class="info-label">Contacto</div>
                        <div class="info-value-last">
                            @if($customer['phone'] !== '')
                                Tel: {{ $customer['phone'] }}
                            @endif
                            @if($customer['phone'] !== '' && $customer['email'] !== '')
                                &nbsp;&middot;&nbsp;
                            @endif
                            @if($customer['email'] !== '')
                                {{ $customer['email'] }}
                            @endif
                            @if($customer['phone'] === '' && $customer['email'] === '')
                                Sin datos de contacto registrados
                            @endif
                        </div>
                    </td>
                    <td style="width: 48%;">
                        <div class="info-label">Dirección de Entrega</div>
                        <div class="info-value">
                            {{ $customer['address'] !== '' ? $customer['address'] : 'Sin dirección física registrada' }}
                            @if($customer['location'] !== '')
                                <br><span style="color: #475569; font-size: 9px;">{{ $customer['location'] }}</span>
                            @endif
                        </div>

                        <div class="info-label">Modalidad de Envío</div>
                        <div class="info-value-last">
                            <span class="shipping-pill">{{ $orderMeta['shipping_label'] }}</span>
                        </div>
                    </td>
                </tr>
            </table>
        </div>

        <!-- 3. TABLA DE PRODUCTOS / ÍTEMS -->
        <table class="items-table">
            <thead>
                <tr>
                    <th class="text-center" style="width: 5%;">#</th>
                    <th style="width: {{ $hasDiscounts ? '47%' : '54%' }};">Producto y Especificaciones</th>
                    <th class="text-center" style="width: 9%;">Cant.</th>
                    <th class="text-right" style="width: 15%;">Vr. Unitario</th>
                    @if($hasDiscounts)
                        <th class="text-center" style="width: 9%;">Desc.</th>
                    @endif
                    <th class="text-right" style="width: 15%;">Subtotal</th>
                </tr>
            </thead>
            <tbody>
                @forelse($items as $item)
                    <tr>
                        <td class="text-center" style="color: #64748b; font-weight: bold;">{{ $item['index'] }}</td>
                        <td>
                            <div class="item-name">{{ $item['name'] }}</div>
                            @if(!empty($item['variant_summary']))
                                <div class="item-variant">{{ $item['variant_summary'] }}</div>
                            @endif
                        </td>
                        <td class="text-center" style="font-weight: bold;">{{ $item['quantity_formatted'] }}</td>
                        <td class="text-right" style="white-space: nowrap;">{{ $item['unit_price_formatted'] }}</td>
                        @if($hasDiscounts)
                            <td class="text-center" style="color: #b45309; font-weight: bold;">{{ $item['discount_formatted'] }}</td>
                        @endif
                        <td class="text-right" style="font-weight: bold; white-space: nowrap;">{{ $item['subtotal_formatted'] }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $hasDiscounts ? 6 : 5 }}" class="text-center" style="color: #64748b; padding: 14px;">
                            Este pedido no tiene productos registrados.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>

        <!-- 4. OBSERVACIONES + RESUMEN FINANCIERO -->
        <table class="bottom-block">
            <tr>
                <td style="width: 52%; padding-right: 14px;">
                    @if($orderMeta['notes'] !== '')
                        <div class="notes-box">
                            <div class="notes-title">Observaciones / Notas del Pedido</div>
                            <p class="notes-text">{{ $orderMeta['notes'] }}</p>
                        </div>
                    @endif

                    @if($showPayments && count($payments) > 0)
                        <div class="notes-box" style="background-color: #ffffff;">
                            <div class="notes-title">Detalle de Abonos Registrados ({{ count($payments) }})</div>
                            <table class="payments-mini-table">
                                <thead>
                                    <tr>
                                        <th>Fecha</th>
                                        <th>Medio</th>
                                        <th class="text-right">Monto</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($payments as $pay)
                                        <tr>
                                            <td>{{ $pay['date'] }}</td>
                                            <td>{{ $pay['method'] }}</td>
                                            <td class="text-right" style="font-weight: bold; white-space: nowrap;">{{ $pay['amount_formatted'] }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </td>
                <td style="width: 48%;">
                    <table class="totals-table">
                        <tr>
                            <td class="totals-label">Subtotal</td>
                            <td class="totals-value">{{ $financials['gross_subtotal_formatted'] }}</td>
                        </tr>
                        @if($financials['total_discount'] > 0)
                            <tr>
                                <td class="totals-label">Descuentos</td>
                                <td class="totals-value" style="color: #b45309;">- {{ $financials['total_discount_formatted'] }}</td>
                            </tr>
                        @endif
                        <tr class="total-row">
                            <td>TOTAL PEDIDO</td>
                            <td class="text-right" style="white-space: nowrap;">{{ $financials['total_amount_formatted'] }}</td>
                        </tr>
                        @if($showPayments)
                            <tr class="paid-row">
                                <td>Total Abonado</td>
                                <td class="text-right" style="white-space: nowrap;">{{ $financials['paid_amount_formatted'] }}</td>
                            </tr>
                            @if($financials['pending_balance'] > 0)
                                <tr class="balance-row">
                                    <td>SALDO PENDIENTE</td>
                                    <td class="text-right" style="white-space: nowrap;">{{ $financials['pending_balance_formatted'] }}</td>
                                </tr>
                            @else
                                <tr class="balance-paid-row">
                                    <td>SALDO PENDIENTE</td>
                                    <td class="text-right" style="white-space: nowrap;">$ 0 (Pagado)</td>
                                </tr>
                            @endif
                        @endif
                    </table>
                </td>
            </tr>
        </table>

        <!-- 5. FIRMAS Y PIE DE PÁGINA -->
        <table class="signatures-block">
            <tr>
                <td>
                    <div class="signature-line">Elaborado por / Taller</div>
                    <div class="signature-sub">{{ $tenant['name'] }}</div>
                </td>
                <td style="width: 8%;"></td>
                <td>
                    <div class="signature-line">Recibido / Aprobado por Cliente</div>
                    <div class="signature-sub">{{ $customer['name'] }}</div>
                </td>
            </tr>
        </table>

        <div class="legal-footer">
            Orden de pedido generada en gipPyme &middot; Documento interno de soporte comercial, no sustituye factura electrónica de venta.
        </div>
    </div>

    @if(!empty($isPrint))
        <script>
            window.addEventListener('load', () => {
                window.print();
            });
        </script>
    @endif
</body>
</html>
