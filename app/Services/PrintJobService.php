<?php

namespace App\Services;

use App\Models\DiningTable;
use App\Models\Place;
use App\Models\PrintJob;
use App\Models\Sale;
use App\Models\TableOrder;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class PrintJobService
{
    public function enqueue(int $placeId, string $type, string $printerIp, array $payload, int $port = 9100): PrintJob
    {
        $ip = trim($printerIp);
        if ($ip === '') {
            throw new Exception('No hay IP de impresora configurada.');
        }

        return PrintJob::query()->create([
            'place_id' => $placeId,
            'type' => $type,
            'printer_ip' => $ip,
            'printer_port' => $port > 0 ? $port : 9100,
            'payload' => $payload,
            'status' => PrintJob::STATUS_PENDING,
        ]);
    }

    /**
     * Build and enqueue a prebill (precuenta) for the open order on a table.
     *
     * @return array{job: ?PrintJob, warning: ?string, table: DiningTable, order: ?TableOrder}
     */
    public function enqueuePrebillForTable(int $diningTableId): array
    {
        $table = DiningTable::with('diningZone')->findOrFail($diningTableId);
        $order = app(TableOrderService::class)->getOpenOrderForTable($diningTableId);

        if (! $order || $order->lines->isEmpty()) {
            throw new Exception('No hay productos en la comanda para imprimir precuenta.');
        }

        $printerIp = trim((string) ($table->diningZone?->prebill_printer_ip ?? ''));
        if ($printerIp === '') {
            return [
                'job' => null,
                'warning' => 'Mesa en Cuenta, pero la zona no tiene IP de impresora de precuenta.',
                'table' => $table->fresh('diningZone'),
                'order' => $order,
            ];
        }

        $payload = $this->buildPrebillPayload($table, $order);
        $job = $this->enqueue((int) $table->place_id, PrintJob::TYPE_PREBILL, $printerIp, $payload);

        return [
            'job' => $job,
            'warning' => null,
            'table' => $table->fresh('diningZone'),
            'order' => $order,
        ];
    }

    /**
     * Enqueue an invoice / sale ticket for the table zone invoice printer.
     *
     * @return array{job: ?PrintJob, warning: ?string}
     */
    public function enqueueInvoiceForSale(Sale $sale, ?DiningTable $table = null): array
    {
        $sale->loadMissing(['lines.product', 'lines.presentation', 'payments', 'customer', 'waiter']);
        if ($table) {
            $table->loadMissing('diningZone');
        }

        $printerIp = trim((string) ($table?->diningZone?->invoice_printer_ip ?? ''));
        if ($printerIp === '') {
            return [
                'job' => null,
                'warning' => 'Venta guardada, pero la zona no tiene IP de impresora de factura.',
            ];
        }

        $payload = $this->buildInvoicePayload($sale, $table);
        $job = $this->enqueue((int) $sale->place_id, PrintJob::TYPE_INVOICE, $printerIp, $payload);

        return [
            'job' => $job,
            'warning' => null,
        ];
    }

    public function enqueueKitchenBatches(int $placeId, array $batches, array $meta = []): Collection
    {
        $jobs = collect();
        foreach ($batches as $batch) {
            $ip = trim((string) ($batch['printer_ip'] ?? ''));
            if ($ip === '') {
                continue;
            }
            $jobs->push($this->enqueue($placeId, PrintJob::TYPE_KITCHEN, $ip, [
                'ticket_kind' => $meta['ticket_kind'] ?? ($batch['ticket_kind'] ?? 'COMANDA'),
                'station_name' => $batch['station_name'] ?? 'Cocina',
                'table_label' => $meta['table_label'] ?? null,
                'from_table_label' => $meta['from_table_label'] ?? null,
                'to_table_label' => $meta['to_table_label'] ?? null,
                'zone_name' => $meta['zone_name'] ?? null,
                'waiter_name' => $meta['waiter_name'] ?? null,
                'lines' => $batch['lines'] ?? [],
                'sent_at' => $meta['sent_at'] ?? Carbon::now()->toIso8601String(),
            ]));
        }

        return $jobs;
    }

    public function claimPending(int $placeId, int $limit = 10): Collection
    {
        $limit = max(1, min(50, $limit));

        return \Illuminate\Support\Facades\DB::transaction(function () use ($placeId, $limit) {
            $jobs = PrintJob::query()
                ->where('place_id', $placeId)
                ->where('status', PrintJob::STATUS_PENDING)
                ->orderBy('id')
                ->limit($limit)
                ->lockForUpdate()
                ->get();

            foreach ($jobs as $job) {
                $job->update([
                    'status' => PrintJob::STATUS_PRINTING,
                    'attempts' => ((int) $job->attempts) + 1,
                ]);
            }

            return $jobs->map->fresh();
        });
    }

    public function markPrinted(int $jobId, int $placeId): PrintJob
    {
        $job = PrintJob::query()
            ->where('place_id', $placeId)
            ->where('id', $jobId)
            ->firstOrFail();

        $job->update([
            'status' => PrintJob::STATUS_PRINTED,
            'printed_at' => Carbon::now(),
            'last_error' => null,
        ]);

        return $job->fresh();
    }

    public function markFailed(int $jobId, int $placeId, string $error): PrintJob
    {
        $job = PrintJob::query()
            ->where('place_id', $placeId)
            ->where('id', $jobId)
            ->firstOrFail();

        $job->update([
            'status' => PrintJob::STATUS_FAILED,
            'last_error' => Str::limit(trim($error), 1000, ''),
        ]);

        return $job->fresh();
    }

    /**
     * Delete finished print jobs older than N days (keeps pending/printing).
     */
    public function pruneOlderThanDays(int $days = 7): int
    {
        $days = max(1, $days);
        $cutoff = Carbon::now()->subDays($days);

        return PrintJob::query()
            ->whereIn('status', [PrintJob::STATUS_PRINTED, PrintJob::STATUS_FAILED])
            ->where('created_at', '<', $cutoff)
            ->delete();
    }

    public function ensurePlaceToken(Place $place, bool $rotate = false): string
    {
        if (! $rotate && ! empty($place->print_agent_token)) {
            return (string) $place->print_agent_token;
        }

        $token = Str::random(48);
        $place->forceFill(['print_agent_token' => $token])->save();

        return $token;
    }

    public function findPlaceByAgentToken(string $token): ?Place
    {
        $token = trim($token);
        if ($token === '') {
            return null;
        }

        return Place::query()->where('print_agent_token', $token)->first();
    }

    protected function buildPrebillPayload(DiningTable $table, TableOrder $order): array
    {
        $lines = $order->lines->map(fn ($line) => [
            'qty' => (float) $line->qty,
            'product_name' => HalfAndHalfService::displayName(
                $line->half_mode,
                $line->half_a_name,
                $line->half_b_name,
                $line->product_name
            ),
            'presentation_name' => HalfAndHalfService::isHalfHalf($line->half_mode)
                ? null
                : $line->presentation_name,
            'unit_price' => (float) $line->unit_price,
            'line_total' => (float) $line->line_total,
            'half_mode' => $line->half_mode ?: HalfAndHalfService::MODE_WHOLE,
            'half_a_name' => $line->half_a_name,
            'half_b_name' => $line->half_b_name,
        ])->values()->all();

        $tableLabel = trim((string) ($table->name ?: $table->code ?: 'Mesa'));
        $includeTip = $table->diningZone?->prebill_include_tip !== false;
        $total = (float) $order->total;
        $tipSuggestions = [];
        if ($includeTip && $total > 0) {
            foreach ([10] as $percent) {
                $tipSuggestions[] = [
                    'percent' => $percent,
                    'amount' => round($total * ($percent / 100), 0),
                    'total_with_tip' => round($total * (1 + ($percent / 100)), 0),
                ];
            }
        }

        $brand = app(EscPosLogoService::class)->brandForPlaceId((int) $table->place_id);

        return array_merge($brand, [
            'title' => 'PRECUENTA',
            'table_label' => $tableLabel,
            'zone_name' => $table->diningZone?->name,
            'waiter_name' => $order->waiter?->name,
            'opened_at' => optional($order->opened_at)->toIso8601String(),
            'printed_at' => Carbon::now()->toIso8601String(),
            'lines' => $lines,
            'subtotal' => (float) $order->subtotal,
            'discount_amount' => (float) ($order->discount_amount ?? 0),
            'tax_total' => (float) $order->tax_total,
            'total' => $total,
            'include_tip' => $includeTip,
            'tip_suggestions' => $tipSuggestions,
            'footnote' => 'Documento no fiscal. Solicite factura al pagar.',
        ]);
    }

    protected function buildInvoicePayload(Sale $sale, ?DiningTable $table = null): array
    {
        $lines = $sale->lines->map(fn ($line) => [
            'qty' => (float) $line->qty,
            'product_name' => HalfAndHalfService::displayName(
                $line->half_mode,
                $line->half_a_name,
                $line->half_b_name,
                $line->product?->name
            ),
            'presentation_name' => HalfAndHalfService::isHalfHalf($line->half_mode)
                ? null
                : $line->presentation?->name,
            'unit_price' => (float) $line->unit_price,
            'line_total' => (float) ($line->line_total ?? 0),
            'notes' => null,
            'half_mode' => $line->half_mode ?: HalfAndHalfService::MODE_WHOLE,
            'half_a_name' => $line->half_a_name,
            'half_b_name' => $line->half_b_name,
        ])->values()->all();

        $payments = $sale->payments->map(fn ($payment) => [
            'payment_method' => (string) $payment->payment_method,
            'amount' => (float) $payment->amount,
        ])->values()->all();

        $docType = (string) ($sale->document_type ?? 'pos_ticket');
        $title = $docType === Sale::DOCUMENT_ELECTRONIC_INVOICE ? 'FACTURA' : 'TICKET';
        $tableLabel = $table
            ? trim((string) ($table->name ?: $table->code ?: 'Mesa'))
            : null;

        $customer = $sale->customer;
        $customerName = $customer
            ? trim((string) ($customer->display_name ?: $customer->legal_name ?: ''))
            : '';
        $customerDoc = '';
        if ($customer) {
            $customerDoc = trim((string) ($customer->document_number ?: ''));
            $dv = trim((string) ($customer->verification_digit ?? ''));
            if ($customerDoc !== '' && $dv !== '') {
                $customerDoc .= '-'.$dv;
            }
        }
        $brand = app(EscPosLogoService::class)->brandForPlaceId((int) $sale->place_id);

        return array_merge($brand, [
            'title' => $title,
            'document_type' => $docType,
            'sale_id' => $sale->id,
            'document_number' => $sale->fe_number
                ?: ($sale->pos_number ?: ('#'.$sale->id)),
            'table_label' => $tableLabel,
            'zone_name' => $table?->diningZone?->name,
            'waiter_name' => $sale->waiter?->name,
            'customer_name' => $customerName !== '' ? $customerName : null,
            'customer_document' => $customerDoc !== '' ? $customerDoc : null,
            'printed_at' => Carbon::now()->toIso8601String(),
            'sold_at' => optional($sale->sold_at ?? $sale->created_at)->toIso8601String(),
            'lines' => $lines,
            'subtotal' => (float) $sale->subtotal,
            'discount_amount' => (float) ($sale->discount_amount ?? 0),
            'tax_total' => (float) $sale->tax_total,
            'include_tip' => $table?->diningZone?->invoice_include_tip !== false,
            'tip_amount' => ($table?->diningZone?->invoice_include_tip === false)
                ? 0.0
                : (float) ($sale->tip_amount ?? 0),
            'total' => (float) $sale->total,
            'payments' => $payments,
            'footnote' => $docType === Sale::DOCUMENT_ELECTRONIC_INVOICE
                ? 'Factura electrónica'
                : 'Documento equivalente POS',
        ]);
    }
}
