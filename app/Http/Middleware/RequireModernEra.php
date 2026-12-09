<?php

namespace App\Http\Middleware;

use App\Support\EraInterface;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireModernEra
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_unless(EraInterface::modern($user), 403);

        /** L'interfaccia nuova apre solo le sezioni con dati filtrati per noleggiatore. Segmenti e anteprima restano amministrativi. */
        if (!$user->hasRole('admin')) {
            abort_unless($request->routeIs('amd-rent.index', 'public-bookings.index', 'amd-rent.enquiries.*')
                && $user->can('rentals.viewAny'), 403);
        }

        return $next($request);
    }
}
