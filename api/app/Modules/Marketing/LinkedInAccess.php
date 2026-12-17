<?php

namespace App\Modules\Marketing;

use App\Modules\User\Models\User;
use Closure;
use Illuminate\Http\Request;

class LinkedInAccess
{
    public function handle(Request $request, Closure $next, string $ability = 'admin')
    {
        $origin = rtrim(config('app.url'), '/');
        abort_unless(preg_match('#^https://[a-z0-9.-]+(:\d+)?$#iD', $origin)
            && $request->getSchemeAndHttpHost() === $origin, 403);

        if ($ability === 'admin') {
            $id = session('linkedin_admin');
            $user = $id && session('linkedin_until') > time() ? User::find($id) : auth('web')->user();
            if (! $user || ! $user->hasAnyRole(['admin', 'super-admin'])) {
                if ($request->routeIs('linkedin.settings')) {
                    return response()->view('linkedin', ['login' => true])->header('Cache-Control', 'no-store')->header('X-Frame-Options', 'DENY');
                }

                return response()->json(['error' => 'admin_required'], 403);
            }
            $request->attributes->set('admin_id', $user->getKey());
        } elseif ($ability !== 'login') {
            $key = $request->bearerToken();
            abort_unless($key && hash_equals(config('linkedin.device_hash'), hash('sha256', $key)), 401);
            abort_unless(in_array($ability, explode(',', config('linkedin.abilities')), true), 403);
        }
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Frame-Options', 'DENY');

        return $response;
    }
}
