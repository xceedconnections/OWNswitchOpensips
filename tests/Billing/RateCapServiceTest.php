<?php

declare(strict_types=1);

namespace Ownswitch\Tests\Billing;

use Ownswitch\Services\Billing\RateCapService;
use PHPUnit\Framework\TestCase;

final class RateCapServiceTest extends TestCase
{
    public function testNormalizeType(): void
    {
        $this->assertSame('intra', RateCapService::normalizeType('intra'));
        $this->assertSame('inter', RateCapService::normalizeType('INTER'));
        $this->assertSame('intra', RateCapService::normalizeType(''));
        $this->assertSame('intra', RateCapService::normalizeType('other'));
    }
}
