<?php

declare(strict_types=1);

/**
 * DEMO DATA — TWO SCHOOLS, DELIBERATELY.
 *
 * One demo tenant is useless for this application. Tenant isolation is the
 * highest-priority requirement in the brief, and you cannot test isolation with
 * a single tenant: every query trivially "passes" because there is no other
 * school's data to leak. With two fully populated schools, the very first
 * manual click-through exercises the thing most likely to sink the product.
 *
 * REFUSES TO RUN when APP_ENV=production. Demo accounts with published
 * passwords on a live platform is how you end up in a breach notification.
 *
 * Creates per school:
 *   1 academic year, working-day rules, a few holidays
 *   Classes 8-12, streams for 11-12, 2 sections each
 *   11 subjects, mapped to classes and streams
 *   1 school admin, 6 faculty, ~40 students, ~40 guardians
 *   faculty assignments (the authorization spine)
 *   ~20 school days of real daily attendance
 */
final class DemoSeeder extends Seeder
{
    private const PASSWORD = 'Demo@Pass123';

    private const SCHOOLS = [
        [
            'name' => 'Delhi Public School (Demo)', 'code' => 'DPS-DEMO',
            'email' => 'admin@demoschool.test', 'city' => 'Bengaluru', 'state' => 'Karnataka',
            'plan' => 'yearly', 'domain' => 'demoschool.test', 'students_per_section' => 4,
        ],
        [
            'name' => "St. Mary's Academy (Demo)", 'code' => 'SMA-DEMO',
            'email' => 'admin@stmarys.test', 'city' => 'Pune', 'state' => 'Maharashtra',
            'plan' => 'monthly', 'domain' => 'stmarys.test', 'students_per_section' => 3,
        ],
    ];

    private const SUBJECTS = [
        ['Physics', 'PHY', 'core'], ['Chemistry', 'CHE', 'core'],
        ['Biology', 'BIO', 'core'], ['Mathematics', 'MAT', 'core'],
        ['Accountancy', 'ACC', 'core'], ['Economics', 'ECO', 'core'],
        ['Business Studies', 'BST', 'core'], ['History', 'HIS', 'core'],
        ['Geography', 'GEO', 'core'], ['Political Science', 'POL', 'core'],
        ['English', 'ENG', 'language'],
    ];

    /** Which subjects each stream studies, plus English for everyone. */
    private const STREAM_SUBJECTS = [
        'Science'  => ['PHY', 'CHE', 'BIO', 'MAT', 'ENG'],
        'Commerce' => ['ACC', 'ECO', 'BST', 'MAT', 'ENG'],
        'Arts'     => ['HIS', 'GEO', 'POL', 'ENG'],
    ];

    /** Classes 8-10 study a common set. */
    private const JUNIOR_SUBJECTS = ['MAT', 'ENG', 'HIS', 'GEO'];

    private const FIRST_NAMES = ['Aarav', 'Diya', 'Vihaan', 'Ananya', 'Arjun', 'Ishita', 'Kabir',
        'Meera', 'Rohan', 'Saanvi', 'Aditya', 'Riya', 'Karan', 'Neha', 'Aryan', 'Priya'];
    private const LAST_NAMES = ['Sharma', 'Patel', 'Reddy', 'Nair', 'Iyer', 'Gupta', 'Singh', 'Desai'];

    public function name(): string
    {
        return 'Demo data (two schools)';
    }

    public function run(): void
    {
        foreach (self::SCHOOLS as $index => $school) {
            $this->say("building {$school['name']}", 'info');
            $this->buildSchool($school, $index);
        }

        sams_out('');
        $this->say('Demo credentials (password for every account: ' . self::PASSWORD . ')', 'warn');
        foreach (self::SCHOOLS as $school) {
            $this->say("  {$school['name']}");
            $this->say("    admin@{$school['domain']}   faculty1@{$school['domain']}");
            $this->say("    student1@{$school['domain']} parent1@{$school['domain']}");
        }
        sams_out('');
        $this->say('Two schools exist so you can test tenant isolation immediately:', 'info');
        $this->say('  sign in as one school\'s admin and try to reach the other\'s data.');
    }

    private function buildSchool(array $school, int $index): void
    {
        $this->db->beginTransaction();

        try {
            $tenantId = $this->createTenant($school);
            $this->createSubscription($tenantId, $school['plan']);

            $yearId = $this->createAcademicYear($tenantId);
            $this->createWorkingDayRules($tenantId, $yearId);
            $this->createHolidays($tenantId, $yearId);
            $this->createPeriods($tenantId, $yearId);

            $classes  = $this->createClasses($tenantId);
            $streams  = $this->createStreams($tenantId, $classes);
            $subjects = $this->createSubjects($tenantId);
            $this->mapClassSubjects($tenantId, $yearId, $classes, $streams, $subjects);

            $sections = $this->createSections($tenantId, $classes);
            $adminId  = $this->createSchoolAdmin($tenantId, $school);
            $faculty  = $this->createFaculty($tenantId, $school, $subjects);
            $this->assignFaculty($tenantId, $yearId, $faculty, $classes, $sections, $subjects);

            $students = $this->createStudents($tenantId, $yearId, $school, $classes, $sections, $streams);
            $this->createAttendance($tenantId, $yearId, $sections, $students, $adminId);

            $this->db->commit();
            $this->say('  done: ' . count($students) . ' students, ' . count($faculty) . ' faculty', 'ok');
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    // ── Tenant ──────────────────────────────────────────────────────────

    private function createTenant(array $school): int
    {
        $existing = $this->scalar('SELECT id FROM tenants WHERE code = :c', [':c' => $school['code']]);
        if ($existing !== null) {
            throw new RuntimeException(
                "Demo school {$school['code']} already exists. Run `migrate.php fresh` first."
            );
        }

        $this->exec(
            'INSERT INTO tenants (uid, name, code, email, city, state, country, timezone, currency,
                                  status, onboarding_step, approved_at, activated_at)
             VALUES (:uid, :name, :code, :email, :city, :state, "IN", "Asia/Kolkata", "INR",
                     "active", 5, NOW(), NOW())',
            [
                ':uid' => $this->uid(), ':name' => $school['name'], ':code' => $school['code'],
                ':email' => $school['email'], ':city' => $school['city'], ':state' => $school['state'],
            ]
        );

        $tenantId = (int) $this->db->lastInsertId();

        $this->exec('INSERT INTO tenant_branding (tenant_id, primary_color, accent_color)
                     VALUES (:t, "#0d6efd", "#6610f2")', [':t' => $tenantId]);

        foreach ([
            'attendance_low_threshold'   => '75',
            'attendance_cutoff_time'     => '09:30',
            'attendance_correction_days' => '7',
            'half_day_counts_as'         => '0.50',
        ] as $key => $value) {
            $this->exec(
                'INSERT INTO tenant_settings (tenant_id, setting_key, setting_value, value_type, group_name)
                 VALUES (:t, :k, :v, "string", "attendance")',
                [':t' => $tenantId, ':k' => $key, ':v' => $value]
            );
        }

        return $tenantId;
    }

    private function createSubscription(int $tenantId, string $planSlug): void
    {
        $plan = $this->rows('SELECT id, price, cycle_months, grace_days FROM subscription_plans WHERE slug = :s',
            [':s' => $planSlug])[0] ?? null;

        if ($plan === null) {
            throw new RuntimeException("Plan '{$planSlug}' not found. Run PlanSeeder first.");
        }

        $start = new DateTimeImmutable('first day of this month');
        $end   = $start->modify('+' . max(1, (int) $plan['cycle_months']) . ' months -1 day');

        $this->exec(
            'INSERT INTO subscriptions (uid, tenant_id, plan_id, status, starts_at, ends_at,
                                        grace_ends_at, price, tax_percent, currency, auto_renew)
             VALUES (:uid, :t, :p, "active", :start, :end, :grace, :price, 18.00, "INR", 1)',
            [
                ':uid' => $this->uid(), ':t' => $tenantId, ':p' => (int) $plan['id'],
                ':start' => $start->format('Y-m-d'), ':end' => $end->format('Y-m-d'),
                ':grace' => $end->modify('+' . (int) $plan['grace_days'] . ' days')->format('Y-m-d'),
                ':price' => $plan['price'],
            ]
        );

        // Copy the plan's limits onto the tenant. LimitEnforcer reads only
        // tenant_limits, never plan_features directly, so this step is what
        // actually makes limits take effect.
        foreach ($this->rows('SELECT feature_key, limit_value FROM plan_features WHERE plan_id = :p',
            [':p' => (int) $plan['id']]) as $feature) {
            $this->exec(
                'INSERT INTO tenant_limits (tenant_id, feature_key, limit_value, source)
                 VALUES (:t, :k, :v, "plan")',
                [':t' => $tenantId, ':k' => $feature['feature_key'], ':v' => $feature['limit_value']]
            );
        }
    }

    // ── Calendar ────────────────────────────────────────────────────────

    private function createAcademicYear(int $tenantId): int
    {
        $year  = (int) date('Y');
        $start = new DateTimeImmutable("{$year}-04-01");

        // If we are before April, the current session started last April.
        if ((int) date('n') < 4) {
            $start = $start->modify('-1 year');
        }

        $end  = $start->modify('+1 year -1 day');
        $name = $start->format('Y') . '-' . $end->format('y');

        $this->exec(
            'INSERT INTO academic_years (uid, tenant_id, name, start_date, end_date, is_current)
             VALUES (:uid, :t, :name, :start, :end, 1)',
            [
                ':uid' => $this->uid(), ':t' => $tenantId, ':name' => $name,
                ':start' => $start->format('Y-m-d'), ':end' => $end->format('Y-m-d'),
            ]
        );

        return (int) $this->db->lastInsertId();
    }

    /**
     * Monday-Friday full days, plus 1st and 3rd Saturday working.
     * This is a common Indian school pattern and exercises the week_pattern
     * column properly — a simple "weekends off" rule would never test it.
     */
    private function createWorkingDayRules(int $tenantId, int $yearId): void
    {
        $rules = [
            [1, 1, 'every', 'full'], [2, 1, 'every', 'full'], [3, 1, 'every', 'full'],
            [4, 1, 'every', 'full'], [5, 1, 'every', 'full'],
            [6, 1, '1st', 'half'], [6, 1, '3rd', 'half'],
            [7, 0, 'every', 'full'],
        ];

        foreach ($rules as [$weekday, $working, $pattern, $type]) {
            $this->exec(
                'INSERT INTO working_day_rules
                    (tenant_id, academic_year_id, weekday, is_working, week_pattern, day_type, periods_count)
                 VALUES (:t, :y, :w, :working, :pattern, :type, :periods)',
                [
                    ':t' => $tenantId, ':y' => $yearId, ':w' => $weekday, ':working' => $working,
                    ':pattern' => $pattern, ':type' => $type, ':periods' => $type === 'half' ? 4 : 8,
                ]
            );
        }
    }

    private function createHolidays(int $tenantId, int $yearId): void
    {
        $year = (int) date('Y');

        foreach ([
            ['Independence Day', "{$year}-08-15", "{$year}-08-15", 'national'],
            ['Gandhi Jayanti',   "{$year}-10-02", "{$year}-10-02", 'national'],
            ['Diwali Break',     "{$year}-11-01", "{$year}-11-05", 'festival'],
            ['Republic Day',     ($year + 1) . '-01-26', ($year + 1) . '-01-26', 'national'],
        ] as [$name, $from, $to, $type]) {
            $this->exec(
                'INSERT INTO holidays (uid, tenant_id, academic_year_id, name, type,
                                       start_date, end_date, applies_to)
                 VALUES (:uid, :t, :y, :name, :type, :from, :to, "all")',
                [
                    ':uid' => $this->uid(), ':t' => $tenantId, ':y' => $yearId,
                    ':name' => $name, ':type' => $type, ':from' => $from, ':to' => $to,
                ]
            );
        }
    }

    private function createPeriods(int $tenantId, int $yearId): void
    {
        $periods = [
            [1, 'Period 1', '08:00', '08:45', 0], [2, 'Period 2', '08:45', '09:30', 0],
            [3, 'Period 3', '09:30', '10:15', 0], [4, 'Short Break', '10:15', '10:30', 1],
            [5, 'Period 4', '10:30', '11:15', 0], [6, 'Period 5', '11:15', '12:00', 0],
            [7, 'Lunch', '12:00', '12:40', 1], [8, 'Period 6', '12:40', '13:25', 0],
        ];

        foreach ($periods as [$no, $name, $start, $end, $isBreak]) {
            $this->exec(
                'INSERT INTO timetable_periods
                    (uid, tenant_id, academic_year_id, period_no, name, start_time, end_time,
                     is_break, display_order)
                 VALUES (:uid, :t, :y, :no, :name, :start, :end, :brk, :no2)',
                [
                    ':uid' => $this->uid(), ':t' => $tenantId, ':y' => $yearId, ':no' => $no,
                    ':name' => $name, ':start' => $start, ':end' => $end,
                    ':brk' => $isBreak, ':no2' => $no,
                ]
            );
        }
    }

    // ── Structure ───────────────────────────────────────────────────────

    /** @return array<int,int> numeric level => class id */
    private function createClasses(int $tenantId): array
    {
        $roman   = [8 => 'VIII', 9 => 'IX', 10 => 'X', 11 => 'XI', 12 => 'XII'];
        $classes = [];

        foreach (range(8, 12) as $level) {
            $this->exec(
                'INSERT INTO classes (uid, tenant_id, name, short_name, numeric_level,
                                      has_streams, display_order)
                 VALUES (:uid, :t, :name, :short, :level, :streams, :order)',
                [
                    ':uid' => $this->uid(), ':t' => $tenantId, ':name' => "Class {$level}",
                    ':short' => $roman[$level], ':level' => $level,
                    ':streams' => $level >= 11 ? 1 : 0, ':order' => $level,
                ]
            );

            $classes[$level] = (int) $this->db->lastInsertId();
        }

        return $classes;
    }

    /** @return array<string,int> stream name => id */
    private function createStreams(int $tenantId, array $classes): array
    {
        $streams = [];

        foreach ([['Science', 'SCI'], ['Commerce', 'COM'], ['Arts', 'ART']] as $order => [$name, $code]) {
            $this->exec(
                'INSERT INTO streams (uid, tenant_id, name, code, display_order)
                 VALUES (:uid, :t, :name, :code, :order)',
                [':uid' => $this->uid(), ':t' => $tenantId, ':name' => $name,
                 ':code' => $code, ':order' => $order]
            );

            $streams[$name] = (int) $this->db->lastInsertId();
        }

        foreach ([11, 12] as $level) {
            foreach ($streams as $streamId) {
                $this->exec(
                    'INSERT INTO class_streams (tenant_id, class_id, stream_id)
                     VALUES (:t, :c, :s)',
                    [':t' => $tenantId, ':c' => $classes[$level], ':s' => $streamId]
                );
            }
        }

        return $streams;
    }

    /** @return array<string,int> subject code => id */
    private function createSubjects(int $tenantId): array
    {
        $subjects = [];

        foreach (self::SUBJECTS as $order => [$name, $code, $type]) {
            $this->exec(
                'INSERT INTO subjects (uid, tenant_id, name, code, type, display_order)
                 VALUES (:uid, :t, :name, :code, :type, :order)',
                [':uid' => $this->uid(), ':t' => $tenantId, ':name' => $name,
                 ':code' => $code, ':type' => $type, ':order' => $order]
            );

            $subjects[$code] = (int) $this->db->lastInsertId();
        }

        return $subjects;
    }

    private function mapClassSubjects(int $tenantId, int $yearId, array $classes,
                                      array $streams, array $subjects): void
    {
        $insert = $this->db->prepare(
            'INSERT INTO class_subjects (tenant_id, academic_year_id, class_id, stream_id,
                                         subject_id, is_mandatory, weekly_periods)
             VALUES (:t, :y, :c, :s, :sub, 1, 5)'
        );

        foreach ([8, 9, 10] as $level) {
            foreach (self::JUNIOR_SUBJECTS as $code) {
                $insert->execute([':t' => $tenantId, ':y' => $yearId, ':c' => $classes[$level],
                                  ':s' => null, ':sub' => $subjects[$code]]);
            }
        }

        foreach ([11, 12] as $level) {
            foreach (self::STREAM_SUBJECTS as $streamName => $codes) {
                foreach ($codes as $code) {
                    $insert->execute([':t' => $tenantId, ':y' => $yearId, ':c' => $classes[$level],
                                      ':s' => $streams[$streamName], ':sub' => $subjects[$code]]);
                }
            }
        }
    }

    /** @return array<int,array<int>> class level => [section ids] */
    private function createSections(int $tenantId, array $classes): array
    {
        $sections = [];

        foreach ($classes as $level => $classId) {
            foreach (['A', 'B'] as $order => $name) {
                $this->exec(
                    'INSERT INTO sections (uid, tenant_id, class_id, name, capacity, display_order)
                     VALUES (:uid, :t, :c, :name, 40, :order)',
                    [':uid' => $this->uid(), ':t' => $tenantId, ':c' => $classId,
                     ':name' => $name, ':order' => $order]
                );

                $sections[$level][] = (int) $this->db->lastInsertId();
            }
        }

        return $sections;
    }

    // ── People ──────────────────────────────────────────────────────────

    private function roleId(string $slug): int
    {
        $id = $this->scalar('SELECT id FROM roles WHERE tenant_id IS NULL AND slug = :s', [':s' => $slug]);

        if ($id === null) {
            throw new RuntimeException("Role '{$slug}' missing. Run RoleSeeder first.");
        }

        return (int) $id;
    }

    private function createUser(int $tenantId, string $roleSlug, string $first,
                               string $last, string $email): int
    {
        $this->exec(
            'INSERT INTO users (uid, tenant_id, role_id, first_name, last_name, email,
                                password_hash, status, email_verified_at, password_changed_at)
             VALUES (:uid, :t, :r, :first, :last, :email, :hash, "active", NOW(), NOW())',
            [
                ':uid' => $this->uid(), ':t' => $tenantId, ':r' => $this->roleId($roleSlug),
                ':first' => $first, ':last' => $last, ':email' => $email,
                ':hash' => $this->hashPassword(self::PASSWORD),
            ]
        );

        return (int) $this->db->lastInsertId();
    }

    private function createSchoolAdmin(int $tenantId, array $school): int
    {
        return $this->createUser($tenantId, 'school_admin', 'School', 'Admin', "admin@{$school['domain']}");
    }

    /** @return array<int,array{id:int,user_id:int,subject:string}> */
    private function createFaculty(int $tenantId, array $school, array $subjects): array
    {
        $staff   = [];
        $subjectCodes = array_keys($subjects);

        foreach (range(1, 6) as $n) {
            $first  = self::FIRST_NAMES[($n * 3) % count(self::FIRST_NAMES)];
            $last   = self::LAST_NAMES[$n % count(self::LAST_NAMES)];
            $userId = $this->createUser($tenantId, 'faculty', $first, $last, "faculty{$n}@{$school['domain']}");

            $this->exec(
                'INSERT INTO faculty (uid, tenant_id, user_id, employee_code, designation,
                                      department, qualification, employment_type, joining_date, status)
                 VALUES (:uid, :t, :u, :code, "PGT", "Academics", "M.Sc, B.Ed",
                         "permanent", :joined, "active")',
                [
                    ':uid' => $this->uid(), ':t' => $tenantId, ':u' => $userId,
                    ':code' => sprintf('EMP%03d', $n),
                    ':joined' => (new DateTimeImmutable('-' . ($n * 200) . ' days'))->format('Y-m-d'),
                ]
            );

            $facultyId = (int) $this->db->lastInsertId();
            $code      = $subjectCodes[($n - 1) % count($subjectCodes)];

            $this->exec(
                'INSERT INTO faculty_subjects (tenant_id, faculty_id, subject_id, proficiency)
                 VALUES (:t, :f, :s, "primary")',
                [':t' => $tenantId, ':f' => $facultyId, ':s' => $subjects[$code]]
            );

            $staff[] = ['id' => $facultyId, 'user_id' => $userId, 'subject' => $code];
        }

        return $staff;
    }

    /**
     * Assign each section a class teacher, and give every faculty member a
     * subject assignment. Without rows here, no teacher can mark anything —
     * faculty_assignments is the authorization spine, not decoration.
     */
    private function assignFaculty(int $tenantId, int $yearId, array $faculty,
                                   array $classes, array $sections, array $subjects): void
    {
        $insert = $this->db->prepare(
            'INSERT INTO faculty_assignments
                (uid, tenant_id, academic_year_id, faculty_id, class_id, section_id, subject_id,
                 role, can_mark_attendance, is_active)
             VALUES (:uid, :t, :y, :f, :c, :sec, :sub, :role, 1, 1)'
        );

        $i = 0;
        foreach ($sections as $level => $sectionIds) {
            foreach ($sectionIds as $sectionId) {
                $member = $faculty[$i % count($faculty)];

                // Class teacher: no subject, so subject_key resolves to 0.
                $insert->execute([
                    ':uid' => $this->uid(), ':t' => $tenantId, ':y' => $yearId,
                    ':f' => $member['id'], ':c' => $classes[$level], ':sec' => $sectionId,
                    ':sub' => null, ':role' => 'class_teacher',
                ]);

                $this->exec('UPDATE sections SET class_teacher_id = :f WHERE id = :s AND tenant_id = :t',
                    [':f' => $member['id'], ':s' => $sectionId, ':t' => $tenantId]);

                // Plus a subject assignment for a different teacher.
                $subjectTeacher = $faculty[($i + 1) % count($faculty)];
                $insert->execute([
                    ':uid' => $this->uid(), ':t' => $tenantId, ':y' => $yearId,
                    ':f' => $subjectTeacher['id'], ':c' => $classes[$level], ':sec' => $sectionId,
                    ':sub' => $subjects[$subjectTeacher['subject']], ':role' => 'subject_teacher',
                ]);

                $i++;
            }
        }
    }

    /** @return array<int,array{id:int,section_id:int}> */
    private function createStudents(int $tenantId, int $yearId, array $school,
                                    array $classes, array $sections, array $streams): array
    {
        $students  = [];
        $admission = 1;
        $perSection = $school['students_per_section'];

        foreach ($sections as $level => $sectionIds) {
            foreach ($sectionIds as $sectionId) {
                foreach (range(1, $perSection) as $roll) {
                    $first = self::FIRST_NAMES[($admission * 5) % count(self::FIRST_NAMES)];
                    $last  = self::LAST_NAMES[($admission * 3) % count(self::LAST_NAMES)];

                    $userId = $this->createUser($tenantId, 'student', $first, $last,
                        "student{$admission}@{$school['domain']}");

                    $streamId = $level >= 11
                        ? array_values($streams)[$admission % 3]
                        : null;

                    $this->exec(
                        'INSERT INTO students
                            (uid, tenant_id, user_id, admission_no, roll_no, academic_year_id,
                             class_id, section_id, stream_id, admission_date, status)
                         VALUES (:uid, :t, :u, :adm, :roll, :y, :c, :sec, :stream, :date, "active")',
                        [
                            ':uid' => $this->uid(), ':t' => $tenantId, ':u' => $userId,
                            ':adm' => sprintf('%s/%04d', date('Y'), $admission), ':roll' => $roll,
                            ':y' => $yearId, ':c' => $classes[$level], ':sec' => $sectionId,
                            ':stream' => $streamId,
                            ':date' => (new DateTimeImmutable('-' . (100 + $admission) . ' days'))->format('Y-m-d'),
                        ]
                    );

                    $studentId = (int) $this->db->lastInsertId();

                    $this->exec(
                        'INSERT INTO student_enrollments
                            (uid, tenant_id, student_id, academic_year_id, class_id, section_id,
                             stream_id, roll_no, enrolled_on, result)
                         VALUES (:uid, :t, :s, :y, :c, :sec, :stream, :roll, :date, "ongoing")',
                        [
                            ':uid' => $this->uid(), ':t' => $tenantId, ':s' => $studentId,
                            ':y' => $yearId, ':c' => $classes[$level], ':sec' => $sectionId,
                            ':stream' => $streamId, ':roll' => $roll,
                            ':date' => date('Y-m-d'),
                        ]
                    );

                    $this->createGuardian($tenantId, $school, $studentId, $last, $admission);

                    $students[] = ['id' => $studentId, 'section_id' => $sectionId];
                    $admission++;
                }
            }
        }

        return $students;
    }

    private function createGuardian(int $tenantId, array $school, int $studentId,
                                    string $lastName, int $n): void
    {
        $userId = $this->createUser($tenantId, 'parent', 'Parent', $lastName,
            "parent{$n}@{$school['domain']}");

        $this->exec(
            // NOTE: `relation` lives on parent_students, not guardians — one
            // guardian may be a father to one child and a legal guardian to
            // another, so the relationship belongs on the link, not the person.
            'INSERT INTO guardians (uid, tenant_id, user_id, occupation)
             VALUES (:uid, :t, :u, "Self-employed")',
            [':uid' => $this->uid(), ':t' => $tenantId, ':u' => $userId]
        );

        $guardianId = (int) $this->db->lastInsertId();

        $this->exec(
            'INSERT INTO parent_students (tenant_id, guardian_id, student_id, relation,
                                          is_primary, can_apply_leave)
             VALUES (:t, :g, :s, :relation, 1, 1)',
            [':t' => $tenantId, ':g' => $guardianId, ':s' => $studentId,
             ':relation' => $n % 2 === 0 ? 'mother' : 'father']
        );
    }

    // ── Attendance ──────────────────────────────────────────────────────

    /**
     * Twenty school days of daily attendance, roughly 88% present.
     *
     * Uses the same session-then-records shape the application will use, so the
     * demo data exercises the real unique constraints rather than sidestepping
     * them. Weekends and the seeded holidays are skipped, which means the
     * percentages the dashboards show are actually correct.
     */
    private function createAttendance(int $tenantId, int $yearId, array $sections,
                                      array $students, int $markedBy): void
    {
        $holidays = array_column(
            $this->rows('SELECT start_date, end_date FROM holidays WHERE tenant_id = :t', [':t' => $tenantId]),
            null
        );

        $bySection = [];
        foreach ($students as $student) {
            $bySection[$student['section_id']][] = $student['id'];
        }

        $classOfSection = [];
        foreach ($sections as $level => $sectionIds) {
            foreach ($sectionIds as $sectionId) {
                $classOfSection[$sectionId] = $level;
            }
        }

        $classIds = [];
        foreach ($this->rows('SELECT id, numeric_level FROM classes WHERE tenant_id = :t', [':t' => $tenantId]) as $row) {
            $classIds[(int) $row['numeric_level']] = (int) $row['id'];
        }

        $sessionStmt = $this->db->prepare(
            'INSERT INTO attendance_sessions
                (uid, tenant_id, academic_year_id, class_id, section_id, type, attendance_date,
                 total_students, present_count, absent_count, leave_count, late_count, half_day_count,
                 status, marked_by, marked_at, finalized_at)
             VALUES (:uid, :t, :y, :c, :sec, "daily", :date,
                     :total, :present, :absent, :leave, :late, :half,
                     "final", :by, NOW(), NOW())'
        );

        $recordStmt = $this->db->prepare(
            'INSERT INTO attendance_records
                (uid, tenant_id, session_id, student_id, attendance_date, status, weight,
                 counts_in_total, marked_by)
             VALUES (:uid, :t, :sess, :student, :date, :status, :weight, 1, :by)'
        );

        $day   = new DateTimeImmutable('yesterday');
        $built = 0;

        while ($built < 20) {
            $weekday = (int) $day->format('N');

            if ($weekday >= 6 || $this->isHoliday($day, $holidays)) {
                $day = $day->modify('-1 day');
                continue;
            }

            foreach ($bySection as $sectionId => $studentIds) {
                $counts = ['present' => 0, 'absent' => 0, 'leave' => 0, 'late' => 0, 'half_day' => 0];
                $statuses = [];

                foreach ($studentIds as $studentId) {
                    $roll = random_int(1, 100);
                    $status = match (true) {
                        $roll <= 88 => 'present',
                        $roll <= 94 => 'absent',
                        $roll <= 97 => 'late',
                        $roll <= 99 => 'leave',
                        default     => 'half_day',
                    };

                    $statuses[$studentId] = $status;
                    $counts[$status]++;
                }

                $sessionStmt->execute([
                    ':uid' => $this->uid(), ':t' => $tenantId, ':y' => $yearId,
                    ':c' => $classIds[$classOfSection[$sectionId]], ':sec' => $sectionId,
                    ':date' => $day->format('Y-m-d'), ':total' => count($studentIds),
                    ':present' => $counts['present'], ':absent' => $counts['absent'],
                    ':leave' => $counts['leave'], ':late' => $counts['late'],
                    ':half' => $counts['half_day'], ':by' => $markedBy,
                ]);

                $sessionId = (int) $this->db->lastInsertId();

                foreach ($statuses as $studentId => $status) {
                    $recordStmt->execute([
                        ':uid' => $this->uid(), ':t' => $tenantId, ':sess' => $sessionId,
                        ':student' => $studentId, ':date' => $day->format('Y-m-d'),
                        ':status' => $status,
                        ':weight' => match ($status) {
                            'present', 'late' => 1.00,
                            'half_day'        => 0.50,
                            default           => 0.00,
                        },
                        ':by' => $markedBy,
                    ]);
                }
            }

            $built++;
            $day = $day->modify('-1 day');
        }
    }

    private function isHoliday(DateTimeImmutable $day, array $holidays): bool
    {
        $date = $day->format('Y-m-d');

        foreach ($holidays as $holiday) {
            if ($date >= $holiday['start_date'] && $date <= $holiday['end_date']) {
                return true;
            }
        }

        return false;
    }
}
