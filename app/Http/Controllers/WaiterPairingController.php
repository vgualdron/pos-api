<?php

namespace App\Http\Controllers;

use App\Services\WaiterPairingService;
use App\Support\PlaceScope;
use App\Support\RequestActor;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WaiterPairingController extends Controller
{
    public function __construct(protected WaiterPairingService $service)
    {
    }

    public function challenge(Request $request): JsonResponse
    {
        try {
            $data = $request->validate([
                'place_id' => 'required|integer|exists:places,id',
                'force_new' => 'nullable|boolean',
            ]);
            PlaceScope::assert($request->user(), (int) $data['place_id'], 'waiters.allPlaces', 'dining-tables.allPlaces');
            $challenge = $this->service->challengeForPlace(
                (int) $data['place_id'],
                $request->user()?->id,
                (bool) ($data['force_new'] ?? false)
            );
            $status = $this->service->statusForPlace((int) $data['place_id']);

            return response()->json(array_merge($status, ['challenge' => $challenge]));
        } catch (Exception $e) {
            return response()->json(['error' => 'Error al generar emparejamiento', 'message' => $e->getMessage()], 400);
        }
    }

    public function status(Request $request): JsonResponse
    {
        try {
            $data = $request->validate([
                'place_id' => 'required|integer|exists:places,id',
            ]);
            PlaceScope::assert($request->user(), (int) $data['place_id'], 'waiters.allPlaces', 'dining-tables.allPlaces');

            return response()->json($this->service->statusForPlace((int) $data['place_id']));
        } catch (Exception $e) {
            return response()->json(['error' => 'Error al consultar emparejamiento', 'message' => $e->getMessage()], 400);
        }
    }

    public function reset(Request $request): JsonResponse
    {
        try {
            $data = $request->validate([
                'place_id' => 'required|integer|exists:places,id',
            ]);
            PlaceScope::assert($request->user(), (int) $data['place_id'], 'waiters.allPlaces', 'dining-tables.allPlaces');
            $result = $this->service->resetPlace((int) $data['place_id'], $request->user()?->id);

            return response()->json([
                'message' => 'Código renovado y dispositivos desvinculados',
                'data' => $result,
            ]);
        } catch (Exception $e) {
            return response()->json(['error' => 'Error al reiniciar emparejamiento', 'message' => $e->getMessage()], 400);
        }
    }

    public function revokeSession(Request $request, $sessionId): JsonResponse
    {
        try {
            $data = $request->validate([
                'place_id' => 'required|integer|exists:places,id',
            ]);
            PlaceScope::assert($request->user(), (int) $data['place_id'], 'waiters.allPlaces', 'dining-tables.allPlaces');
            $status = $this->service->revokeSessionForPlace((int) $data['place_id'], (int) $sessionId);

            return response()->json([
                'message' => 'Sesión de mesero cerrada',
                'data' => $status,
            ]);
        } catch (Exception $e) {
            return response()->json(['error' => 'Error al cerrar sesión', 'message' => $e->getMessage()], 400);
        }
    }

    public function claim(Request $request): JsonResponse
    {
        try {
            $data = $request->validate([
                'token' => 'nullable|string|max:64',
                'code' => 'nullable|string|max:8',
                'place_id' => 'nullable|integer|exists:places,id',
            ]);

            return response()->json($this->service->claim($data));
        } catch (Exception $e) {
            return response()->json(['error' => 'Error al validar emparejamiento', 'message' => $e->getMessage()], 400);
        }
    }

    public function startSession(Request $request): JsonResponse
    {
        try {
            $data = $request->validate([
                'token' => 'nullable|string|max:64',
                'code' => 'nullable|string|max:8',
                'place_id' => 'nullable|integer|exists:places,id',
                'waiter_id' => 'required|integer|exists:waiters,id',
                'device_label' => 'nullable|string|max:120',
            ]);
            $session = $this->service->startSession($data);

            return response()->json([
                'message' => 'Sesión de mesero iniciada',
                'data' => $session,
            ], 201);
        } catch (Exception $e) {
            return response()->json(['error' => 'Error al iniciar sesión de mesero', 'message' => $e->getMessage()], 400);
        }
    }

    public function me(Request $request): JsonResponse
    {
        try {
            $session = RequestActor::waiterSession($request);
            if (! $session) {
                throw new Exception('Sesión de mesero no válida.');
            }

            $session->loadMissing('place.company');

            return response()->json([
                'place_id' => (int) $session->place_id,
                'place_name' => $session->place?->name,
                'expires_at' => optional($session->expires_at)->toIso8601String(),
                'waiter' => [
                    'id' => $session->waiter?->id,
                    'name' => $session->waiter?->name,
                ],
                'brand' => $this->service->brandForPlace($session->place),
            ]);
        } catch (Exception $e) {
            return response()->json(['error' => 'Error de sesión', 'message' => $e->getMessage()], 401);
        }
    }

    public function logout(Request $request): JsonResponse
    {
        try {
            $session = RequestActor::waiterSession($request);
            if ($session) {
                $this->service->logout($session);
            }

            return response()->json(['message' => 'Sesión de mesero cerrada']);
        } catch (Exception $e) {
            return response()->json(['error' => 'Error al cerrar sesión', 'message' => $e->getMessage()], 400);
        }
    }
}