<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Cierre de caja #{{ $session->id }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #111; margin: 24px; }
        h1 { font-size: 18px; margin: 0 0 4px; }
        h2 { font-size: 13px; margin: 16px 0 6px; border-bottom: 1px solid #ccc; padding-bottom: 3px; }
        .meta { color: #444; margin-bottom: 12px; line-height: 1.45; }
        .row { display: table; width: 100%; margin: 2px 0; }
        .row span { display: table-cell; }
        .row span:last-child { text-align: right; font-weight: bold; }
        .money { white-space: nowrap; }
        table { width: 100%; border-collapse: collapse; margin-top: 6px; }
        th, td { border-bottom: 1px solid #ddd; padding: 4px 2px; text-align: left; }
        th { font-size: 10px; text-transform: uppercase; color: #555; }
        td.num, th.num { text-align: right; }
        .totals { margin-top: 10px; }
        .footnote { margin-top: 18px; color: #666; font-size: 10px; }
    </style>
</head>
<body>
    @php
        $money = fn ($v) => '$'.number_format((float) ($v ?? 0), 0, ',', '.');
        $qty = function ($v) {
            $n = (float) ($v ?? 0);
            return abs($n - round($n)) < 0.001 ? (string) (int) round($n) : rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
        };
        $when = function ($iso) {
            if (!$iso) return '—';
            try {
                return \Carbon\Carbon::parse($iso)->timezone('America/Bogota')->format('d/m/Y H:i');
            } catch (\Throwable $e) {
                return (string) $iso;
            }
        };
        $payLabel = function ($method) {
            $m = strtolower((string) $method);
            if ($m === 'card') return 'Tarjeta';
            if ($m === 'transfer') return 'Transfer.';
            if ($m === 'mixto' || $m === 'mixed') return 'Mixto';
            return 'Efectivo';
        };
    @endphp

    <h1>{{ $summary['title'] ?? 'Cierre de caja' }}</h1>
    <div class="meta">
        <div><strong>{{ $company?->name ?: 'Empresa' }}</strong> · {{ $place?->name ?: 'Sede' }}</div>
        <div>Caja: {{ $summary['station_name'] ?? $session->station?->name ?? '—' }}</div>
        <div>Cajero: {{ $summary['cashier_name'] ?? $session->user?->name ?? '—' }}</div>
        <div>Turno #{{ $session->id }}</div>
        <div>Apertura: {{ $when($summary['opened_at'] ?? $session->opened_at) }}</div>
        <div>Cierre: {{ $session->status === 'closed' ? $when($summary['closed_at'] ?? $session->closed_at) : 'Abierta' }}</div>
    </div>

    <h2>Resumen</h2>
    <div class="totals">
        <div class="row"><span>Base inicial</span><span class="money">{{ $money($summary['opening_cash'] ?? 0) }}</span></div>
        <div class="row"><span>Ventas efectivo</span><span class="money">{{ $money($summary['cash_sales_total'] ?? 0) }}</span></div>
        <div class="row"><span>Ventas tarjeta</span><span class="money">{{ $money($summary['card_sales_total'] ?? 0) }}</span></div>
        <div class="row"><span>Ventas transferencia</span><span class="money">{{ $money($summary['transfer_sales_total'] ?? 0) }}</span></div>
        <div class="row"><span>Propinas</span><span class="money">{{ $money($summary['tips_total'] ?? 0) }}</span></div>
        @if (($summary['discount_total'] ?? 0) > 0)
            <div class="row"><span>Descuentos</span><span class="money">-{{ $money($summary['discount_total']) }}</span></div>
        @endif
        @if (($summary['refunds_total'] ?? 0) > 0)
            <div class="row"><span>Devoluciones</span><span class="money">-{{ $money($summary['refunds_total']) }}</span></div>
        @endif
        <div class="row"><span>Cant. ventas</span><span>{{ (int) ($summary['sales_count'] ?? 0) }}</span></div>
        @if (($summary['cancelled_count'] ?? 0) > 0)
            <div class="row"><span>Anuladas</span><span>{{ (int) $summary['cancelled_count'] }}</span></div>
        @endif
        <div class="row"><span>Total ventas</span><span class="money">{{ $money($summary['sales_total'] ?? 0) }}</span></div>
        @if (($summary['expenses_total'] ?? 0) > 0)
            <div class="row"><span>Gastos de caja</span><span class="money">-{{ $money($summary['expenses_total']) }}</span></div>
        @endif
        <div class="row"><span>Efectivo esperado</span><span class="money">{{ $money($summary['expected_cash'] ?? 0) }}</span></div>
        @if ($session->status === 'closed')
            <div class="row"><span>Efectivo contado</span><span class="money">{{ $money($summary['closing_cash'] ?? 0) }}</span></div>
            <div class="row"><span>Diferencia</span><span class="money">{{ $money($summary['difference_cash'] ?? 0) }}</span></div>
        @endif
    </div>

    @if (!empty($summary['categories']))
        <h2>Ventas por categoría</h2>
        @foreach ($summary['categories'] as $category)
            <div class="row" style="margin-top: 10px;">
                <span><strong>{{ strtoupper($category['category_name'] ?? 'Sin categoría') }}</strong></span>
                <span class="money">{{ $money($category['total'] ?? 0) }}</span>
            </div>
            <table>
                <thead>
                    <tr>
                        <th>Producto</th>
                        <th class="num">Cant.</th>
                        <th class="num">Total</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach (($category['products'] ?? []) as $item)
                        <tr>
                            <td>
                                {{ $item['product_name'] ?? 'Producto' }}
                                @if (!empty($item['presentation_name']))
                                    ({{ $item['presentation_name'] }})
                                @endif
                            </td>
                            <td class="num">{{ $qty($item['qty'] ?? 0) }}</td>
                            <td class="num">{{ $money($item['total'] ?? 0) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endforeach
    @elseif (!empty($summary['products']))
        <h2>Productos vendidos</h2>
        <table>
            <thead>
                <tr>
                    <th>Producto</th>
                    <th class="num">Cant.</th>
                    <th class="num">Total</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($summary['products'] as $item)
                    <tr>
                        <td>
                            {{ $item['product_name'] ?? 'Producto' }}
                            @if (!empty($item['presentation_name']))
                                ({{ $item['presentation_name'] }})
                            @endif
                        </td>
                        <td class="num">{{ $qty($item['qty'] ?? 0) }}</td>
                        <td class="num">{{ $money($item['total'] ?? 0) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if (!empty($summary['expenses']))
        <h2>Gastos de caja</h2>
        <table>
            <thead>
                <tr>
                    <th>Concepto</th>
                    <th>Hora</th>
                    <th class="num">Valor</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($summary['expenses'] as $expense)
                    <tr>
                        <td>{{ $expense['concept'] ?? 'Gasto' }}</td>
                        <td>{{ $when($expense['spent_at'] ?? null) }}</td>
                        <td class="num">-{{ $money($expense['amount'] ?? 0) }}</td>
                    </tr>
                @endforeach
                <tr>
                    <td colspan="2"><strong>Total gastos</strong></td>
                    <td class="num"><strong>-{{ $money($summary['expenses_total'] ?? 0) }}</strong></td>
                </tr>
            </tbody>
        </table>
    @endif

    @if (!empty($summary['sales']))
        <h2>Detalle de ventas</h2>
        <table>
            <thead>
                <tr>
                    <th>Documento</th>
                    <th>Pago</th>
                    <th class="num">Total</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($summary['sales'] as $sale)
                    <tr>
                        <td>{{ $sale['document'] ?? ('#'.($sale['id'] ?? '')) }}</td>
                        <td>{{ $payLabel($sale['payment_method'] ?? '') }}</td>
                        <td class="num">{{ $money($sale['total'] ?? 0) }}</td>
                    </tr>
                    @foreach (($sale['lines'] ?? []) as $line)
                        <tr>
                            <td colspan="2" style="padding-left: 12px; color: #444;">
                                {{ $qty($line['qty'] ?? 0) }} x {{ $line['product_name'] ?? 'Producto' }}
                                @if (!empty($line['presentation_name']))
                                    ({{ $line['presentation_name'] }})
                                @endif
                            </td>
                            <td class="num">{{ $money($line['line_total'] ?? 0) }}</td>
                        </tr>
                    @endforeach
                @endforeach
            </tbody>
        </table>
    @endif

    @if (!empty($summary['notes']))
        <h2>Notas</h2>
        <div>{{ $summary['notes'] }}</div>
    @endif

    <div class="footnote">Arqueo de turno · documento no fiscal · generado {{ now()->timezone('America/Bogota')->format('d/m/Y H:i') }}</div>
</body>
</html>
