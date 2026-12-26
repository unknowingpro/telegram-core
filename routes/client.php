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
    $router->post('/auth/logout-all', 'App\Controllers\ClientApi\SessionController@logoutAll');

    // Sessions (devices)
    $router->get('/sessions', 'App\Controllers\ClientApi\SessionController@index');
    $router->match(['DELETE'], '/sessions/{id}', 'App\Controllers\ClientApi\SessionController@delete');

    // Own profile
    $router->get('/me', 'App\Controllers\ClientApi\MeController@show');
    $router->match(['POST', 'PATCH'], '/me/update', 'App\Controllers\ClientApi\MeController@update');
    $router->post('/me/password', 'App\Controllers\ClientApi\SessionController@changePassword');
    $router->get('/me/username/available', 'App\Controllers\ClientApi\MeController@usernameAvailable');
    $router->post('/me/photo', 'App\Controllers\ClientApi\MeController@setPhoto');
    $router->match(['DELETE'], '/me/photo', 'App\Controllers\ClientApi\MeController@deletePhoto');
    $router->get('/me/photos', 'App\Controllers\ClientApi\MeController@photos');
    $router->get('/me/settings', 'App\Controllers\ClientApi\MeController@settings');
    $router->match(['POST', 'PATCH'], '/me/settings', 'App\Controllers\ClientApi\MeController@updateSettings');
    $router->get('/me/star-balance', 'App\Controllers\ClientApi\MeController@starBalance');
    $router->get('/me/star-transactions', 'App\Controllers\ClientApi\MeController@starTransactions');
    $router->get('/me/gifts', 'App\Controllers\ClientApi\MeController@gifts');
    $router->get('/me/emoji-status', 'App\Controllers\ClientApi\MeController@emojiStatus');
    $router->post('/me/emoji-status', 'App\Controllers\ClientApi\MeController@setEmojiStatus');
    $router->match(['DELETE'], '/me/emoji-status', 'App\Controllers\ClientApi\MeController@deleteEmojiStatus');

    // Users (static segments before {id})
    $router->get('/users/search', 'App\Controllers\ClientApi\UserController@searchAll');
    $router->get('/users', 'App\Controllers\ClientApi\UserController@search');
    $router->get('/users/{id}', 'App\Controllers\ClientApi\UserController@show');
    $router->get('/users/{id}/full', 'App\Controllers\ClientApi\UserController@full');
    $router->get('/users/{id}/photos', 'App\Controllers\ClientApi\UserController@photos');
    $router->get('/users/{id}/gifts', 'App\Controllers\ClientApi\UserController@gifts');
    $router->get('/users/{id}/stories', 'App\Controllers\ClientApi\UserController@stories');
    $router->get('/users/{id}/common-chats', 'App\Controllers\ClientApi\UserController@commonChats');

    // Contacts & blocks (static segments before {id})
    $router->get('/contacts', 'App\Controllers\ClientApi\ContactsController@index');
    $router->post('/contacts', 'App\Controllers\ClientApi\ContactsController@store');
    $router->post('/contacts/import', 'App\Controllers\ClientApi\ContactsController@import');
    $router->get('/contacts/search', 'App\Controllers\ClientApi\ContactsController@search');
    $router->get('/contacts/blocked', 'App\Controllers\ClientApi\ContactsController@blocked');
    $router->get('/contacts/close-friends', 'App\Controllers\ClientApi\ContactsController@closeFriends');
    $router->get('/contacts/{id}', 'App\Controllers\ClientApi\ContactsController@show');
    $router->match(['POST', 'PATCH'], '/contacts/{id}', 'App\Controllers\ClientApi\ContactsController@update');
    $router->match(['DELETE'], '/contacts/{id}', 'App\Controllers\ClientApi\ContactsController@destroy');
    $router->post('/contacts/{id}/block', 'App\Controllers\ClientApi\ContactsController@block');
    $router->match(['DELETE'], '/contacts/{id}/block', 'App\Controllers\ClientApi\ContactsController@unblock');
    $router->post('/contacts/{id}/close-friend', 'App\Controllers\ClientApi\ContactsController@addCloseFriend');
    $router->match(['DELETE'], '/contacts/{id}/close-friend', 'App\Controllers\ClientApi\ContactsController@removeCloseFriend');
    $router->get('/contacts/{id}/common-chats', 'App\Controllers\ClientApi\ContactsController@commonChats');

    // Media upload and access-controlled download
    $router->post('/media', 'App\Controllers\ClientApi\MediaController@upload');
    $router->get('/files/{fileId}', 'App\Controllers\ClientApi\MediaController@download');

    // Chats (static segments before {id})
    $router->get('/chats', 'App\Controllers\ClientApi\ChatController@index');
    $router->post('/chats', 'App\Controllers\ClientApi\ChatController@store');
    $router->post('/chats/join', 'App\Controllers\ClientApi\InviteController@join');
    $router->get('/chats/{id}', 'App\Controllers\ClientApi\ChatController@show');
    $router->match(['POST', 'PATCH'], '/chats/{id}', 'App\Controllers\ClientApi\ChatController@update');
    $router->match(['DELETE'], '/chats/{id}', 'App\Controllers\ClientApi\ChatController@destroy');
    $router->post('/chats/{id}/photo', 'App\Controllers\ClientApi\ChatController@setPhoto');
    $router->match(['DELETE'], '/chats/{id}/photo', 'App\Controllers\ClientApi\ChatController@deletePhoto');
    $router->post('/chats/{id}/leave', 'App\Controllers\ClientApi\ChatController@leave');
    $router->post('/chats/{id}/clear-history', 'App\Controllers\ClientApi\ChatController@clearHistory');
    $router->get('/chats/{id}/admins', 'App\Controllers\ClientApi\ChatController@admins');
    $router->get('/chats/{id}/banned', 'App\Controllers\ClientApi\ChatController@banned');
    $router->get('/chats/{id}/settings', 'App\Controllers\ClientApi\ChatController@settings');
    $router->match(['POST', 'PATCH'], '/chats/{id}/settings', 'App\Controllers\ClientApi\ChatController@updateSettings');
    $router->get('/chats/{id}/boosts', 'App\Controllers\ClientApi\ChatController@boosts');
    $router->get('/chats/{id}/members', 'App\Controllers\ClientApi\ChatController@members');
    $router->post('/chats/{id}/members', 'App\Controllers\ClientApi\ChatController@addMember');
    $router->match(['DELETE'], '/chats/{id}/members/{userId}', 'App\Controllers\ClientApi\ChatController@removeMember');
    $router->post('/chats/{id}/members/{userId}/promote', 'App\Controllers\ClientApi\ChatAdminController@promote');
    $router->post('/chats/{id}/members/{userId}/demote', 'App\Controllers\ClientApi\ChatAdminController@demote');
    $router->post('/chats/{id}/members/{userId}/restrict', 'App\Controllers\ClientApi\ChatAdminController@restrict');
    $router->post('/chats/{id}/members/{userId}/ban', 'App\Controllers\ClientApi\ChatAdminController@ban');
    $router->post('/chats/{id}/members/{userId}/unban', 'App\Controllers\ClientApi\ChatAdminController@unban');
    $router->get('/chats/{id}/permissions', 'App\Controllers\ClientApi\ChatAdminController@permissions');
    $router->match(['POST', 'PATCH'], '/chats/{id}/permissions', 'App\Controllers\ClientApi\ChatAdminController@updatePermissions');
    $router->get('/chats/{id}/invite-links', 'App\Controllers\ClientApi\InviteController@index');
    $router->post('/chats/{id}/invite-links', 'App\Controllers\ClientApi\InviteController@store');
    $router->match(['POST', 'PATCH'], '/chats/{id}/invite-links/{linkId}', 'App\Controllers\ClientApi\InviteController@update');
    $router->match(['DELETE'], '/chats/{id}/invite-links/{linkId}', 'App\Controllers\ClientApi\InviteController@destroy');
    $router->get('/chats/{id}/join-requests', 'App\Controllers\ClientApi\InviteController@joinRequests');
    $router->post('/chats/{id}/join-requests/{userId}/approve', 'App\Controllers\ClientApi\InviteController@approve');
    $router->post('/chats/{id}/join-requests/{userId}/decline', 'App\Controllers\ClientApi\InviteController@decline');
    $router->get('/chats/{id}/pinned', 'App\Controllers\ClientApi\PinnedController@index');
    $router->match(['DELETE'], '/chats/{id}/pinned', 'App\Controllers\ClientApi\PinnedController@clear');
    $router->post('/chats/{id}/pinned/{messageId}', 'App\Controllers\ClientApi\PinnedController@pin');
    $router->match(['DELETE'], '/chats/{id}/pinned/{messageId}', 'App\Controllers\ClientApi\PinnedController@unpin');
    $router->get('/chats/{id}/topics', 'App\Controllers\ClientApi\TopicController@index');
    $router->post('/chats/{id}/topics', 'App\Controllers\ClientApi\TopicController@store');
    $router->match(['POST', 'PATCH'], '/chats/{id}/topics/{threadId}', 'App\Controllers\ClientApi\TopicController@update');
    $router->match(['DELETE'], '/chats/{id}/topics/{threadId}', 'App\Controllers\ClientApi\TopicController@destroy');
    $router->post('/chats/{id}/read', 'App\Controllers\ClientApi\ChatController@read');
    $router->post('/chats/{id}/typing', 'App\Controllers\ClientApi\ChatController@typing');

    // Messages (static segments before {messageId})
    $router->get('/chats/{id}/messages', 'App\Controllers\ClientApi\MessageController@index');
    $router->post('/chats/{id}/messages', 'App\Controllers\ClientApi\MessageController@store');
    $router->post('/chats/{id}/messages/forward', 'App\Controllers\ClientApi\MessageController@forwardMany');
    $router->get('/chats/{id}/messages/search', 'App\Controllers\ClientApi\MessageController@search');
    $router->get('/chats/{id}/media', 'App\Controllers\ClientApi\MessageController@media');
    $router->match(['POST', 'PATCH', 'PUT'], '/chats/{id}/messages/{messageId}', 'App\Controllers\ClientApi\MessageController@update');
    $router->match(['DELETE'], '/chats/{id}/messages/{messageId}', 'App\Controllers\ClientApi\MessageController@delete');
    $router->get('/chats/{id}/messages/{messageId}', 'App\Controllers\ClientApi\MessageController@show');
    $router->get('/chats/{id}/messages/{messageId}/context', 'App\Controllers\ClientApi\MessageController@context');
    $router->post('/chats/{id}/messages/{messageId}/forward', 'App\Controllers\ClientApi\MessageController@forward');
    $router->post('/chats/{id}/messages/{messageId}/react', 'App\Controllers\ClientApi\MessageController@react');
    $router->get('/chats/{id}/messages/{messageId}/reactions', 'App\Controllers\ClientApi\MessageController@reactions');
    $router->post('/chats/{id}/messages/{messageId}/vote', 'App\Controllers\ClientApi\MessageController@vote');
    $router->get('/chats/{id}/messages/{messageId}/poll', 'App\Controllers\ClientApi\MessageController@poll');

    // Chat folders (chatlists)
    $router->get('/folders', 'App\Controllers\ClientApi\FolderController@index');
    $router->post('/folders', 'App\Controllers\ClientApi\FolderController@store');
    $router->get('/folders/{id}', 'App\Controllers\ClientApi\FolderController@show');
    $router->match(['POST', 'PATCH'], '/folders/{id}', 'App\Controllers\ClientApi\FolderController@update');
    $router->match(['DELETE'], '/folders/{id}', 'App\Controllers\ClientApi\FolderController@destroy');
    $router->post('/folders/{id}/chats', 'App\Controllers\ClientApi\FolderController@addChat');
    $router->match(['DELETE'], '/folders/{id}/chats/{chatId}', 'App\Controllers\ClientApi\FolderController@removeChat');

    // Stories
    $router->get('/stories', 'App\Controllers\ClientApi\StoriesController@index');
    $router->post('/stories', 'App\Controllers\ClientApi\StoriesController@store');
    $router->get('/stories/{id}', 'App\Controllers\ClientApi\StoriesController@show');
    $router->match(['POST', 'PATCH'], '/stories/{id}', 'App\Controllers\ClientApi\StoriesController@update');
    $router->match(['DELETE'], '/stories/{id}', 'App\Controllers\ClientApi\StoriesController@destroy');
    $router->post('/stories/{id}/view', 'App\Controllers\ClientApi\StoriesController@view');
    $router->get('/stories/{id}/viewers', 'App\Controllers\ClientApi\StoriesController@viewers');
    $router->post('/stories/{id}/react', 'App\Controllers\ClientApi\StoriesController@react');
    $router->match(['DELETE'], '/stories/{id}/react', 'App\Controllers\ClientApi\StoriesController@unreact');

    // Stickers
    $router->get('/stickers/installed', 'App\Controllers\ClientApi\StickerController@installed');
    $router->get('/stickers/sets', 'App\Controllers\ClientApi\StickerController@sets');
    $router->get('/stickers/sets/{name}', 'App\Controllers\ClientApi\StickerController@show');
    $router->get('/stickers/sets/{name}/stickers', 'App\Controllers\ClientApi\StickerController@stickers');
    $router->post('/stickers/sets/{name}/install', 'App\Controllers\ClientApi\StickerController@install');
    $router->match(['DELETE'], '/stickers/sets/{name}/install', 'App\Controllers\ClientApi\StickerController@uninstall');

    // Global search and public username resolution
    $router->get('/search', 'App\Controllers\ClientApi\SearchController@index');
    $router->get('/resolve/{username}', 'App\Controllers\ClientApi\SearchController@resolve');

    // Misc
    $router->get('/reactions/available', 'App\Controllers\ClientApi\MiscController@reactions');
    $router->get('/config', 'App\Controllers\ClientApi\MiscController@config');

    // Client update stream (long polling, same queue as Bot API updates)
    $router->get('/updates', 'App\Controllers\ClientApi\UpdateController@index');

}, [AuthMiddleware::class, RateLimitMiddleware::class]);
