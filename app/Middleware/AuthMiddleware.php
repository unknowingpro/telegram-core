<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Core\Request;
use App\Core\Response;
use App\Services\AuthService;

/**
 * User auth middleware — validates the Bearer session token for client API routes.
 * On success attaches the user row to the request as attribute "user".
 */
class AuthMiddleware
{
    public function handle(Request $request): ?Response
    {
        $token = $request->bearerToken();
        if (!$token) {
            return Response::error('Unauthorized', 401);
        }

        $auth = new AuthService();
        $user = $auth->validateToken($token);
        if (!$user) {
            return Response::error('Unauthorized', 401);
        }

        $request->setAttribute('user', $user);
        return null;
    }
}
