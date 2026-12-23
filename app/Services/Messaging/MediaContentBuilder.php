<?php
declare(strict_types=1);

namespace App\Services\Messaging;

use App\Core\Database;
use App\Core\Request;
use App\Core\TelegramApiException;
use App\Services\BotApi\TelegramSerializer;
use App\Services\FileService;

/**
 * Media helpers: InputFile/URL/file_id resolution, thumbnail building and
 * Telegram media object construction for send / edit / album / paid media items.
 */
class MediaContentBuilder
{
    private Database $db;
    private TelegramSerializer $ser;
    private FileService $files;
    private TextEntityParser $parser;

    public function __construct(?Database $db = null, ?TelegramSerializer $ser = null, ?FileService $files = null, ?TextEntityParser $parser = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->ser = $ser ?? new TelegramSerializer($this->db);
        $this->files = $files ?? new FileService();
        $this->parser = $parser ?? new TextEntityParser();
    }

    /**
     * Resolve a raw InputFile-ish value (upload array, attach://, file_id, URL) to a media row.
     */
    public function resolveMediaValue(mixed $value, Request $r, int $botId, string $prefix): array
    {
        if (is_array($value) && isset($value['tmp_name'])) {
            $res = $this->files->storeUpload($value, $botId, $prefix);
            $media = $this->files->findByFileId($res['file_id']);
            if ($media) {
                return $media;
            }
            throw TelegramApiException::badRequest('failed to upload file');
        }
        if (is_string($value) && str_starts_with($value, 'attach://')) {
            $name = substr($value, 9);
            return $this->resolveMediaValue($r->input($name), $r, $botId, $prefix);
        }
        if (is_string($value) && $value !== '') {
            $media = $this->files->findByFileId($value);
            if ($media) {
                return $media;
            }
            if (preg_match('#^https?://#i', $value)) {
                return $this->downloadToMedia($value, $botId, $prefix);
            }
            throw TelegramApiException::badRequest('wrong file identifier/HTTP URL specified');
        }
        throw TelegramApiException::badRequest('wrong file identifier/HTTP URL specified');
    }

    private function downloadToMedia(string $url, int $botId, string $prefix): array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || empty($parts['host'])) {
            throw TelegramApiException::badRequest('wrong HTTP URL specified');
        }
        $host = strtolower((string) $parts['host']);
        $allowPrivate = (bool) env('WEBHOOK_ALLOW_PRIVATE_URLS', false);
        if (!$allowPrivate) {
            $isPrivate = $host === 'localhost' || $host === '::1' || $host === '0.0.0.0';
            if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
                $isPrivate = $isPrivate || filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
            }
            if ($isPrivate) {
                throw TelegramApiException::badRequest('wrong HTTP URL specified');
            }
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_MAXFILESIZE => 50 * 1024 * 1024,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'tg-backend/1.0',
        ]);
        $data = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (!is_string($data) || $data === '' || $status >= 400 || strlen($data) > 50 * 1024 * 1024) {
            throw TelegramApiException::badRequest('failed to get HTTP URL content');
        }

        $name = basename((string) (parse_url($url, PHP_URL_PATH) ?: 'file'));
        if ($name === '' || $name === '/' || $name === '.') {
            $name = 'file';
        }
        $res = $this->files->storeBytes($data, $name, $botId, $prefix);
        $media = $this->files->findByFileId($res['file_id']);
        if (!$media) {
            throw TelegramApiException::badRequest('failed to get HTTP URL content');
        }
        return $media;
    }

    public function buildThumbnail(mixed $value, Request $r, int $botId): ?array
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }
        $media = $this->resolveMediaValue($value, $r, $botId, 'thumb_');
        return $this->ser->photoSize($media);
    }

    private function thumbValue(array $input, Request $r, string $field = 'thumbnail'): mixed
    {
        if (array_key_exists($field, $input) && $input[$field] !== null && $input[$field] !== '') {
            return $input[$field];
        }
        return $r->has($field) ? $r->input($field) : null;
    }

    /**
     * Build the Telegram media object for a send / edit / group item.
     *
     * @param string $type  photo|video|audio|document|animation|voice|video_note|voice_note|sticker|live_photo|paid_photo|paid_video|paid_live_photo
     * @param array<string,mixed> $input item / request params; must contain 'media' (or live_photo video for live_photo)
     * @return array<string,mixed> ['content_type','content_data','caption','caption_entities','show_caption_above_media','has_media_spoiler']
     */
    public function buildMediaContent(string $type, array $input, Request $r, int $botId): array
    {
        $caption = null;
        $captionEntities = null;
        if (array_key_exists('caption', $input) && $input['caption'] !== null) {
            [$caption, $captionEntities] = $this->parser->parseTextEntities(
                (string) $input['caption'],
                isset($input['parse_mode']) && is_string($input['parse_mode']) ? $input['parse_mode'] : null,
                isset($input['caption_entities']) && is_array($input['caption_entities']) ? $input['caption_entities'] : null
            );
            if (mb_strlen($caption) > 1024) {
                throw TelegramApiException::badRequest('message caption is too long');
            }
        }

        $showAbove = !empty($input['show_caption_above_media']);
        $hasSpoiler = !empty($input['has_spoiler']);
        $contentType = $type;
        $mediaValue = $input['media'] ?? null;

        switch ($type) {
            case 'photo':
                $media = $this->resolveMediaValue($mediaValue, $r, $botId, 'photo_');
                $content = [$this->ser->photoSize($media)];
                break;

            case 'video':
                $media = $this->resolveMediaValue($mediaValue, $r, $botId, 'video_');
                $content = $this->videoObject($media, $input, $r, $botId);
                break;

            case 'animation':
                $media = $this->resolveMediaValue($mediaValue, $r, $botId, 'animation_');
                $content = [
                    'file_id' => (string) $media['file_id'],
                    'file_unique_id' => (string) $media['file_unique_id'],
                    'width' => (int) ($input['width'] ?? $media['width'] ?? 0),
                    'height' => (int) ($input['height'] ?? $media['height'] ?? 0),
                    'duration' => (int) ($input['duration'] ?? $media['duration'] ?? 0),
                ];
                $thumb = $this->buildThumbnail($this->thumbValue($input, $r), $r, $botId);
                if ($thumb) {
                    $content['thumbnail'] = $thumb;
                }
                if (!empty($media['file_name'])) {
                    $content['file_name'] = (string) $media['file_name'];
                }
                if (!empty($media['mime_type'])) {
                    $content['mime_type'] = (string) $media['mime_type'];
                }
                if (!empty($media['file_size'])) {
                    $content['file_size'] = (int) $media['file_size'];
                }
                break;

            case 'audio':
                $media = $this->resolveMediaValue($mediaValue, $r, $botId, 'audio_');
                $content = [
                    'file_id' => (string) $media['file_id'],
                    'file_unique_id' => (string) $media['file_unique_id'],
                    'duration' => (int) ($input['duration'] ?? $media['duration'] ?? 0),
                ];
                $performer = $input['performer'] ?? $media['performer'] ?? null;
                if ($performer !== null && $performer !== '') {
                    $content['performer'] = (string) $performer;
                }
                $title = $input['title'] ?? $media['title'] ?? null;
                if ($title !== null && $title !== '') {
                    $content['title'] = (string) $title;
                }
                if (!empty($media['file_name'])) {
                    $content['file_name'] = (string) $media['file_name'];
                }
                if (!empty($media['mime_type'])) {
                    $content['mime_type'] = (string) $media['mime_type'];
                }
                if (!empty($media['file_size'])) {
                    $content['file_size'] = (int) $media['file_size'];
                }
                $thumb = $this->buildThumbnail($this->thumbValue($input, $r), $r, $botId);
                if ($thumb) {
                    $content['thumbnail'] = $thumb;
                }
                break;

            case 'document':
                $media = $this->resolveMediaValue($mediaValue, $r, $botId, 'document_');
                $content = [
                    'file_id' => (string) $media['file_id'],
                    'file_unique_id' => (string) $media['file_unique_id'],
                ];
                $thumb = $this->buildThumbnail($this->thumbValue($input, $r), $r, $botId);
                if ($thumb) {
                    $content['thumbnail'] = $thumb;
                }
                if (!empty($media['file_name'])) {
                    $content['file_name'] = (string) $media['file_name'];
                }
                if (!empty($media['mime_type'])) {
                    $content['mime_type'] = (string) $media['mime_type'];
                }
                if (!empty($media['file_size'])) {
                    $content['file_size'] = (int) $media['file_size'];
                }
                break;

            case 'voice':
            case 'voice_note':
                $contentType = 'voice';
                $media = $this->resolveMediaValue($mediaValue, $r, $botId, 'voice_');
                $content = [
                    'file_id' => (string) $media['file_id'],
                    'file_unique_id' => (string) $media['file_unique_id'],
                    'duration' => (int) ($input['duration'] ?? $media['duration'] ?? 0),
                ];
                if (!empty($media['mime_type'])) {
                    $content['mime_type'] = (string) $media['mime_type'];
                }
                if (!empty($media['file_size'])) {
                    $content['file_size'] = (int) $media['file_size'];
                }
                break;

            case 'video_note':
                $media = $this->resolveMediaValue($mediaValue, $r, $botId, 'video_note_');
                $content = [
                    'file_id' => (string) $media['file_id'],
                    'file_unique_id' => (string) $media['file_unique_id'],
                    'length' => (int) ($input['length'] ?? $input['width'] ?? $media['width'] ?? 0),
                    'duration' => (int) ($input['duration'] ?? $media['duration'] ?? 0),
                ];
                $thumb = $this->buildThumbnail($this->thumbValue($input, $r), $r, $botId);
                if ($thumb) {
                    $content['thumbnail'] = $thumb;
                }
                if (!empty($media['file_size'])) {
                    $content['file_size'] = (int) $media['file_size'];
                }
                break;

            case 'sticker':
                $media = $this->resolveMediaValue($mediaValue, $r, $botId, 'sticker_');
                $content = $this->stickerObject($media, $input);
                break;

            case 'live_photo':
                $videoMedia = $this->resolveMediaValue($input['live_photo'] ?? $input['media'] ?? null, $r, $botId, 'video_');
                $photoMedia = $this->resolveMediaValue($input['photo'] ?? null, $r, $botId, 'photo_');
                $content = $this->livePhotoObject($videoMedia, $photoMedia);
                break;

            case 'paid_photo':
                $contentType = 'paid_media';
                $media = $this->resolveMediaValue($mediaValue, $r, $botId, 'photo_');
                $content = ['type' => 'photo', 'photo' => [$this->ser->photoSize($media)]];
                break;

            case 'paid_video':
                $contentType = 'paid_media';
                $media = $this->resolveMediaValue($mediaValue, $r, $botId, 'video_');
                $content = ['type' => 'video', 'video' => $this->videoObject($media, $input, $r, $botId)];
                break;

            case 'paid_live_photo':
                $contentType = 'paid_media';
                $videoMedia = $this->resolveMediaValue($mediaValue, $r, $botId, 'video_');
                $photoMedia = $this->resolveMediaValue($input['photo'] ?? null, $r, $botId, 'photo_');
                $content = ['type' => 'live_photo', 'live_photo' => $this->livePhotoObject($videoMedia, $photoMedia)];
                break;

            default:
                throw TelegramApiException::badRequest("can't parse media: unsupported type \"{$type}\"");
        }

        return [
            'content_type' => $contentType,
            'content_data' => $content,
            'caption' => $caption,
            'caption_entities' => $captionEntities,
            'show_caption_above_media' => $showAbove,
            'has_media_spoiler' => $hasSpoiler,
        ];
    }

    /** @return array<string,mixed> */
    private function videoObject(array $media, array $input, Request $r, int $botId): array
    {
        $out = [
            'file_id' => (string) $media['file_id'],
            'file_unique_id' => (string) $media['file_unique_id'],
            'width' => (int) ($input['width'] ?? $media['width'] ?? 0),
            'height' => (int) ($input['height'] ?? $media['height'] ?? 0),
            'duration' => (int) ($input['duration'] ?? $media['duration'] ?? 0),
        ];
        $thumb = $this->buildThumbnail($this->thumbValue($input, $r), $r, $botId);
        if ($thumb) {
            $out['thumbnail'] = $thumb;
        }
        $cover = $this->buildThumbnail($this->thumbValue($input, $r, 'cover'), $r, $botId);
        if ($cover) {
            $out['cover'] = [$cover];
        }
        if (isset($input['start_timestamp'])) {
            $out['start_timestamp'] = (int) $input['start_timestamp'];
        }
        if (!empty($media['file_name'])) {
            $out['file_name'] = (string) $media['file_name'];
        }
        if (!empty($media['mime_type'])) {
            $out['mime_type'] = (string) $media['mime_type'];
        }
        if (!empty($media['file_size'])) {
            $out['file_size'] = (int) $media['file_size'];
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private function stickerObject(array $media, array $input): array
    {
        $sticker = $this->db->table('stickers')->where('file_id', $media['file_id'])->first();
        if ($sticker) {
            $set = $this->db->table('sticker_sets')->where('id', $sticker['set_id'])->first();
            if ($set) {
                $sticker['set_name'] = $set['name'];
            }
            return $this->ser->sticker($sticker);
        }
        $mime = strtolower((string) ($media['mime_type'] ?? ''));
        $ext = strtolower(pathinfo((string) ($media['file_path'] ?? ''), PATHINFO_EXTENSION));
        $out = [
            'file_id' => (string) $media['file_id'],
            'file_unique_id' => (string) $media['file_unique_id'],
            'type' => 'regular',
            'width' => (int) ($media['width'] ?? 512),
            'height' => (int) ($media['height'] ?? 512),
            'is_animated' => $mime === 'application/x-tgsticker' || $ext === 'tgs',
            'is_video' => $mime === 'video/webm' || $ext === 'webm',
        ];
        if (!empty($input['emoji'])) {
            $out['emoji'] = (string) $input['emoji'];
        }
        if (!empty($media['file_size'])) {
            $out['file_size'] = (int) $media['file_size'];
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private function livePhotoObject(array $videoMedia, array $photoMedia): array
    {
        return [
            'photo' => [$this->ser->photoSize($photoMedia)],
            'file_id' => (string) $videoMedia['file_id'],
            'file_unique_id' => (string) $videoMedia['file_unique_id'],
            'width' => (int) ($videoMedia['width'] ?? $photoMedia['width'] ?? 0),
            'height' => (int) ($videoMedia['height'] ?? $photoMedia['height'] ?? 0),
            'duration' => (int) ($videoMedia['duration'] ?? 0),
            'mime_type' => (string) ($videoMedia['mime_type'] ?? 'video/mp4'),
            'file_size' => (int) ($videoMedia['file_size'] ?? 0),
        ];
    }

    /**
     * Normalize an edit media input (InputMedia object) into content fields.
     *
     * @return array<string,mixed> ['content_type','content_data','caption','caption_entities','show_caption_above_media','has_media_spoiler']
     */
    public function buildEditMedia(array $media, Request $r, int $botId): array
    {
        $type = strtolower((string) ($media['type'] ?? ''));
        if ($type === '') {
            throw TelegramApiException::badRequest("can't parse media: type is empty");
        }
        if (!isset($media['media'])) {
            throw TelegramApiException::badRequest('media is empty');
        }
        return $this->buildMediaContent($type, $media, $r, $botId);
    }
}
