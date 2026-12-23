<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Core\Request;
use App\Core\Response;
use App\Services\BotApi\MethodValidator;
use App\Services\BotApi\SpecRegistry;

/**
 * Validates every Bot API request against the pinned spec before the controller runs.
 * Runs after BotAuthMiddleware and RateLimitMiddleware.
 */
class BotValidationMiddleware
{
    public function handle(Request $request): ?Response
    {
        if (!preg_match('#^/bot/?([^/]+)/([^/?]+)#', $request->uri(), $m)) {
            return null;
        }

        $methodName = $m[2];
        $spec = SpecRegistry::instance();
        $method = $spec->method($methodName);
        if ($method === null) {
            return Response::error('Not Found', 404);
        }

        (new MethodValidator($spec))->validate($method['method'], $request);
        $request->setAttribute('method_spec', $method);

        return null;
    }
}
