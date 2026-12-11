<?php

declare(strict_types=1);

namespace Ownswitch\Tests\Support;

use Ownswitch\Support\CapBlockNote;
use Ownswitch\Tests\TestCase;

final class CapBlockNoteTest extends TestCase
{
    public function test_trunk_line_names_buy_and_cap(): void
    {
        $line = CapBlockNote::trunkLine('Peer A', '0.009', '0.008');
        $this->assertSame('Blocked by trunk CAP (Peer A, buy 0.009 > cap 0.008)', $line);
        $this->assertTrue(CapBlockNote::isTrunk($line));
        $this->assertTrue(CapBlockNote::isCap($line));
    }

    public function test_missing_buy_rate_is_still_a_cap_block(): void
    {
        $line = CapBlockNote::trunkLine('Peer A', '', '0.008');
        $this->assertStringContains('no provider rate', $line);
        $this->assertTrue(CapBlockNote::isTrunk($line));
    }

    public function test_encode_roundtrip_and_summary(): void
    {
        $skips = [
            ['id' => 4, 'name' => 'Peer A', 'buy' => '0.009', 'cap' => '0.008'],
            ['id' => 9, 'name' => 'Peer B', 'buy' => '', 'cap' => '0.005'],
        ];
        $decoded = CapBlockNote::decode(CapBlockNote::encode($skips));
        $this->assertSame($skips, $decoded);
        $summary = CapBlockNote::summary($skips);
        $this->assertTrue(CapBlockNote::isTrunk($summary));
        $this->assertStringContains('Peer A buy 0.009 > cap 0.008', $summary);
        $this->assertStringContains('Peer B no provider rate', $summary);
    }

    public function test_user_cap_is_not_a_vendor_error(): void
    {
        $reason = 'Blocked by user CAP (tariff 0.01 > cap 0.006)';
        $this->assertTrue(CapBlockNote::isUser($reason));
        $this->assertFalse(CapBlockNote::isTrunk($reason));
        $this->assertTrue(CapBlockNote::isCap($reason));
        $this->assertSame('UCAP', CapBlockNote::code($reason));
        $this->assertSame('UCAP', CapBlockNote::resultLabel($reason));
    }

    public function test_trunk_cap_code_is_tcap(): void
    {
        $reason = CapBlockNote::trunkLine('Peer A', '0.009', '0.008');
        $this->assertSame('TCAP', CapBlockNote::code($reason));
        $this->assertSame('TCAP', CapBlockNote::resultLabel($reason));
    }

    public function test_no_balance_code_is_nb(): void
    {
        $this->assertTrue(CapBlockNote::isNoBalance('No Balance'));
        $this->assertTrue(CapBlockNote::isNoBalance('Payment Required'));
        $this->assertSame('N-B', CapBlockNote::code('No Balance'));
        $this->assertSame('No Balance', CapBlockNote::resultLabel('402 No Balance'));
        $this->assertSame('No Balance', CapBlockNote::resultLabel('No Balance'));
    }

    public function test_reserve_restricted_code_is_rr(): void
    {
        $this->assertTrue(CapBlockNote::isReserveRestricted('Reserve Restricted'));
        $this->assertTrue(CapBlockNote::isReserveRestricted('402 Reserve Restricted'));
        $this->assertFalse(CapBlockNote::isNoBalance('402 Reserve Restricted'));
        $this->assertSame('R-R', CapBlockNote::code('Reserve Restricted'));
        $this->assertSame('Reserve Restricted', CapBlockNote::resultLabel('402 Reserve Restricted'));
    }
}
