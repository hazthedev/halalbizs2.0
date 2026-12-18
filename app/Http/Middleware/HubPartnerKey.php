<?php

namespace App\Http\Middleware;

use App\Http\Api\ApiResponse;
use App\Services\HubPartnerLinker;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Muslim Hub partner API guard (alias `partner.hub`): `Authorization: Bearer
 * <HUB_PARTNER_KEY>` compared in constant time with config('services.hub.
 * partner_key'). A missing or short configured key refuses everything, so an
 * unset .env never opens the routes. Refusals write one audit line (never the
 * presented key).
 */
class HubPartnerKey
{
    public const MIN_KEY_LENGTH = 32;

    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('services.hub.partner_key');
        $given = (string) $request->bearerToken();

        if (strlen($expected) < self::MIN_KEY_LENGTH || $given === '' || ! hash_equals($expected, $given)) {
            HubPartnerLinker::audit(
                (string) ($request->route('hubUserId') ?? $request->input('hub_user_id') ?? ''),
                (string) ($request->route()?->getName() ?? 'unknown'),
                'unauthorized',
            );

            return ApiResponse::error('unauthenticated', __('Partner key missing or wrong.'), 401);
        }

        return $next($request);
    }
}
