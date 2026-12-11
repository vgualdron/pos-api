<?php

namespace App\Services;

use App\Models\RegisterSession;
use App\Models\Sale;
use App\Support\PosStation;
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
        $summary = $this->buildSummary($closed, true);
        $summary['closing_cash'] = round((float) $closed->closing_cash, 2);
        $summary['difference_cash'] = round((float) $closed->difference_cash, 2);
        $summary['notes'] = $closed->notes;
        $summary['closed_at'] = optional($closed->closed_at)->toIso8601String();

        $print = app(PrintJobService::class)->enqueueRegisterClose($closed, $summary);

        return [
            'session' => $closed,
            'summary' => $summary,
            'print_job' => $print['job'] ?? null,
            'print_warning' => $print['warning'] ?? null,
        ];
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

        $sales = Sale::with('payments')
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

        $opening = (float) $session->opening_cash;
        $expected = round($opening + $cash, 2);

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
            'expected_cash' => $expected,
        ];

        if ($detailed) {
            $payload['sales'] = $sales->map(function (Sale $sale) {
                $method = $sale->payment_method;
                if ($sale->payments && $sale->payments->count() > 0) {
                    $methods = $sale->payments->pluck('payment_method')->unique()->values()->all();
                    $method = count($methods) === 1 ? $methods[0] : 'mixto';
                }

                return [
                    'id' => $sale->id,
                    'document' => $sale->fe_number ?: ($sale->pos_number ?: ('#'.$sale->id)),
                    'total' => round((float) $sale->total, 2),
                    'tip_amount' => round((float) ($sale->tip_amount ?? 0), 2),
                    'payment_method' => $method,
                    'sold_at' => optional($sale->sold_at ?? $sale->created_at)->toIso8601String(),
                ];
            })->values()->all();
        }

        return $payload;
    }
}
