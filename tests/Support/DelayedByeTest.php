<?php

declare(strict_types=1);

namespace Ownswitch\Tests\Support;

use Ownswitch\Services\Billing\RatingService;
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
        $this->assertSame(2, DelayedBye::extensionSeconds(10, 12, 0));
        // Feature off → no hold.
        $this->assertSame(0, DelayedBye::extensionSeconds(5, 0, 0));
    }

    public function testExtraDelayedByeAddsOnTop(): void
    {
        $this->assertSame(22, DelayedBye::extensionSeconds(5, 25, 2));
        $this->assertSame(2, DelayedBye::extensionSeconds(40, 25, 2));
        $this->assertSame(3, DelayedBye::extensionSeconds(10, 0, 3));
    }

    public function testCarrierDurationHonoursBuyingFlag(): void
    {
        // Feature on + count buying → extended.
        $this->assertSame(8, DelayedBye::carrierDuration(8, 25, 0, false));
        $this->assertSame(25, DelayedBye::carrierDuration(8, 25, 0, true));
        $this->assertSame(27, DelayedBye::carrierDuration(8, 25, 2, true));
        $this->assertSame(12, DelayedBye::carrierDuration(10, 12, 0, true));
        $this->assertSame(10, DelayedBye::carrierDuration(10, 12, 0, false));
        // Feature off → always actual.
        $this->assertSame(5, DelayedBye::carrierDuration(5, 0, 0, true));
        $this->assertSame(5, DelayedBye::carrierDuration(5, 0, 0, false));
        $this->assertSame(40, DelayedBye::carrierDuration(40, 25, 0, true));
        $this->assertSame(42, DelayedBye::carrierDuration(40, 25, 2, true));
    }

    public function testSummarizeIgnoresBillableWhenFeatureOff(): void
    {
        // Regression: I/S billable 12s on a 5s call must not look like Delayed Bye.
        $off = DelayedBye::summarizeCall([
            'delay_bye' => 0,
            'delay_mcd' => 0,
            'actual' => 5,
            'duration_carrier' => 12,
            'count_buying' => true,
        ]);
        $this->assertFalse($off['applied']);
        $this->assertSame(0, $off['hold']);
        $this->assertSame(5, $off['carrier_seconds']);
        $this->assertFalse($off['buy_uses_hold']);
    }

    public function testSummarizeCallShowsAppliedHoldWhenEnabled(): void
    {
        $s = DelayedBye::summarizeCall([
            'delay_bye' => 0,
            'delay_mcd' => 12,
            'actual' => 10,
            'count_buying' => true,
        ]);
        $this->assertSame(0, $s['delay_bye']);
        $this->assertSame(12, $s['delay_mcd']);
        $this->assertSame(2, $s['mcd_hold']);
        $this->assertSame(2, $s['hold']);
        $this->assertTrue($s['applied']);
        $this->assertTrue($s['buy_uses_hold']);
        $this->assertSame(12, $s['carrier_seconds']);

        $holdNoBuy = DelayedBye::summarizeCall([
            'delay_bye' => 0,
            'delay_mcd' => 12,
            'actual' => 10,
            'count_buying' => false,
        ]);
        $this->assertTrue($holdNoBuy['applied']);
        $this->assertFalse($holdNoBuy['buy_uses_hold']);
        // Hold still shows carrier estimate; buy stays on actual when checkbox off.
        $this->assertSame(12, $holdNoBuy['carrier_seconds']);
    }

    public function testTrunkSettingsOverrideStaleTraceHold(): void
    {
        $s = DelayedBye::summarizeCall([
            'delay_bye' => 0,
            'delay_mcd' => 0,
            'actual' => 5,
            'sip_trace' => "Delay BYE: 0s\nDelay MCD: 0s\nHold added: 7s (actual 5s → carrier 12s)\nDelay applied: yes\n",
        ]);
        $this->assertFalse($s['applied']);
        $this->assertSame(0, $s['hold']);
        $this->assertSame(5, $s['carrier_seconds']);
    }

    public function testTraceAnnotationIncludesZeroes(): void
    {
        $text = DelayedBye::traceAnnotation(10, 0, 0, false);
        $this->assertStringContainsString('Delay BYE: 0s', $text);
        $this->assertStringContainsString('Delay MCD: 0s', $text);
        $this->assertStringContainsString('Hold added: 0s', $text);
        $this->assertStringContainsString('Delay applied: no', $text);
        $this->assertStringContainsString('Buy uses hold: no', $text);

        $on = DelayedBye::traceAnnotation(10, 12, 0, true);
        $this->assertStringContainsString('Delay MCD: 12s', $on);
        $this->assertStringContainsString('Hold added: 2s', $on);
        $this->assertStringContainsString('Delay applied: yes', $on);
        $this->assertStringContainsString('Buy uses hold: yes', $on);
    }

    public function testBuyConnectedRatedWithProviderIncrements(): void
    {
        // Actual 10s, MCD 12, Count in Buying → connected 12s, then provider I/S.
        $connected = DelayedBye::carrierDuration(10, 12, 0, true);
        $this->assertSame(12, $connected);
        $rating = new RatingService();
        $this->assertSame(12, $rating->billableSeconds($connected, 12, 6));
        $this->assertSame(12, $rating->billableSeconds($connected, 6, 6));
        $this->assertSame(30, $rating->billableSeconds($connected, 30, 6));

        // Without Count in Buying → rate actual talk only.
        $actualOnly = DelayedBye::carrierDuration(10, 12, 0, false);
        $this->assertSame(10, $actualOnly);
        $this->assertSame(12, $rating->billableSeconds($actualOnly, 12, 6));
        $this->assertSame(12, $rating->billableSeconds($actualOnly, 6, 6));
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
