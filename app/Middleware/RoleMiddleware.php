<?php

declare(strict_types=1);

namespace Ownswitch\Middleware;

use Ownswitch\App;
use Ownswitch\Http\Request;
use Ownswitch\Http\Response;
use Ownswitch\Services\Access\FeatureVisibilityService;

/** Allows only listed roles. Must run after AuthMiddleware. Fails closed. */
final class RoleMiddleware implements MiddlewareInterface
{
    /** @param list<string> $allowed */
    public function __construct(private array $allowed)
    {
    }

    public function handle(Request $request, callable $next): Response
    {
        $user = $request->attr('user');
        $role = is_array($user) ? ($user['role'] ?? null) : null;
        if (is_array($user) && in_array($role, $this->allowed, true)) {
            return $next($request);
        }
        if (is_array($user) && $this->grantedByAccess($user, $request)) {
            return $next($request);
        }
        $body = '403 Forbidden - your role does not permit this action.';
        return $request->wantsJson()
            ? Response::json(['error' => 'forbidden'], 403)
            : new Response($body, 403, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    /** @param array<string,mixed> $user */
    private function grantedByAccess(array $user, Request $request): bool
    {
        if (FeatureVisibilityService::isVendorUser($user)) {
            return true;
        }
        $role = (string) ($user['role'] ?? '');
        $customer = in_array($role, ['customer_owner', 'customer_tech'], true);
        $staffAdmin = in_array($role, ['super_admin', 'admin'], true);
        if (!$customer && !$staffAdmin) {
            return false;
        }
        $path = (string) ($request->path ?? '/');
        if (FeatureVisibilityService::isVendorOnlyPath($path)) {
            return false;
        }
        try {
            $features = new FeatureVisibilityService(App::db());
            $key = $features->pageKeyForPath($path, $request->query);
            if ($key === null) {
                return false;
            }
            if ($key === '') {
                return $features->canSee($user, 'menu.settings.system_tools');
            }
            return $features->canSee($user, $key);
        } catch (\Throwable) {
            return false;
        }
    }
}
