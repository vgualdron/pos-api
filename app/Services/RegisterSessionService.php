<?php

namespace App\Services;

use App\Models\RegisterSession;
use App\Models\RegisterSessionExpense;
use App\Models\Sale;
use App\Models\User;
use App\Support\PlaceScope;
use App\Support\PosStation;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\DB;

class RegisterSessionService
{
    /**
     * @return array{session: RegisterSession, summary: array, print_job: mixed, print_warning: ?string}
     */
    public function closeWithTicket($user, array $data): array
    {
        $closed = $this->close($user, $data);
        $closed->loadMissing(['station', 'user', 'place']);
        $summary = $this->detailedSummaryForSession($closed);

        $print = app(PrintJobService::class)->enqueueRegisterClose($closed, $summary);

        return [
            'session' => $closed,
            'summary' => $summary,
            'print_job' => $print['job'] ?? null,
            'print_warning' => $print['warning'] ?? null,
        ];
    }

    /**
     * @return array{session: RegisterSession, summary: array, print_job: mixed, print_warning: ?string}
     */
    public function reprintTicket(User $user, int $sessionId): array
    {
        $session = $this->findScoped($user, $sessionId);
        $summary = $this->detailedSummaryForSession($session);
        $print = app(PrintJobService::class)->enqueueRegisterClose($session, $summary);

        return [
            'session' => $session,
            'summary' => $summary,
            'print_job' => $print['job'] ?? null,
            'print_warning' => $print['warning'] ?? null,
        ];
    }

    public function downloadPdf(User $user, int $sessionId)
    {
        $session = $this->findScoped($user, $sessionId);
        $summary = $this->detailedSummaryForSession($session);
        $session->loadMissing(['place.company']);

        $pdf = Pdf::loadView('pdf.register_close', [
            'session' => $session,
            'summary' => $summary,
            'place' => $session->place,
            'company' => $session->place?->company,
        ])->setPaper('letter');

        $day = ($session->closed_at ?: $session->opened_at ?: Carbon::now())
            ->timezone('America/Bogota')
            ->format('Y-m-d');
        $fileName = 'cierre-caja-'.$day.'-turno-'.$session->id.'.pdf';

        return $pdf->download($fileName);
    }

    public function findScoped(User $user, int $sessionId): RegisterSession
    {
        $session = RegisterSession::with(['station', 'user', 'place'])->find($sessionId);
        if (! $session) {
            throw new Exception('Sesión de caja no encontrada.');
        }

        PlaceScope::assert(
            $user,
            (int) $session->place_id,
            'register-sessions.allPlaces',
            'sales.allPlaces'
        );

        return $session;
    }

    public function detailedSummaryForSession(RegisterSession $session): array
    {
        $session->loadMissing(['station', 'user', 'place']);
        $summary = $this->buildSummary($session, true);
        $summary['notes'] = $session->notes;
        $summary['closed_at'] = optional($session->closed_at)->toIso8601String();
        $summary['title'] = $session->status === RegisterSession::STATUS_CLOSED
            ? 'CIERRE DE CAJA'
            : 'ARQUEO DE CAJA';

        if ($session->status === RegisterSession::STATUS_CLOSED) {
            $summary['closing_cash'] = round((float) ($session->closing_cash ?? 0), 2);
            $summary['difference_cash'] = round((float) ($session->difference_cash ?? 0), 2);
            $summary['expected_cash'] = round((float) ($session->expected_cash ?? $summary['expected_cash']), 2);
        }

        return $summary;
    }

    public function historyForPlace(int $placeId, ?string $dateFrom = null, ?string $dateTo = null)
    {
        $from = $dateFrom
            ? Carbon::parse($dateFrom)->startOfDay()
            : Carbon::today()->startOfDay();
        $to = $dateTo
            ? Carbon::parse($dateTo)->endOfDay()
            : ($dateFrom
                ? Carbon::parse($dateFrom)->endOfDay()
                : Carbon::today()->endOfDay());

        if ($to->lt($from)) {
            [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
        }

        return RegisterSession::with(['station', 'user'])
            ->where('place_id', $placeId)
            ->where(function ($query) use ($from, $to) {
                $query->whereBetween('opened_at', [$from, $to])
                    ->orWhereBetween('closed_at', [$from, $to]);
            })
            ->orderByDesc('opened_at')
            ->orderByDesc('id')
            ->limit(500)
            ->get();
    }

    public function current($user, ?int $stationId = null): ?RegisterSession
    {
        $station = PosStation::tryResolve($user, $stationId);
        if (!$station) {
            return null;
        }

        return RegisterSession::where('station_id', $station->id)
            ->where('status', RegisterSession::STATUS_OPEN)
            ->latest('id')
            ->first();
    }

    public function summary($user, ?int $stationId = null): array
    {
        $session = $this->current($user, $stationId);
        if (!$session) {
            throw new Exception('No hay una caja abierta.');
        }

        return $this->buildSummary($session);
    }

    public function open($user, array $data): RegisterSession
    {
        $stationId = isset($data['station_id']) ? (int) $data['station_id'] : null;
        $station = PosStation::resolve($user, $stationId);
        $existing = $this->current($user, $station->id);
        if ($existing) {
            return $existing;
        }

        return RegisterSession::create([
            'place_id' => $station->place_id,
            'station_id' => $station->id,
            'user_id' => $user->id,
            'opened_at' => Carbon::now(),
            'opening_cash' => (float) ($data['opening_cash'] ?? 0),
            'status' => RegisterSession::STATUS_OPEN,
        ]);
    }

    public function close($user, array $data): RegisterSession
    {
        return DB::transaction(function () use ($user, $data) {
            $stationId = isset($data['station_id']) ? (int) $data['station_id'] : null;
            $open = $this->current($user, $stationId);
            if (!$open) {
                throw new Exception('No hay una caja abierta.');
            }

            if (!array_key_exists('closing_cash', $data) || $data['closing_cash'] === null || $data['closing_cash'] === '') {
                throw new Exception('Indique el efectivo contado al cerrar la caja.');
            }

            $closingCash = (float) $data['closing_cash'];
            if ($closingCash < 0) {
                throw new Exception('El efectivo contado no puede ser negativo.');
            }

            $summary = $this->buildSummary($open);
            $expected = $summary['expected_cash'];
            $difference = round($closingCash - $expected, 2);

            $open->update([
                'closed_at' => Carbon::now(),
                'closing_cash' => round($closingCash, 2),
                'expected_cash' => $expected,
                'cash_sales_total' => $summary['cash_sales_total'],
                'card_sales_total' => $summary['card_sales_total'],
                'transfer_sales_total' => $summary['transfer_sales_total'],
                'sales_count' => $summary['sales_count'],
                'tips_total' => $summary['tips_total'],
                'expenses_total' => $summary['expenses_total'],
                'difference_cash' => $difference,
                'notes' => isset($data['notes']) ? trim((string) $data['notes']) : null,
                'status' => RegisterSession::STATUS_CLOSED,
            ]);

            return $open->fresh(['station', 'user', 'place']);
        });
    }

    protected function buildSummary(RegisterSession $session, bool $detailed = false): array
    {
        $session->loadMissing(['station', 'user']);

        $sales = Sale::with(['payments', 'lines.product.category', 'lines.presentation'])
            ->where('register_session_id', $session->id)
            ->whereIn('status', [Sale::STATUS_COMPLETED, Sale::STATUS_PARTIALLY_RETURNED])
            ->orderBy('id')
            ->get();

        $cash = 0.0;
        $card = 0.0;
        $transfer = 0.0;
        $discountTotal = 0.0;
        $taxTotal = 0.0;
        $salesGross = 0.0;

        foreach ($sales as $sale) {
            $discountTotal += (float) ($sale->discount_amount ?? 0);
            $taxTotal += (float) ($sale->tax_total ?? 0);
            $salesGross += (float) ($sale->total ?? 0);

            $payments = $sale->payments;
            if ($payments && $payments->count() > 0) {
                foreach ($payments as $payment) {
                    $amount = (float) $payment->amount;
                    if ($payment->payment_method === Sale::PAYMENT_CARD) {
                        $card += $amount;
                    } elseif ($payment->payment_method === Sale::PAYMENT_TRANSFER) {
                        $transfer += $amount;
                    } else {
                        $cash += $amount;
                    }
                }
                continue;
            }

            // Legacy fallback before sale_payments backfill.
            $total = (float) $sale->total;
            if ($sale->payment_method === Sale::PAYMENT_CARD) {
                $card += $total;
            } elseif ($sale->payment_method === Sale::PAYMENT_TRANSFER) {
                $transfer += $total;
            } else {
                $cash += $total;
            }
        }

        // Subtract refunds recorded in this register session (partial returns).
        $refundPayments = \App\Models\SaleReturnPayment::query()
            ->whereHas('saleReturn', function ($query) use ($session) {
                $query->where('register_session_id', $session->id);
            })
            ->get();

        $refundsTotal = 0.0;
        foreach ($refundPayments as $payment) {
            $amount = (float) $payment->amount;
            $refundsTotal += $amount;
            if ($payment->payment_method === Sale::PAYMENT_CARD) {
                $card -= $amount;
            } elseif ($payment->payment_method === Sale::PAYMENT_TRANSFER) {
                $transfer -= $amount;
            } else {
                $cash -= $amount;
            }
        }

        $cancelledCount = Sale::query()
            ->where('register_session_id', $session->id)
            ->where('status', Sale::STATUS_CANCELLED)
            ->count();

        $tipsTotal = round((float) $sales->sum(fn (Sale $sale) => (float) ($sale->tip_amount ?? 0)), 2);

        $expenseRows = RegisterSessionExpense::query()
            ->with('user')
            ->where('register_session_id', $session->id)
            ->orderBy('spent_at')
            ->orderBy('id')
            ->get();
        $expensesTotal = round((float) $expenseRows->sum('amount'), 2);

        $opening = (float) $session->opening_cash;
        // Efectivo en caja = base + ventas efectivo − gastos (salidas de efectivo).
        $expected = round($opening + $cash - $expensesTotal, 2);

        $payload = [
            'session' => $session,
            'session_id' => $session->id,
            'station_name' => $session->station?->name,
            'cashier_name' => $session->user?->name,
            'opened_at' => optional($session->opened_at)->toIso8601String(),
            'opening_cash' => round($opening, 2),
            'cash_sales_total' => round($cash, 2),
            'card_sales_total' => round($card, 2),
            'transfer_sales_total' => round($transfer, 2),
            'sales_count' => $sales->count(),
            'sales_total' => round($cash + $card + $transfer, 2),
            'sales_gross_total' => round($salesGross, 2),
            'discount_total' => round($discountTotal, 2),
            'tax_total' => round($taxTotal, 2),
            'refunds_total' => round($refundsTotal, 2),
            'cancelled_count' => $cancelledCount,
            'tips_total' => $tipsTotal,
            'expenses_total' => $expensesTotal,
            'expected_cash' => $expected,
        ];

        if ($detailed) {
            $productsMap = [];

            $payload['sales'] = $sales->map(function (Sale $sale) use (&$productsMap) {
                $method = $sale->payment_method;
                if ($sale->payments && $sale->payments->count() > 0) {
                    $methods = $sale->payments->pluck('payment_method')->unique()->values()->all();
                    $method = count($methods) === 1 ? $methods[0] : 'mixto';
                }

                $lines = $sale->lines->map(function ($line) use (&$productsMap) {
                    $qtyOrdered = (float) ($line->qty ?? 0);
                    $qtySold = max(0, $qtyOrdered - (float) ($line->qty_returned ?? 0));
                    if ($qtySold <= 0) {
                        return null;
                    }

                    $name = HalfAndHalfService::displayName(
                        $line->half_mode,
                        $line->half_a_name,
                        $line->half_b_name,
                        $line->product?->name
                    );
                    $presentation = HalfAndHalfService::isHalfHalf($line->half_mode)
                        ? null
                        : ($line->presentation?->name ?: null);
                    $ratio = $qtyOrdered > 0 ? ($qtySold / $qtyOrdered) : 0;
                    $lineTotal = round((float) ($line->line_total ?? 0) * $ratio, 2);

                    $category = $line->product?->category;
                    $categoryId = (int) ($category?->id ?? $line->product?->product_category_id ?? 0);
                    $categoryName = trim((string) ($category?->name ?? '')) ?: 'Sin categoría';
                    $categorySort = (int) ($category?->sort_order ?? 9999);

                    $key = implode('|', [
                        (string) $categoryId,
                        (string) ($line->product_id ?? 0),
                        (string) ($line->product_presentation_id ?? 0),
                        (string) ($line->half_mode ?? ''),
                        $name,
                        (string) ($presentation ?? ''),
                    ]);
                    if (! isset($productsMap[$key])) {
                        $productsMap[$key] = [
                            'category_id' => $categoryId,
                            'category_name' => $categoryName,
                            'category_sort' => $categorySort,
                            'product_name' => $name,
                            'presentation_name' => $presentation,
                            'qty' => 0.0,
                            'total' => 0.0,
                        ];
                    }
                    $productsMap[$key]['qty'] = round($productsMap[$key]['qty'] + $qtySold, 4);
                    $productsMap[$key]['total'] = round($productsMap[$key]['total'] + $lineTotal, 2);

                    return [
                        'qty' => round($qtySold, 4),
                        'product_name' => $name,
                        'presentation_name' => $presentation,
                        'line_total' => $lineTotal,
                        'category_id' => $categoryId,
                        'category_name' => $categoryName,
                    ];
                })->filter()->values()->all();

                return [
                    'id' => $sale->id,
                    'document' => $sale->fe_number ?: ($sale->pos_number ?: ('#'.$sale->id)),
                    'total' => round((float) $sale->total, 2),
                    'tip_amount' => round((float) ($sale->tip_amount ?? 0), 2),
                    'payment_method' => $method,
                    'sold_at' => optional($sale->sold_at ?? $sale->created_at)->toIso8601String(),
                    'lines' => $lines,
                ];
            })->values()->all();

            $payload['products'] = collect($productsMap)
                ->sortBy(fn ($row) => mb_strtolower((string) ($row['product_name'] ?? '')))
                ->values()
                ->map(fn ($row) => [
                    'category_id' => (int) ($row['category_id'] ?? 0),
                    'category_name' => $row['category_name'] ?? 'Sin categoría',
                    'product_name' => $row['product_name'],
                    'presentation_name' => $row['presentation_name'],
                    'qty' => round((float) $row['qty'], 4),
                    'total' => round((float) $row['total'], 2),
                ])
                ->all();

            $payload['categories'] = collect($productsMap)
                ->groupBy(fn ($row) => (string) ($row['category_id'] ?? 0).'|'.($row['category_name'] ?? 'Sin categoría'))
                ->map(function ($rows) {
                    $first = $rows->first();
                    $products = $rows
                        ->sortBy(fn ($row) => mb_strtolower((string) ($row['product_name'] ?? '')))
                        ->values()
                        ->map(fn ($row) => [
                            'product_name' => $row['product_name'],
                            'presentation_name' => $row['presentation_name'],
                            'qty' => round((float) $row['qty'], 4),
                            'total' => round((float) $row['total'], 2),
                        ])
                        ->all();

                    return [
                        'category_id' => (int) ($first['category_id'] ?? 0),
                        'category_name' => $first['category_name'] ?? 'Sin categoría',
                        'category_sort' => (int) ($first['category_sort'] ?? 9999),
                        'total' => round((float) $rows->sum('total'), 2),
                        'qty' => round((float) $rows->sum('qty'), 4),
                        'products' => $products,
                    ];
                })
                ->sortBy(fn ($row) => sprintf(
                    '%05d-%s',
                    (int) ($row['category_sort'] ?? 9999),
                    mb_strtolower((string) ($row['category_name'] ?? ''))
                ))
                ->values()
                ->all();

            $payload['expenses'] = $expenseRows->map(fn (RegisterSessionExpense $expense) => [
                'id' => $expense->id,
                'amount' => round((float) $expense->amount, 2),
                'concept' => $expense->concept,
                'spent_at' => optional($expense->spent_at)->toIso8601String(),
                'user_name' => $expense->user?->name,
            ])->values()->all();
        }

        return $payload;
    }

    public function listExpenses(User $user, ?int $stationId = null)
    {
        $session = $this->current($user, $stationId);
        if (! $session) {
            throw new Exception('No hay una caja abierta.');
        }

        return RegisterSessionExpense::with('user')
            ->where('register_session_id', $session->id)
            ->orderByDesc('spent_at')
            ->orderByDesc('id')
            ->get();
    }

    public function addExpense(User $user, array $data): RegisterSessionExpense
    {
        $stationId = isset($data['station_id']) ? (int) $data['station_id'] : null;
        $session = $this->current($user, $stationId);
        if (! $session) {
            throw new Exception('No hay una caja abierta.');
        }
        if ($session->status !== RegisterSession::STATUS_OPEN) {
            throw new Exception('Solo se pueden registrar gastos en un turno abierto.');
        }

        $amount = (float) ($data['amount'] ?? 0);
        if ($amount <= 0) {
            throw new Exception('El valor del gasto debe ser mayor a cero.');
        }

        $concept = trim((string) ($data['concept'] ?? ''));
        if ($concept === '') {
            throw new Exception('Indique el concepto del gasto.');
        }
        if (mb_strlen($concept) > 255) {
            throw new Exception('El concepto del gasto es demasiado largo.');
        }

        return DB::transaction(function () use ($user, $session, $amount, $concept) {
            $expense = RegisterSessionExpense::create([
                'register_session_id' => $session->id,
                'place_id' => $session->place_id,
                'station_id' => $session->station_id,
                'user_id' => $user->id,
                'amount' => round($amount, 2),
                'concept' => $concept,
                'spent_at' => Carbon::now(),
            ]);

            $session->update([
                'expenses_total' => round((float) RegisterSessionExpense::query()
                    ->where('register_session_id', $session->id)
                    ->sum('amount'), 2),
            ]);

            return $expense->fresh('user');
        });
    }

    public function deleteExpense(User $user, int $expenseId, ?int $stationId = null): void
    {
        $session = $this->current($user, $stationId);
        if (! $session) {
            throw new Exception('No hay una caja abierta.');
        }

        $expense = RegisterSessionExpense::query()->find($expenseId);
        if (! $expense || (int) $expense->register_session_id !== (int) $session->id) {
            throw new Exception('Gasto no encontrado en el turno actual.');
        }

        DB::transaction(function () use ($expense, $session) {
            $expense->delete();
            $session->update([
                'expenses_total' => round((float) RegisterSessionExpense::query()
                    ->where('register_session_id', $session->id)
                    ->sum('amount'), 2),
            ]);
        });
    }
}
