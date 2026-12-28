<?php

declare(strict_types=1);

/**
 * ═══════════════════════════════════════════════════════════════════════════
 * AUTHENTICATION AND JWT ATTACK TESTS
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * These are adversarial. Each test forges, tampers with, or replays a token the
 * way an attacker would, and asserts the application refuses it.
 *
 * A passing suite here is not proof of security — but a failing one is proof of
 * its absence, and every failure is an authentication bypass.
 */

use App\Core\Config;
use App\Core\Database;
use App\Core\Env;
use App\Core\Logger;
use App\Core\Request;
use App\Exceptions\AuthenticationException;
use App\Exceptions\RateLimitException;
use App\Exceptions\ValidationException;
use App\Repositories\AuthUserRepository;
use App\Services\Auth\AuthService;
use App\Services\Auth\HmacTokenSigner;
use App\Services\Auth\LoginThrottleService;
use App\Services\Auth\PasswordService;
use App\Services\Auth\TokenService;

return static function (TestRunner $t): void {

    Env::load(SAMS_ROOT . '/.env');
    Config::load(SAMS_ROOT . '/config');

    $db     = new Database(Config::get('database', []));
    $logger = new Logger(SAMS_ROOT . '/storage/logs', 'test', 'test');
    $signer = new HmacTokenSigner();
    $secret = (string) Env::get('JWT_SECRET', '');

    $tokens    = new TokenService($db, $logger, $signer);
    $users     = new AuthUserRepository($db);
    $passwords = new PasswordService();
    $throttle  = new LoginThrottleService($db);
    $auth      = new AuthService($users, $tokens, $passwords, $throttle, $logger);

    $demoUser = $users->findForLogin('admin@demoschool.test');

    if ($demoUser === null) {
        echo "\n  \033[33mSKIPPED: auth tests need the demo data. Run: php database/seed.php --demo\033[0m\n";

        return;
    }

    $request = static fn(): Request => Request::make('POST', '/api/v1/auth/login');

    // ═══════════════════════════════════════════════════════════════════
    $t->suite('JWT — the classic attacks');

    $t->test('a valid token verifies', function (TestRunner $t) use ($tokens, $demoUser): void {
        $issued = $tokens->issueAccessToken($demoUser, 'school_admin');
        $claims = $tokens->verifyAccessToken($issued['token']);

        $t->assertSame($demoUser['uid'], $claims['sub']);
        $t->assertSame('access', $claims['typ']);
    });

    $t->test('THE alg:none ATTACK is rejected',
        function (TestRunner $t) use ($tokens, $demoUser, $secret, $signer): void {
            // Forge a token with the signature stripped and alg set to none —
            // the single most common JWT vulnerability in the wild.
            $b64 = static fn(array $d): string
                => rtrim(strtr(base64_encode(json_encode($d)), '+/', '-_'), '=');

            $header  = $b64(['typ' => 'JWT', 'alg' => 'none']);
            $payload = $b64([
                'iss' => Env::get('JWT_ISSUER'), 'aud' => Env::get('JWT_AUDIENCE'),
                'sub' => $demoUser['uid'], 'tid' => $demoUser['tenant_id'],
                'rol' => 'super_admin',                  // privilege escalation attempt
                'typ' => 'access', 'jti' => 'forged', 'ver' => 1,
                'iat' => time(), 'exp' => time() + 3600,
            ]);

            $t->assertThrows(AuthenticationException::class,
                static fn() => $tokens->verifyAccessToken("{$header}.{$payload}."),
                'CRITICAL: an alg:none token was accepted — full authentication bypass');

            // And with a fabricated signature attached.
            $t->assertThrows(AuthenticationException::class,
                static fn() => $tokens->verifyAccessToken("{$header}.{$payload}.anything"));
        });

    $t->test('a tampered payload is rejected', function (TestRunner $t) use ($tokens, $demoUser): void {
        $issued = $tokens->issueAccessToken($demoUser, 'student');
        [$header, $payload, $signature] = explode('.', $issued['token']);

        // Escalate 'student' to 'super_admin' while keeping the real signature.
        $claims        = json_decode(base64_decode(strtr($payload, '-_', '+/') . '=='), true);
        $claims['rol'] = 'super_admin';
        $forged        = rtrim(strtr(base64_encode(json_encode($claims)), '+/', '-_'), '=');

        $t->assertThrows(AuthenticationException::class,
            static fn() => $tokens->verifyAccessToken("{$header}.{$forged}.{$signature}"),
            'CRITICAL: a tampered payload was accepted');
    });

    $t->test('a token signed with the wrong secret is rejected',
        function (TestRunner $t) use ($tokens, $demoUser, $signer): void {
            $forged = $signer->sign([
                'iss' => Env::get('JWT_ISSUER'), 'aud' => Env::get('JWT_AUDIENCE'),
                'sub' => $demoUser['uid'], 'tid' => $demoUser['tenant_id'], 'rol' => 'super_admin',
                'typ' => 'access', 'jti' => 'x', 'ver' => 1, 'iat' => time(), 'exp' => time() + 3600,
            ], str_repeat('attacker-guessed-secret-padding!', 2));

            $t->assertThrows(AuthenticationException::class,
                static fn() => $tokens->verifyAccessToken($forged));
        });

    $t->test('an expired token is rejected', function (TestRunner $t) use ($tokens, $demoUser, $signer, $secret): void {
        $expired = $signer->sign([
            'iss' => Env::get('JWT_ISSUER'), 'aud' => Env::get('JWT_AUDIENCE'),
            'sub' => $demoUser['uid'], 'tid' => $demoUser['tenant_id'], 'rol' => 'school_admin',
            'typ' => 'access', 'jti' => 'x', 'ver' => 1,
            'iat' => time() - 7200, 'exp' => time() - 3600,
        ], $secret);

        $t->assertThrows(AuthenticationException::class,
            static fn() => $tokens->verifyAccessToken($expired));
    });

    $t->test('a token with NO expiry is rejected', function (TestRunner $t) use ($tokens, $demoUser, $signer, $secret): void {
        // "No exp" must not be read as "never expires" — that is an immortal token.
        $eternal = $signer->sign([
            'iss' => Env::get('JWT_ISSUER'), 'aud' => Env::get('JWT_AUDIENCE'),
            'sub' => $demoUser['uid'], 'tid' => $demoUser['tenant_id'], 'rol' => 'school_admin',
            'typ' => 'access', 'jti' => 'x', 'ver' => 1, 'iat' => time(),
        ], $secret);

        $t->assertThrows(AuthenticationException::class,
            static fn() => $tokens->verifyAccessToken($eternal));
    });

    $t->test('a token from another issuer or audience is rejected',
        function (TestRunner $t) use ($tokens, $demoUser, $signer, $secret): void {
            // A staging deployment sharing the secret must not mint tokens here.
            $foreign = $signer->sign([
                'iss' => 'https://someone-elses-app.test', 'aud' => Env::get('JWT_AUDIENCE'),
                'sub' => $demoUser['uid'], 'tid' => $demoUser['tenant_id'], 'rol' => 'school_admin',
                'typ' => 'access', 'jti' => 'x', 'ver' => 1, 'iat' => time(), 'exp' => time() + 3600,
            ], $secret);

            $t->assertThrows(AuthenticationException::class,
                static fn() => $tokens->verifyAccessToken($foreign));
        });

    $t->test('a refresh token cannot be presented as an access token',
        function (TestRunner $t) use ($tokens, $demoUser, $signer, $secret): void {
            $wrongType = $signer->sign([
                'iss' => Env::get('JWT_ISSUER'), 'aud' => Env::get('JWT_AUDIENCE'),
                'sub' => $demoUser['uid'], 'tid' => $demoUser['tenant_id'], 'rol' => 'school_admin',
                'typ' => 'refresh', 'jti' => 'x', 'ver' => 1, 'iat' => time(), 'exp' => time() + 3600,
            ], $secret);

            $t->assertThrows(AuthenticationException::class,
                static fn() => $tokens->verifyAccessToken($wrongType));
        });

    $t->test('malformed tokens are rejected without a crash', function (TestRunner $t) use ($tokens): void {
        foreach (['', 'not-a-token', 'a.b', 'a.b.c.d', '...', 'ä.ö.ü',
                  base64_encode('nonsense')] as $garbage) {
            $t->assertThrows(AuthenticationException::class,
                static fn() => $tokens->verifyAccessToken($garbage),
                "Malformed input '{$garbage}' did not raise AuthenticationException");
        }
    });

    $t->test('a short JWT secret is refused outright', function (TestRunner $t) use ($signer): void {
        // A weak secret is brute-forceable offline; issuing with one is worse
        // than failing, because it looks secure.
        $t->assertThrows(LogicException::class,
            static fn() => $signer->sign(['exp' => time() + 60], 'too-short'));
    });

    // ═══════════════════════════════════════════════════════════════════
    $t->suite('Login flow');

    $t->test('correct credentials succeed and return tokens',
        function (TestRunner $t) use ($auth, $request): void {
            $result = $auth->login('admin@demoschool.test', 'Demo@Pass123', $request());

            $t->assertTrue(isset($result['access']['token']));
            $t->assertTrue(isset($result['refresh']['token']));
            $t->assertSame('school_admin', $result['user']['role']);
            $t->assertTrue(count($result['permissions']) > 50, 'School admin should hold many permissions');
        });

    $t->test('the response contains no password material',
        function (TestRunner $t) use ($auth, $request): void {
            $result = $auth->login('admin@demoschool.test', 'Demo@Pass123', $request());
            $json   = json_encode($result);

            $t->assertFalse(str_contains($json, 'password_hash'), 'LEAK: password_hash in the response');
            $t->assertFalse(str_contains($json, '$argon'), 'LEAK: a password hash in the response');
            $t->assertFalse(str_contains($json, 'Demo@Pass123'), 'LEAK: the plaintext password echoed back');
        });

    $t->test('a wrong password and an unknown user give the SAME message',
        function (TestRunner $t) use ($auth, $request): void {
            $wrongPassword = null;
            $unknownUser   = null;

            try { $auth->login('admin@demoschool.test', 'WrongPassword123', $request()); }
            catch (AuthenticationException $e) { $wrongPassword = $e->getMessage(); }

            try { $auth->login('nobody@nowhere.test', 'WrongPassword123', $request()); }
            catch (AuthenticationException $e) { $unknownUser = $e->getMessage(); }

            $t->assertNotNull($wrongPassword);
            $t->assertSame($wrongPassword, $unknownUser,
                'LEAK: the login endpoint reveals whether an account exists');
        });

    $t->test('an unknown user still costs a password hash (timing defence)',
        function (TestRunner $t) use ($auth, $request): void {
            // Not asserting a precise duration — CI timing is noisy. Asserting
            // that the unknown-user path is not near-instant, which is what a
            // missing fakeVerify() would produce.
            $start = microtime(true);

            try { $auth->login('definitely-nobody@nowhere.test', 'x', $request()); }
            catch (AuthenticationException) {}

            $elapsed = (microtime(true) - $start) * 1000;

            $t->assertTrue($elapsed > 5,
                sprintf('Unknown-user login returned in %.2fms — too fast, enumeration is possible', $elapsed));
        });

    $t->test('repeated failures trigger the throttle', function (TestRunner $t) use ($auth, $db, $request): void {
        $db->write()->exec("DELETE FROM rate_limits WHERE bucket_key LIKE 'login:%throttle-victim%'");

        $threw = false;

        for ($i = 0; $i < 8; $i++) {
            try {
                $auth->login('throttle-victim@demoschool.test', 'wrong', $request());
            } catch (RateLimitException) {
                $threw = true;
                break;
            } catch (AuthenticationException) {
                // expected for the first few
            }
        }

        $t->assertTrue($threw, 'Brute-force throttling never engaged after 8 attempts');
        $db->write()->exec("DELETE FROM rate_limits WHERE bucket_key LIKE 'login:%throttle-victim%'");
    });

    // ═══════════════════════════════════════════════════════════════════
    $t->suite('Refresh token rotation and reuse detection');

    $t->test('a refresh token rotates into a new pair', function (TestRunner $t) use ($auth, $request, $db): void {
        $db->write()->exec("DELETE FROM rate_limits WHERE bucket_key LIKE 'login:%'");

        $login     = $auth->login('admin@demoschool.test', 'Demo@Pass123', $request());
        $refreshed = $auth->refresh($login['refresh']['token'], $request());

        $t->assertTrue(isset($refreshed['access']['token']));
        $t->assertFalse($refreshed['refresh']['token'] === $login['refresh']['token'],
            'The refresh token was not rotated');
        $t->assertSame($login['refresh']['family_id'], $refreshed['refresh']['family_id'],
            'The family id changed — reuse detection would be broken across the chain');
    });

    $t->test('REUSE DETECTION: replaying an old token kills the whole family',
        function (TestRunner $t) use ($auth, $request, $db): void {
            $db->write()->exec("DELETE FROM rate_limits WHERE bucket_key LIKE 'login:%'");

            $login = $auth->login('admin@demoschool.test', 'Demo@Pass123', $request());
            $old   = $login['refresh']['token'];

            $rotated = $auth->refresh($old, $request());          // legitimate use
            $new     = $rotated['refresh']['token'];

            // The attacker now replays the stolen (already-rotated) token.
            $t->assertThrows(AuthenticationException::class,
                static fn() => $auth->refresh($old, $request()),
                'A rotated refresh token was accepted a second time');

            // ...and the legitimate user's CURRENT token must also be dead,
            // because we cannot tell which party was the thief.
            $t->assertThrows(AuthenticationException::class,
                static fn() => $auth->refresh($new, $request()),
                'The token family was not revoked after reuse was detected');
        });

    $t->test('a revoked refresh token cannot be used', function (TestRunner $t) use ($auth, $request, $db): void {
        $db->write()->exec("DELETE FROM rate_limits WHERE bucket_key LIKE 'login:%'");

        $login = $auth->login('admin@demoschool.test', 'Demo@Pass123', $request());
        $auth->logout($login['refresh']['token']);

        $t->assertThrows(AuthenticationException::class,
            static fn() => $auth->refresh($login['refresh']['token'], $request()));
    });

    $t->test('logout-all bumps token_version, killing every issued access token',
        function (TestRunner $t) use ($auth, $tokens, $users, $request, $db): void {
            $db->write()->exec("DELETE FROM rate_limits WHERE bucket_key LIKE 'login:%'");

            $login  = $auth->login('admin@demoschool.test', 'Demo@Pass123', $request());
            $before = $users->findForLogin('admin@demoschool.test');

            // The access token still verifies cryptographically...
            $claims = $tokens->verifyAccessToken($login['access']['token']);
            $t->assertSame((int) $before['token_version'], (int) $claims['ver']);

            $auth->logoutEverywhere((int) $before['id']);

            // ...but the version no longer matches the user row, which is what
            // AuthenticateMiddleware checks. One UPDATE ends every session.
            $after = $users->findForLogin('admin@demoschool.test');
            $t->assertFalse((int) $after['token_version'] === (int) $claims['ver'],
                'token_version did not change — logout-all does not actually revoke access tokens');
        });

    // ═══════════════════════════════════════════════════════════════════
    $t->suite('Password policy');

    $t->test('hashes use Argon2id and never repeat', function (TestRunner $t) use ($passwords): void {
        $a = $passwords->hash('CorrectHorseBattery9');
        $b = $passwords->hash('CorrectHorseBattery9');

        $t->assertFalse($a === $b, 'Identical passwords produced identical hashes — the salt is missing');
        $t->assertTrue($passwords->verify('CorrectHorseBattery9', $a));
        $t->assertFalse($passwords->verify('CorrectHorseBattery8', $a));

        if (defined('PASSWORD_ARGON2ID')) {
            $t->assertTrue(str_starts_with($a, '$argon2id$'), 'Not an Argon2id hash');
        }
    });

    $t->test('weak passwords are refused', function (TestRunner $t) use ($passwords): void {
        foreach (['short', 'password123', 'aaaaaaaaaaaa', '12345678901', 'schoolschool'] as $weak) {
            $t->assertThrows(ValidationException::class,
                static fn() => $passwords->validate($weak, 'school_admin'),
                "Weak password '{$weak}' was accepted");
        }
    });

    $t->test('a password containing the user\'s own details is refused',
        function (TestRunner $t) use ($passwords): void {
            $t->assertThrows(ValidationException::class,
                static fn() => $passwords->validate('rajesh-sharma-2026', 'faculty',
                    ['Rajesh', 'Sharma', 'rajesh@school.test']));
        });

    $t->test('admins need a longer password than students', function (TestRunner $t) use ($passwords): void {
        // 11 characters: fine for a student, short for an admin.
        $passwords->validate('Tigerfish11', 'student');

        $t->assertThrows(ValidationException::class,
            static fn() => $passwords->validate('Tigerfish11', 'school_admin'));
    });

    $t->test('a strong password is accepted', function (TestRunner $t) use ($passwords): void {
        $passwords->validate('Marigold-Kettle-Ravine-42', 'super_admin');
        $t->assertTrue(true);
    });
};
