<?php

namespace App\Http\Middleware;

use App\Services\WaiterPairingService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateApiOrWaiter
{
    public function __construct(protected WaiterPairingService $waiterPairing)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $bearer = (string) $request->bearerToken();

        if ($bearer !== '') {
            $session = $this->waiterPairing->findValidByToken($bearer);
            if ($session) {
                $request->attributes->set('waiter_session', $session);
                $request->attributes->set('waiter', $session->waiter);
                $request->attributes->set('waiter_place_id', (int) $session->place_id);

                return $next($request);
            }
        }

        return app(Authenticate::class)->handle($request, $next, 'api');
    }
}
