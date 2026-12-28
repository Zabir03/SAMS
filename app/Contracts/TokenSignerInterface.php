<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * Signs and verifies JWTs.
 *
 * This interface exists so the signing implementation is a swap, not a rewrite.
 * Two implementations ship:
 *
 *   HmacTokenSigner     — hand written, no dependencies, used when Composer
 *                         has not run (shared hosting without SSH).
 *   FirebaseTokenSigner — wraps firebase/php-jwt, used automatically when the
 *                         package is installed.
 *
 * TokenService picks the Firebase one if it is available. Token verification is
 * exactly the code where a subtle mistake becomes a full authentication bypass,
 * so an audited library is preferred whenever it is present.
 */
interface TokenSignerInterface
{
    /** @param array<string,mixed> $claims */
    public function sign(array $claims, string $secret): string;

    /**
     * Verify signature, algorithm, expiry and not-before.
     *
     * @param string[] $secrets Current secret first, then any previous secret
     *                          still inside its rotation window.
     * @return array<string,mixed> The decoded claims.
     * @throws \App\Exceptions\AuthenticationException on ANY failure.
     */
    public function verify(string $token, array $secrets): array;

    public function name(): string;
}
