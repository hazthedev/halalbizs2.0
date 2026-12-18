<?php

namespace App\Http\Controllers\Api;

use App\Http\Api\ApiResponse;
use App\Http\Controllers\AppWebSignInController;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Services\AccountDeletionService;
use App\Settings\GeneralSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * The signed-in user's own profile (mobile plan §4). Same rules as the web
 * Account/Profile component, minus the browser-only bits.
 */
class MeController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return ApiResponse::ok(new UserResource($request->user()));
    }

    public function update(Request $request, GeneralSettings $settings): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'preferred_locale' => ['sometimes', 'required', Rule::in($settings->enabled_locales)],
        ]);

        $user = $request->user();

        if (array_key_exists('phone', $data)) {
            $data['phone'] = $data['phone'] ?: null;

            // A different number is a different phone — verification resets.
            if ($data['phone'] !== $user->phone) {
                $data['phone_verified_at'] = null;
            }
        }

        $user->update($data);

        return ApiResponse::ok(new UserResource($user->fresh()));
    }

    public function password(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ], [
            'current_password.current_password' => __('That doesn\'t match your current password — try again.'),
        ]);

        $user = $request->user();
        $device = $user->currentAccessToken()->name;
        $user->update(['password' => $data['password'], 'password_set_at' => now()]);

        // Every token dies, this one included (it may have been copied). The
        // device that changed the password continues on a fresh token.
        $user->revokeAppAccess();

        return ApiResponse::ok(['token' => $user->createToken($device)->plainTextToken]);
    }

    /**
     * Apple 5.1.1(v) / Google Play account deletion in-app: the web's PDPA
     * flow (which also revokes every token and device token).
     */
    public function destroy(Request $request, AccountDeletionService $deletion): JsonResponse
    {
        $request->validate([
            'password' => ['required', 'current_password'],
        ], [
            'password.current_password' => __('That doesn\'t match your current password — try again.'),
        ]);

        $user = $request->user();

        if (($blocker = $deletion->deleteUnlessBlocked($user)) !== null) {
            return ApiResponse::error('account_deletion_blocked', $blocker, 409);
        }

        return ApiResponse::ok(null);
    }

    /** A 5-minute, single-use URL that signs this user into the web and opens `to` (AppWebSignInController). */
    public function webSignInLink(Request $request): JsonResponse
    {
        $data = $request->validate([
            'to' => ['required', Rule::in(array_keys(AppWebSignInController::DESTINATIONS))],
            'id' => ['required_if:to,'.implode(',', AppWebSignInController::SUB_ORDER_DESTINATIONS), 'nullable', 'integer'],
        ]);
        $to = $data['to'];
        $id = in_array($to, AppWebSignInController::SUB_ORDER_DESTINATIONS, true) ? (int) $data['id'] : null;

        if (! AppWebSignInController::allowed($request->user())) {
            return ApiResponse::error('forbidden', __('Admin accounts sign in on the website.'), 403);
        }

        // A buyer-only (Muslim Hub partner) token opens buyer pages only, and never a seller's web session.
        if ($request->user()->usesBuyerOnlyToken()
            && (! in_array($to, AppWebSignInController::BUYER_DESTINATIONS, true) || $request->user()->hasRole('seller'))) {
            return ApiResponse::error('buyer_token', __('This sign-in can only buy. Use the HalalBizs website for this page.'), 403);
        }

        // Another buyer's order is "not found", as everywhere else in the API.
        abort_if($id !== null && ! AppWebSignInController::ownsSubOrder($request->user(), $id), 404);

        return ApiResponse::ok(AppWebSignInController::issue($request->user(), $to, $id));
    }
}
