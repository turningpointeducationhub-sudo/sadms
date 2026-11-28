<?php

declare(strict_types=1);

/*
 * A tiny test harness (no PHPUnit needed, matching the rest of the SADMS repository).
 * Run: php tests/run.php
 */

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/Fakes.php';

final class TestFailure extends \RuntimeException
{
}

/** @var array{passed: int, failed: list<string>} $GLOBALS['__results'] */
$GLOBALS['__results'] = ['passed' => 0, 'failed' => []];

function test(string $name, callable $fn): void
{
    try {
        $fn();
        ++$GLOBALS['__results']['passed'];
        echo "  ok   {$name}\n";
    } catch (\Throwable $e) {
        $GLOBALS['__results']['failed'][] = $name;
        $where = $e instanceof TestFailure ? '' : ' (' . get_class($e) . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . ')';
        echo "  FAIL {$name}\n       " . $e->getMessage() . $where . "\n";
    }
}

function check(bool $condition, string $message = 'expected condition to be true'): void
{
    if (!$condition) {
        throw new TestFailure($message);
    }
}

function same(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        throw new TestFailure(($message !== '' ? $message . ': ' : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function contains(string $needle, string $haystack, string $message = ''): void
{
    if (!str_contains($haystack, $needle)) {
        throw new TestFailure(($message !== '' ? $message . ': ' : '') . "expected to find '{$needle}' in '" . mb_substr($haystack, 0, 300) . "'");
    }
}

function not_contains(string $needle, string $haystack, string $message = ''): void
{
    if (str_contains($haystack, $needle)) {
        throw new TestFailure(($message !== '' ? $message . ': ' : '') . "did not expect '{$needle}' in '" . mb_substr($haystack, 0, 300) . "'");
    }
}

function section(string $title): void
{
    echo "\n{$title}\n";
}
