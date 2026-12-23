<?php
declare(strict_types=1);

use App\Core\Router;
use App\Middleware\AuthMiddleware;
use App\Middleware\RateLimitMiddleware;

/** @var Router $router */

// Client (user) API — authenticated with a Bearer session token.
// Public routes (auth/register, auth/login, health) are registered in routes/api.php.
$router->group('/api', function (Router $router) {

    // Auth / session
    $router->post('/auth/logout', 'App\Controllers\AuthController@logout');

    // Own profile
    $router->get('/me', 'App\Controllers\ClientApi\MeController@show');
    $router->match(['POST', 'PATCH'], '/me/update', 'App\Controllers\ClientApi\MeController@update');

    // Users
    $router->get('/users', 'App\Controllers\ClientApi\UserController@search');
    $router->get('/users/{id}', 'App\Controllers\ClientApi\UserController@show');

    // Media upload and access-controlled download
    $router->post('/media', 'App\Controllers\ClientApi\MediaController@upload');
    $router->get('/files/{fileId}', 'App\Controllers\ClientApi\MediaController@download');

    // Chats
    $router->get('/chats', 'App\Controllers\ClientApi\ChatController@index');
    $router->post('/chats', 'App\Controllers\ClientApi\ChatController@store');
    $router->get('/chats/{id}', 'App\Controllers\ClientApi\ChatController@show');
    $router->get('/chats/{id}/members', 'App\Controllers\ClientApi\ChatController@members');
    $router->post('/chats/{id}/members', 'App\Controllers\ClientApi\ChatController@addMember');
    $router->match(['DELETE'], '/chats/{id}/members/{userId}', 'App\Controllers\ClientApi\ChatController@removeMember');
    $router->post('/chats/{id}/read', 'App\Controllers\ClientApi\ChatController@read');
    $router->post('/chats/{id}/typing', 'App\Controllers\ClientApi\ChatController@typing');

    // Messages
    $router->get('/chats/{id}/messages', 'App\Controllers\ClientApi\MessageController@index');
    $router->post('/chats/{id}/messages', 'App\Controllers\ClientApi\MessageController@store');
    $router->match(['POST', 'PATCH', 'PUT'], '/chats/{id}/messages/{messageId}', 'App\Controllers\ClientApi\MessageController@update');
    $router->match(['DELETE'], '/chats/{id}/messages/{messageId}', 'App\Controllers\ClientApi\MessageController@delete');
    $router->post('/chats/{id}/messages/{messageId}/react', 'App\Controllers\ClientApi\MessageController@react');
    $router->get('/chats/{id}/messages/{messageId}/reactions', 'App\Controllers\ClientApi\MessageController@reactions');

    // Client update stream (long polling, same queue as Bot API updates)
    $router->get('/updates', 'App\Controllers\ClientApi\UpdateController@index');

}, [AuthMiddleware::class, RateLimitMiddleware::class]);
