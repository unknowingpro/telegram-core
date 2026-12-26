<?php
declare(strict_types=1);

namespace App\Controllers\ClientApi;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;

/**
 * Client API — chat folders (chatlists) owned by the authenticated user.
 */
class FolderController extends ClientApiController
{
    private const MAX_FOLDERS = 10;
    private const MAX_CHATS = 200;

    /** GET /api/folders */
    public function index(Request $request): Response
    {
        $uid = $this->userId($request);
        $rows = $this->db->table('chat_folders')
            ->where('user_id', $uid)
            ->orderBy('sort', 'ASC')
            ->orderBy('id', 'ASC')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->serializeFolder($row);
        }
        return $this->ok($out);
    }

    /** POST /api/folders */
    public function store(Request $request): Response
    {
        $request->all();
        $uid = $this->userId($request);

        $name = trim((string) $request->input('name', ''));
        $length = mb_strlen($name);
        if ($length < 1 || $length > 64) {
            throw TelegramApiException::badRequest('folder name must be 1-64 characters long');
        }

        $count = $this->db->table('chat_folders')->where('user_id', $uid)->count();
        if ($count >= self::MAX_FOLDERS) {
            throw TelegramApiException::badRequest('too many folders');
        }

        $emoticon = $this->emoticonInput($request);
        $isChatList = $request->bool('is_chat_list', true) ? 1 : 0;
        $includeContacts = $request->bool('include_contacts', false) ? 1 : 0;
        $excludeMuted = $request->bool('exclude_muted', false) ? 1 : 0;
        $excludeRead = $request->bool('exclude_read', false) ? 1 : 0;
        $excludeArchived = $request->bool('exclude_archived', false) ? 1 : 0;

        if ($request->has('sort') && $request->input('sort') !== '' && $request->input('sort') !== null) {
            if (!is_numeric($request->input('sort'))) {
                throw TelegramApiException::badRequest('invalid sort');
            }
            $sort = (int) $request->input('sort');
        } else {
            $max = $this->db->rawFetch(
                'SELECT COALESCE(MAX(sort), -1) AS m FROM chat_folders WHERE user_id = ?',
                [$uid]
            );
            $sort = ((int) ($max['m'] ?? -1)) + 1;
        }

        $chatIds = [];
        if ($request->has('chat_ids')) {
            $parsed = $this->jsonArrayInput($request, 'chat_ids');
            $chatIds = $this->validateChatIds($parsed ?? [], $uid);
        }

        $folderId = $this->db->transaction(function (Database $db) use ($uid, $name, $emoticon, $isChatList, $includeContacts, $excludeMuted, $excludeRead, $excludeArchived, $sort, $chatIds): int {
            $id = (int) $db->table('chat_folders')->insert([
                'user_id' => $uid,
                'name' => $name,
                'emoticon' => $emoticon,
                'is_chat_list' => $isChatList,
                'include_contacts' => $includeContacts,
                'exclude_muted' => $excludeMuted,
                'exclude_read' => $excludeRead,
                'exclude_archived' => $excludeArchived,
                'sort' => $sort,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            foreach ($chatIds as $chatId) {
                $db->table('chat_folder_chats')->insert([
                    'folder_id' => $id,
                    'chat_id' => $chatId,
                    'created_at' => now(),
                ]);
            }
            return $id;
        });

        return $this->ok($this->serializeFolder($this->folderRow($uid, $folderId)));
    }

    /** GET /api/folders/{id} */
    public function show(Request $request, string $id): Response
    {
        $uid = $this->userId($request);
        $folder = $this->folderRow($uid, $this->routeInt($id, 'folder id'));
        return $this->ok($this->serializeFolder($folder));
    }

    /** POST|PATCH /api/folders/{id} */
    public function update(Request $request, string $id): Response
    {
        $request->all();
        $uid = $this->userId($request);
        $folder = $this->folderRow($uid, $this->routeInt($id, 'folder id'));

        $updates = [];
        if ($request->has('name')) {
            $name = trim((string) $request->input('name', ''));
            $length = mb_strlen($name);
            if ($length < 1 || $length > 64) {
                throw TelegramApiException::badRequest('folder name must be 1-64 characters long');
            }
            $updates['name'] = $name;
        }
        if ($request->has('emoticon')) {
            $updates['emoticon'] = $this->emoticonInput($request);
        }
        foreach (['is_chat_list', 'include_contacts', 'exclude_muted', 'exclude_read', 'exclude_archived'] as $flag) {
            if ($request->has($flag)) {
                $updates[$flag] = $request->bool($flag, false) ? 1 : 0;
            }
        }
        if ($request->has('sort')) {
            if (!is_numeric($request->input('sort'))) {
                throw TelegramApiException::badRequest('invalid sort');
            }
            $updates['sort'] = (int) $request->input('sort');
        }

        $chatIdsProvided = $request->has('chat_ids');
        $chatIds = [];
        if ($chatIdsProvided) {
            $parsed = $this->jsonArrayInput($request, 'chat_ids');
            $chatIds = $this->validateChatIds($parsed ?? [], $uid);
        }

        if ($updates === [] && !$chatIdsProvided) {
            throw TelegramApiException::badRequest('no fields to update');
        }

        $this->db->transaction(function (Database $db) use ($folder, $updates, $chatIdsProvided, $chatIds): void {
            if ($updates !== []) {
                $updates['updated_at'] = now();
                $db->table('chat_folders')->where('id', $folder['id'])->update($updates);
            }
            if ($chatIdsProvided) {
                $db->table('chat_folder_chats')->where('folder_id', $folder['id'])->delete();
                foreach ($chatIds as $chatId) {
                    $db->table('chat_folder_chats')->insert([
                        'folder_id' => $folder['id'],
                        'chat_id' => $chatId,
                        'created_at' => now(),
                    ]);
                }
            }
        });

        return $this->ok($this->serializeFolder($this->folderRow($uid, (int) $folder['id'])));
    }

    /** DELETE /api/folders/{id} */
    public function destroy(Request $request, string $id): Response
    {
        $uid = $this->userId($request);
        $folder = $this->folderRow($uid, $this->routeInt($id, 'folder id'));
        $folderId = (int) $folder['id'];

        $this->db->transaction(function (Database $db) use ($folderId, $uid): void {
            $db->table('chat_folders')->where('id', $folderId)->delete();
            $db->table('chat_members')
                ->where('user_id', $uid)
                ->where('folder_id', $folderId)
                ->update(['folder_id' => null]);
        });

        return $this->ok(true);
    }

    /** POST /api/folders/{id}/chats — body: chat_id OR chat_ids */
    public function addChat(Request $request, string $id): Response
    {
        $request->all();
        $uid = $this->userId($request);
        $folder = $this->folderRow($uid, $this->routeInt($id, 'folder id'));
        $folderId = (int) $folder['id'];

        $ids = [];
        $chatIdRaw = $request->input('chat_id');
        if ($chatIdRaw !== null && $chatIdRaw !== '') {
            if (!is_numeric($chatIdRaw)) {
                throw TelegramApiException::badRequest('invalid chat_id');
            }
            $ids[] = (int) $chatIdRaw;
        } elseif ($request->has('chat_ids')) {
            $parsed = $this->jsonArrayInput($request, 'chat_ids');
            if (!is_array($parsed) || $parsed === []) {
                throw TelegramApiException::badRequest('chat_id or chat_ids is required');
            }
            $ids = $parsed;
        } else {
            throw TelegramApiException::badRequest('chat_id or chat_ids is required');
        }

        $chatIds = $this->validateChatIds($ids, $uid);
        foreach ($chatIds as $chatId) {
            $exists = $this->db->table('chat_folder_chats')
                ->where('folder_id', $folderId)
                ->where('chat_id', $chatId)
                ->exists();
            if (!$exists) {
                $this->db->table('chat_folder_chats')->insert([
                    'folder_id' => $folderId,
                    'chat_id' => $chatId,
                    'created_at' => now(),
                ]);
            }
        }

        return $this->ok($this->serializeFolder($this->folderRow($uid, $folderId)));
    }

    /** DELETE /api/folders/{id}/chats/{chatId} */
    public function removeChat(Request $request, string $id, string $chatId): Response
    {
        $uid = $this->userId($request);
        $folder = $this->folderRow($uid, $this->routeInt($id, 'folder id'));
        $folderId = (int) $folder['id'];
        $cid = $this->routeInt($chatId, 'chat id');

        $this->db->table('chat_folder_chats')
            ->where('folder_id', $folderId)
            ->where('chat_id', $cid)
            ->delete();

        return $this->ok($this->serializeFolder($this->folderRow($uid, $folderId)));
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function folderRow(int $userId, int $folderId): array
    {
        $folder = $this->db->table('chat_folders')
            ->where('id', $folderId)
            ->where('user_id', $userId)
            ->first();
        if (!$folder) {
            throw TelegramApiException::badRequest('folder not found');
        }
        return $folder;
    }

    private function serializeFolder(array $row): array
    {
        $folderId = (int) $row['id'];
        $chatRows = $this->db->rawFetchAll(
            'SELECT chat_id FROM chat_folder_chats WHERE folder_id = ? ORDER BY chat_id ASC',
            [$folderId]
        );
        $chatIds = array_map(static fn (array $r): int => (int) $r['chat_id'], $chatRows);
        return [
            'id' => $folderId,
            'name' => (string) $row['name'],
            'emoticon' => $row['emoticon'] !== null ? (string) $row['emoticon'] : null,
            'is_chat_list' => (bool) ($row['is_chat_list'] ?? false),
            'include_contacts' => (bool) ($row['include_contacts'] ?? false),
            'exclude_muted' => (bool) ($row['exclude_muted'] ?? false),
            'exclude_read' => (bool) ($row['exclude_read'] ?? false),
            'exclude_archived' => (bool) ($row['exclude_archived'] ?? false),
            'sort' => (int) ($row['sort'] ?? 0),
            'chat_ids' => $chatIds,
        ];
    }

    private function emoticonInput(Request $request): ?string
    {
        $raw = $request->input('emoticon');
        if ($raw === null) {
            return null;
        }
        if (!is_scalar($raw)) {
            throw TelegramApiException::badRequest('invalid emoticon');
        }
        $emoticon = trim((string) $raw);
        if ($emoticon === '') {
            return null;
        }
        if (mb_strlen($emoticon) > 16) {
            throw TelegramApiException::badRequest('emoticon is too long');
        }
        return $emoticon;
    }

    /**
     * Validate a list of chat ids: numeric, <= 200 unique entries, each an active chat of the user.
     *
     * @param array<int, mixed> $raw
     * @return int[]
     */
    private function validateChatIds(array $raw, int $userId): array
    {
        if (count($raw) > self::MAX_CHATS) {
            throw TelegramApiException::badRequest('chat_ids must not contain more than 200 chats');
        }
        $ids = [];
        foreach ($raw as $value) {
            if (!is_numeric($value)) {
                throw TelegramApiException::badRequest('invalid chat id');
            }
            $chatId = (int) $value;
            if (isset($ids[$chatId])) {
                continue;
            }
            if (!$this->db->table('chats')->where('id', $chatId)->exists()) {
                throw TelegramApiException::badRequest('chat not found');
            }
            $member = $this->access->getMember($chatId, $userId);
            if (!$this->access->isActiveMember($member)) {
                throw TelegramApiException::badRequest('not a member of the chat');
            }
            $ids[$chatId] = $chatId;
        }
        return array_values($ids);
    }
}
