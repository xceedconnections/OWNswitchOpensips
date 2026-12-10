<?php

declare(strict_types=1);

namespace Ownswitch\Tests\Unit\Payments;

use Ownswitch\Services\Payments\BankAccountService;
use Ownswitch\Tests\TestCase;
use PDO;

final class BankAccountServiceTest extends TestCase
{
    private function svc(): BankAccountService
    {
        // Validation does not touch PDO; a lightweight sqlite memory handle is enough.
        return new BankAccountService(new PDO('sqlite::memory:'));
    }

    public function testInternationalRequiresIban(): void
    {
        [$data, $errors] = $this->svc()->validate([
            'account_type' => 'international',
            'title' => 'USD wire',
            'bank_name' => 'Example Bank',
            'account_number' => '123',
            'iban' => '',
            'enabled' => 1,
        ]);
        $this->assertArrayHasKey('iban', $errors);
        $this->assertSame('international', $data['account_type']);
    }

    public function testLocalRequiresAccountNumber(): void
    {
        [, $errors] = $this->svc()->validate([
            'account_type' => 'local',
            'title' => 'PKR local',
            'bank_name' => 'Local Bank',
            'account_number' => '',
            'iban' => 'PK00TEST',
            'enabled' => 1,
        ]);
        $this->assertArrayHasKey('account_number', $errors);
    }

    public function testValidInternational(): void
    {
        [$data, $errors] = $this->svc()->validate([
            'account_type' => 'international',
            'title' => 'USD wire',
            'bank_name' => 'Example Bank',
            'account_number' => '',
            'iban' => 'gb29 nwbk 6016 1331 9268 19',
            'enabled' => 1,
        ]);
        $this->assertSame([], $errors);
        $this->assertSame('GB29NWBK60161331926819', $data['iban']);
        $this->assertNull($data['account_number']);
    }

    public function testLabel(): void
    {
        $label = BankAccountService::label([
            'title' => 'Ops',
            'bank_name' => 'HBL',
            'account_type' => 'local',
        ]);
        $this->assertSame('Ops — HBL (Local)', $label);
    }
}
