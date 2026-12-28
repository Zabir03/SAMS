<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Exceptions\ValidationException;

/**
 * Password hashing and strength policy.
 *
 * ON THE POLICY CHOICE: no forced symbol/digit/case composition rules. They
 * push people toward Password1! — predictable to a cracker and hard to
 * remember, so it gets written on a sticky note next to the school computer.
 * Length plus a blocklist of guessable words is measurably more effective, and
 * matches current NIST guidance.
 */
final class PasswordService
{
    /** Roles that must use a longer password. */
    private const ADMIN_ROLES = ['super_admin', 'school_admin', 'co_admin'];

    private const COMMON = [
        'password', 'passw0rd', '12345678', '123456789', 'qwerty', 'admin',
        'letmein', 'welcome', 'iloveyou', 'abc123', 'monkey', 'dragon',
        'sunshine', 'princess', 'football', 'changeme', 'superadmin',
        'school', 'teacher', 'student', 'sams', 'attendance',
    ];

    public function hash(string $plain): string
    {
        // Argon2id is memory-hard, which makes GPU and ASIC cracking expensive
        // in a way bcrypt is not. 64 MB per hash is comfortable for a login
        // rate of a few per second and painful for an offline attacker.
        if (defined('PASSWORD_ARGON2ID')) {
            return password_hash($plain, PASSWORD_ARGON2ID, [
                'memory_cost' => 65536,
                'time_cost'   => 4,
                'threads'     => 2,
            ]);
        }

        // Detected at runtime rather than assumed — some shared hosts build PHP
        // without Argon2, and guessing wrong means either a fatal error or
        // silently weaker hashing.
        return password_hash($plain, PASSWORD_BCRYPT, ['cost' => 12]);
    }

    public function verify(string $plain, string $hash): bool
    {
        return password_verify($plain, $hash);
    }

    /**
     * A dummy verify, run when no user matched.
     *
     * Without it, a login against an unknown address returns in ~1ms while a
     * login against a real address takes ~80ms doing the Argon2 work. That
     * difference is trivially measurable and turns the login endpoint into a
     * user-enumeration oracle — which, for a school, means confirming whether a
     * particular child attends.
     */
    public function fakeVerify(): void
    {
        static $dummy = null;

        $dummy ??= $this->hash('timing-equalisation-only-' . bin2hex(random_bytes(8)));

        password_verify('wrong-password-placeholder', $dummy);
    }

    public function needsRehash(string $hash): bool
    {
        if (defined('PASSWORD_ARGON2ID')) {
            return password_needs_rehash($hash, PASSWORD_ARGON2ID, [
                'memory_cost' => 65536, 'time_cost' => 4, 'threads' => 2,
            ]);
        }

        return password_needs_rehash($hash, PASSWORD_BCRYPT, ['cost' => 12]);
    }

    /**
     * Validate strength. Throws with every problem at once rather than one at a
     * time, so the user is not sent round the loop repeatedly.
     *
     * @param array<string> $personal Name, email, school name — anything an
     *                                attacker would guess first.
     * @throws ValidationException
     */
    public function validate(string $password, string $role = 'student', array $personal = []): void
    {
        $errors  = [];
        $minimum = in_array($role, self::ADMIN_ROLES, true) ? 12 : 10;

        if (mb_strlen($password) < $minimum) {
            $errors[] = "Password must be at least {$minimum} characters.";
        }

        if (mb_strlen($password) > 200) {
            // Not a strength rule — a defence against a very long input forcing
            // an expensive hash. Argon2 cost is bounded by parameters, but the
            // memory copy is not free.
            $errors[] = 'Password may not be longer than 200 characters.';
        }

        $lower = mb_strtolower($password);

        foreach (self::COMMON as $common) {
            if (str_contains($lower, $common)) {
                $errors[] = "Password contains the common word '{$common}'. Choose something less guessable.";
                break;
            }
        }

        foreach ($personal as $item) {
            $item = trim(mb_strtolower((string) $item));

            if ($item !== '' && mb_strlen($item) >= 4 && str_contains($lower, $item)) {
                $errors[] = 'Password must not contain your name, email or school name.';
                break;
            }
        }

        if (preg_match('/^(.)\1+$/u', $password)) {
            $errors[] = 'Password cannot be a single repeated character.';
        }

        if (preg_match('/^(0123|1234|2345|3456|4567|5678|6789|abcd|qwer)/i', $password)) {
            $errors[] = 'Password cannot start with a simple sequence.';
        }

        if ($errors !== []) {
            throw (new ValidationException('The password is not strong enough.'))
                ->withErrors(['password' => $errors]);
        }
    }

    /** A readable temporary password for admin-created accounts. */
    public function generateTemporary(): string
    {
        $words = ['maple', 'river', 'stone', 'cloud', 'ember', 'harbor', 'willow', 'cedar',
                  'meadow', 'summit', 'copper', 'lantern'];

        return sprintf(
            '%s-%s-%d',
            $words[random_int(0, count($words) - 1)],
            $words[random_int(0, count($words) - 1)],
            random_int(1000, 9999)
        );
    }
}
