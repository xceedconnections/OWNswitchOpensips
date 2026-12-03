<?php

declare(strict_types=1);

namespace Ownswitch\Tests\Support;

use Ownswitch\Support\FailoverSipCodes;
use Ownswitch\Tests\TestCase;

final class FailoverSipCodesTest extends TestCase
{
    public function test_accepts_ucap_and_tcap_with_sip_codes(): void
    {
        $norm = FailoverSipCodes::normalize('408, 480, TCAP, ucap, 503');
        $this->assertSame('408,480,TCAP,UCAP,503', $norm);
        $this->assertSame(['408', '480', '503'], FailoverSipCodes::numeric($norm));
    }

    public function test_legacy_tc_uc_aliases_normalize(): void
    {
        $this->assertSame('408,TCAP,UCAP', FailoverSipCodes::normalize('408,T-C,U-C'));
    }

    public function test_tcap_and_ucap_failover_flags(): void
    {
        $this->assertTrue(FailoverSipCodes::allowsTrunkCap('408,480,486,503,TCAP'));
        $this->assertTrue(FailoverSipCodes::allowsTrunkCap('408,CAP'));
        $this->assertTrue(FailoverSipCodes::allowsTrunkCap('408,480,486,503')); // legacy
        $this->assertFalse(FailoverSipCodes::allowsTrunkCap('408,UCAP'));
        $this->assertTrue(FailoverSipCodes::allowsTrunkCap('408,480,486,503,TCAP,UCAP'));
        $this->assertFalse(FailoverSipCodes::allowsUserCapFailover('408,TCAP'));
        $this->assertTrue(FailoverSipCodes::allowsUserCapFailover('408,UCAP,TCAP'));
        $this->assertTrue(FailoverSipCodes::allowsUserCapFailover('408,480,486,503,TCAP,UCAP'));
    }
}
