<?php

declare(strict_types=1);

/**
 * Creates the first Super Admin — interactively, never with a default password.
 *
 * A seeded account with a known password is how SaaS platforms get owned in
 * week one. Attackers scan for exactly this. So:
 *   * the password is typed by the operator, never generated into a file
 *   * it is checked against a minimum length and a common-password list
 *   * terminal echo is disabled while typing where the OS allows it
 *   * the account is created once; re-running does not reset the password
 */
final class SuperAdminSeeder extends Seeder
{
    public function name(): string
    {
        return 'Super Admin account';
    }

    public function run(): void
    {
        $roleId = $this->scalar("SELECT id FROM roles WHERE tenant_id IS NULL AND slug = 'super_admin'");

        if ($roleId === null) {
            throw new RuntimeException('super_admin role missing. Run RoleSeeder first.');
        }

        $existing = $this->scalar('SELECT COUNT(*) FROM users WHERE tenant_id IS NULL AND role_id = :r',
            [':r' => (int) $roleId]);

        if ((int) $existing > 0) {
            $this->say('a Super Admin already exists — skipping (use the UI to add more)', 'warn');
            return;
        }

        sams_out('');
        sams_out('  Create the first Super Admin', 'bold');
        sams_out('  This account owns the entire platform. Use a real address you control.', 'dim');
        sams_out('');

        $firstName = $this->ask('  First name', 'Platform');
        $lastName  = $this->ask('  Last name', 'Owner');
        $email     = $this->askEmail('  Email');
        $password  = $this->askPassword('  Password');

        $this->exec(
            'INSERT INTO users
                (uid, tenant_id, role_id, first_name, last_name, email, password_hash,
                 status, email_verified_at, must_change_password, password_changed_at, token_version)
             VALUES
                (:uid, NULL, :role_id, :first, :last, :email, :hash,
                 "active", NOW(), 0, NOW(), 1)',
            [
                ':uid'     => $this->uid(),
                ':role_id' => (int) $roleId,
                ':first'   => $firstName,
                ':last'    => $lastName,
                ':email'   => $email,
                ':hash'    => $this->hashPassword($password),
            ]
        );

        sams_out('');
        $this->say("Super Admin created: {$email}", 'ok');
        $this->say('The password was not written to any file or log.', 'dim');
    }

    private function ask(string $label, string $default): string
    {
        echo "{$label} [{$default}]: ";
        $value = trim((string) fgets(STDIN));

        return $value === '' ? $default : $value;
    }

    private function askEmail(string $label): string
    {
        while (true) {
            echo "{$label}: ";
            $value = trim((string) fgets(STDIN));

            if (filter_var($value, FILTER_VALIDATE_EMAIL)) {
                return $value;
            }

            sams_out('  Not a valid email address.', 'error');
        }
    }

    /**
     * Read a password without echoing it, then confirm it.
     *
     * `stty -echo` works on Linux and macOS, which covers Hostinger SSH and a
     * developer's machine. On Windows without a POSIX shell the input is
     * visible; we warn rather than pretend otherwise.
     */
    private function askPassword(string $label): string
    {
        $canHide = PHP_OS_FAMILY !== 'Windows' && function_exists('shell_exec');

        if (!$canHide) {
            sams_out('  (this terminal cannot hide input — the password will be visible)', 'warn');
        }

        while (true) {
            $first  = $this->readSecret("{$label}: ", $canHide);
            $errors = $this->validatePassword($first);

            if ($errors !== []) {
                foreach ($errors as $error) {
                    sams_out("  {$error}", 'error');
                }
                continue;
            }

            $second = $this->readSecret('  Confirm password: ', $canHide);

            if (!hash_equals($first, $second)) {
                sams_out('  Passwords do not match.', 'error');
                continue;
            }

            return $first;
        }
    }

    private function readSecret(string $prompt, bool $canHide): string
    {
        echo $prompt;

        if ($canHide) {
            shell_exec('stty -echo');
        }

        $value = trim((string) fgets(STDIN));

        if ($canHide) {
            shell_exec('stty echo');
            echo "\n";
        }

        return $value;
    }

    /** @return string[] */
    private function validatePassword(string $password): array
    {
        $errors = [];

        // 12 for platform-level accounts, matching platform_settings.
        if (strlen($password) < 12) {
            $errors[] = 'Must be at least 12 characters.';
        }

        // Deliberately NOT enforcing symbol/digit/case composition rules. They
        // push people toward Password1! patterns that are easy to crack and
        // hard to remember. Length plus a blocklist is more effective.
        $common = [
            'password', 'admin', '123456', 'qwerty', 'letmein', 'welcome',
            'superadmin', 'school', 'sams', 'changeme', 'passw0rd', 'iloveyou',
        ];

        $lower = strtolower($password);
        foreach ($common as $bad) {
            if (str_contains($lower, $bad)) {
                $errors[] = "Contains the common word '{$bad}'. Choose something less guessable.";
                break;
            }
        }

        if (preg_match('/^(.)\1+$/', $password)) {
            $errors[] = 'Cannot be a single repeated character.';
        }

        return $errors;
    }
}
