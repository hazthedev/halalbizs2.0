<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Session\Middleware\AuthenticateSession;

class AuthenticateBrowserSession extends AuthenticateSession
{
    public function handle($request, Closure $next)
    {
        // HB-G192: suspension ends the browser session on the next request,
        // the web twin of ApiNotSuspended. The user is already resolved for
        // the parent's password check, so this adds no query. logout() (not
        // logoutCurrentDevice) cycles remember_token, so a remember-me cookie
        // on any device stops signing the account back in.
        if ($request->hasSession() && $request->user()?->isSuspended()) {
            $this->guard()->logout();
            $request->session()->invalidate();

            throw new AuthenticationException(
                'Unauthenticated.', [$this->auth->getDefaultDriver()], $this->redirectTo($request)
            );
        }

        return parent::handle($request, $next);
    }

    protected function storePasswordHashInSession($request)
    {
        // Pre-upgrade sessions have no password proof. Require a fresh login
        // rather than blessing a possibly compromised session after recovery.
        if (! $request->session()->has('password_hash_'.$this->auth->getDefaultDriver())
            && $request->session()->has($this->guard()->getName())) {
            $this->logout($request);
        }

        parent::storePasswordHashInSession($request);
    }
}
