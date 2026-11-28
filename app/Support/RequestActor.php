<?php

namespace App\Support;

use App\Models\User;
use App\Models\Waiter;
use App\Models\WaiterSession;
use Exception;
use Illuminate\Http\Request;

class RequestActor
{
    public static function isWaiter(Request $request): bool
    {
        return $request->attributes->get('waiter_session') instanceof WaiterSession;
    }

    public static function waiterSession(Request $request): ?WaiterSession
    {
        $session = $request->attributes->get('waiter_session');

        return $session instanceof WaiterSession ? $session : null;
    }

    public static function waiter(Request $request): ?Waiter
    {
        $waiter = $request->attributes->get('waiter');

        return $waiter instanceof Waiter ? $waiter : null;
    }

    public static function waiterId(Request $request): ?int
    {
        $waiter = self::waiter($request);

        return $waiter?->id ? (int) $waiter->id : null;
    }

    public static function userId(Request $request): ?int
    {
        $user = $request->user();

        return $user instanceof User ? (int) $user->id : null;
    }

    public static function assertPlace(Request $request, int $placeId, string ...$allPlacesPermissions): void
    {
        if (self::isWaiter($request)) {
            $waiterPlaceId = (int) $request->attributes->get('waiter_place_id');
            if ($waiterPlaceId !== (int) $placeId) {
                throw new Exception('No tiene permiso para operar en otra sede.');
            }

            return;
        }

        $user = $request->user();
        if (! $user) {
            throw new Exception('No autenticado.');
        }

        PlaceScope::assert($user, $placeId, ...$allPlacesPermissions);
    }
}