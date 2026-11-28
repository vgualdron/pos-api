<?php

namespace App\Services;

use App\Models\File;
use App\Models\Place;
use App\Models\Waiter;
use App\Models\WaiterPairingChallenge;
use App\Models\WaiterSession;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WaiterPairingService
{
    public const CHALLENGE_TTL_MINUTES = 60;

    public const SESSION_TTL_HOURS = 12;

    public function challengeForPlace(int $placeId, ?int $userId = null, bool $forceNew = false): array
    {
        Place::findOrFail($placeId);

        $active = WaiterPairingChallenge::query()
            ->where('place_id', $placeId)
            ->where('expires_at', '>', Carbon::now())
            ->latest('id')
            ->first();

        if (! $active || $forceNew) {
            $active = WaiterPairingChallenge::create([
                'place_id' => $placeId,
                'code' => $this->generateCode(),
                'token' => Str::random(48),
                'expires_at' => Carbon::now()->addMinutes(self::CHALLENGE_TTL_MINUTES),
                'created_by' => $userId,
            ]);
        }

        return $this->serializeChallenge($active);
    }

    public function statusForPlace(int $placeId): array
    {
        $challenge = WaiterPairingChallenge::query()
            ->where('place_id', $placeId)
            ->where('expires_at', '>', Carbon::now())
            ->latest('id')
            ->first();

        $sessions = WaiterSession::query()
            ->with('waiter:id,name,status')
            ->where('place_id', $placeId)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', Carbon::now())
            ->orderByDesc('paired_at')
            ->get();

        return [
            'challenge' => $challenge ? $this->serializeChallenge($challenge) : null,
            'paired_count' => $sessions->count(),
            'sessions' => $sessions->map(fn (WaiterSession $session) => [
                'id' => $session->id,
                'waiter_id' => $session->waiter_id,
                'waiter_name' => $session->waiter?->name,
                'device_label' => $session->device_label,
                'paired_at' => optional($session->paired_at)->toIso8601String(),
                'expires_at' => optional($session->expires_at)->toIso8601String(),
            ])->values()->all(),
        ];
    }

    public function resetPlace(int $placeId, ?int $userId = null): array
    {
        return DB::transaction(function () use ($placeId, $userId) {
            WaiterSession::query()
                ->where('place_id', $placeId)
                ->whereNull('revoked_at')
                ->update(['revoked_at' => Carbon::now()]);

            WaiterPairingChallenge::query()
                ->where('place_id', $placeId)
                ->where('expires_at', '>', Carbon::now())
                ->update(['expires_at' => Carbon::now()]);

            $challenge = $this->challengeForPlace($placeId, $userId, true);
            $status = $this->statusForPlace($placeId);

            return array_merge($status, ['challenge' => $challenge]);
        });
    }

    /**
     * Public claim: validate pairing code/token and return active waiters for the place.
     */
    public function claim(array $data): array
    {
        $challenge = $this->resolveChallenge($data);
        if ($challenge->isExpired()) {
            throw new Exception('El código de emparejamiento expiró. Pida uno nuevo en caja.');
        }

        $waiters = Waiter::query()
            ->where('place_id', $challenge->place_id)
            ->where('status', Waiter::STATUS_ACTIVE)
            ->orderBy('name')
            ->get(['id', 'place_id', 'name', 'status']);

        if ($waiters->isEmpty()) {
            throw new Exception('No hay meseros activos en esta sede. Créelos desde administración.');
        }

        $busyIds = $this->activeWaiterIdsForPlace((int) $challenge->place_id);
        $place = Place::with('company')->find($challenge->place_id);

        return [
            'place_id' => (int) $challenge->place_id,
            'place_name' => $place?->name,
            'challenge_token' => $challenge->token,
            'waiters' => $waiters->map(fn (Waiter $waiter) => [
                'id' => $waiter->id,
                'place_id' => $waiter->place_id,
                'name' => $waiter->name,
                'status' => $waiter->status,
                'has_active_session' => $busyIds->contains((int) $waiter->id),
            ])->values(),
            'brand' => $this->brandForPlace($place),
        ];
    }

    public function startSession(array $data): array
    {
        $challenge = $this->resolveChallenge($data);
        if ($challenge->isExpired()) {
            throw new Exception('El código de emparejamiento expiró. Pida uno nuevo en caja.');
        }

        $waiter = Waiter::findOrFail((int) $data['waiter_id']);
        if ((int) $waiter->place_id !== (int) $challenge->place_id) {
            throw new Exception('El mesero no pertenece a esta sede.');
        }
        if (! $waiter->isActive()) {
            throw new Exception('El mesero está inactivo.');
        }

        $existing = $this->activeSessionForWaiter((int) $waiter->id);
        if ($existing) {
            throw new Exception(
                'Este mesero ya tiene una sesión activa en otro dispositivo. Cierre esa sesión desde caja (Emparejar meseros) o use Salir en el otro equipo.'
            );
        }

        $plainToken = Str::random(64);
        $session = WaiterSession::create([
            'place_id' => $waiter->place_id,
            'waiter_id' => $waiter->id,
            'token_hash' => hash('sha256', $plainToken),
            'device_label' => isset($data['device_label']) ? trim((string) $data['device_label']) : null,
            'paired_at' => Carbon::now(),
            'expires_at' => Carbon::now()->addHours(self::SESSION_TTL_HOURS),
        ]);

        $place = Place::with('company')->find($session->place_id);

        return [
            'token' => $plainToken,
            'expires_at' => $session->expires_at->toIso8601String(),
            'place_id' => (int) $session->place_id,
            'place_name' => $place?->name,
            'waiter' => [
                'id' => $waiter->id,
                'name' => $waiter->name,
            ],
            'session_id' => $session->id,
            'brand' => $this->brandForPlace($place),
        ];
    }

    public function brandForPlace(?Place $place): array
    {
        $company = $place?->company;
        $config = is_array($company?->configuration) ? $company->configuration : [];
        $templateColor = $config['template_color'] ?? $config['color'] ?? null;
        $logoUrl = null;

        $logoPath = null;
        if ($company?->id) {
            $file = File::query()
                ->where('model_name', 'companies')
                ->where(function ($query) use ($company) {
                    $query->where('model_id', $company->id)
                        ->orWhere('model_id', (string) $company->id);
                })
                ->where('name', 'PHOTO_LOGO')
                ->where(function ($query) {
                    $query->whereNull('status')
                        ->orWhere('status', '')
                        ->orWhereNotIn('status', ['eliminado', 'deleted', 'inactive']);
                })
                ->latest('id')
                ->first();

            // Prefer relative path so the SPA can resolve with its own URL_FILES.
            $logoPath = $file?->url ?: null;
            $logoUrl = $file?->full_url ?: null;
            if ($logoUrl && ! str_starts_with((string) $logoUrl, 'http')) {
                $logoUrl = null;
            }
        }

        return [
            'company_id' => $company?->id,
            'company_name' => $company?->name,
            'logo_path' => $logoPath,
            'logo_url' => $logoUrl,
            'template_color' => is_string($templateColor) && $templateColor !== ''
                ? $templateColor
                : '#3D6F9C',
        ];
    }

    public function findValidByToken(string $plainToken): ?WaiterSession
    {
        if ($plainToken === '') {
            return null;
        }

        $session = WaiterSession::query()
            ->with('waiter')
            ->where('token_hash', hash('sha256', $plainToken))
            ->first();

        if (! $session || ! $session->isValid()) {
            return null;
        }

        if ($session->waiter && ! $session->waiter->isActive()) {
            return null;
        }

        return $session;
    }

    public function logout(WaiterSession $session): void
    {
        if (! $session->revoked_at) {
            $session->update(['revoked_at' => Carbon::now()]);
        }
    }

    public function revokeSessionForPlace(int $placeId, int $sessionId): array
    {
        $session = WaiterSession::query()
            ->where('place_id', $placeId)
            ->where('id', $sessionId)
            ->firstOrFail();

        $this->logout($session);

        return $this->statusForPlace($placeId);
    }

    public function activeSessionForWaiter(int $waiterId): ?WaiterSession
    {
        return WaiterSession::query()
            ->where('waiter_id', $waiterId)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', Carbon::now())
            ->latest('id')
            ->first();
    }

    protected function activeWaiterIdsForPlace(int $placeId)
    {
        return WaiterSession::query()
            ->where('place_id', $placeId)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', Carbon::now())
            ->pluck('waiter_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
    }

    protected function resolveChallenge(array $data): WaiterPairingChallenge
    {
        $token = trim((string) ($data['token'] ?? ''));
        $code = trim((string) ($data['code'] ?? ''));
        $placeId = isset($data['place_id']) ? (int) $data['place_id'] : null;

        if ($token !== '') {
            $challenge = WaiterPairingChallenge::query()->where('token', $token)->latest('id')->first();
            if (! $challenge) {
                throw new Exception('Código QR inválido.');
            }

            return $challenge;
        }

        if ($code === '') {
            throw new Exception('Indique el código de emparejamiento o escanee el QR.');
        }

        $query = WaiterPairingChallenge::query()
            ->where('code', $code)
            ->where('expires_at', '>', Carbon::now())
            ->latest('id');

        if ($placeId) {
            $query->where('place_id', $placeId);
        }

        $challenge = $query->first();

        if (! $challenge) {
            throw new Exception('Código de emparejamiento inválido o vencido.');
        }

        return $challenge;
    }

    protected function generateCode(): string
    {
        return str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
    }

    protected function serializeChallenge(WaiterPairingChallenge $challenge): array
    {
        return [
            'place_id' => (int) $challenge->place_id,
            'code' => $challenge->code,
            'token' => $challenge->token,
            'expires_at' => optional($challenge->expires_at)->toIso8601String(),
        ];
    }
}
