<?php

declare(strict_types=1);

namespace App\Services\Attendance;

use App\Core\Database;
use App\Services\Tenant\TenantContext;

/**
 * Decides whether a date is a working day, and counts working days in a range.
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * THIS CLASS OWNS THE DENOMINATOR.
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * Attendance percentage = present ÷ working days. The numerator is easy — it is
 * a sum of rows. The denominator is where school systems quietly get it wrong,
 * and a wrong percentage on a report card destroys trust faster than an outage.
 *
 * Three things decide it, in order of precedence:
 *   1. A holiday row covering the date        → not working
 *   2. A holiday row with is_working_day = 1  → working, even on a Sunday
 *      (a Saturday makeup class reclaiming a normally-off day)
 *   3. working_day_rules for that weekday, honouring week_pattern so that
 *      "2nd and 4th Saturday off" is one row rather than twenty-four
 *
 * Results are memoised per request. Building a monthly report asks about the
 * same thirty dates for every student in the class.
 */
final class WorkingDayService
{
    /** @var array<string,bool> */
    private array $cache = [];

    /** @var array<string,array>|null */
    private ?array $rules = null;

    public function __construct(
        private readonly Database $db,
        private readonly TenantContext $tenant,
    ) {}

    public function isWorkingDay(string $date, ?int $classId = null, ?int $sectionId = null): bool
    {
        $key = "{$date}:" . ($classId ?? 0) . ':' . ($sectionId ?? 0);

        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }

        $holiday = $this->holidayFor($date, $classId, $sectionId);

        if ($holiday !== null) {
            // A holiday row that RECLAIMS the day wins over the weekly pattern.
            return $this->cache[$key] = (bool) $holiday['is_working_day'];
        }

        return $this->cache[$key] = $this->matchesWorkingPattern($date);
    }

    /** The holiday covering a date, if any, respecting per-class scoping. */
    public function holidayFor(string $date, ?int $classId = null, ?int $sectionId = null): ?array
    {
        $sql = 'SELECT id, uid, name, type, is_working_day, applies_to, class_id, section_id
                  FROM holidays
                 WHERE tenant_id = :tenant_id
                   AND deleted_at IS NULL
                   AND :date BETWEEN start_date AND end_date
                   AND (
                        applies_to = "all"
                     OR (applies_to = "class"   AND class_id   = :class_id)
                     OR (applies_to = "section" AND section_id = :section_id)
                   )
              ORDER BY applies_to = "all" ASC
                 LIMIT 1';

        $stmt = $this->db->read()->prepare($sql);
        $stmt->execute([
            ':tenant_id'  => $this->tenant->id(),
            ':date'       => $date,
            ':class_id'   => $classId ?? 0,
            ':section_id' => $sectionId ?? 0,
        ]);

        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Count working days between two dates, inclusive.
     *
     * Walks day by day rather than doing arithmetic on weekday counts. Slower,
     * and correct — arithmetic shortcuts fall apart the moment a school has an
     * alternate-Saturday pattern plus a five-day Diwali break plus one reclaimed
     * Sunday, which is to say, the moment they are real.
     */
    public function countWorkingDays(string $from, string $to,
                                     ?int $classId = null, ?int $sectionId = null): int
    {
        $start = new \DateTimeImmutable($from);
        $end   = new \DateTimeImmutable($to);

        if ($end < $start) {
            return 0;
        }

        $count  = 0;
        $cursor = $start;

        // A hard stop, so a bad date range cannot spin for a year.
        $limit = 400;

        while ($cursor <= $end && $limit-- > 0) {
            if ($this->isWorkingDay($cursor->format('Y-m-d'), $classId, $sectionId)) {
                $count++;
            }

            $cursor = $cursor->modify('+1 day');
        }

        return $count;
    }

    /** Does the weekly pattern make this date a working day? */
    private function matchesWorkingPattern(string $date): bool
    {
        $day     = new \DateTimeImmutable($date);
        $weekday = (int) $day->format('N');        // 1 = Monday .. 7 = Sunday
        $rules   = $this->rulesForWeekday($weekday);

        if ($rules === []) {
            // No rule configured. Default to Monday-Friday rather than assuming
            // every day is a working day — an over-counted denominator silently
            // depresses every percentage in the school.
            return $weekday <= 5;
        }

        $occurrence = (int) ceil((int) $day->format('j') / 7);   // 1st..5th of the month
        $isLast     = (int) $day->format('j') > ((int) $day->format('t') - 7);

        foreach ($rules as $rule) {
            $matches = match ($rule['week_pattern']) {
                'every' => true,
                'odd'   => $occurrence % 2 === 1,
                'even'  => $occurrence % 2 === 0,
                '1st'   => $occurrence === 1,
                '2nd'   => $occurrence === 2,
                '3rd'   => $occurrence === 3,
                '4th'   => $occurrence === 4,
                'last'  => $isLast,
                default => false,
            };

            if ($matches) {
                return (bool) $rule['is_working'];
            }
        }

        // A weekday with rules, none of which match this occurrence — for
        // example "1st and 3rd Saturday working" on the 2nd Saturday.
        return false;
    }

    /** @return array<array{is_working:int,week_pattern:string,day_type:string}> */
    private function rulesForWeekday(int $weekday): array
    {
        if ($this->rules === null) {
            $sql = 'SELECT weekday, is_working, week_pattern, day_type
                      FROM working_day_rules
                     WHERE tenant_id = :tenant_id';

            $bindings = [':tenant_id' => $this->tenant->id()];

            if ($this->tenant->academicYearId() !== null) {
                $sql .= ' AND academic_year_id = :year_id';
                $bindings[':year_id'] = $this->tenant->academicYearId();
            }

            // 'every' last, so a specific pattern is considered before the
            // catch-all for the same weekday.
            $sql .= " ORDER BY (week_pattern = 'every') ASC";

            $stmt = $this->db->read()->prepare($sql);
            $stmt->execute($bindings);

            $this->rules = [];
            foreach ($stmt->fetchAll() as $row) {
                $this->rules[(int) $row['weekday']][] = $row;
            }
        }

        return $this->rules[$weekday] ?? [];
    }

    /** Is this a half day? Affects the expected period count, not the weight. */
    public function isHalfDay(string $date): bool
    {
        $weekday = (int) (new \DateTimeImmutable($date))->format('N');

        foreach ($this->rulesForWeekday($weekday) as $rule) {
            if ((bool) $rule['is_working'] && $rule['day_type'] === 'half') {
                return true;
            }
        }

        return false;
    }
}
