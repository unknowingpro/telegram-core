<?php
declare(strict_types=1);

namespace App\Services\ClientApi;

use App\Core\Database;
use App\Core\Request;
use App\Core\TelegramApiException;
use App\Services\BotApi\MediaAccessService;
use App\Services\FileService;
use App\Services\MessagingService;

/**
 * Client media pipeline: validates and stores user uploads, enforces media type
 * compatibility and builds Telegram media message payloads through the shared
 * MessagingService builders.
 */
class ClientMediaService
{
    public const MEDIA_TYPES = ['photo', 'video', 'audio', 'document', 'animation', 'voice', 'video_note', 'sticker'];

    private const PREFIXES = [
        'photo' => 'photo_',
        'video' => 'video_',
        'audio' => 'audio_',
        'document' => 'document_',
        'animation' => 'animation_',
        'voice' => 'voice_',
        'video_note' => 'video_note_',
        'sticker' => 'sticker_',
    ];

    private Database $db;
    private FileService $files;
    private MediaAccessService $access;
    private MessagingService $messaging;
    private int $dailyQuotaBytes;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->files = new FileService();
        $this->access = new MediaAccessService($this->db);
        $this->messaging = new MessagingService($this->db);
        $this->dailyQuotaBytes = (int) env('CLIENT_UPLOAD_DAILY_BYTES', 200 * 1024 * 1024);
    }

    /**
     * Store a user upload (POST /api/media) and return its descriptor.
     * Without an explicit type the type is inferred from the detected MIME type.
     */
    public function upload(Request $request, int $userId): array
    {
        $rawType = $request->input('type');
        if ($rawType !== null && $rawType !== '' && !is_string($rawType)) {
            throw TelegramApiException::badRequest('invalid media type');
        }
        $type = is_string($rawType) ? strtolower(trim($rawType)) : '';
        if ($type !== '' && !in_array($type, self::MEDIA_TYPES, true)) {
            throw TelegramApiException::badRequest('invalid media type');
        }

        $file = $this->uploadedFile($request, $type);
        if ($file === null) {
            throw TelegramApiException::badRequest('file is required');
        }

        $mime = $this->files->inspectUpload($file);
        if ($type === '') {
            $type = match (true) {
                str_starts_with($mime, 'image/') && $mime !== 'image/svg+xml' => 'photo',
                str_starts_with($mime, 'video/') => 'video',
                str_starts_with($mime, 'audio/') => 'audio',
                default => 'document',
            };
        }
        $media = $this->storeUploadedFile($file, $userId, $type, $mime);

        return [
            'file_id' => (string) $media['file_id'],
            'file_unique_id' => (string) $media['file_unique_id'],
            'type' => $type,
            'media_type' => (string) ($media['media_type'] ?? $type),
            'file_size' => (int) ($media['file_size'] ?? 0),
            'mime_type' => $media['mime_type'] ?? null,
            'width' => isset($media['width']) ? (int) $media['width'] : null,
            'height' => isset($media['height']) ? (int) $media['height'] : null,
            'file_name' => $media['file_name'] ?? null,
        ];
    }

    /**
     * Resolve the media row for an outgoing client message: either a fresh multipart
     * upload (field "file" or the type name) or an accessible file_id owned by the user.
     * Remote URLs are never fetched.
     */
    public function resolveForMessage(Request $request, int $userId, string $type): array
    {
        if (!in_array($type, self::MEDIA_TYPES, true)) {
            throw TelegramApiException::badRequest('invalid media type');
        }

        $file = $this->uploadedFile($request, $type);
        if ($file !== null) {
            $mime = $this->files->inspectUpload($file);
            return $this->storeUploadedFile($file, $userId, $type, $mime);
        }

        $raw = $request->input('file_id');
        if ($raw === null || $raw === '') {
            $raw = $request->input('media');
        }
        if (!is_string($raw) || trim($raw) === '') {
            throw TelegramApiException::badRequest('wrong file identifier/HTTP URL specified');
        }

        $media = $this->files->findByFileId(trim($raw));
        if (!$media) {
            throw TelegramApiException::badRequest('wrong file identifier/HTTP URL specified');
        }
        $uploaderId = (int) ($media['user_id'] ?? 0);
        if ($uploaderId !== $userId && !$this->access->canUserAccessMedia($media, $userId)) {
            throw TelegramApiException::badRequest('wrong file identifier/HTTP URL specified');
        }
        if (!$this->isMimeCompatible($type, (string) ($media['mime_type'] ?? ''))) {
            throw TelegramApiException::badRequest('wrong file type for ' . $type);
        }
        return $media;
    }

    /**
     * Build the message payload fields for a media message using the shared Bot API
     * media builders. A trimmed synthetic request keeps client-supplied fields such as
     * thumbnail/cover from reaching the builder.
     *
     * @param array<int, array<string, mixed>>|null $captionEntities sanitized entities
     * @return array<string, mixed>
     */
    public function buildMessagePayload(string $type, Request $request, int $userId, string $fileId, ?array $captionEntities): array
    {
        $input = ['media' => $fileId];
        if ($request->has('caption')) {
            $captionIn = $request->input('caption');
            $input['caption'] = $captionIn === null ? null : (string) $captionIn;
        }
        if ($captionEntities !== null) {
            $input['caption_entities'] = $captionEntities;
        }
        if ($request->has('show_caption_above_media')) {
            $input['show_caption_above_media'] = $request->bool('show_caption_above_media');
        }
        if ($request->has('has_spoiler')) {
            $input['has_spoiler'] = $request->bool('has_spoiler');
        }

        $synthetic = new Request('POST', '/', [], [], $input, [], []);
        $content = $this->messaging->buildMediaContent($type, $input, $synthetic, $userId);

        $payload = [
            'content_type' => (string) $content['content_type'],
            'content_data' => $content['content_data'],
        ];
        if (isset($content['caption']) && $content['caption'] !== '') {
            $payload['caption'] = (string) $content['caption'];
        }
        if (!empty($content['caption_entities'])) {
            $payload['caption_entities'] = $content['caption_entities'];
        }
        if (!empty($content['show_caption_above_media'])) {
            $payload['show_caption_above_media'] = true;
        }
        if (!empty($content['has_media_spoiler'])) {
            $payload['has_media_spoiler'] = true;
        }
        return $payload;
    }

    /** Validate type, quota and store a checked upload; returns the media row. */
    private function storeUploadedFile(array $file, int $userId, string $type, string $mime): array
    {
        if (!$this->isMimeCompatible($type, $mime)) {
            throw TelegramApiException::badRequest('wrong file type for ' . $type);
        }
        $this->assertUploadQuota($userId, $file);
        $stored = $this->files->storeUpload($file, $userId, self::PREFIXES[$type]);
        $media = $this->files->findByFileId((string) $stored['file_id']);
        if (!$media) {
            throw TelegramApiException::badRequest('failed to upload file');
        }
        return $media;
    }

    /**
     * Detect a media message request and return its media type, or null for a text message.
     * Media is requested by a "type" (or "media_type") param, an uploaded file field, or file_id.
     */
    public function requestedType(Request $request): ?string
    {
        $raw = $request->input('type');
        if ($raw === null || $raw === '') {
            $raw = $request->input('media_type');
        }
        if ($raw !== null && $raw !== '' && !is_string($raw)) {
            throw TelegramApiException::badRequest('invalid media type');
        }
        $type = is_string($raw) ? strtolower(trim($raw)) : '';
        $fileIdIn = $request->input('file_id');
        $mediaIn = $request->input('media');

        $hasMedia = ($raw !== null && $raw !== '')
            || $this->hasUploadedFile($request, 'file')
            || ($fileIdIn !== null && $fileIdIn !== '')
            || ($mediaIn !== null && $mediaIn !== '');
        if (!$hasMedia) {
            foreach (self::MEDIA_TYPES as $candidate) {
                if ($this->hasUploadedFile($request, $candidate)) {
                    $hasMedia = true;
                    if ($type === '') {
                        $type = $candidate;
                    }
                    break;
                }
            }
        }
        if (!$hasMedia) {
            return null;
        }
        if ($type === '') {
            throw TelegramApiException::badRequest('type is required for media messages');
        }
        if (!in_array($type, self::MEDIA_TYPES, true)) {
            throw TelegramApiException::badRequest('invalid media type');
        }
        return $type;
    }

    /** True when the request carries an actual upload in $field (not an empty file input). */
    private function hasUploadedFile(Request $request, string $field): bool
    {
        $file = $request->file($field);
        return $file !== null && (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    }

    /** Uploaded file entry for the "file" field or the type-named field, or null. */
    private function uploadedFile(Request $request, string $type): ?array
    {
        foreach (['file', $type] as $field) {
            if ($field === '') {
                continue;
            }
            $file = $request->file($field);
            if ($file !== null && (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                return $file;
            }
        }
        return null;
    }

    /**
     * Per-user rolling 24h upload quota (CLIENT_UPLOAD_DAILY_BYTES, default 200 MiB; 0 disables).
     */
    private function assertUploadQuota(int $userId, array $file): void
    {
        if ($this->dailyQuotaBytes <= 0) {
            return;
        }
        $size = (int) filesize((string) $file['tmp_name']);
        $since = gmdate('Y-m-d H:i:s', time() - 86400);
        $row = $this->db->rawFetch(
            'SELECT COALESCE(SUM(file_size), 0) AS used FROM media
             WHERE user_id = ? AND owner_bot_id IS NULL AND created_at >= ?',
            [$userId, $since]
        );
        $used = (int) ($row['used'] ?? 0);
        if ($used + $size > $this->dailyQuotaBytes) {
            throw TelegramApiException::badRequest('daily upload limit exceeded');
        }
    }

    private function isMimeCompatible(string $type, string $mime): bool
    {
        $mime = strtolower(trim($mime));
        return match ($type) {
            'photo' => str_starts_with($mime, 'image/') && $mime !== 'image/svg+xml',
            'video', 'animation', 'video_note' => str_starts_with($mime, 'video/') || $mime === 'image/gif',
            'audio', 'voice' => str_starts_with($mime, 'audio/'),
            default => true,
        };
    }
}
