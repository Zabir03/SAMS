<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Core\Env;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Exceptions\AuthenticationException;
use App\Services\Auth\AuthService;
use App\Services\Tenant\TenantContext;
use App\Support\ApiResponse;

/**
 * Authentication endpoints.
 *
 * ON REFRESH TOKEN DELIVERY: the refresh token is set as an HttpOnly, Secure,
 * SameSite=Strict cookie AND returned in the body. The cookie is the secure
 * path — JavaScript cannot read it, so an XSS bug cannot steal a long-lived
 * session. The body copy exists for mobile and API clients, which have no
 * cookie jar. Web clients should use the cookie and ignore the body value.
 *
 * The ACCESS token is only ever returned in the body, to be held in memory.
 * Never localStorage: an XSS bug would otherwise become account takeover.
 */
final class AuthController
{
    public function __construct(private readonly AuthService $auth) {}

    public function login(Request $request): Response
    {
        $data = Validator::make($request->all(), [
            'identifier' => 'required|string|max:191',
            'password'   => 'required|string|max:200',
        ], [
            'identifier.required' => 'Enter your email address or username.',
            'password.required'   => 'Enter your password.',
        ])->validate();

        $result = $this->auth->login($data['identifier'], $data['password'], $request);

        return $this->tokenResponse($result, 'Signed in successfully.');
    }

    public function refresh(Request $request): Response
    {
        // Cookie first (web), body second (mobile and API clients).
        $token = $_COOKIE['sams_refresh'] ?? $request->input('refresh_token');

        if (!is_string($token) || $token === '') {
            throw new AuthenticationException('No refresh token was provided.');
        }

        $result = $this->auth->refresh($token, $request);

        return $this->tokenResponse($result, 'Session refreshed.');
    }

    public function logout(Request $request): Response
    {
        $token = $_COOKIE['sams_refresh'] ?? $request->input('refresh_token');

        if (is_string($token) && $token !== '') {
            $this->auth->logout($token);
        }

        $this->clearRefreshCookie();

        // Always 200, even when no token was supplied. Logging out should never
        // fail — a client that cannot clear its session is worse off than one
        // that succeeds trivially.
        return ApiResponse::success(null, 'Signed out.');
    }

    public function logoutAll(Request $request): Response
    {
        /** @var TenantContext $context */
        $context = $request->attribute('tenant');

        $this->auth->logoutEverywhere($context->userId());
        $this->clearRefreshCookie();

        return ApiResponse::success(null, 'Signed out of all devices.');
    }

    public function changePassword(Request $request): Response
    {
        $data = Validator::make($request->all(), [
            'current_password' => 'required|string|max:200',
            'new_password'     => 'required|string|min:10|max:200',
        ])->validate();

        /** @var TenantContext $context */
        $context = $request->attribute('tenant');

        $this->auth->changePassword($context, $data['current_password'], $data['new_password']);
        $this->clearRefreshCookie();

        return ApiResponse::success(null,
            'Password changed. You have been signed out of all devices — please sign in again.');
    }

    /** The current user, their permissions, and their school's branding. */
    public function me(Request $request): Response
    {
        /** @var TenantContext $context */
        $context = $request->attribute('tenant');
        $user    = $request->attribute('auth_user');

        return ApiResponse::success([
            'user' => [
                'uid'        => $user['uid'],
                'first_name' => $user['first_name'],
                'last_name'  => $user['last_name'],
                'email'      => $user['email'],
                'role'       => $context->role(),
            ],
            'tenant' => $context->isPlatform() ? null : [
                'uid'  => $context->tenantUid(),
                'name' => $context->tenantName(),
            ],
            'academic_year_id' => $context->academicYearId(),
            'permissions'      => $context->permissions(),
            'impersonated'     => $context->isImpersonated(),
        ], 'Profile loaded.');
    }

    private function tokenResponse(array $result, string $message): Response
    {
        $this->setRefreshCookie($result['refresh']['token'], $result['refresh']['expires_in']);

        return ApiResponse::success([
            'user'          => $result['user'],
            'permissions'   => $result['permissions'],
            'access_token'  => $result['access']['token'],
            'token_type'    => 'Bearer',
            'expires_in'    => $result['access']['expires_in'],
            'refresh_token' => $result['refresh']['token'],
        ], $message);
    }

    private function setRefreshCookie(string $token, int $ttl): void
    {
        if (headers_sent()) {
            return;
        }

        setcookie('sams_refresh', $token, [
            'expires'  => time() + $ttl,
            'path'     => '/api/v1/auth',   // sent only to the auth endpoints
            'secure'   => (bool) Env::get('SESSION_SECURE_COOKIE', true),
            'httponly' => true,             // JavaScript cannot read it
            'samesite' => 'Strict',         // not sent on cross-site requests: CSRF defence
        ]);
    }

    private function clearRefreshCookie(): void
    {
        if (headers_sent()) {
            return;
        }

        setcookie('sams_refresh', '', [
            'expires'  => time() - 3600,
            'path'     => '/api/v1/auth',
            'secure'   => (bool) Env::get('SESSION_SECURE_COOKIE', true),
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
    }
}
