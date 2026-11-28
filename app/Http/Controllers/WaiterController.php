<?php

namespace App\Http\Controllers;

use App\Services\WaiterService;
use App\Support\PlaceScope;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WaiterController extends Controller
{
    public function __construct(protected WaiterService $service)
    {
    }

    public function byPlace(Request $request, $place): JsonResponse
    {
        try {
            PlaceScope::assert($request->user(), (int) $place, 'waiters.allPlaces');
            $onlyActive = filter_var($request->query('active', false), FILTER_VALIDATE_BOOLEAN);

            return response()->json($this->service->byPlace((int) $place, $onlyActive));
        } catch (Exception $e) {
            return response()->json(['error' => 'Error al listar meseros', 'message' => $e->getMessage()], 400);
        }
    }

    public function store(Request $request): JsonResponse
    {
        try {
            $data = $request->validate([
                'place_id' => 'required|integer|exists:places,id',
                'name' => 'required|string|max:120',
                'status' => 'nullable|string|max:20',
            ]);
            PlaceScope::assert($request->user(), (int) $data['place_id'], 'waiters.allPlaces');
            $record = $this->service->create($data);

            return response()->json(['message' => 'Mesero creado', 'data' => $record], 201);
        } catch (Exception $e) {
            return response()->json(['error' => 'Error al crear mesero', 'message' => $e->getMessage()], 400);
        }
    }

    public function update(Request $request, $id): JsonResponse
    {
        try {
            $existing = $this->service->find((int) $id);
            PlaceScope::assert($request->user(), (int) $existing->place_id, 'waiters.allPlaces');
            $data = $request->validate([
                'name' => 'sometimes|string|max:120',
                'status' => 'nullable|string|max:20',
            ]);
            $record = $this->service->update((int) $id, $data);

            return response()->json(['message' => 'Mesero actualizado', 'data' => $record]);
        } catch (Exception $e) {
            return response()->json(['error' => 'Error al actualizar mesero', 'message' => $e->getMessage()], 400);
        }
    }

    public function destroy(Request $request, $id): JsonResponse
    {
        try {
            $existing = $this->service->find((int) $id);
            PlaceScope::assert($request->user(), (int) $existing->place_id, 'waiters.allPlaces');
            $this->service->delete((int) $id);

            return response()->json(['message' => 'Mesero eliminado']);
        } catch (Exception $e) {
            return response()->json(['error' => 'Error al eliminar mesero', 'message' => $e->getMessage()], 400);
        }
    }
}
