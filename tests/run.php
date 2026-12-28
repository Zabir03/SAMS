<?php

declare(strict_types=1);

/**
 * A dependency-free test runner.
 *
 * PHPUnit is the eventual home for these (composer.json is ready for it), but
 * the foundation must be verifiable on a machine where Composer has not run —
 * including a shared host where it cannot. A test you can always run beats a
 * better test you sometimes can.
 *
 * Usage: php tests/run.php
 * Exit code 1 on any failure, so it can gate a deploy.
 */

define('SAMS_ROOT', dirname(__DIR__));

require SAMS_ROOT . '/app/Core/Autoloader.php';
$autoloader = new App\Core\Autoloader();
$autoloader->addNamespace('App', SAMS_ROOT . '/app');
$autoloader->register();
require SAMS_ROOT . '/app/Support/helpers.php';

final class TestRunner
{
    private int $passed = 0;
    private int $failed = 0;
    private array $failures = [];
    private string $suite = '';

    public function suite(string $name): void
    {
        $this->suite = $name;
        echo "\n\033[1m  {$name}\033[0m\n";
    }

    public function test(string $description, callable $assertion): void
    {
        try {
            $assertion($this);
            $this->passed++;
            echo "    \033[32mPASS\033[0m  {$description}\n";
        } catch (Throwable $e) {
            $this->failed++;
            $this->failures[] = "{$this->suite} / {$description}: " . $e->getMessage();
            echo "    \033[31mFAIL\033[0m  {$description}\n";
            echo "          \033[31m{$e->getMessage()}\033[0m\n";
        }
    }

    public function assertTrue(bool $condition, string $message = 'Expected true'): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    public function assertFalse(bool $condition, string $message = 'Expected false'): void
    {
        $this->assertTrue(!$condition, $message);
    }

    public function assertSame(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException($message !== '' ? $message : sprintf(
                'Expected %s, got %s',
                var_export($expected, true),
                var_export($actual, true)
            ));
        }
    }

    public function assertNull(mixed $value, string $message = 'Expected null'): void
    {
        $this->assertTrue($value === null, $message . ', got ' . var_export($value, true));
    }

    public function assertNotNull(mixed $value, string $message = 'Expected a value, got null'): void
    {
        $this->assertTrue($value !== null, $message);
    }

    public function assertCount(int $expected, array $actual, string $message = ''): void
    {
        if (count($actual) !== $expected) {
            throw new RuntimeException($message !== '' ? $message
                : "Expected {$expected} items, got " . count($actual));
        }
    }

    /** Assert that a callable throws a given exception class. */
    public function assertThrows(string $exceptionClass, callable $callback, string $message = ''): void
    {
        try {
            $callback();
        } catch (Throwable $e) {
            if ($e instanceof $exceptionClass) {
                return;
            }

            throw new RuntimeException(
                "Expected {$exceptionClass}, got " . $e::class . ': ' . $e->getMessage()
            );
        }

        throw new RuntimeException($message !== '' ? $message
            : "Expected {$exceptionClass} to be thrown, but nothing was thrown.");
    }

    public function summary(): int
    {
        $total = $this->passed + $this->failed;

        echo "\n" . str_repeat('─', 60) . "\n";

        if ($this->failed === 0) {
            echo "  \033[32m{$this->passed} of {$total} assertions passed.\033[0m\n\n";

            return 0;
        }

        echo "  \033[31m{$this->failed} of {$total} FAILED\033[0m\n\n";
        foreach ($this->failures as $failure) {
            echo "  - {$failure}\n";
        }
        echo "\n";

        return 1;
    }
}

$runner = new TestRunner();

foreach (glob(__DIR__ . '/{Unit,Feature,Security}/*Test.php', GLOB_BRACE) ?: [] as $file) {
    (require $file)($runner);
}

exit($runner->summary());
