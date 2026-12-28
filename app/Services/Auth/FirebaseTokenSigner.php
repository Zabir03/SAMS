<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Contracts\TokenSignerInterface;
use App\Exceptions\AuthenticationException;

/**
 * Adapter for firebase/php-jwt, used automatically when the package is present.
 *
 * The library is audited and widely deployed, which is what you want for token
 * verification. The one thing it will NOT do for you: `JWT::decode()` requires
 * you to name the algorithm, and passing the token's own `alg` there recreates
 * the confusion attack. This adapter hardcodes HS256, exactly as the built-in
 * signer does.
 */
final class FirebaseTokenSigner implements TokenSignerInterface
{
    private const ALGORITHM = 'HS256';

    public static function isAvailable(): bool
    {
        return class_exists(\Firebase\JWT\JWT::class);
    }

    public function name(): string
    {
        return 'firebase/php-jwt';
    }

    public function sign(array $claims, string $secret): string
    {
        return \Firebase\JWT\JWT::encode($claims, $secret, self::ALGORITHM);
    }

    public function verify(string $token, array $secrets): array
    {
        \Firebase\JWT\JWT::$leeway = 60;

        foreach ($secrets as $secret) {
            if ($secret === '' || $secret === null) {
                continue;
            }

            try {
                // The algorithm is supplied by US, never read from the token.
                $decoded = \Firebase\JWT\JWT::decode(
                    $token,
                    new \Firebase\JWT\Key($secret, self::ALGORITHM)
                );

                return json_decode(json_encode($decoded), true);
            } catch (\Throwable) {
                continue;   // try the previous secret during rotation
            }
        }

        throw new AuthenticationException('Invalid or expired token.');
    }
}
