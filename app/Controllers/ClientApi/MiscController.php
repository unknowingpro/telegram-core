<?php
declare(strict_types=1);

namespace App\Controllers\ClientApi;

use App\Core\Request;
use App\Core\Response;

/**
 * Client API — static client metadata (available reactions, limits and features).
 */
class MiscController extends ClientApiController
{
    private const REACTIONS = [
        '👍', '👎', '❤️', '🔥', '🥰', '👏', '😁', '🤔', '🤯', '😱', '😢', '🎉',
        '🤩', '🙏', '👌', '💩', '🤡', '🥴', '😍', '💯', '🤣', '⚡', '🏆', '💋',
    ];
    private const MAX_REACTIONS_PER_MESSAGE = 3;

    /** GET /api/reactions/available */
    public function reactions(Request $request): Response
    {
        return $this->ok([
            'reactions' => self::REACTIONS,
            'max_per_message' => self::MAX_REACTIONS_PER_MESSAGE,
        ]);
    }

    /** GET /api/config */
    public function config(Request $request): Response
    {
        return $this->ok([
            'api_version' => '1.0',
            'limits' => [
                'message_max_length' => 4096,
                'caption_max_length' => 1024,
                'story_caption_max_length' => 1024,
                'folders_max' => 10,
                'upload_daily_bytes' => (int) env('CLIENT_UPLOAD_DAILY_BYTES', 209715200),
                'reactions_max_per_message' => self::MAX_REACTIONS_PER_MESSAGE,
            ],
            'features' => [
                'stories' => true,
                'folders' => true,
                'contacts' => true,
                'polls' => true,
                'stickers' => true,
                'gifts' => true,
                'stars' => true,
            ],
        ]);
    }
}
