<?php

declare(strict_types=1);

namespace Ownswitch\Support;

use Ownswitch\App;

final class View
{
    /** @param array<string,mixed> $data */
    public static function render(string $template, array $data = [], ?string $layout = 'layout'): string
    {
        $content = self::capture($template, $data);
        if ($layout === null) {
            return $content;
        }
        $session = App::session();
        $user = current_user();
        $role = is_array($user) ? (string) ($user['role'] ?? '') : '';
        $killSwitch = false;
        try {
            $killSwitch = (new \Ownswitch\Services\Settings\SettingsService(App::db()))->bool('kill_switch');
        } catch (\Throwable) {
            $killSwitch = false;
        }
        $customerAccountStatus = null;
        if (is_array($user) && in_array($role, ['customer_owner', 'customer_tech'], true) && !empty($user['customer_id'])) {
            try {
                $st = App::db()->prepare('SELECT status FROM customers WHERE id = ? LIMIT 1');
                $st->execute([(int) $user['customer_id']]);
                $customerAccountStatus = \Ownswitch\Support\CustomerAccountStatus::normalize(
                    (string) ($st->fetchColumn() ?: 'active')
                );
            } catch (\Throwable) {
                $customerAccountStatus = 'active';
            }
        }
        $menuUser = is_array($user) ? $user : null;
        return self::capture($layout, $data + [
            'content' => $content,
            'flashes' => $session->pullFlash(),
            'menu'    => Menu::for($role, $menuUser),
            'menuSearch' => Menu::searchIndex($role, $menuUser),
            'killSwitch' => $killSwitch,
            'customerAccountStatus' => $customerAccountStatus,
        ] + ['title' => 'ON Switch']);
    }

    /** @param array<string,mixed> $data */
    private static function capture(string $template, array $data): string
    {
        if (!preg_match('#^[a-z0-9_/\-]+$#i', $template)) {
            throw new \InvalidArgumentException('Bad template name');
        }
        $file = App::basePath("app/Views/{$template}.php");
        if (!is_file($file)) {
            throw new \RuntimeException("View not found: {$template}");
        }
        extract($data, EXTR_SKIP);
        ob_start();
        try {
            include $file;
            return (string) ob_get_clean();
        } catch (\Throwable $t) {
            ob_end_clean();
            throw $t;
        }
    }
}
