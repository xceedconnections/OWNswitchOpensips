<?php

declare(strict_types=1);

namespace Ownswitch\Middleware;

use Ownswitch\App;
use Ownswitch\Http\Request;
use Ownswitch\Http\Response;
use Ownswitch\Repositories\UserRepository;
use Ownswitch\Services\Desktop\DesktopApiGate;
use Ownswitch\Services\Desktop\DesktopTokenService;
use Ownswitch\Support\TenantScope;

/** Bearer token auth for /api/desktop/* (no session / CSRF). */
final class DesktopAuthMiddleware implements MiddlewareInterface
{
    public function __construct(
        private DesktopTokenService $tokens,
        private UserRepository $users,
    ) {
    }

    public function handle(Request $request, callable $next): Response
    {
        if (!(new DesktopApiGate(App::db()))->isEnabled()) {
            return Response::json(['ok' => false, 'error' => 'Desktop Softphone API is disabled on this server (Settings → API).'], 403)
                ->withHeader('Cache-Control', 'no-store');
        }
        $hdr = (string) ($request->header('authorization') ?? '');
        $token = '';
        if (preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $hdr, $m)) {
            $token = $m[1];
        }
        if ($token === '') {
            $token = trim((string) $request->query('access_token', ''));
        }
        $resolved = $token !== '' ? $this->tokens->resolve($token) : null;
        if ($resolved === null) {
            return Response::json(['ok' => false, 'error' => 'unauthenticated'], 401)
                ->withHeader('Cache-Control', 'no-store');
        }
        $user = $this->users->findWithRole($resolved['user_id']);
        if ($user === null || strtolower((string) ($user['status'] ?? '')) !== 'active') {
            return Response::json(['ok' => false, 'error' => 'unauthenticated'], 401)
                ->withHeader('Cache-Control', 'no-store');
        }
        unset($user['password_hash']);
        $request->setAttr('user', $user);
        $request->setAttr('desktop_token', $token);
        $request->setAttr('desktop_domain', $resolved['domain']);
        $request->setAttr('tenant', TenantScope::fromUser($user));
        return $next($request);
    }
}
