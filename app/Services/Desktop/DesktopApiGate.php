<?php

declare(strict_types=1);

namespace Ownswitch\Services\Desktop;

use Ownswitch\Services\Settings\SettingsService;
use PDO;

/** Master switch for Windows Softphone / Desktop API connectivity. */
final class DesktopApiGate
{
    public const SETTING_KEY = 'desktop_api_enabled';

    public function __construct(private PDO $pdo)
    {
    }

    public function isEnabled(): bool
    {
        $s = new SettingsService($this->pdo);
        $raw = $s->get(self::SETTING_KEY, '1');
        if ($raw === null || $raw === '') {
            return true;
        }
        return in_array(strtolower(trim($raw)), ['1', 'true', 'yes', 'on'], true);
    }

    public function enable(?int $userId = null): void
    {
        (new SettingsService($this->pdo))->set(self::SETTING_KEY, '1', $userId);
    }

    public function disable(?int $userId = null): void
    {
        (new SettingsService($this->pdo))->set(self::SETTING_KEY, '0', $userId);
        (new DesktopTokenService($this->pdo))->revokeAll();
    }
}
