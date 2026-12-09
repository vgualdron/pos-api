<?php

namespace App\Services;

use App\Models\DiningTable;
use App\Models\ProductPresentation;
use App\Models\Sale;
use App\Models\Station;
use App\Models\TableOrder;
use App\Models\TableOrderLine;
use App\Support\PosStation;
use App\Support\SalePricing;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TableOrderService
{
    public function catalogForPlace(int $placeId)
    {
        return app(ProductService::class)->catalog($placeId);
    }

    public function openOrderForTable(int $diningTableId, ?int $userId = null, ?int $waiterId = null): TableOrder
    {
        $table = DiningTable::with('diningZone')->findOrFail($diningTableId);

        $order = TableOrder::query()
            ->where('dining_table_id', $table->id)
            ->where('status', TableOrder::STATUS_OPEN)
            ->with(['lines', 'waiter'])
            ->first();

        if ($order) {
            $updates = [];
            if ($userId) {
                $updates['user_id'] = $userId;
            }
            if ($waiterId) {
                $updates['waiter_id'] = $waiterId;
            }
            if ($updates) {
                $order->update($updates);
            }

            return $order->fresh(['lines', 'waiter']);
        }

        return TableOrder::create([
            'place_id' => $table->place_id,
            'dining_table_id' => $table->id,
            'user_id' => $userId,
            'waiter_id' => $waiterId,
            'status' => TableOrder::STATUS_OPEN,
            'opened_at' => Carbon::now(),
            'subtotal' => 0,
            'discount_amount' => 0,
            'discount_percent' => null,
            'tax_base' => 0,
            'tax_total' => 0,
            'total' => 0,
        ])->fresh(['lines', 'waiter']);
    }

    public function getOpenOrderForTable(int $diningTableId): ?TableOrder
    {
        return TableOrder::query()
            ->where('dining_table_id', $diningTableId)
            ->where('status', TableOrder::STATUS_OPEN)
            ->with(['lines.kitchenStation'])
            ->first();
    }

    public function addLine(int $diningTableId, array $data, ?int $userId = null, ?int $waiterId = null): TableOrder
    {
        return DB::transaction(function () use ($diningTableId, $data, $userId, $waiterId) {
            $table = DiningTable::findOrFail($diningTableId);
            $order = $this->openOrderForTable($diningTableId, $userId, $waiterId);

            $presentationId = (int) ($data['product_presentation_id'] ?? 0);
            $presentation = ProductPresentation::with(['product.category.kitchenStation', 'tax'])->find($presentationId);
            if (!$presentation || (int) $presentation->product?->place_id !== (int) $table->place_id) {
                throw new Exception('La presentación no pertenece a esta sede.');
            }
            if (($presentation->status ?? 'activo') !== 'activo') {
                throw new Exception('La presentación no está activa.');
            }
            if (($presentation->product?->status ?? 'activo') !== 'activo') {
                throw new Exception('El producto no está activo.');
            }

            $qty = round((float) ($data['qty'] ?? 0), 4);
            if ($qty <= 0) {
                throw new Exception('La cantidad debe ser mayor a 0.');
            }

            $half = app(HalfAndHalfService::class)->resolve($presentation, $data);

            $tax = $presentation->tax ?: SalePricing::defaultTax();
            $unitPrice = array_key_exists('unit_price', $data) && $data['unit_price'] !== null && $data['unit_price'] !== ''
                ? round((float) $data['unit_price'], 2)
                : (float) $half['unit_price'];

            if ($unitPrice < 0) {
                throw new Exception('El precio no puede ser negativo.');
            }

            $notes = trim((string) ($data['notes'] ?? ''));
            if (mb_strlen($notes) > 500) {
                throw new Exception('La observación no puede superar 500 caracteres.');
            }

            $factor = max(0.0001, (float) ($presentation->factor ?: 1));
            $maxSort = (int) $order->lines()->max('sort_order');

            $kitchenStationId = $presentation->product?->category?->kitchen_station_id
                ? (int) $presentation->product->category->kitchen_station_id
                : null;

            TableOrderLine::create([
                'table_order_id' => $order->id,
                'product_id' => $presentation->product_id,
                'product_presentation_id' => $presentation->id,
                'kitchen_station_id' => $kitchenStationId,
                'product_name' => $half['product_name'],
                'presentation_name' => $presentation->name,
                'qty' => $qty,
                'factor' => $factor,
                'qty_base' => round($qty * $factor, 4),
                'unit_price' => $unitPrice,
                'tax_id' => $tax->id,
                'tax_rate' => (float) $tax->rate,
                'tax_name' => $tax->short_name ?: $tax->name,
                'tax_code' => $tax->code,
                'discount_amount' => 0,
                'line_base' => 0,
                'tax_amount' => 0,
                'line_total' => 0,
                'notes' => $notes !== '' ? $notes : null,
                'half_mode' => $half['half_mode'],
                'half_a_product_id' => $half['half_a_product_id'],
                'half_b_product_id' => $half['half_b_product_id'],
                'half_a_name' => $half['half_a_name'],
                'half_b_name' => $half['half_b_name'],
                'half_a_unit_price' => $half['half_a_unit_price'],
                'half_b_unit_price' => $half['half_b_unit_price'],
                'sort_order' => $maxSort + 1,
            ]);

            $this->recomputeTotals($order->fresh('lines'));
            $this->syncTableServiceState($table, $userId, false, $waiterId);

            return $order->fresh(['lines.kitchenStation', 'diningTable.diningZone', 'waiter']);
        });
    }

    /**
     * Send pending lines to kitchen, or resend already-sent lines (reprint) without duplicating the order.
     *
     * @return array{order: TableOrder, batches: array<int, array<string, mixed>>, invoice_printer_ip: ?string, mode: string}
     */
    public function sendPending(
        int $diningTableId,
        ?int $userId = null,
        ?int $waiterId = null,
        bool $resend = false
    ): array {
        return DB::transaction(function () use ($diningTableId, $userId, $waiterId, $resend) {
            $table = DiningTable::with('diningZone')->findOrFail($diningTableId);
            $order = $this->getOpenOrderForTable($diningTableId);
            if (! $order) {
                throw new Exception('No hay comanda abierta en esta mesa.');
            }

            $pending = $order->lines()->whereNull('sent_at')->orderBy('sort_order')->orderBy('id')->get();
            $hadPreviousSend = $order->last_sent_at !== null;
            $mode = 'send';
            $ticketKind = 'COMANDA';
            $linesToPrint = $pending;

            if ($pending->isNotEmpty()) {
                $ticketKind = $hadPreviousSend ? 'AGREGADO' : 'COMANDA';
                $batchId = (string) Str::uuid();
                $now = Carbon::now();
                foreach ($pending as $line) {
                    $line->update([
                        'sent_at' => $now,
                        'send_batch_id' => $batchId,
                    ]);
                }
                $orderUpdates = [
                    'last_sent_at' => $now,
                    'user_id' => $userId ?: $order->user_id,
                ];
                if ($waiterId) {
                    $orderUpdates['waiter_id'] = $waiterId;
                }
                $order->update($orderUpdates);
                $this->syncTableServiceState($table, $userId, true, $waiterId);
                $sendBatchId = $batchId;
                $sentAt = $now;
            } elseif ($resend) {
                $linesToPrint = $order->lines()->whereNotNull('sent_at')->orderBy('sort_order')->orderBy('id')->get();
                if ($linesToPrint->isEmpty()) {
                    throw new Exception('No hay productos enviados para volver a imprimir.');
                }
                $mode = 'resend';
                $ticketKind = 'REENVIO';
                $sentAt = Carbon::now();
                $sendBatchId = (string) Str::uuid();
                $orderUpdates = ['last_sent_at' => $sentAt];
                if ($userId) {
                    $orderUpdates['user_id'] = $userId;
                }
                if ($waiterId) {
                    $orderUpdates['waiter_id'] = $waiterId;
                }
                $order->update($orderUpdates);
            } else {
                throw new Exception('No hay productos pendientes por enviar.');
            }

            $stationIds = $linesToPrint->pluck('kitchen_station_id')->filter()->unique()->values();
            $stations = Station::query()->whereIn('id', $stationIds)->get()->keyBy('id');

            $batches = [];
            $grouped = $linesToPrint->groupBy(fn ($line) => $line->kitchen_station_id ?: 'none');
            foreach ($grouped as $key => $lines) {
                $station = $key === 'none' ? null : $stations->get((int) $key);
                $batches[] = [
                    'station_id' => $station?->id,
                    'station_name' => $station?->name ?: 'Sin estación',
                    'printer_ip' => $station?->printer_ip,
                    'ticket_kind' => $ticketKind,
                    'lines' => $lines->values()->map(fn ($line) => $this->kitchenLinePayload(
                        $line,
                        $ticketKind === 'AGREGADO' ? 'AGREGAR' : ($ticketKind === 'REENVIO' ? 'REENVIO' : 'PEDIDO')
                    ))->all(),
                ];
            }

            $fresh = $order->fresh(['lines.kitchenStation', 'diningTable.diningZone', 'waiter']);
            $tableLabel = trim((string) ($table->name ?: $table->code ?: 'Mesa'));
            $printJobs = app(PrintJobService::class)->enqueueKitchenBatches(
                (int) $table->place_id,
                $batches,
                [
                    'ticket_kind' => $ticketKind,
                    'table_label' => $tableLabel,
                    'zone_name' => $table->diningZone?->name,
                    'waiter_name' => $fresh->waiter?->name,
                    'sent_at' => $sentAt->toIso8601String(),
                ]
            );

            return [
                'order' => $fresh,
                'batches' => $batches,
                'send_batch_id' => $sendBatchId,
                'invoice_printer_ip' => $table->diningZone?->invoice_printer_ip,
                'prebill_printer_ip' => $table->diningZone?->prebill_printer_ip,
                'print_jobs' => $printJobs->values(),
                'mode' => $mode,
                'ticket_kind' => $ticketKind,
            ];
        });
    }

    public function updateLine(int $lineId, array $data, ?int $userId = null, ?int $waiterId = null): TableOrder
    {
        return DB::transaction(function () use ($lineId, $data, $userId, $waiterId) {
            $line = TableOrderLine::with('order')->findOrFail($lineId);
            $order = $line->order;
            if (!$order || !$order->isOpen()) {
                throw new Exception('La comanda no está abierta.');
            }

            $wasSent = $line->sent_at !== null;
            $oldQty = (float) $line->qty;
            $qtyChanged = false;

            if (array_key_exists('qty', $data)) {
                $qty = round((float) $data['qty'], 4);
                if ($qty <= 0) {
                    throw new Exception('La cantidad debe ser mayor a 0.');
                }
                $qtyChanged = abs($qty - $oldQty) > 0.0001;
                $line->qty = $qty;
                $line->qty_base = round($qty * (float) $line->factor, 4);
            }

            if (array_key_exists('notes', $data)) {
                $notes = trim((string) ($data['notes'] ?? ''));
                if (mb_strlen($notes) > 500) {
                    throw new Exception('La observación no puede superar 500 caracteres.');
                }
                $line->notes = $notes !== '' ? $notes : null;
            }

            $line->save();
            $updates = [];
            if ($userId) {
                $updates['user_id'] = $userId;
            }
            if ($waiterId) {
                $updates['waiter_id'] = $waiterId;
            }
            if ($updates) {
                $order->update($updates);
            }

            $this->recomputeTotals($order->fresh('lines'));
            $fresh = $order->fresh(['lines.kitchenStation', 'diningTable.diningZone', 'waiter']);

            if ($wasSent && $qtyChanged) {
                $line->loadMissing('kitchenStation');
                $table = DiningTable::with('diningZone')->find($order->dining_table_id);
                $tableLabel = trim((string) ($table?->name ?: $table?->code ?: 'Mesa'));
                $station = $line->kitchenStation;
                $batches = [[
                    'station_id' => $station?->id,
                    'station_name' => $station?->name ?: 'Sin estación',
                    'printer_ip' => $station?->printer_ip,
                    'ticket_kind' => 'CAMBIO',
                    'lines' => [[
                        ...$this->kitchenLinePayload($line, 'CAMBIO'),
                        'notes' => trim('Antes: '.$oldQty.' → Ahora: '.(float) $line->qty.($line->notes ? ' · '.$line->notes : '')),
                    ]],
                ]];
                app(PrintJobService::class)->enqueueKitchenBatches((int) $order->place_id, $batches, [
                    'ticket_kind' => 'CAMBIO',
                    'table_label' => $tableLabel,
                    'zone_name' => $table?->diningZone?->name,
                    'waiter_name' => $fresh->waiter?->name,
                    'sent_at' => Carbon::now()->toIso8601String(),
                ]);
            }

            return $fresh;
        });
    }

    public function removeLine(int $lineId, ?int $userId = null, ?int $waiterId = null): TableOrder
    {
        return DB::transaction(function () use ($lineId, $userId, $waiterId) {
            $line = TableOrderLine::with(['order', 'kitchenStation'])->findOrFail($lineId);
            $order = $line->order;
            if (!$order || !$order->isOpen()) {
                throw new Exception('La comanda no está abierta.');
            }

            $wasSent = $line->sent_at !== null;
            $snapshot = $this->kitchenLinePayload($line, 'QUITAR');
            $station = $line->kitchenStation;
            $placeId = (int) $order->place_id;

            $line->delete();
            $updates = [];
            if ($userId) {
                $updates['user_id'] = $userId;
            }
            if ($waiterId) {
                $updates['waiter_id'] = $waiterId;
            }
            if ($updates) {
                $order->update($updates);
            }

            $this->recomputeTotals($order->fresh('lines'));
            $fresh = $order->fresh(['lines.kitchenStation', 'diningTable.diningZone', 'waiter']);

            if ($wasSent) {
                $table = DiningTable::with('diningZone')->find($order->dining_table_id);
                $tableLabel = trim((string) ($table?->name ?: $table?->code ?: 'Mesa'));
                $batches = [[
                    'station_id' => $station?->id,
                    'station_name' => $station?->name ?: 'Sin estación',
                    'printer_ip' => $station?->printer_ip,
                    'ticket_kind' => 'QUITAR',
                    'lines' => [$snapshot],
                ]];
                app(PrintJobService::class)->enqueueKitchenBatches($placeId, $batches, [
                    'ticket_kind' => 'QUITAR',
                    'table_label' => $tableLabel,
                    'zone_name' => $table?->diningZone?->name,
                    'waiter_name' => $fresh->waiter?->name,
                    'sent_at' => Carbon::now()->toIso8601String(),
                ]);
            }

            return $fresh;
        });
    }

    /**
     * Convert an open table order into a completed sale, then free the table.
     *
     * @return array{sale: Sale, order: TableOrder, table: DiningTable}
     */
    public function checkout(int $diningTableId, $user, array $data): array
    {
        $table = DiningTable::with('diningZone')->findOrFail($diningTableId);
        $order = $this->getOpenOrderForTable($diningTableId);

        if (! $order) {
            throw new Exception('No hay comanda abierta en esta mesa.');
        }
        if ($order->sale_id) {
            throw new Exception('Esta comanda ya fue facturada.');
        }
        if ($order->lines->isEmpty()) {
            throw new Exception('La comanda está vacía. Agregue productos antes de facturar.');
        }

        $station = PosStation::resolve(
            $user,
            isset($data['station_id']) ? (int) $data['station_id'] : null
        );

        if ((int) $station->place_id !== (int) $table->place_id) {
            throw new Exception('La caja seleccionada no pertenece a la sede de la mesa.');
        }

        $allowInvoiceTip = $table->diningZone?->invoice_include_tip !== false;
        $salePayload = [
            'station_id' => $station->id,
            'payments' => $data['payments'] ?? [],
            'amount_received' => $data['amount_received'] ?? null,
            'discount_amount' => array_key_exists('discount_amount', $data)
                ? $data['discount_amount']
                : ($order->discount_amount ?? 0),
            'discount_percent' => array_key_exists('discount_percent', $data)
                ? $data['discount_percent']
                : ($order->discount_percent ?? null),
            'tip_amount' => $allowInvoiceTip ? ($data['tip_amount'] ?? 0) : 0,
            'tip_percent' => $allowInvoiceTip ? ($data['tip_percent'] ?? null) : null,
            'customer_id' => $data['customer_id'] ?? null,
            'document_type' => $data['document_type'] ?? Sale::DOCUMENT_POS_TICKET,
            'waiter_id' => $order->waiter_id,
            'lines' => $order->lines->map(fn (TableOrderLine $line) => [
                'product_presentation_id' => (int) $line->product_presentation_id,
                'qty' => (float) $line->qty,
                'unit_price' => (float) $line->unit_price,
                'half_mode' => $line->half_mode ?: HalfAndHalfService::MODE_WHOLE,
                'half_b_product_id' => $line->half_b_product_id ? (int) $line->half_b_product_id : null,
            ])->all(),
        ];

        $sale = app(SaleService::class)->create($user, $salePayload);

        $printInvoice = (bool) ($data['print_invoice'] ?? true);
        $printJob = null;
        $printWarning = null;
        if ($printInvoice) {
            $printResult = app(PrintJobService::class)->enqueueInvoiceForSale($sale, $table);
            $printJob = $printResult['job'] ?? null;
            $printWarning = $printResult['warning'] ?? null;
        }

        $closed = DB::transaction(function () use ($order, $sale, $table) {
            $freshOrder = TableOrder::query()
                ->where('id', $order->id)
                ->where('status', TableOrder::STATUS_OPEN)
                ->lockForUpdate()
                ->first();

            if (! $freshOrder) {
                throw new Exception('La comanda ya no está abierta. Recargue e intente de nuevo.');
            }

            $freshOrder->update([
                'sale_id' => $sale->id,
                'status' => TableOrder::STATUS_CLOSED,
                'closed_at' => Carbon::now(),
                'subtotal' => $sale->subtotal,
                'discount_amount' => $sale->discount_amount,
                'discount_percent' => $sale->discount_percent,
                'tax_base' => $sale->tax_base,
                'tax_total' => $sale->tax_total,
                'total' => $sale->total,
            ]);

            $table->update([
                'operational_status' => DiningTable::OP_FREE,
                'occupied_at' => null,
                'order_taken_at' => null,
            ]);

            return [
                'order' => $freshOrder->fresh(['lines.kitchenStation', 'diningTable.diningZone', 'waiter']),
                'table' => $table->fresh('diningZone'),
            ];
        });

        return [
            'sale' => $sale,
            'order' => $closed['order'],
            'table' => $closed['table'],
            'print_job' => $printJob,
            'print_warning' => $printWarning,
            'print_invoice' => $printInvoice,
        ];
    }

    public function closeOpenOrdersForTable(int $diningTableId, string $status = TableOrder::STATUS_VOID): void
    {
        TableOrder::query()
            ->where('dining_table_id', $diningTableId)
            ->where('status', TableOrder::STATUS_OPEN)
            ->update([
                'status' => $status,
                'closed_at' => Carbon::now(),
            ]);
    }

    /**
     * Move an open order to another free table and print a CAMBIO MESA kitchen ticket.
     *
     * @return array{order: TableOrder, from_table: DiningTable, to_table: DiningTable, batches: array<int, array<string, mixed>>}
     */
    public function moveToTable(
        int $fromDiningTableId,
        int $toDiningTableId,
        ?int $userId = null,
        ?int $waiterId = null
    ): array {
        return DB::transaction(function () use ($fromDiningTableId, $toDiningTableId, $userId, $waiterId) {
            if ($fromDiningTableId === $toDiningTableId) {
                throw new Exception('La mesa destino debe ser distinta a la actual.');
            }

            $from = DiningTable::with('diningZone')->findOrFail($fromDiningTableId);
            $to = DiningTable::with('diningZone')->findOrFail($toDiningTableId);

            if ((int) $from->place_id !== (int) $to->place_id) {
                throw new Exception('La mesa destino debe ser de la misma sede.');
            }
            if (($to->status ?? DiningTable::STATUS_ACTIVE) !== DiningTable::STATUS_ACTIVE) {
                throw new Exception('La mesa destino no está activa.');
            }

            $order = $this->getOpenOrderForTable($fromDiningTableId);
            if (! $order) {
                throw new Exception('No hay comanda abierta en esta mesa.');
            }

            $targetOrder = $this->getOpenOrderForTable($toDiningTableId);
            if ($targetOrder) {
                throw new Exception('La mesa destino ya tiene una comanda abierta.');
            }
            if (($to->operational_status ?? DiningTable::OP_FREE) !== DiningTable::OP_FREE) {
                throw new Exception('La mesa destino no está libre.');
            }

            $fromLabel = trim((string) ($from->name ?: $from->code ?: 'Mesa'));
            $toLabel = trim((string) ($to->name ?: $to->code ?: 'Mesa'));
            $sourceStatus = $from->operational_status ?? DiningTable::OP_OCCUPIED;
            $occupiedAt = $from->occupied_at;
            $orderTakenAt = $from->order_taken_at;

            $orderUpdates = [
                'dining_table_id' => $to->id,
            ];
            if ($userId) {
                $orderUpdates['user_id'] = $userId;
            }
            if ($waiterId) {
                $orderUpdates['waiter_id'] = $waiterId;
            }
            $order->update($orderUpdates);

            $from->update([
                'operational_status' => DiningTable::OP_FREE,
                'occupied_at' => null,
                'order_taken_at' => null,
            ]);

            $now = Carbon::now();
            $to->update([
                'operational_status' => in_array($sourceStatus, [DiningTable::OP_BILLING, DiningTable::OP_OCCUPIED], true)
                    ? $sourceStatus
                    : DiningTable::OP_OCCUPIED,
                'occupied_at' => $occupiedAt ?: $now,
                'order_taken_at' => $orderTakenAt,
            ]);

            $fresh = $order->fresh(['lines.kitchenStation', 'diningTable.diningZone', 'waiter']);
            $linesToPrint = $fresh->lines;
            $batches = [];

            if ($linesToPrint->isNotEmpty()) {
                $stationIds = $linesToPrint->pluck('kitchen_station_id')->filter()->unique()->values();
                $stations = Station::query()->whereIn('id', $stationIds)->get()->keyBy('id');
                $grouped = $linesToPrint->groupBy(fn ($line) => $line->kitchen_station_id ?: 'none');
                foreach ($grouped as $key => $lines) {
                    $station = $key === 'none' ? null : $stations->get((int) $key);
                    $batches[] = [
                        'station_id' => $station?->id,
                        'station_name' => $station?->name ?: 'Sin estación',
                        'printer_ip' => $station?->printer_ip,
                        'ticket_kind' => 'CAMBIO MESA',
                        'lines' => $lines->values()->map(
                            fn ($line) => $this->kitchenLinePayload($line, 'CAMBIO MESA')
                        )->all(),
                    ];
                }

                app(PrintJobService::class)->enqueueKitchenBatches(
                    (int) $to->place_id,
                    $batches,
                    [
                        'ticket_kind' => 'CAMBIO MESA',
                        'table_label' => $toLabel,
                        'from_table_label' => $fromLabel,
                        'to_table_label' => $toLabel,
                        'zone_name' => $to->diningZone?->name,
                        'waiter_name' => $fresh->waiter?->name,
                        'sent_at' => $now->toIso8601String(),
                    ]
                );
            }

            return [
                'order' => $fresh,
                'from_table' => $from->fresh('diningZone'),
                'to_table' => $to->fresh('diningZone'),
                'batches' => $batches,
            ];
        });
    }

    protected function kitchenLinePayload(TableOrderLine $line, string $action): array
    {
        return [
            'id' => $line->id,
            'action' => $action,
            'product_name' => $line->product_name,
            'presentation_name' => $line->presentation_name,
            'qty' => (float) $line->qty,
            'notes' => $line->notes,
            'half_mode' => $line->half_mode ?: HalfAndHalfService::MODE_WHOLE,
            'half_a_name' => $line->half_a_name,
            'half_b_name' => $line->half_b_name,
        ];
    }

    protected function recomputeTotals(TableOrder $order): void
    {
        $lines = $order->lines;
        $lineGrosses = [];
        foreach ($lines as $index => $line) {
            $lineGrosses[$index] = round(((float) $line->qty) * ((float) $line->unit_price), 2);
        }

        $itemsSubtotal = round(array_sum($lineGrosses), 2);
        $discount = round(max(0, min((float) ($order->discount_amount ?? 0), $itemsSubtotal)), 2);
        $allocated = SalePricing::allocateDiscount($lineGrosses, $discount);

        $taxBase = 0.0;
        $taxTotal = 0.0;
        $payable = 0.0;

        foreach ($lines as $index => $line) {
            $lineDiscount = round($allocated[$index] ?? 0, 2);
            $linePayable = round(max(0, $lineGrosses[$index] - $lineDiscount), 2);
            $split = SalePricing::splitGross($linePayable, (float) $line->tax_rate);

            $line->update([
                'discount_amount' => $lineDiscount,
                'line_base' => $split['base'],
                'tax_amount' => $split['tax'],
                'line_total' => $linePayable,
            ]);

            $taxBase = round($taxBase + $split['base'], 2);
            $taxTotal = round($taxTotal + $split['tax'], 2);
            $payable = round($payable + $linePayable, 2);
        }

        $percent = null;
        if ($itemsSubtotal > 0 && $discount > 0) {
            $percent = round(($discount / $itemsSubtotal) * 100, 2);
        }

        $order->update([
            'subtotal' => $itemsSubtotal,
            'discount_amount' => $discount,
            'discount_percent' => $percent,
            'tax_base' => $taxBase,
            'tax_total' => $taxTotal,
            'total' => $payable,
        ]);
    }

    protected function syncTableServiceState(
        DiningTable $table,
        ?int $userId,
        bool $orderTaken,
        ?int $waiterId = null
    ): void {
        $now = Carbon::now();
        $updates = [];

        if (($table->operational_status ?? DiningTable::OP_FREE) === DiningTable::OP_FREE) {
            $updates['operational_status'] = DiningTable::OP_OCCUPIED;
            $updates['occupied_at'] = $table->occupied_at ?: $now;
        } elseif (!$table->occupied_at) {
            $updates['occupied_at'] = $now;
        }

        if ($orderTaken && !$table->order_taken_at) {
            $updates['order_taken_at'] = $now;
        }

        if ($updates) {
            $table->update($updates);
        }

        $orderUpdates = [];
        if ($userId) {
            $orderUpdates['user_id'] = $userId;
        }
        if ($waiterId) {
            $orderUpdates['waiter_id'] = $waiterId;
        }
        if ($orderUpdates) {
            TableOrder::query()
                ->where('dining_table_id', $table->id)
                ->where('status', TableOrder::STATUS_OPEN)
                ->update($orderUpdates);
        }
    }
}
