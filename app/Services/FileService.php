<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\TelegramApiException;

/**
 * File service — stores uploads in a sharded upload directory, records media rows
 * and streams files safely. Mirrors Telegram file handling (getFile, /file/bot<token>/<path>).
 */
class FileService
{
    private Database $db;
    private string $uploadDir;
    private int $maxBytes;

    /** Extensions that must never be stored/served with an active content type. */
    private const BLOCKED_EXTENSIONS = ['php', 'phtml', 'phar', 'svg', 'html', 'htm', 'xhtml', 'css', 'js', 'mjs', 'xml', 'swf'];

    /** Safe extensions kept for convenience; any other document is stored without extension. */
    private const SAFE_EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'tif', 'tiff', 'heic', 'mp4', 'webm', 'mov', 'mkv', 'avi',
        'mp3', 'ogg', 'opus', 'wav', 'flac', 'aac', 'm4a', 'tgs', 'pdf', 'zip', 'rar', '7z', 'tar', 'gz', 'txt',
        'csv', 'json', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'rtf', 'psd', 'ai', 'eps', 'ico',
    ];

    public function __construct()
    {
        $this->db = Database::getInstance();
        $configured = (string) env('UPLOAD_DIR', 'storage/uploads');
        $this->uploadDir = str_starts_with($configured, '/') ? $configured : BASE_PATH . '/' . trim($configured, '/');
        $this->maxBytes = (int) env('MAX_UPLOAD_BYTES', 50 * 1024 * 1024);
        $this->ensureUploadDir();
    }

    public function uploadDir(): string
    {
        return $this->uploadDir;
    }

    /**
     * Validate an uploaded file entry without storing it and return its detected MIME type.
     */
    public function inspectUpload(array $file): string
    {
        $tmpName = $this->validateUploadEntry($file);
        [$mimeType] = $this->inspectFile($tmpName);
        return $mimeType;
    }

    /** Validate error code, temp file and size limits; returns the temp file path. */
    private function validateUploadEntry(array $file): string
    {
        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($error !== UPLOAD_ERR_OK) {
            $message = match ((int) $error) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'file is too big',
                UPLOAD_ERR_NO_FILE => 'file is empty',
                default => 'failed to upload file',
            };
            throw TelegramApiException::badRequest($message);
        }

        $tmpName = (string) ($file['tmp_name'] ?? '');
        if ($tmpName === '' || !is_file($tmpName)) {
            throw TelegramApiException::badRequest('failed to upload file');
        }
        $size = (int) filesize($tmpName);
        if ($size <= 0) {
            throw TelegramApiException::badRequest('file is empty');
        }
        if ($size > $this->maxBytes) {
            throw TelegramApiException::badRequest('file is too big');
        }
        return $tmpName;
    }

    /**
     * Store an uploaded file from multipart form data.
     *
     * @param array $file $_FILES-style entry
     * @param int|string $userId uploader (bot user id or human user id)
     * @param string|null $fileIdPrefix optional prefix for the generated file_id
     * @param int|null $ownerBotId bot that owns the file (for access checks)
     */
    public function storeUpload(array $file, int|string $userId, ?string $fileIdPrefix = null, ?int $ownerBotId = null): array
    {
        $tmpName = $this->validateUploadEntry($file);
        $size = (int) filesize($tmpName);
        $originalName = (string) ($file['name'] ?? 'file');
        [$mimeType, $width, $height] = $this->inspectFile($tmpName);
        $ext = $this->safeExtension($originalName, $mimeType);

        $prefix = $fileIdPrefix !== null && $fileIdPrefix !== '' ? rtrim($fileIdPrefix, '_') . '_' : 'file_';
        $fileId = $prefix . bin2hex(random_bytes(16));
        $fileUniqueId = 'fu_' . bin2hex(random_bytes(12));
        $storageName = $fileUniqueId . ($ext !== '' ? '.' . $ext : '');
        $relativePath = $this->getStoragePath($storageName);
        $absolutePath = $this->uploadDir . '/' . $relativePath;

        $dir = dirname($absolutePath);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Failed to create upload directory');
        }

        $moved = is_uploaded_file($tmpName) ? move_uploaded_file($tmpName, $absolutePath) : copy($tmpName, $absolutePath);
        if (!$moved) {
            throw new \RuntimeException('Failed to store uploaded file');
        }
        @chmod($absolutePath, 0644);

        $mediaType = $this->mediaTypeFromMime($mimeType);
        $this->db->table('media')->insert([
            'owner_bot_id' => $ownerBotId,
            'user_id' => (int) $userId,
            'file_id' => $fileId,
            'file_unique_id' => $fileUniqueId,
            'media_type' => $mediaType,
            'file_path' => $relativePath,
            'file_name' => mb_substr($originalName, 0, 255),
            'file_size' => $size,
            'mime_type' => $mimeType,
            'width' => $width,
            'height' => $height,
            'created_at' => now(),
        ]);

        return [
            'media_id' => (int) $this->db->rawFetch('SELECT id FROM media WHERE file_id = ?', [$fileId])['id'],
            'file_id' => $fileId,
            'file_unique_id' => $fileUniqueId,
            'file_size' => $size,
            'file_path' => $relativePath,
            'mime_type' => $mimeType,
            'width' => $width,
            'height' => $height,
        ];
    }

    /** Find a media row by file_id. */
    public function findByFileId(string $fileId): ?array
    {
        return $this->db->table('media')->where('file_id', $fileId)->first();
    }

    /**
     * Full HTTP URL for downloading a file by file_id (Telegram getFile format).
     */
    public function getFileUrl(string $fileId, string $token): ?string
    {
        $media = $this->findByFileId($fileId);
        if (!$media || empty($media['file_path'])) {
            return null;
        }
        $appUrl = rtrim((string) env('APP_URL', 'http://localhost'), '/');
        return "{$appUrl}/file/bot{$token}/{$media['file_path']}";
    }

    /**
     * Stream a stored file with safe headers. Never returns.
     */
    public function serveFile(string $filePath): never
    {
        $absolutePath = $this->resolveStoredPath($filePath);
        if ($absolutePath === null || !is_file($absolutePath)) {
            if (!headers_sent()) {
                http_response_code(404);
                header('Content-Type: application/json; charset=utf-8');
            }
            echo json_encode(['ok' => false, 'error_code' => 404, 'description' => 'Not Found']);
            exit;
        }

        [$mimeType] = $this->inspectFile($absolutePath);
        $inline = (str_starts_with($mimeType, 'image/') && $mimeType !== 'image/svg+xml')
            || str_starts_with($mimeType, 'video/')
            || str_starts_with($mimeType, 'audio/')
            || $mimeType === 'application/pdf';

        if (!headers_sent()) {
            header('Content-Type: ' . ($inline ? $mimeType : 'application/octet-stream'));
            header('Content-Length: ' . filesize($absolutePath));
            header('Cache-Control: private, max-age=3600');
            header('X-Content-Type-Options: nosniff');
            header('Content-Security-Policy: sandbox; default-src none');
            header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . basename($absolutePath) . '"');
        }

        readfile($absolutePath);
        exit;
    }

    /** Resolve a stored relative path, rejecting traversal outside the upload directory. */
    public function resolveStoredPath(string $relativePath): ?string
    {
        $relativePath = ltrim($relativePath, '/');
        if ($relativePath === '' || str_contains($relativePath, '..') || str_contains($relativePath, "\0")) {
            return null;
        }
        $base = realpath($this->uploadDir);
        $full = realpath($this->uploadDir . '/' . $relativePath);
        if ($base === false || $full === false) {
            return null;
        }
        if (!str_starts_with($full, $base . DIRECTORY_SEPARATOR)) {
            return null;
        }
        return $full;
    }

    /** Validate and save a media file attached to a Bot API request (InputFile multipart). */
    public function processInputFile(string $fieldName, int|string $userId): ?array
    {
        if (!isset($_FILES[$fieldName]) || ($_FILES[$fieldName]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        return $this->storeUpload($_FILES[$fieldName], $userId);
    }

    /** Store bytes as a new media file (used by local generators/tests). */
    public function storeBytes(string $bytes, string $filename, int|string $userId, string $fileIdPrefix = 'file_', ?int $ownerBotId = null): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'tgb_');
        if ($tmp === false) {
            throw new \RuntimeException('Failed to create temp file');
        }
        file_put_contents($tmp, $bytes);
        try {
            return $this->storeUpload([
                'name' => $filename,
                'type' => '',
                'tmp_name' => $tmp,
                'error' => UPLOAD_ERR_OK,
                'size' => strlen($bytes),
            ], $userId, $fileIdPrefix, $ownerBotId);
        } finally {
            @unlink($tmp);
        }
    }

    /** @return array{0: string, 1: ?int, 2: ?int} [mime, width, height] */
    private function inspectFile(string $path): array
    {
        $mimeType = 'application/octet-stream';
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $detected = finfo_file($finfo, $path);
                finfo_close($finfo);
                if (is_string($detected) && $detected !== '') {
                    $mimeType = $detected;
                }
            }
        }
        $width = null;
        $height = null;
        if (str_starts_with($mimeType, 'image/') && $mimeType !== 'image/svg+xml') {
            $info = @getimagesize($path);
            if (is_array($info)) {
                $width = (int) $info[0];
                $height = (int) $info[1];
            }
        }
        return [$mimeType, $width, $height];
    }

    private function safeExtension(string $originalName, string $mimeType): string
    {
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if ($ext === '' || in_array($ext, self::BLOCKED_EXTENSIONS, true)) {
            return '';
        }
        if (in_array($ext, self::SAFE_EXTENSIONS, true)) {
            return $ext;
        }
        return '';
    }

    private function mediaTypeFromMime(string $mimeType): string
    {
        return match (true) {
            str_starts_with($mimeType, 'image/') && $mimeType !== 'image/svg+xml' => 'photo',
            str_starts_with($mimeType, 'video/') => 'video',
            str_starts_with($mimeType, 'audio/') => 'audio',
            default => 'document',
        };
    }

    private function getStoragePath(string $filename): string
    {
        $hash = md5($filename);
        return substr($hash, 0, 2) . '/' . substr($hash, 2, 2) . '/' . $filename;
    }

    private function ensureUploadDir(): void
    {
        if (!is_dir($this->uploadDir)) {
            @mkdir($this->uploadDir, 0775, true);
        }
    }
}
