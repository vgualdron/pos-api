<?php

namespace App\Services;

use App\Models\Station;
use App\Models\TableOrder;
use App\Models\TableOrderLine;
use App\Models\User;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\DB;

class KitchenQueueService
{
    public function resolveKitchenStation(User $user): Station
    {
        $user->loadMissing('station');
        $station = $user->station;
        if (! $station || ! $station->isKitchen()) {
            throw new Exception('Este usuario no está asignado a una estación de cocina.');
        }
        if (($station->status ?? 'activo') !== 'activo') {
            throw new Exception('La estación de cocina está inactiva.');
        }

        return $station;
    }

    /**
     * Kitchen tickets grouped by dining table (pending + done stay visible while order is open).
     */
    public function queueForStation(Station $station): array
    {
        $lines = TableOrderLine::query()
            ->with([
                'order:id,place_id,dining_table_id,status,opened_at',
                'order.diningTable:id,code,name,operational_status,dining_zone_id',
                'order.diningTable.diningZone:id,name',
                'order.waiter:id,name',
            ])
            ->where('kitchen_station_id', $station->id)
            ->whereNotNull('sent_at')
            ->whereHas('order', function ($query) use ($station) {
                $query->where('place_id', $station->place_id)
                    ->where('status', TableOrder::STATUS_OPEN);
            })
            ->orderByRaw('CASE WHEN prepared_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('sent_at')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $grouped = $lines->groupBy(fn (TableOrderLine $line) => (int) $line->order->dining_table_id);

        $tables = [];
        $pendingTotal = 0;
        foreach ($grouped as $diningTableId => $tableLines) {
            /** @var TableOrderLine $first */
            $first = $tableLines->first();
            $table = $first->order?->diningTable;
            $pending = $tableLines->filter(fn (TableOrderLine $line) => ! $line->prepared_at);
            $pendingCount = $pending->count();
            $pendingTotal += $pendingCount;
            $allDone = $pendingCount === 0;
            // Pedido = primer envío a esta estación; finalizado = último ítem marcado listo.
            $orderedAt = $tableLines->min('sent_at');
            $finishedAt = $allDone ? $tableLines->max('prepared_at') : null;

            $tables[] = [
                'dining_table_id' => (int) $diningTableId,
                'table_code' => $table?->code,
                'table_name' => $table?->name,
                'zone_name' => $table?->diningZone?->name,
                'waiter_name' => $first->order?->waiter?->name,
                'ordered_at' => optional($orderedAt)->toIso8601String(),
                'finished_at' => optional($finishedAt)->toIso8601String(),
                'oldest_sent_at' => optional($orderedAt)->toIso8601String(),
                'pending_count' => $pendingCount,
                'all_done' => $allDone,
                'lines' => $tableLines->map(fn (TableOrderLine $line) => [
                    'id' => $line->id,
                    'product_name' => $line->product_name,
                    'presentation_name' => $line->presentation_name,
                    'qty' => (float) $line->qty,
                    'notes' => $line->notes,
                    'sent_at' => optional($line->sent_at)->toIso8601String(),
                    'prepared_at' => optional($line->prepared_at)->toIso8601String(),
                    'done' => $line->prepared_at !== null,
                    'send_batch_id' => $line->send_batch_id,
                ])->values()->all(),
            ];
        }

        usort($tables, function ($a, $b) {
            // Pending tables first, then by oldest send time.
            if ((bool) $a['all_done'] !== (bool) $b['all_done']) {
                return $a['all_done'] ? 1 : -1;
            }

            return strcmp((string) ($a['oldest_sent_at'] ?? ''), (string) ($b['oldest_sent_at'] ?? ''));
        });

        return [
            'station' => [
                'id' => $station->id,
                'name' => $station->name,
                'code' => $station->code,
                'printer_ip' => $station->printer_ip,
                'place_id' => (int) $station->place_id,
            ],
            'tables' => $tables,
            'pending_total' => $pendingTotal,
        ];
    }

    public function markLineDone(Station $station, int $lineId): TableOrderLine
    {
        return DB::transaction(function () use ($station, $lineId) {
            $line = TableOrderLine::query()
                ->with('order')
                ->where('id', $lineId)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertLineBelongsToStation($line, $station);

            if (! $line->sent_at) {
                throw new Exception('El producto aún no fue enviado a cocina.');
            }
            if ($line->prepared_at) {
                return $line;
            }

            $line->update(['prepared_at' => Carbon::now()]);

            return $line->fresh();
        });
    }

    public function markTableDone(Station $station, int $diningTableId): array
    {
        return DB::transaction(function () use ($station, $diningTableId) {
            $lines = TableOrderLine::query()
                ->with('order')
                ->where('kitchen_station_id', $station->id)
                ->whereNotNull('sent_at')
                ->whereNull('prepared_at')
                ->whereHas('order', function ($query) use ($station, $diningTableId) {
                    $query->where('place_id', $station->place_id)
                        ->where('dining_table_id', $diningTableId)
                        ->where('status', TableOrder::STATUS_OPEN);
                })
                ->lockForUpdate()
                ->get();

            if ($lines->isEmpty()) {
                throw new Exception('No hay productos pendientes para esta mesa en esta estación.');
            }

            $now = Carbon::now();
            foreach ($lines as $line) {
                $line->update(['prepared_at' => $now]);
            }

            return [
                'dining_table_id' => $diningTableId,
                'marked' => $lines->count(),
            ];
        });
    }

    protected function assertLineBelongsToStation(TableOrderLine $line, Station $station): void
    {
        if ((int) $line->kitchen_station_id !== (int) $station->id) {
            throw new Exception('Este producto no pertenece a esta estación.');
        }
        if (! $line->order || (int) $line->order->place_id !== (int) $station->place_id) {
            throw new Exception('La comanda no pertenece a la sede de la estación.');
        }
        if ($line->order->status !== TableOrder::STATUS_OPEN) {
            throw new Exception('La comanda ya no está abierta.');
        }
    }
}