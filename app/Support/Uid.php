<?php

declare(strict_types=1);

namespace App\Support;

/**
 * ULID generator — the public identifier used in every URL and API response.
 *
 * WHY NOT expose the auto-increment id?
 *   1. Enumeration. /students/1, /students/2 tells an attacker exactly how many
 *      students exist and lets them walk the whole table. With a ULID, guessing
 *      a valid id is computationally hopeless.
 *   2. Business intelligence leakage. Sequential invoice ids tell a competitor
 *      your customer count and growth rate.
 *
 * WHY ULID rather than UUIDv4?
 *   A ULID is time-ordered. Its first 48 bits are a millisecond timestamp, so
 *   ULIDs generated in sequence are lexicographically sortable and land in
 *   ADJACENT places in a B-tree index. Random UUIDv4s scatter across the index,
 *   which fragments pages and slows inserts badly on a table the size of
 *   attendance_records. Same collision resistance, far better index behaviour.
 *
 * Format: 26 characters, Crockford base32 (no I, L, O or U — nothing that can
 * be misread over the phone by a school office).
 *   01JAKX9PZ4  QK7N2R8V3M5T6W
 *   └ 10 chars ┘└─ 16 chars ──┘
 *    timestamp    randomness
 */
final class Uid
{
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    private const LENGTH   = 26;

    /** Last millisecond seen, for monotonic generation within the same ms. */
    private static int $lastTime = 0;

    /** @var int[] Last randomness, as 16 base32 indexes. */
    private static array $lastRandom = [];

    /**
     * Generate a new ULID.
     *
     * Monotonic within a millisecond: if called twice in the same millisecond,
     * the randomness is incremented rather than regenerated, so the second ULID
     * still sorts after the first. This matters when a bulk insert writes 45
     * attendance records in one transaction and you want them to keep order.
     */
    public static function generate(): string
    {
        $time = (int) (microtime(true) * 1000);

        if ($time === self::$lastTime && self::$lastRandom !== []) {
            self::$lastRandom = self::increment(self::$lastRandom);
        } else {
            self::$lastTime   = $time;
            self::$lastRandom = self::randomness();
        }

        return self::encodeTime($time) . self::encodeRandom(self::$lastRandom);
    }

    /** Validate the format. Does NOT check that the id exists. */
    public static function isValid(string $uid): bool
    {
        if (strlen($uid) !== self::LENGTH) {
            return false;
        }

        return (bool) preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $uid);
    }

    /** Extract the creation time. Useful in support and debugging. */
    public static function timeOf(string $uid): ?\DateTimeImmutable
    {
        if (!self::isValid($uid)) {
            return null;
        }

        $ms = 0;
        foreach (str_split(substr($uid, 0, 10)) as $char) {
            $ms = $ms * 32 + strpos(self::ALPHABET, $char);
        }

        return (new \DateTimeImmutable())->setTimestamp(intdiv($ms, 1000));
    }

    /** 48-bit timestamp as 10 base32 characters. */
    private static function encodeTime(int $time): string
    {
        $out = '';
        for ($i = 9; $i >= 0; $i--) {
            $out = self::ALPHABET[$time % 32] . $out;
            $time = intdiv($time, 32);
        }

        return $out;
    }

    /** @return int[] 16 cryptographically random base32 indexes. */
    private static function randomness(): array
    {
        $bytes  = random_bytes(16);   // CSPRNG, not mt_rand
        $values = [];
        for ($i = 0; $i < 16; $i++) {
            $values[] = ord($bytes[$i]) % 32;
        }

        return $values;
    }

    /**
     * Add one to the randomness, carrying leftward.
     *
     * On overflow (all 16 positions at 31 — astronomically unlikely) we fall
     * back to fresh randomness rather than wrapping to zero, because wrapping
     * would break the sort guarantee this method exists to provide.
     *
     * @param  int[] $random
     * @return int[]
     */
    private static function increment(array $random): array
    {
        for ($i = 15; $i >= 0; $i--) {
            if ($random[$i] < 31) {
                $random[$i]++;
                return $random;
            }
            $random[$i] = 0;
        }

        return self::randomness();
    }

    /** @param int[] $random */
    private static function encodeRandom(array $random): string
    {
        $out = '';
        foreach ($random as $value) {
            $out .= self::ALPHABET[$value];
        }

        return $out;
    }
}
