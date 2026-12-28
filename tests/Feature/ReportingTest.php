<?php

declare(strict_types=1);

/**
 * ═══════════════════════════════════════════════════════════════════════════
 * REPORTS AND EXPORTS
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * The register is the artefact a school hands to a parent, so the tests are
 * about arithmetic and disclosure rather than plumbing:
 *
 *   * the grid agrees with the raw attendance rows, cell by cell
 *   * unmarked days are BLANK, never "absent"
 *   * the totals row is derived from the same rows that are printed
 *   * CSV formula injection is neutralised
 *   * the file a school opens in Excel is a valid .xlsx
 *   * a teacher cannot export a register for a class they do not teach
 */

use App\Core\Application;
use App\Core\Config;
use App\Core\Database;
use App\Core\Env;
use App\Core\Request;
use App\Core\Response;
use App\Services\Reporting\Exporters\CsvExporter;
use App\Services\Reporting\Exporters\HtmlExporter;
use App\Services\Reporting\Exporters\XlsxExporter;
use App\Services\Reporting\MonthlyRegisterReport;
use App\Services\Reporting\ReportData;

return static function (TestRunner $t): void {

    Env::load(SAMS_ROOT . '/.env');
    Config::load(SAMS_ROOT . '/config');

    $db  = new Database(Config::get('database', []));
    $pdo = $db->read();

    $call = static function (string $method, string $path, ?string $token = null,
                             array $body = [], array $query = []): Response {
        $app = new Application(SAMS_ROOT);
        $app->loadRoutes(SAMS_ROOT . '/routes/api.php');

        $headers = ['content-type' => 'application/json'];

        if ($token !== null) {
            $headers['authorization'] = 'Bearer ' . $token;
        }

        return $app->handle(Request::make($method, $path, $body, $query, $headers));
    };

    $login = static function (string $email) use ($call, $db): ?string {
        $db->write()->exec("DELETE FROM rate_limits WHERE bucket_key LIKE 'login:%'");

        return $call('POST', '/api/v1/auth/login', null, [
            'identifier' => $email,
            'password'   => 'Demo@Pass123',
        ])->decoded()['data']['access_token'] ?? null;
    };

    $adminToken   = $login('admin@demoschool.test');
    $facultyToken = $login('faculty1@demoschool.test');

    if ($adminToken === null) {
        echo "\n  \033[33mSKIPPED: report tests need the demo data.\033[0m\n";

        return;
    }

    // A section that actually has attendance, and the month it falls in.
    $target = $pdo->query(
        "SELECT sec.uid AS section_uid, sec.id AS section_id,
                YEAR(r.attendance_date) AS y, MONTH(r.attendance_date) AS m,
                COUNT(*) AS marks
           FROM attendance_records r
           JOIN students s ON s.id = r.student_id AND s.tenant_id = r.tenant_id
           JOIN sections sec ON sec.id = s.section_id AND sec.tenant_id = s.tenant_id
          WHERE r.tenant_id = 1 AND r.subject_id IS NULL
       GROUP BY sec.id, y, m
       ORDER BY marks DESC
          LIMIT 1"
    )->fetch();

    $unassigned = $pdo->query(
        "SELECT sec.uid FROM sections sec
          WHERE sec.tenant_id = 1 AND sec.id NOT IN (
                SELECT fa.section_id FROM faculty_assignments fa
                  JOIN faculty f ON f.id = fa.faculty_id
                  JOIN users u ON u.id = f.user_id
                 WHERE u.email = 'faculty1@demoschool.test')
          LIMIT 1"
    )->fetchColumn();

    // ═══════════════════════════════════════════════════════════════════
    $t->suite('Monthly register — the grid');

    $t->test('the register builds and its columns are working days only',
        function (TestRunner $t) use ($call, $adminToken, $target): void {
            $response = $call('GET', '/api/v1/reports/monthly-register', $adminToken, [], [
                'section_uid' => $target['section_uid'],
                'year'        => (string) $target['y'],
                'month'       => (string) $target['m'],
            ]);

            $t->assertSame(200, $response->status(), substr($response->body(), 0, 220));

            $data = $response->decoded()['data'];
            $days = array_values(array_filter(
                array_keys($data['columns']),
                static fn(string $key): bool => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $key)
            ));

            $t->assertTrue(count($days) > 0, 'The register has no day columns');
            $t->assertTrue(count($days) <= 27,
                'More day columns than a month can have working days — holidays are being printed');

            foreach ($days as $day) {
                $weekday = (int) (new DateTimeImmutable($day))->format('N');
                $t->assertTrue($weekday !== 7, "Sunday {$day} appears as a column");
            }
        });

    $t->test('every cell matches the raw attendance rows',
        function (TestRunner $t) use ($call, $adminToken, $target, $pdo): void {
            $response = $call('GET', '/api/v1/reports/monthly-register', $adminToken, [], [
                'section_uid' => $target['section_uid'],
                'year'        => (string) $target['y'],
                'month'       => (string) $target['m'],
            ]);

            $data  = $response->decoded()['data'];
            $codes = ['present' => 'P', 'absent' => 'A', 'leave' => 'L',
                      'half_day' => 'H', 'late' => 'T'];

            // Rebuild the expected grid straight from the database and compare.
            $stmt = $pdo->prepare(
                "SELECT s.roll_no, r.attendance_date, r.status
                   FROM attendance_records r
                   JOIN students s ON s.id = r.student_id AND s.tenant_id = r.tenant_id
                  WHERE r.tenant_id = 1 AND s.section_id = :section_id
                    AND YEAR(r.attendance_date) = :y AND MONTH(r.attendance_date) = :m
                    AND r.subject_id IS NULL"
            );
            $stmt->execute([
                ':section_id' => $target['section_id'],
                ':y'          => $target['y'],
                ':m'          => $target['m'],
            ]);

            $expected = [];
            foreach ($stmt->fetchAll() as $row) {
                $expected[(string) $row['roll_no']][(string) $row['attendance_date']]
                    = $codes[$row['status']] ?? '?';
            }

            $checked = 0;

            foreach ($data['rows'] as $row) {
                $roll = (string) $row['roll'];

                foreach ($row as $key => $value) {
                    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $key)) {
                        continue;
                    }

                    $want = $expected[$roll][$key] ?? '';

                    $t->assertSame($want, (string) $value,
                        "Cell mismatch for roll {$roll} on {$key}: register says '{$value}', rows say '{$want}'");

                    $checked++;
                }
            }

            $t->assertTrue($checked > 10, "Only {$checked} cells were compared — the grid looks empty");
        });

    $t->test('an unmarked day is BLANK, not absent',
        function (TestRunner $t) use ($call, $adminToken, $target): void {
            // Conflating "the teacher forgot" with "the child was away"
            // manufactures absences, and a parent cannot argue with a register.
            $response = $call('GET', '/api/v1/reports/monthly-register', $adminToken, [], [
                'section_uid' => $target['section_uid'],
                'year'        => (string) $target['y'],
                'month'       => (string) $target['m'],
            ]);

            $data  = $response->decoded()['data'];
            $blank = 0;

            foreach ($data['rows'] as $row) {
                foreach ($row as $key => $value) {
                    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $key) && $value === '') {
                        $blank++;
                    }
                }
            }

            // The seed marks 20 days; a month has more working days than that,
            // so blanks must exist and must not have become 'A'.
            $t->assertTrue($blank > 0,
                'No blank cells at all — unmarked days may be rendering as absent');
        });

    $t->test('the totals row is consistent with the printed rows',
        function (TestRunner $t) use ($call, $adminToken, $target): void {
            $response = $call('GET', '/api/v1/reports/monthly-register', $adminToken, [], [
                'section_uid' => $target['section_uid'],
                'year'        => (string) $target['y'],
                'month'       => (string) $target['m'],
            ]);

            $data = $response->decoded()['data'];

            foreach (['present', 'absent', 'leave', 'half_day', 'late'] as $status) {
                $sum = 0;
                foreach ($data['rows'] as $row) {
                    $sum += (int) ($row[$status] ?? 0);
                }

                $t->assertSame($sum, (int) $data['totals'][$status],
                    "The totals row disagrees with the grid for '{$status}'");
            }
        });

    $t->test('a teacher cannot build a register for a class they do not teach',
        function (TestRunner $t) use ($call, $facultyToken, $unassigned, $target): void {
            $response = $call('GET', '/api/v1/reports/monthly-register', $facultyToken, [], [
                'section_uid' => $unassigned,
                'year'        => (string) $target['y'],
                'month'       => (string) $target['m'],
            ]);

            $t->assertSame(403, $response->status(),
                'A teacher exported the register for a class they are not assigned to');
        });

    $t->test('another school\'s section uid is a 404',
        function (TestRunner $t) use ($call, $adminToken, $pdo, $target): void {
            $foreign = $pdo->query('SELECT uid FROM sections WHERE tenant_id = 2 LIMIT 1')->fetchColumn();

            $response = $call('GET', '/api/v1/reports/monthly-register', $adminToken, [], [
                'section_uid' => $foreign,
                'year'        => (string) $target['y'],
                'month'       => (string) $target['m'],
            ]);

            $t->assertSame(404, $response->status(),
                'CRITICAL: a register was built for another school\'s section');
        });

    // ═══════════════════════════════════════════════════════════════════
    $t->suite('Exports');

    $sample = new ReportData(
        title: 'Test Register',
        columns: ['name' => 'Student', 'note' => 'Note', 'pct' => '%'],
        rows: [
            ['name' => 'Aarav Sharma',            'note' => 'Regular',  'pct' => '92.50'],
            ['name' => '=cmd|\'/c calc\'!A1',     'note' => '+1+1',     'pct' => '75.00'],
            ['name' => '@SUM(A1:A9)',             'note' => "-2+3",     'pct' => '60.00'],
            ['name' => 'Ünïcödé Nàme',            'note' => 'Accents',  'pct' => '88.00'],
        ],
        meta: ['school' => 'Demo School', 'month' => 'August 2026'],
        totals: ['name' => 'Total', 'note' => '', 'pct' => '78.88'],
    );

    $t->test('CSV FORMULA INJECTION is neutralised', function (TestRunner $t) use ($sample): void {
        // A student named =cmd|'/c calc'!A1 is a harmless string on a web page.
        // In a CSV opened by Excel it is a FORMULA, and Excel's DDE handling
        // will offer to execute it. The attack needs no flaw in this
        // application — the spreadsheet does the work.
        $path = sys_get_temp_dir() . '/sams_test_' . bin2hex(random_bytes(4)) . '.csv';
        (new CsvExporter())->export($sample, $path);

        $csv = (string) file_get_contents($path);
        @unlink($path);

        foreach (["\n=cmd", "\n+1+1", "\n@SUM", ',=cmd', ',+1+1', ',@SUM'] as $dangerous) {
            $t->assertFalse(str_contains($csv, $dangerous),
                "CSV contains an unescaped formula start: {$dangerous}");
        }

        // The value must still be readable — the guard prefixes, it does not delete.
        $t->assertTrue(str_contains($csv, "cmd|'/c calc'!A1"),
            'The sanitiser destroyed the value instead of neutralising it');
        $t->assertTrue(str_contains($csv, "'=cmd") || str_contains($csv, '"\'=cmd'),
            'The formula was not prefixed with a quote');
    });

    $t->test('CSV starts with a UTF-8 BOM and keeps accented names intact',
        function (TestRunner $t) use ($sample): void {
            $path = sys_get_temp_dir() . '/sams_test_' . bin2hex(random_bytes(4)) . '.csv';
            (new CsvExporter())->export($sample, $path);

            $csv = (string) file_get_contents($path);
            @unlink($path);

            $t->assertTrue(str_starts_with($csv, "\xEF\xBB\xBF"),
                'No BOM — Excel on Windows will mangle every non-ASCII name');
            $t->assertTrue(str_contains($csv, 'Ünïcödé Nàme'), 'Accented characters were lost');
        });

    $t->test('the XLSX is a real, openable workbook', function (TestRunner $t) use ($sample): void {
        if (!class_exists(ZipArchive::class)) {
            $t->assertTrue(true);   // zip extension unavailable on this host
            return;
        }

        $path = sys_get_temp_dir() . '/sams_test_' . bin2hex(random_bytes(4)) . '.xlsx';
        (new XlsxExporter())->export($sample, $path);

        $t->assertTrue(file_exists($path) && filesize($path) > 0, 'No file was written');

        $zip = new ZipArchive();
        $t->assertSame(true, $zip->open($path) === true, 'The .xlsx is not a valid ZIP');

        // Excel refuses the whole file if any required part is missing.
        foreach (['[Content_Types].xml', '_rels/.rels', 'xl/workbook.xml',
                  'xl/worksheets/sheet1.xml', 'xl/styles.xml'] as $part) {
            $t->assertTrue($zip->locateName($part) !== false, "Missing required part: {$part}");
        }

        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        @unlink($path);

        // Every part must be well-formed XML, or Excel shows "unreadable
        // content" and blames the file. Skipped rather than failed where
        // ext-xml is absent — a missing test dependency is not a bug in the
        // exporter, and pretending otherwise trains people to ignore red.
        if (function_exists('simplexml_load_string')) {
            $previous = libxml_use_internal_errors(true);
            $document = simplexml_load_string($sheet);
            libxml_use_internal_errors($previous);

            $t->assertTrue($document !== false, 'sheet1.xml is not well-formed XML');
        }
        $t->assertTrue(str_contains($sheet, 'Aarav Sharma'), 'The data is missing from the sheet');
        $t->assertTrue(str_contains($sheet, 'Ünïcödé') || str_contains($sheet, '&#'),
            'Unicode was lost in the sheet XML');
    });

    $t->test('HTML export escapes every value', function (TestRunner $t): void {
        $hostile = new ReportData(
            title: '<script>alert(1)</script>',
            columns: ['name' => 'Student'],
            rows: [['name' => '<img src=x onerror=alert(1)>']],
            meta: ['school' => '"><script>alert(2)</script>'],
        );

        $html = (new HtmlExporter())->render($hostile);

        $t->assertFalse(str_contains($html, '<script>alert(1)</script>'),
            'XSS: the title was rendered unescaped');
        $t->assertFalse(str_contains($html, '<img src=x onerror'),
            'XSS: a row value was rendered unescaped');
        $t->assertFalse(str_contains($html, '"><script>alert(2)'),
            'XSS: a meta value broke out of its attribute');
        $t->assertTrue(str_contains($html, '&lt;script&gt;'), 'Nothing was escaped at all');
    });

    $t->test('the register downloads as CSV through the API',
        function (TestRunner $t) use ($call, $adminToken, $target): void {
            $response = $call('GET', '/api/v1/reports/monthly-register', $adminToken, [], [
                'section_uid' => $target['section_uid'],
                'year'        => (string) $target['y'],
                'month'       => (string) $target['m'],
                'format'      => 'csv',
            ]);

            $t->assertSame(200, $response->status());

            $headers = $response->headers();
            $t->assertTrue(str_contains($headers['Content-Type'] ?? '', 'text/csv'),
                'Wrong content type for a CSV download');
            $t->assertTrue(str_contains($headers['Content-Disposition'] ?? '', 'attachment'),
                'The report was not sent as an attachment');
            $t->assertSame('nosniff', $headers['X-Content-Type-Options'] ?? null,
                'A downloaded file without nosniff can be interpreted as something executable');
            $t->assertTrue(strlen($response->body()) > 50, 'The CSV body is suspiciously short');
        });

    $t->test('the register renders as printable HTML',
        function (TestRunner $t) use ($call, $adminToken, $target): void {
            $response = $call('GET', '/api/v1/reports/monthly-register', $adminToken, [], [
                'section_uid' => $target['section_uid'],
                'year'        => (string) $target['y'],
                'month'       => (string) $target['m'],
                'format'      => 'html',
            ]);

            $t->assertSame(200, $response->status());

            $body = $response->body();
            $t->assertTrue(str_contains($body, '@page'),
                'No print stylesheet — a month grid must print landscape');
            $t->assertTrue(str_contains($body, 'display: table-header-group'),
                'Headers will not repeat across printed pages');
        });

    $t->test('no temporary report files are left on disk',
        function (TestRunner $t) use ($call, $adminToken, $target): void {
            $directory = SAMS_ROOT . '/storage/reports';
            $before    = is_dir($directory) ? count(glob($directory . '/*') ?: []) : 0;

            $call('GET', '/api/v1/reports/monthly-register', $adminToken, [], [
                'section_uid' => $target['section_uid'],
                'year'        => (string) $target['y'],
                'month'       => (string) $target['m'],
                'format'      => 'csv',
            ]);

            $after = is_dir($directory) ? count(glob($directory . '/*') ?: []) : 0;

            $t->assertSame($before, $after,
                'A temporary report file was left behind — storage quota would creep up silently');
        });

    // ═══════════════════════════════════════════════════════════════════
    $t->suite('The async threshold');

    $t->test('a large report is QUEUED rather than rendered inline',
        function (TestRunner $t) use ($call, $adminToken, $target, $db, $pdo): void {
            // Dompdf on a few thousand rows exceeds memory_limit on shared
            // hosting and returns a white page. The async path is not an
            // optimisation, it is the difference between a report and nothing.
            Env::set('REPORT_SYNC_ROW_LIMIT', '1');

            $response = $call('GET', '/api/v1/reports/monthly-register', $adminToken, [], [
                'section_uid' => $target['section_uid'],
                'year'        => (string) $target['y'],
                'month'       => (string) $target['m'],
                'format'      => 'pdf',
            ]);

            Env::set('REPORT_SYNC_ROW_LIMIT', '5000');

            $t->assertSame(202, $response->status(),
                'A report over the threshold was rendered inline: ' . substr($response->body(), 0, 160));

            $data = $response->decoded()['data'];
            $t->assertSame('queued', $data['status']);

            $job = $pdo->query(
                "SELECT status, report_type, format FROM report_jobs
                  WHERE uid = '{$data['job_uid']}' AND tenant_id = 1"
            )->fetch();

            $t->assertTrue($job !== false, 'No report_jobs row was written');
            $t->assertSame('monthly_register', $job['report_type']);

            $db->write()->exec("DELETE FROM report_jobs WHERE uid = '{$data['job_uid']}'");
        });

    $t->test('a job belonging to another school is a 404',
        function (TestRunner $t) use ($call, $adminToken, $db, $pdo): void {
            $uid = \App\Support\Uid::generate();

            // The requester must be a user of tenant 2. The first version of
            // this fixture hardcoded user 1, and the COMPOSITE foreign key
            // (tenant_id, requested_by) -> users(tenant_id, id) rejected it
            // with a 1452 — the schema refusing to let a tenant-2 job be
            // attributed to a tenant-1 user. The constraint was right; the
            // fixture was wrong.
            $otherUser = (int) $pdo->query(
                'SELECT id FROM users WHERE tenant_id = 2 LIMIT 1'
            )->fetchColumn();

            $db->write()->prepare(
                'INSERT INTO report_jobs (uid, tenant_id, requested_by, report_type, format,
                                          parameters, status, expires_at)
                 VALUES (:uid, 2, :requested_by, "monthly_register", "csv", "{}", "queued",
                         DATE_ADD(NOW(), INTERVAL 1 DAY))'
            )->execute([':uid' => $uid, ':requested_by' => $otherUser]);

            $response = $call('GET', '/api/v1/reports/jobs/' . $uid, $adminToken);

            $t->assertSame(404, $response->status(),
                'A school read another school\'s report job');

            $db->write()->exec("DELETE FROM report_jobs WHERE uid = '{$uid}'");
        });
};
