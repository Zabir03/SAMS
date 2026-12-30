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
 * SameSite=Strict cookie for browsers. Native clients can request body
 * delivery at login with X-SAMS-Token-Delivery: body and send the token
 * in the refresh request body.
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

        $bodyDelivery = $request->header('x-sams-token-delivery') === 'body';

        return $this->tokenResponse($result, 'Signed in successfully.', $bodyDelivery);
    }

    public function refresh(Request $request): Response
    {
        // Cookie first (web), body second (mobile and API clients).
        $cookieToken = $_COOKIE['sams_refresh'] ?? null;
        $token = $cookieToken ?? ($request->body['refresh_token'] ?? null);

        if (!is_string($token) || $token === '') {
            throw new AuthenticationException('No refresh token was provided.');
        }

        $result = $this->auth->refresh($token, $request);

        return $this->tokenResponse($result, 'Session refreshed.', $cookieToken === null);
    }

    public function logout(Request $request): Response
    {
        $token = $_COOKIE['sams_refresh'] ?? ($request->body['refresh_token'] ?? null);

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

    private function tokenResponse(array $result, string $message, bool $bodyDelivery = false): Response
    {
        if (!$bodyDelivery) {
            $this->setRefreshCookie($result['refresh']['token'], $result['refresh']['expires_in']);
        }

        $data = [
            'user'          => $result['user'],
            'permissions'   => $result['permissions'],
            'access_token'  => $result['access']['token'],
            'token_type'    => 'Bearer',
            'expires_in'    => $result['access']['expires_in'],
        ];

        if ($bodyDelivery) {
            $data['refresh_token'] = $result['refresh']['token'];
        }

        return ApiResponse::success($data, $message);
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
