<?php

declare(strict_types=1);

namespace n5s\BlockVisitor\Tests;

use Closure;
use n5s\BlockVisitor\Tests\Support\AssertsHtml;
use PHPUnit\Framework\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use AssertsHtml;

    protected static function fixturesPath(): string
    {
        return __DIR__ . '/fixtures';
    }

    protected static function fixture(string $name): string
    {
        return \file_get_contents(self::fixturesPath() . '/' . $name);
    }

    /**
     * Asserts that a run does not cost the square of its size.
     *
     * Each size is timed several times and the fastest run kept, which is the one the rest of
     * the machine disturbed the least: a single timing fails on a busy machine. The cycle
     * collector runs before each timing, so the trees a previous run left behind are freed
     * first and every timing starts from the same state.
     *
     * @param Closure(int): float $time Runs once at the given size and returns the CPU time it
     *                                  took, read with `cpuTime()`.
     */
    protected static function assertStaysLinear(Closure $time, int $small = 5000, int $large = 20000): void
    {
        $fastest = static function (int $size) use ($time): float {
            $runs = [];
            for ($run = 0; $run < 3; $run++) {
                \gc_collect_cycles();
                $runs[] = $time($size);
            }

            return \min($runs);
        };

        // Four times the size: linear is 4x, quadratic 16x. Leave room for noise.
        self::assertLessThan(8 * $fastest($small), $fastest($large));
    }

    /**
     * The CPU time this process has used so far, in nanoseconds.
     *
     * A cost is measured in CPU time, not in elapsed time: on a busy machine a long run is
     * interrupted where a short one is not, and the time spent waiting counts four times the
     * size as far more than four times the cost.
     */
    protected static function cpuTime(): float
    {
        $usage = \getrusage();
        if ($usage === false) {
            self::fail('The CPU time of the process cannot be read.');
        }

        return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1e9
            + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) * 1e3;
    }
}
