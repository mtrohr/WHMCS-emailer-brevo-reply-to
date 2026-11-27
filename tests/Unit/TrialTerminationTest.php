<?php

namespace BrevoMailProvider\Tests\Unit;

use TrialTerminator;

class TrialTerminationTest extends \PHPUnit\Framework\TestCase
{
    /** @var string[] */
    private $log;

    /** @var array Arguments the finder received. */
    private $finderArgs;

    /** @var int[] Service IDs the terminator received. */
    private $terminated;

    protected function setUp(): void
    {
        $this->log = array();
        $this->finderArgs = null;
        $this->terminated = array();
    }

    private function make(array $config, array $services, $result = null)
    {
        $test = $this;
        return new TrialTerminator(
            $config,
            function ($productIds, $statuses, $cutoff) use ($test, $services) {
                $test->finderArgs = array($productIds, $statuses, $cutoff);
                return $services;
            },
            function ($service) use ($test, $result) {
                $test->terminated[] = $service['id'];
                if (is_callable($result)) {
                    return $result($service);
                }
                return $result ?: array('result' => 'success');
            },
            function ($message) use ($test) {
                $test->log[] = $message;
            }
        );
    }

    private function services($count)
    {
        $services = array();
        for ($i = 1; $i <= $count; $i++) {
            $services[] = array('id' => $i, 'userid' => 100 + $i, 'nextduedate' => '2026-11-01');
        }
        return $services;
    }

    public function testCutoffSubtractsDays()
    {
        $this->assertSame('2026-11-20', TrialTerminator::cutoffDate('2026-11-27', 7));
        $this->assertSame('2026-02-27', TrialTerminator::cutoffDate('2026-03-01', 2));
        $this->assertSame('2026-11-27', TrialTerminator::cutoffDate('2026-11-27', 0));
    }

    public function testNoProductIdsDoesNothing()
    {
        $summary = $this->make(array('productIds' => array(), 'dryRun' => false), $this->services(2))
            ->run('2026-11-27');

        $this->assertNull($this->finderArgs);
        $this->assertSame(array(), $this->terminated);
        $this->assertSame(0, $summary['found']);
        $this->assertStringContainsString('No trial product IDs set', $this->log[0]);
    }

    public function testNegativeDaysDoesNothing()
    {
        $this->make(array('productIds' => array(5), 'daysAfterExpiry' => -1, 'dryRun' => false), $this->services(1))
            ->run('2026-11-27');

        $this->assertNull($this->finderArgs);
        $this->assertSame(array(), $this->terminated);
    }

    public function testFinderGetsCleanProductIdsStatusesAndCutoff()
    {
        $this->make(array(
            'productIds' => array('5', 0, 'x', 12),
            'daysAfterExpiry' => 10,
            'statuses' => array('Active'),
            'dryRun' => false,
        ), array())->run('2026-11-27');

        $this->assertSame(array(array(5, 12), array('Active'), '2026-11-17'), $this->finderArgs);
    }

    public function testDryRunTerminatesNothing()
    {
        $summary = $this->make(array('productIds' => array(5)), $this->services(2))->run('2026-11-27');

        $this->assertSame(array(), $this->terminated);
        $this->assertSame(2, $summary['found']);
        $this->assertSame(2, $summary['skipped']);
        $this->assertStringContainsString('Dry run. Would terminate trial service #1 (client #101)', $this->log[0]);
    }

    public function testTerminatesEveryExpiredService()
    {
        $summary = $this->make(array('productIds' => array(5), 'dryRun' => false), $this->services(3))
            ->run('2026-11-27');

        $this->assertSame(array(1, 2, 3), $this->terminated);
        $this->assertSame(3, $summary['terminated']);
        $this->assertSame(0, $summary['failed']);
        $this->assertSame('Trial Termination: Terminated trial service #1 (client #101), expired 2026-11-01.', $this->log[0]);
    }

    public function testFailureIsLoggedAndRunContinues()
    {
        $result = function ($service) {
            return $service['id'] === 2
                ? array('result' => 'error', 'message' => 'Server unreachable')
                : array('result' => 'success');
        };
        $summary = $this->make(array('productIds' => array(5), 'dryRun' => false), $this->services(3), $result)
            ->run('2026-11-27');

        $this->assertSame(array(1, 2, 3), $this->terminated);
        $this->assertSame(2, $summary['terminated']);
        $this->assertSame(1, $summary['failed']);
        $this->assertStringContainsString('Failed to terminate trial service #2 (client #102)', $this->log[1]);
        $this->assertStringContainsString('Server unreachable', $this->log[1]);
    }

    public function testMaxPerRunCapsTerminations()
    {
        $summary = $this->make(array('productIds' => array(5), 'maxPerRun' => 2, 'dryRun' => false), $this->services(5))
            ->run('2026-11-27');

        $this->assertSame(array(1, 2), $this->terminated);
        $this->assertSame(5, $summary['found']);
        $this->assertSame(3, $summary['skipped']);
        $this->assertStringContainsString('3 services wait for the next run', implode("\n", $this->log));
    }

    public function testMaxPerRunZeroMeansNoCap()
    {
        $this->make(array('productIds' => array(5), 'maxPerRun' => 0, 'dryRun' => false), $this->services(4))
            ->run('2026-11-27');

        $this->assertSame(array(1, 2, 3, 4), $this->terminated);
    }

    public function testSummaryLineIsLogged()
    {
        $this->make(array('productIds' => array(5), 'dryRun' => false), $this->services(1))->run('2026-11-27');

        $this->assertSame(
            'Trial Termination: Run finished. Cutoff 2026-11-20. Found 1, terminated 1, failed 0, skipped 0.',
            end($this->log)
        );
    }
}
