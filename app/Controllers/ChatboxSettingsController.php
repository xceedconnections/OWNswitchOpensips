<?php

declare(strict_types=1);

namespace Ownswitch\Controllers;

use Ownswitch\Http\Request;
use Ownswitch\Http\Response;
use Ownswitch\Services\Settings\SettingsService;

/** Settings → Chatbox: Tawk.to embed IDs + ON/OFF for the portal chat widget. */
final class ChatboxSettingsController extends BaseController
{
    private const KEYS = [
        'tawk_enabled',
        'tawk_property_id',
        'tawk_widget_id',
    ];

    public function edit(Request $r, array $p = []): Response
    {
        return $this->render($this->currentValues(), [], 200, $this->tabFromRequest($r));
    }

    public function update(Request $r, array $p = []): Response
    {
        $s = new SettingsService($this->db());
        $errors = [];
        $clean = [];
        $activeTab = $this->tabFromRequest($r, true);

        // Optional paste of full embed snippet / URL → fill property + widget when blank.
        $paste = is_string($r->post['tawk_embed_paste'] ?? null) ? trim((string) $r->post['tawk_embed_paste']) : '';
        $parsed = $paste !== '' ? self::parseEmbedPaste($paste) : null;

        foreach (self::KEYS as $k) {
            $raw = $r->post[$k] ?? null;
            if (($k === 'tawk_property_id' || $k === 'tawk_widget_id')
                && (is_string($raw) && trim($raw) === '')
                && $parsed !== null
                && isset($parsed[$k])) {
                $raw = $parsed[$k];
            }
            [$v, $err] = SettingsService::validate($k, $raw);
            if ($err !== null) {
                $errors[$k] = $err;
                continue;
            }
            $clean[$k] = (string) $v;
        }

        if ($errors !== []) {
            $values = $this->currentValues();
            foreach (self::KEYS as $k) {
                $type = SettingsService::SCHEMA[$k][1] ?? 'text';
                if ($type === 'bool') {
                    $values[$k] = !empty($r->post[$k]) ? '1' : '0';
                    continue;
                }
                if (isset($r->post[$k]) && is_string($r->post[$k])) {
                    $values[$k] = (string) $r->post[$k];
                } elseif (isset($clean[$k])) {
                    $values[$k] = $clean[$k];
                }
            }
            return $this->render($values, $errors, 422, $activeTab);
        }

        $uid = (int) ($this->user($r)['id'] ?? 0) ?: null;
        $before = array_intersect_key($s->all(), array_flip(self::KEYS));
        foreach ($clean as $k => $v) {
            $s->set($k, $v, $uid);
        }
        $this->audit($r, 'chatbox_settings_update', 'system_settings', null, $before, $clean);

        $enabled = ($clean['tawk_enabled'] ?? '0') === '1';
        $ready = $enabled
            && trim((string) ($clean['tawk_property_id'] ?? '')) !== ''
            && trim((string) ($clean['tawk_widget_id'] ?? '')) !== '';
        $msg = 'Chatbox settings saved.';
        if ($enabled && !$ready) {
            $msg .= ' Widget is ON but Property ID / Widget ID are incomplete — chat will stay hidden until both are set.';
        } elseif ($ready) {
            $msg .= ' Tawk.to is active on the portal.';
        } else {
            $msg .= ' Tawk.to is deactivated.';
        }

        return $this->redirect($r, '/settings/chatbox?tab=' . rawurlencode($activeTab), $msg);
    }

    /**
     * Extract Property ID + Widget ID from a tawk embed URL or script snippet.
     *
     * @return array{tawk_property_id:string,tawk_widget_id:string}|null
     */
    public static function parseEmbedPaste(string $paste): ?array
    {
        if (preg_match('~embed\.tawk\.to/([A-Za-z0-9_-]+)/([A-Za-z0-9_-]+)~', $paste, $m)) {
            return [
                'tawk_property_id' => $m[1],
                'tawk_widget_id' => $m[2],
            ];
        }
        return null;
    }

    /** @return array<string,string> */
    private function currentValues(): array
    {
        $s = new SettingsService($this->db());
        $out = [];
        foreach (self::KEYS as $k) {
            $out[$k] = (string) ($s->get($k, $k === 'tawk_enabled' ? '0' : '') ?? ($k === 'tawk_enabled' ? '0' : ''));
        }
        return $out;
    }

    private function tabFromRequest(Request $r, bool $fromPost = false): string
    {
        $raw = $fromPost ? ($r->post['active_tab'] ?? null) : ($r->query['tab'] ?? null);
        $tab = is_string($raw) ? strtolower(trim($raw)) : 'tawk';
        return $tab === 'tawk' ? 'tawk' : 'tawk';
    }

    /**
     * @param array<string,string> $values
     * @param array<string,string> $errors
     */
    private function render(array $values, array $errors, int $status, string $activeTab): Response
    {
        $enabled = ($values['tawk_enabled'] ?? '') === '1';
        $prop = trim((string) ($values['tawk_property_id'] ?? ''));
        $widget = trim((string) ($values['tawk_widget_id'] ?? ''));
        $ready = $enabled && $prop !== '' && $widget !== '';
        $statusKey = $ready ? 'active' : ($enabled ? 'incomplete' : 'deactivated');

        return $this->view('settings/chatbox', [
            'title' => 'Chatbox',
            'values' => $values,
            'errors' => $errors,
            'activeTab' => $activeTab,
            'tawkReady' => $ready,
            'tawkStatus' => $statusKey,
        ], $status);
    }
}
