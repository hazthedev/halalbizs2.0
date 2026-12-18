<?php

namespace App\Http\Controllers\Api\Partner;

use App\Exceptions\HubPartnerRefusal;
use App\Http\Api\ApiResponse;
use App\Http\Controllers\Controller;
use App\Services\HubPartnerLinker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Muslim Hub partner API (docs/API.md "Partner: Muslim Hub"): server-to-server
 * account linking for the Hub. Guarded by `throttle:hub-partner` and
 * `partner.hub` (shared bearer key); every call writes one audit line.
 */
class HubController extends Controller
{
    public const HUB_USER_ID_PATTERN = '[A-Za-z0-9_-]{1,64}';

    public function __construct(private readonly HubPartnerLinker $linker) {}

    public function link(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'name' => ['required', 'string', 'max:255'],
            'hub_user_id' => ['required', 'string', 'regex:/^'.self::HUB_USER_ID_PATTERN.'$/'],
            'email_verified_at' => ['required', 'date'],
            'phone' => ['nullable', 'string', 'max:30'],
        ]);

        return $this->guarded($data['hub_user_id'], 'link', function () use ($data) {
            $r = $this->linker->link($data);
            HubPartnerLinker::audit($data['hub_user_id'], 'link', $r['created'] ? 'created' : 'existing', $r['user']->id);

            return ApiResponse::ok([
                'halalbizs_user_id' => $r['user']->id,
                'token' => $r['token'],
                'created' => $r['created'],
            ], null, $r['created'] ? 201 : 200);
        });
    }

    public function token(string $hubUserId): JsonResponse
    {
        return $this->guarded($hubUserId, 'token', function () use ($hubUserId) {
            $r = $this->linker->reissue($hubUserId);
            HubPartnerLinker::audit($hubUserId, 'token', 'issued', $r['user']->id);

            return ApiResponse::ok(['halalbizs_user_id' => $r['user']->id, 'token' => $r['token']]);
        });
    }

    public function unlink(string $hubUserId): JsonResponse
    {
        $revoked = $this->linker->unlink($hubUserId);
        HubPartnerLinker::audit($hubUserId, 'unlink', $revoked > 0 ? 'revoked' : 'nothing_linked');

        return ApiResponse::ok(['revoked' => $revoked]);
    }

    private function guarded(string $hubUserId, string $action, callable $run): JsonResponse
    {
        try {
            return $run();
        } catch (HubPartnerRefusal $e) {
            HubPartnerLinker::audit($hubUserId, $action, $e->errorCode);

            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        }
    }
}
