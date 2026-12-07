<?php

namespace App\Http\Controllers;

use App\Services\PrintJobService;
use App\Support\PlaceScope;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PrintAgentController extends Controller
{
    public function __construct(protected PrintJobService $service)
    {
    }

    public function poll(Request $request): JsonResponse
    {
        try {
            $place = $this->placeFromAgent($request);
            $limit = (int) $request->query('limit', 10);
            $jobs = $this->service->claimPending((int) $place->id, $limit);
            $pollSeconds = max(2, min(60, (int) ($place->print_poll_seconds ?: 3)));

            return response()->json([
                'place_id' => $place->id,
                'place_name' => $place->name,
                'poll_seconds' => $pollSeconds,
                'data' => $jobs->map(fn ($job) => [
                    'id' => $job->id,
                    'type' => $job->type,
                    'printer_ip' => $job->printer_ip,
                    'printer_port' => (int) $job->printer_port,
                    'payload' => $job->payload,
                    'attempts' => (int) $job->attempts,
                    'created_at' => optional($job->created_at)->toIso8601String(),
                ])->values(),
            ]);
        } catch (Exception $e) {
            return response()->json(['error' => 'Error al obtener trabajos', 'message' => $e->getMessage()], 400);
        }
    }

    public function ack(Request $request, $id): JsonResponse
    {
        try {
            $place = $this->placeFromAgent($request);
            $data = $request->validate([
                'status' => 'required|string|in:printed,failed',
                'error' => 'nullable|string|max:1000',
            ]);

            if ($data['status'] === 'printed') {
                $job = $this->service->markPrinted((int) $id, (int) $place->id);
            } else {
                $job = $this->service->markFailed(
                    (int) $id,
                    (int) $place->id,
                    (string) ($data['error'] ?? 'Error de impresión')
                );
            }

            return response()->json(['message' => 'Job actualizado', 'data' => $job]);
        } catch (Exception $e) {
            return response()->json(['error' => 'Error al confirmar job', 'message' => $e->getMessage()], 400);
        }
    }

    public function issueToken(Request $request, $placeId): JsonResponse
    {
        try {
            PlaceScope::assert($request->user(), (int) $placeId, 'places.edit');
            $place = \App\Models\Place::query()->findOrFail((int) $placeId);
            $rotate = filter_var($request->input('rotate', false), FILTER_VALIDATE_BOOLEAN);
            $hadToken = ! empty($place->print_agent_token);
            $token = $this->service->ensurePlaceToken($place, $rotate);

            return response()->json([
                'message' => $rotate
                    ? 'Token regenerado. Actualiza el .env del agente.'
                    : ($hadToken ? 'Token de agente' : 'Token de agente creado'),
                'data' => [
                    'place_id' => $place->id,
                    'place_name' => $place->name,
                    'print_agent_token' => $token,
                    'rotated' => $rotate,
                ],
            ]);
        } catch (Exception $e) {
            return response()->json(['error' => 'Error al emitir token', 'message' => $e->getMessage()], 400);
        }
    }

    protected function placeFromAgent(Request $request): \App\Models\Place
    {
        $token = (string) ($request->header('X-Print-Agent-Token') ?: $request->query('token', ''));
        $place = $this->service->findPlaceByAgentToken($token);
        if (! $place) {
            throw new Exception('Token de agente inválido.');
        }

        return $place;
    }
}
