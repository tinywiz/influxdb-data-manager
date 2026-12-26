<?php
declare(strict_types=1);

final class TestRunner
{
    public static int $passed = 0;
    public static int $failed = 0;
    /** @var list<string> */
    public static array $failures = [];
    public static string $suite = '';

    public static function test(string $name, callable $fn): void
    {
        try {
            $fn();
            self::$passed++;
            echo "  PASS  {$name}\n";
        } catch (Throwable $e) {
            self::$failed++;
            self::$failures[] = $name . ': ' . $e->getMessage();
            echo "  FAIL  {$name}\n        " . str_replace("\n", "\n        ", $e->getMessage()) . "\n";
        }
    }

    public static function summary(): never
    {
        echo "\n" . self::$suite . ': ' . self::$passed . ' passed, ' . self::$failed . " failed\n";
        if (self::$failed > 0) {
            echo "FAILURES:\n";
            foreach (self::$failures as $f) {
                echo " - $f\n";
            }
            exit(1);
        }
        echo "OK\n";
        exit(0);
    }
}

function t_true(bool $condition, string $message = 'Expected true'): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function t_same(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(($message !== '' ? $message . ': ' : '') .
            'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function t_contains(string $needle, string $haystack, string $message = ''): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException(($message !== '' ? $message . ': ' : '') .
            'expected to find ' . var_export($needle, true) . ' in ' . var_export(substr($haystack, 0, 500), true));
    }
}

function t_not_contains(string $needle, string $haystack, string $message = ''): void
{
    if (str_contains($haystack, $needle)) {
        throw new RuntimeException(($message !== '' ? $message . ': ' : '') .
            'did not expect to find ' . var_export($needle, true));
    }
}

function t_throws(callable $fn, string $expectedClass = Throwable::class, ?string $messagePart = null): Throwable
{
    try {
        $fn();
    } catch (Throwable $e) {
        if (!($e instanceof $expectedClass)) {
            throw new RuntimeException('Expected ' . $expectedClass . ', got ' . $e::class . ': ' . $e->getMessage());
        }
        if ($messagePart !== null && !str_contains($e->getMessage(), $messagePart)) {
            throw new RuntimeException('Exception message did not contain ' . var_export($messagePart, true) . ': ' . $e->getMessage());
        }
        return $e;
    }
    throw new RuntimeException('Expected ' . $expectedClass . ' to be thrown.');
}

function t_close(float $expected, float $actual, float $epsilon = 0.000001): void
{
    if (abs($expected - $actual) > $epsilon) {
        throw new RuntimeException("Expected $expected ± $epsilon, got $actual");
    }
}

function t_rmdir_recursive(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = scandir($dir) ?: [];
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . '/' . $item;
        if (is_dir($path) && !is_link($path)) {
            t_rmdir_recursive($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}
