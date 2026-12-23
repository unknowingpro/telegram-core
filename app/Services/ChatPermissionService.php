<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\TelegramApiException;

/**
 * Single owner of chat permission-flag knowledge:
 * default permission and admin-right maps, content type => send flag mapping,
 * client send / invite checks, and permission-map lookups with the legacy
 * chat_permissions table fallback.
 */
class ChatPermissionService
{
    /** Content type => [required permission flag, label] for client sends. */
    public const SEND_PERMISSIONS = [
        'text' => ['can_send_messages', 'text messages'],
        'photo' => ['can_send_photos', 'photos'],
        'video' => ['can_send_videos', 'videos'],
        'animation' => ['can_send_videos', 'animations'],
        'video_note' => ['can_send_video_notes', 'video notes'],
        'audio' => ['can_send_audios', 'audios'],
        'voice' => ['can_send_voice_notes', 'voice notes'],
        'document' => ['can_send_documents', 'documents'],
        'sticker' => ['can_send_other_messages', 'stickers'],
    ];

    /** Send rights implied by can_send_other_messages / can_add_web_page_previews when independent permissions are off. */
    public const SUB_SEND_FLAGS = [
        'can_send_messages', 'can_send_audios', 'can_send_documents', 'can_send_photos',
        'can_send_videos', 'can_send_video_notes', 'can_send_voice_notes',
    ];

    /** Send flags summarised by the legacy chat_permissions.can_send_media column. */
    public const MEDIA_SEND_FLAGS = ['can_send_audios', 'can_send_documents', 'can_send_photos', 'can_send_videos'];

    /** Flags summarised by the legacy chat_permissions.can_send_other column. */
    public const OTHER_SEND_FLAGS = ['can_send_other_messages', 'can_add_web_page_previews'];

    /** Administrator rights accepted by promoteChatMember. */
    public const ADMIN_PERMISSION_FLAGS = [
        'can_manage_chat', 'can_delete_messages', 'can_manage_video_chats', 'can_restrict_members',
        'can_promote_members', 'can_change_info', 'can_invite_users', 'can_post_stories',
        'can_edit_stories', 'can_delete_stories', 'can_post_messages', 'can_edit_messages',
        'can_pin_messages', 'can_manage_topics', 'can_manage_direct_messages', 'can_manage_tags',
        'can_send_welcome_messages',
    ];

    /** Default administrator-right fields accepted by bot settings (always stored, default false). */
    public const DEFAULT_RIGHTS_REQUIRED = [
        'is_anonymous', 'can_manage_chat', 'can_delete_messages', 'can_manage_video_chats',
        'can_restrict_members', 'can_promote_members', 'can_change_info', 'can_invite_users',
        'can_post_stories', 'can_edit_stories', 'can_delete_stories', 'can_send_welcome_messages',
    ];

    /** Default administrator-right fields accepted by bot settings (stored only when true). */
    public const DEFAULT_RIGHTS_OPTIONAL = [
        'can_post_messages', 'can_edit_messages', 'can_pin_messages', 'can_manage_topics',
        'can_manage_direct_messages', 'can_manage_tags',
    ];

    private Database $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    // ------------------------------------------------------------------
    // Default maps
    // ------------------------------------------------------------------

    /** @return array<string, bool> */
    public static function defaultAdminRights(): array
    {
        return [
            'is_anonymous' => false,
            'can_manage_chat' => true,
            'can_delete_messages' => true,
            'can_manage_video_chats' => true,
            'can_restrict_members' => true,
            'can_promote_members' => true,
            'can_change_info' => true,
            'can_invite_users' => true,
            'can_post_stories' => true,
            'can_edit_stories' => true,
            'can_delete_stories' => true,
            'can_post_messages' => true,
            'can_edit_messages' => true,
            'can_pin_messages' => true,
            'can_manage_topics' => true,
            'can_manage_direct_messages' => true,
            'can_manage_tags' => true,
            'can_send_welcome_messages' => true,
        ];
    }

    /** @return array<string, bool> */
    public static function defaultAcceptedGiftTypes(): array
    {
        return [
            'unlimited_gifts' => true,
            'limited_gifts' => true,
            'unique_gifts' => true,
            'premium_subscription' => true,
            'gifts_from_channels' => true,
        ];
    }

    /** @return array<string, bool> */
    public static function defaultPermissions(): array
    {
        return [
            'can_send_messages' => true,
            'can_send_audios' => true,
            'can_send_documents' => true,
            'can_send_photos' => true,
            'can_send_videos' => true,
            'can_send_video_notes' => true,
            'can_send_voice_notes' => true,
            'can_send_polls' => true,
            'can_send_other_messages' => true,
            'can_add_web_page_previews' => true,
            'can_react_to_messages' => true,
            'can_edit_tag' => true,
            'can_change_info' => true,
            'can_invite_users' => true,
            'can_pin_messages' => true,
            'can_manage_topics' => true,
        ];
    }

    // ------------------------------------------------------------------
    // Permission-map lookups
    // ------------------------------------------------------------------

    /** Read a boolean permission flag from a permissions map; null when the flag is absent. */
    public function permissionValue(array $permissions, string $flag): ?bool
    {
        if (!array_key_exists($flag, $permissions)) {
            return null;
        }
        $value = $permissions[$flag];
        return is_bool($value) ? $value : filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /** [required permission flag, human label] for a message content type (text fallback). */
    public function sendFlagFor(string $contentType): array
    {
        return self::SEND_PERMISSIONS[$contentType] ?? self::SEND_PERMISSIONS['text'];
    }

    public function isAdmin(array $member): bool
    {
        return in_array($member['status'] ?? '', ['creator', 'administrator'], true);
    }

    /** True when a member is creator, or administrator with the named right. */
    public function hasRight(array $member, string $permission): bool
    {
        if (($member['status'] ?? '') === 'creator') {
            return true;
        }
        if (($member['status'] ?? '') !== 'administrator') {
            return false;
        }
        $rights = json_decode_array($member['permissions'] ?? null, []);
        return !empty($rights[$permission]);
    }

    /** Legacy chat_permissions row for a chat (summary columns used as a fallback). */
    public function chatPermissionsRow(int $chatId): ?array
    {
        return $this->db->table('chat_permissions')->where('chat_id', $chatId)->first();
    }

    /** Legacy summary columns written alongside the permissions JSON. */
    public function legacyPermissionColumns(array $permissions): array
    {
        return [
            'can_send_media' => $this->anyFlagEnabled($permissions, self::MEDIA_SEND_FLAGS) ? 1 : 0,
            'can_send_other' => $this->anyFlagEnabled($permissions, self::OTHER_SEND_FLAGS) ? 1 : 0,
            'can_add_members' => $permissions['can_invite_users'] ? 1 : 0,
        ];
    }

    /** True when at least one of the listed flags is truthy in a permissions map. */
    private function anyFlagEnabled(array $permissions, array $flags): bool
    {
        foreach ($flags as $flag) {
            if (!empty($permissions[$flag])) {
                return true;
            }
        }
        return false;
    }

    // ------------------------------------------------------------------
    // Client API checks
    // ------------------------------------------------------------------

    /** Client user may add members: admins always; otherwise the chat invite right decides. */
    public function canInvite(array $chat, array $member): bool
    {
        if ($this->isAdmin($member)) {
            return true;
        }
        if ($chat['type'] === 'channel') {
            return false;
        }
        $perms = json_decode_array($chat['permissions'] ?? null, []);
        if ($perms !== []) {
            return !empty($perms['can_invite_users']);
        }
        $permRow = $this->chatPermissionsRow((int) $chat['id']);
        return (bool) ($permRow['can_invite_users'] ?? false);
    }

    /**
     * Enforce the client send permission for a content type: channel post right,
     * restricted-member rights, and chat-level permissions (with legacy fallback).
     */
    public function assertClientCanSend(array $chat, array $member, string $contentType = 'text'): void
    {
        if ($chat['type'] === 'channel') {
            if (!$this->isAdmin($member)) {
                throw TelegramApiException::forbidden("you can't post messages in this channel");
            }
            if (($member['status'] ?? '') === 'administrator' && !$this->hasRight($member, 'can_post_messages')) {
                $rights = json_decode_array($member['permissions'] ?? null, []);
                if (array_key_exists('can_post_messages', $rights) && !$rights['can_post_messages']) {
                    throw TelegramApiException::forbidden('not enough rights to post messages in this channel');
                }
            }
            return;
        }

        [$flag, $label] = $this->sendFlagFor($contentType);

        if (($member['status'] ?? '') === 'restricted') {
            $rights = json_decode_array($member['permissions'] ?? null, []);
            if ($this->permissionValue($rights, $flag) === false) {
                throw TelegramApiException::forbidden("not enough rights to send {$label} to the chat");
            }
        }

        if ($this->isAdmin($member)) {
            return;
        }
        $chatPermissions = json_decode_array($chat['permissions'] ?? null, []);
        $allowed = $this->permissionValue($chatPermissions, $flag);
        if ($allowed === null) {
            $permRow = $this->chatPermissionsRow((int) $chat['id']);
            if ($permRow && array_key_exists($flag, $permRow)) {
                $allowed = (bool) $permRow[$flag];
            }
        }
        if ($allowed === false) {
            throw TelegramApiException::forbidden("not enough rights to send {$label} to the chat");
        }
    }
}
