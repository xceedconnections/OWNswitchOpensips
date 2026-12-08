<?php

declare(strict_types=1);

namespace Ownswitch\Tests\Support;

use Ownswitch\Support\DelayedBye;
use Ownswitch\Tests\TestCase;

final class DelayedByeTest extends TestCase
{
    public function testExtensionMatchesMcdTable(): void
    {
        $this->assertSame(20, DelayedBye::extensionSeconds(5, 25, 0));
        $this->assertSame(15, DelayedBye::extensionSeconds(10, 25, 0));
        $this->assertSame(5, DelayedBye::extensionSeconds(20, 25, 0));
        $this->assertSame(0, DelayedBye::extensionSeconds(25, 25, 0));
        $this->assertSame(0, DelayedBye::extensionSeconds(40, 25, 0));
        // User example: 10s talk, MCD 12 → 2s hold.
        $this->assertSame(2, DelayedBye::extensionSeconds(10, 12, 0));
    }

    public function testExtraDelayedByeAddsOnTop(): void
    {
        $this->assertSame(22, DelayedBye::extensionSeconds(5, 25, 2));
        $this->assertSame(2, DelayedBye::extensionSeconds(40, 25, 2));
        $this->assertSame(3, DelayedBye::extensionSeconds(10, 0, 3));
    }

    public function testCarrierDurationUsesHoldWhenApplied(): void
    {
        // Hold applied → buy always uses extended connected time (checkbox ignored).
        $this->assertSame(25, DelayedBye::carrierDuration(8, 25, 0, false));
        $this->assertSame(25, DelayedBye::carrierDuration(8, 25, 0, true));
        $this->assertSame(27, DelayedBye::carrierDuration(8, 25, 2, true));
        $this->assertSame(12, DelayedBye::carrierDuration(10, 12, 0, false));
        // No hold → actual only.
        $this->assertSame(40, DelayedBye::carrierDuration(40, 25, 0, true));
        $this->assertSame(40, DelayedBye::carrierDuration(40, 25, 0, false));
        // Extra Delayed Bye alone still extends buy.
        $this->assertSame(42, DelayedBye::carrierDuration(40, 25, 2, true));
        $this->assertSame(42, DelayedBye::carrierDuration(40, 25, 2, false));
    }

    public function testSummarizeCallShowsAppliedHold(): void
    {
        $s = DelayedBye::summarizeCall([
            'delay_bye' => 0,
            'delay_mcd' => 12,
            'actual' => 10,
        ]);
        $this->assertSame(0, $s['delay_bye']);
        $this->assertSame(12, $s['delay_mcd']);
        $this->assertSame(2, $s['mcd_hold']);
        $this->assertSame(2, $s['hold']);
        $this->assertTrue($s['applied']);
        $this->assertSame(12, $s['carrier_seconds']);

        $off = DelayedBye::summarizeCall([
            'delay_bye' => 0,
            'delay_mcd' => 0,
            'actual' => 10,
        ]);
        $this->assertSame(0, $off['hold']);
        $this->assertFalse($off['applied']);
        $this->assertSame(10, $off['carrier_seconds']);
    }

    public function testTraceAnnotationIncludesZeroes(): void
    {
        $text = DelayedBye::traceAnnotation(10, 0, 0);
        $this->assertStringContainsString('Delay BYE: 0s', $text);
        $this->assertStringContainsString('Delay MCD: 0s', $text);
        $this->assertStringContainsString('Hold added: 0s', $text);
        $this->assertStringContainsString('Delay applied: no', $text);

        $on = DelayedBye::traceAnnotation(10, 12, 0);
        $this->assertStringContainsString('Delay MCD: 12s', $on);
        $this->assertStringContainsString('Hold added: 2s', $on);
        $this->assertStringContainsString('carrier 12s', $on);
        $this->assertStringContainsString('Delay applied: yes', $on);
    }

    public function testEnabledDefaultsOff(): void
    {
        $this->assertFalse(DelayedBye::enabled(0, 0));
        $this->assertTrue(DelayedBye::enabled(25, 0));
        $this->assertTrue(DelayedBye::enabled(0, 5));
    }

    public function testClamp(): void
    {
        $this->assertSame(0, DelayedBye::clampSeconds(-3));
        $this->assertSame(25, DelayedBye::clampSeconds(25));
        $this->assertSame(DelayedBye::MAX_SECONDS, DelayedBye::clampSeconds(99999));
    }
}
