<?php

declare(strict_types=1);

namespace Ownswitch\Controllers;

use Ownswitch\Http\Request;
use Ownswitch\Http\Response;
use Ownswitch\Services\Access\FeatureVisibilityService;
use Ownswitch\Services\Access\UserAccessService;

/** Admin User Access: create sub-admin users and restrict their menus. */
final class UserAccessController extends BaseController
{
    public function index(Request $r, array $p = []): Response
    {
        if ($deny = $this->denyUnlessAllowed($r)) {
            return $deny;
        }
        $user = $this->user($r);
        $elevated = $this->isElevated($user);
        $svc = new UserAccessService($this->db());
        $svc->ensureSchema();
        $users = $svc->listManagedBy((int) $user['id'], $elevated);
        foreach ($users as &$u) {
            $u['can_delete'] = $svc->canDeleteUser($user, $u);
        }
        unset($u);
        return $this->view('settings/user_access/index', [
            'title' => 'User Access',
            'users' => $users,
            'canWrite' => $this->canWrite($r),
            'asVendor' => $elevated,
            'elevated' => $elevated,
        ]);
    }

    public function create(Request $r, array $p = []): Response
    {
        if ($deny = $this->denyUnlessAllowed($r)) {
            return $deny;
        }
        if (!$this->canWrite($r)) {
            return $this->forbidden();
        }
        $svc = new UserAccessService($this->db());
        $manager = $this->user($r);
        return $this->view('settings/user_access/form', [
            'title' => 'New sub-admin',
            'existing' => null,
            'errors' => [],
            // Use "values" not "data" — View::extract(EXTR_SKIP) would skip a key named data.
            'values' => [
                'name' => '',
                'email' => '',
                'status' => 'active',
                'password' => '',
            ],
            'featureGroups' => $this->featureGroups($manager, []),
            'asVendor' => FeatureVisibilityService::isVendorUser($manager),
            'showFeatureGrants' => true,
        ]);
    }

    public function store(Request $r, array $p = []): Response
    {
        if ($deny = $this->denyUnlessAllowed($r)) {
            return $deny;
        }
        if (!$this->canWrite($r)) {
            return $this->forbidden();
        }
        $manager = $this->user($r);
        $svc = new UserAccessService($this->db());
        $data = $this->formData($r);
        $result = $svc->createSubAdmin(
            $manager,
            $data['email'],
            $data['name'],
            $data['password'],
            $data['status'],
            $data['features']
        );
        if (!$result['ok']) {
            return $this->view('settings/user_access/form', [
                'title' => 'New sub-admin',
                'existing' => null,
                'errors' => ['_form' => $result['error']],
                'values' => $data,
                'featureGroups' => $this->featureGroups($manager, $data['features']),
                'asVendor' => FeatureVisibilityService::isVendorUser($manager),
                'showFeatureGrants' => true,
            ], 422);
        }
        $this->audit($r, 'create', 'user_access', $result['id'], null, [
            'email' => $data['email'],
            'features' => count($data['features']),
        ]);
        return $this->redirect($r, '/settings/user-access/' . $result['id'] . '/edit', 'Sub-admin created.');
    }

    public function edit(Request $r, array $p): Response
    {
        if ($deny = $this->denyUnlessAllowed($r)) {
            return $deny;
        }
        $manager = $this->user($r);
        $elevated = $this->isElevated($manager);
        $svc = new UserAccessService($this->db());
        $existing = $svc->findManaged((int) $p['id'], (int) $manager['id'], $elevated);
        if ($existing === null) {
            return $this->notFound();
        }
        $isManaged = (int) ($existing['managed_by_user_id'] ?? 0) > 0;
        $grants = $isManaged ? array_keys(array_filter($svc->grantsFor((int) $existing['id']))) : [];
        return $this->view('settings/user_access/form', [
            'title' => $isManaged ? 'Edit sub-admin' : 'Edit admin',
            'existing' => $existing,
            'errors' => [],
            // Use "values" not "data" — View::extract(EXTR_SKIP) would skip a key named data.
            'values' => [
                'name' => (string) ($existing['name'] ?? ''),
                'email' => (string) ($existing['email'] ?? ''),
                'status' => (string) ($existing['status'] ?? 'active'),
                'password' => '',
            ],
            'featureGroups' => $isManaged ? $this->featureGroups($manager, $grants) : [],
            'canWrite' => $this->canWrite($r),
            'asVendor' => $elevated,
            'showFeatureGrants' => $isManaged,
            'canDelete' => $svc->canDeleteUser($manager, $existing),
        ]);
    }

    public function update(Request $r, array $p): Response
    {
        if ($deny = $this->denyUnlessAllowed($r)) {
            return $deny;
        }
        if (!$this->canWrite($r)) {
            return $this->forbidden();
        }
        $manager = $this->user($r);
        $elevated = $this->isElevated($manager);
        $svc = new UserAccessService($this->db());
        $id = (int) $p['id'];
        $existing = $svc->findManaged($id, (int) $manager['id'], $elevated);
        if ($existing === null) {
            return $this->notFound();
        }
        $isManaged = (int) ($existing['managed_by_user_id'] ?? 0) > 0;
        $data = $this->formData($r);
        $result = $svc->updateSubAdmin(
            $manager,
            $id,
            $data['email'],
            $data['name'],
            $data['password'] !== '' ? $data['password'] : null,
            $data['status'],
            $data['features'],
            $elevated
        );
        if (!$result['ok']) {
            return $this->view('settings/user_access/form', [
                'title' => $isManaged ? 'Edit sub-admin' : 'Edit admin',
                'existing' => $existing,
                'errors' => ['_form' => $result['error']],
                'values' => $data,
                'featureGroups' => $isManaged ? $this->featureGroups($manager, $data['features']) : [],
                'canWrite' => true,
                'asVendor' => $elevated,
                'showFeatureGrants' => $isManaged,
                'canDelete' => $svc->canDeleteUser($manager, $existing),
            ], 422);
        }
        $this->audit($r, 'update', 'user_access', $id, [
            'email' => $existing['email'],
        ], [
            'email' => $data['email'],
            'features' => count($data['features']),
        ]);
        return $this->redirect($r, '/settings/user-access/' . $id . '/edit', 'Admin profile saved.');
    }

    public function destroy(Request $r, array $p): Response
    {
        if ($deny = $this->denyUnlessAllowed($r)) {
            return $deny;
        }
        if (!$this->canWrite($r)) {
            return $this->forbidden();
        }
        $manager = $this->user($r);
        $elevated = $this->isElevated($manager);
        $svc = new UserAccessService($this->db());
        $id = (int) $p['id'];
        $existing = $svc->findManaged($id, (int) $manager['id'], $elevated);
        if ($existing === null) {
            return $this->notFound();
        }
        if (!$svc->deleteSubAdmin($id, (int) $manager['id'], $elevated, $manager)) {
            return $this->redirect($r, '/settings/user-access/' . $id . '/edit', 'This user cannot be deleted from User Access.', 'danger');
        }
        $this->audit($r, 'delete', 'user_access', $id, ['email' => $existing['email']], null);
        return $this->redirect($r, '/settings/user-access', 'User deleted.');
    }

    private function denyUnlessAllowed(Request $r): ?Response
    {
        $user = $this->user($r);
        if (FeatureVisibilityService::isVendorUser($user)) {
            return null;
        }
        $role = (string) ($user['role'] ?? '');
        // Staff + reseller: resellers manage only the sub-admins they create.
        if (!in_array($role, ['super_admin', 'admin', 'reseller'], true)) {
            return $this->forbidden();
        }
        $svc = new FeatureVisibilityService($this->db());
        if (!$svc->canSee($user, 'menu.settings.user_access')) {
            return $this->forbidden('403 Forbidden — User Access is disabled for your account.');
        }
        return null;
    }

    private function canWrite(Request $r): bool
    {
        return in_array($this->user($r)['role'] ?? '', ['super_admin', 'admin', 'reseller'], true)
            || FeatureVisibilityService::isVendorUser($this->user($r));
    }

    /** @param array<string,mixed> $user */
    private function isElevated(array $user): bool
    {
        return FeatureVisibilityService::isVendorUser($user)
            || (string) ($user['role'] ?? '') === 'super_admin';
    }

    /**
     * @param list<string> $selectedKeys
     * @return array<string, list<array{key:string,label:string,path:?string,enabled:bool}>>
     */
    private function featureGroups(array $manager, array $selectedKeys): array
    {
        $svc = new UserAccessService($this->db());
        $selected = array_fill_keys($selectedKeys, true);
        $groups = [];
        foreach ($svc->assignableCatalog($manager) as $key => $meta) {
            [$label, $audience, $path, $group] = $meta;
            $parent = $meta[4] ?? null;
            $groups[$group][] = [
                'key' => $key,
                'label' => $label,
                'path' => $path,
                'parent' => is_string($parent) && $parent !== '' ? $parent : null,
                'enabled' => isset($selected[$key]),
            ];
        }
        return $groups;
    }

    /** @return array{name:string,email:string,status:string,password:string,features:list<string>} */
    private function formData(Request $r): array
    {
        $raw = $r->input('features', []);
        $features = [];
        if (is_array($raw)) {
            foreach ($raw as $k => $v) {
                if (is_string($k) && !empty($v)) {
                    $features[] = $k;
                }
            }
        }
        return [
            'name' => trim((string) $r->input('name', '')),
            'email' => trim((string) $r->input('email', '')),
            'status' => (string) $r->input('status', 'active') === 'disabled' ? 'disabled' : 'active',
            'password' => (string) $r->input('password', ''),
            'features' => $features,
        ];
    }
}
