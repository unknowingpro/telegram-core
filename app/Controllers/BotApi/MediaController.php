<?php
declare(strict_types=1);

namespace App\Controllers\BotApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\BotApi\MediaAccessService;

/**
 * Media controller — getFile.
 */
class MediaController extends BotApiController
{
    /**
     * getFile — returns the File object (file_id, file_unique_id, file_size, file_path)
     * when the calling bot is allowed to access the media.
     */
    public function getFile(Request $request, string $token): Response
    {
        $fileId = (string) $request->input('file_id');
        $media = $this->db->table('media')->where('file_id', $fileId)->first();
        if (!$media) {
            throw TelegramApiException::badRequest('invalid file_id');
        }

        $access = new MediaAccessService($this->db);
        if (!$access->canBotAccessMedia($media, $this->botUserId($request))) {
            throw TelegramApiException::forbidden('file is not accessible for this bot');
        }

        return $this->ok($this->ser->file($media));
    }
}
