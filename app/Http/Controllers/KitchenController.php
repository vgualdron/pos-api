<?php

namespace App\Http\Controllers;

use App\Services\KitchenQueueService;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class KitchenController extends Controller
{
    public function __construct(protected KitchenQueueService $service)
    {
    }

    public function queue(Request $request): JsonResponse
    {
        try {
            $station = $this->service->resolveKitchenStation($request->user());

            return response()->json($this->service->queueForStation($station));
        } catch (Exception $e) {
            return response()->json(['error' => 'Error al cargar cola de cocina', 'message' => $e->getMessage()], 400);
        }
    }

    public function markLineDone(Request $request, $lineId): JsonResponse
    {
        try {
            $station = $this->service->resolveKitchenStation($request->user());
            $line = $this->service->markLineDone($station, (int) $lineId);

            return response()->json([
                'message' => 'Producto marcado como hecho',
                'data' => $line,
            ]);
        } catch (Exception $e) {
            return response()->json(['error' => 'Error al marcar producto', 'message' => $e->getMessage()], 400);
        }
    }

    public function markTableDone(Request $request, $diningTableId): JsonResponse
    {
        try {
            $station = $this->service->resolveKitchenStation($request->user());
            $result = $this->service->markTableDone($station, (int) $diningTableId);

            return response()->json([
                'message' => 'Mesa marcada como hecha',
                'data' => $result,
            ]);
        } catch (Exception $e) {
            return response()->json(['error' => 'Error al marcar mesa', 'message' => $e->getMessage()], 400);
        }
    }
}