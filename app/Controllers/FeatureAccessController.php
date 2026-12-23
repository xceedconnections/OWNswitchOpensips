<?php

declare(strict_types=1);

namespace Ownswitch\Controllers;

use Ownswitch\Http\Request;
use Ownswitch\Http\Response;
use Ownswitch\Services\Access\FeatureVisibilityService;

/** Vendor-only Access matrix: View / Add / Edit / Delete for the admin group and the user group. */
final class FeatureAccessController extends BaseController
{
    public function edit(Request $r, array $p = []): Response
    {
        $user = $this->user($r);
        if (!FeatureVisibilityService::isVendorUser($user)) {
            return $this->forbidden();
        }
        $svc = new FeatureVisibilityService($this->db());
        $svc->ensureSchemaAndVendor();
        $tab = (string) $r->query('tab', 'admin');
        if (!in_array($tab, ['admin', 'user'], true)) {
            $tab = 'admin';
        }
        return $this->view('settings/feature_access', [
            'title' => 'Access',
            'pages' => FeatureVisibilityService::pages(),
            'matrix' => $svc->permissionMatrix(),
            'vendorName' => FeatureVisibilityService::VENDOR_USERNAME,
            'activeTab' => $tab,
        ]);
    }

    public function update(Request $r, array $p = []): Response
    {
        $user = $this->user($r);
        if (!FeatureVisibilityService::isVendorUser($user)) {
            return $this->forbidden();
        }
        $svc = new FeatureVisibilityService($this->db());
        $raw = $r->input('perm', []);
        $matrix = ['admin' => [], 'customer' => []];
        foreach (['admin' => 'admin', 'user' => 'customer'] as $tab => $audience) {
            $posted = is_array($raw) && isset($raw[$tab]) && is_array($raw[$tab]) ? $raw[$tab] : [];
            foreach (FeatureVisibilityService::pages() as $page) {
                $key = $page['key'];
                $row = isset($posted[$key]) && is_array($posted[$key]) ? $posted[$key] : [];
                $view = !empty($row['view']);
                $matrix[$audience][$key] = [
                    'view' => $view ? 1 : 0,
                    'add' => $view && !empty($row['add']) ? 1 : 0,
                    'edit' => $view && !empty($row['edit']) ? 1 : 0,
                    'delete' => $view && !empty($row['delete']) ? 1 : 0,
                ];
            }
        }
        $svc->savePermissions($matrix, isset($user['id']) ? (int) $user['id'] : null);
        $this->audit($r, 'admin_access_update', 'feature_permissions', null, null, ['pages' => count(FeatureVisibilityService::pages())]);
        $tab = (string) $r->input('active_tab', 'admin');
        if (!in_array($tab, ['admin', 'user'], true)) {
            $tab = 'admin';
        }
        $qs = $tab === 'admin' ? '' : ('?tab=' . rawurlencode($tab));
        return $this->redirect($r, '/settings/admin-access' . $qs, 'Access permissions saved.', 'success');
    }
}
