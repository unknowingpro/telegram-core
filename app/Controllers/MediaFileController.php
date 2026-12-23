<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\BaseController;
use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\AuthService;
use App\Services\BotApi\MediaAccessService;
use App\Services\FileService;

/**
 * Media file controller — serves uploaded files.
 *
 *   GET /file/bot<token>/<file_path>  Telegram-compatible download endpoint
 *   GET /file/{file_id}               Internal endpoint; requires a bot token (?token= or Bearer)
 *                                     or a logged-in user session that can access the file.
 */
class MediaFileController extends BaseController
{
    private FileService $fileService;
    private MediaAccessService $access;

    public function __construct()
    {
        parent::__construct();
        $this->fileService = new FileService();
        $this->access = new MediaAccessService($this->db);
    }

    /** GET /file/{file_id}?token=<bot token> (or Authorization: Bearer <bot token|session token>) */
    public function serve(Request $request, string $fileId): Response
    {
        $media = $this->fileService->findByFileId($fileId);
        if (!$media || empty($media['file_path'])) {
            return Response::error('Not Found', 404);
        }

        $authenticated = false;

        $botToken = $request->input('token');
        $bearer = $request->bearerToken();
        if (!is_string($botToken) || $botToken === '') {
            $botToken = $bearer;
        }

        if (is_string($botToken) && $botToken !== '') {
            $bot = $this->db->table('bot_accounts')->where('token', $botToken)->where('is_active', 1)->first();
            if ($bot && hash_equals((string) $bot['token'], $botToken)) {
                if ($this->access->canBotAccessMedia($media, (int) $bot['user_id'])) {
                    $authenticated = true;
                } else {
                    return Response::error('Forbidden: file is not accessible for this bot', 403);
                }
            }
            if (!$authenticated) {
                $auth = new AuthService();
                $user = $auth->validateToken($botToken);
                if ($user && $this->access->canUserAccessMedia($media, (int) $user['id'])) {
                    $authenticated = true;
                } elseif ($user) {
                    return Response::error('Forbidden: file is not accessible for this user', 403);
                }
            }
        }

        if (!$authenticated) {
            return Response::error('Unauthorized', 401);
        }

        $this->fileService->serveFile((string) $media['file_path']);
        exit;
    }

    /**
     * GET /file/bot{token}/{file_path:.*}
     * Telegram-style file serving. Verifies the bot token and file ownership/sharing.
     */
    public function serveBotFile(Request $request, string $token, string $filePath): Response
    {
        $bot = $this->db->table('bot_accounts')
            ->where('token', $token)
            ->where('is_active', 1)
            ->first();

        if (!$bot || !hash_equals((string) $bot['token'], $token)) {
            return Response::error('Not Found', 404);
        }

        $media = $this->db->table('media')->where('file_path', ltrim($filePath, '/'))->first();
        if (!$media) {
            return Response::error('Not Found', 404);
        }

        if (!$this->access->canBotAccessMedia($media, (int) $bot['user_id'])) {
            return Response::error('Forbidden: file is not accessible for this bot', 403);
        }

        $this->fileService->serveFile((string) $media['file_path']);
        exit;
    }
}
