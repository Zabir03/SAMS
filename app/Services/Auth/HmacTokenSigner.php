<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Contracts\TokenSignerInterface;
use App\Exceptions\AuthenticationException;

/**
 * HS256 JWT signer with no external dependency.
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * THE THREE CLASSIC JWT VULNERABILITIES, AND HOW EACH IS CLOSED HERE
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * 1. THE `alg: none` ATTACK
 *    An attacker sets the header to {"alg":"none"} and strips the signature.
 *    A naive verifier reads `alg` FROM THE TOKEN to decide how to check it,
 *    finds "none", and accepts anything.
 *    CLOSED: this class only ever computes HS256, and REJECTS any token whose
 *    header does not say exactly "HS256". The token never chooses the
 *    algorithm — see verify().
 *
 * 2. ALGORITHM CONFUSION (HS256 / RS256)
 *    Where a server accepts both, an attacker takes the public RSA key,
 *    re-signs the token with HMAC using that public key as the shared secret,
 *    and sets alg to HS256.
 *    CLOSED: only one algorithm is supported. There is nothing to confuse.
 *
 * 3. TIMING ATTACKS ON SIGNATURE COMPARISON
 *    `==` returns early on the first differing byte, leaking the correct
 *    signature one byte at a time to an attacker who can measure response
 *    times precisely.
 *    CLOSED: hash_equals(), which always compares every byte.
 *
 * Also: base64url decoding is STRICT. A permissive decoder silently ignores
 * invalid characters, which lets two different token strings decode to the
 * same payload — and only one of them was signed.
 */
final class HmacTokenSigner implements TokenSignerInterface
{
    private const ALGORITHM = 'HS256';
    private const HASH      = 'sha256';

    /** Tolerance for clock skew between servers, in seconds. */
    private const LEEWAY = 60;

    public function name(): string
    {
        return 'hmac-builtin';
    }

    public function sign(array $claims, string $secret): string
    {
        if (strlen($secret) < 32) {
            // A short secret is brute-forceable offline. Refuse rather than
            // issue a token that only looks secure.
            throw new \LogicException(
                'JWT_SECRET must be at least 32 bytes. Generate one with: openssl rand -base64 48'
            );
        }

        $header  = $this->encode(json_encode(['typ' => 'JWT', 'alg' => self::ALGORITHM], JSON_THROW_ON_ERROR));
        $payload = $this->encode(json_encode($claims, JSON_THROW_ON_ERROR));
        $signing = $header . '.' . $payload;

        return $signing . '.' . $this->encode(hash_hmac(self::HASH, $signing, $secret, true));
    }

    public function verify(string $token, array $secrets): array
    {
        $parts = explode('.', $token);

        if (count($parts) !== 3) {
            throw new AuthenticationException('Malformed token.');
        }

        [$encodedHeader, $encodedPayload, $encodedSignature] = $parts;

        $header = json_decode($this->decode($encodedHeader), true);

        if (!is_array($header)) {
            throw new AuthenticationException('Malformed token header.');
        }

        // THE CRITICAL CHECK. The algorithm is PINNED, not read from the token.
        // If this line ever becomes `$alg = $header['alg']`, the application is
        // fully bypassable.
        if (($header['alg'] ?? null) !== self::ALGORITHM) {
            throw new AuthenticationException('Unsupported token algorithm.');
        }

        $signing   = $encodedHeader . '.' . $encodedPayload;
        $signature = $this->decode($encodedSignature);
        $valid     = false;

        // Every candidate secret is tried, and ALL of them are checked even
        // after a match. Returning early on the first hit would leak, through
        // timing, which key signed the token during a rotation window.
        foreach ($secrets as $secret) {
            if ($secret === '' || $secret === null) {
                continue;
            }

            $expected = hash_hmac(self::HASH, $signing, $secret, true);

            if (hash_equals($expected, $signature)) {
                $valid = true;
            }
        }

        if (!$valid) {
            throw new AuthenticationException('Invalid token signature.');
        }

        $claims = json_decode($this->decode($encodedPayload), true);

        if (!is_array($claims)) {
            throw new AuthenticationException('Malformed token payload.');
        }

        $now = time();

        if (isset($claims['nbf']) && $now + self::LEEWAY < (int) $claims['nbf']) {
            throw new AuthenticationException('Token is not valid yet.');
        }

        if (!isset($claims['exp'])) {
            // A token with no expiry never dies. Refuse it outright rather than
            // treating "no exp" as "never expires".
            throw new AuthenticationException('Token has no expiry.');
        }

        if ($now - self::LEEWAY >= (int) $claims['exp']) {
            throw new AuthenticationException('Token has expired.');
        }

        return $claims;
    }

    private function encode(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    /** Strict base64url decode — invalid characters are an error, not noise. */
    private function decode(string $encoded): string
    {
        $padded  = strtr($encoded, '-_', '+/');
        $padding = strlen($padded) % 4;

        if ($padding > 0) {
            $padded .= str_repeat('=', 4 - $padding);
        }

        $decoded = base64_decode($padded, true);   // strict = true

        if ($decoded === false) {
            throw new AuthenticationException('Malformed token encoding.');
        }

        return $decoded;
    }
}
