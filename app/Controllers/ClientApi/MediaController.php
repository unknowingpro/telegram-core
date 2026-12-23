<?php
declare(strict_types=1);

namespace App\Controllers\ClientApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\BotApi\MediaAccessService;
use App\Services\ClientApi\ClientMediaService;
use App\Services\FileService;

/**
 * Client API — media upload and access-controlled file download.
 */
class MediaController extends ClientApiController
{
    private FileService $files;
    private MediaAccessService $mediaAccess;
    private ClientMediaService $media;

    public function __construct()
    {
        parent::__construct();
        $this->files = new FileService();
        $this->mediaAccess = new MediaAccessService($this->db);
        $this->media = new ClientMediaService($this->db);
    }

    /** POST /api/media (multipart: file, optional type) */
    public function upload(Request $request): Response
    {
        $request->all(); // surface malformed body as 400
        return $this->ok($this->media->upload($request, $this->userId($request)));
    }

    /** GET /api/files/{fileId} — download a file the authenticated user can access. */
    public function download(Request $request, string $fileId): Response
    {
        $media = $this->files->findByFileId($fileId);
        if (!$media || empty($media['file_path'])) {
            throw TelegramApiException::notFound();
        }
        if (!$this->mediaAccess->canUserAccessMedia($media, $this->userId($request))) {
            throw TelegramApiException::forbidden('file is not accessible for this user');
        }
        $this->files->serveFile((string) $media['file_path']);
    }
}
