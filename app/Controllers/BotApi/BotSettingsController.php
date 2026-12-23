<?php
declare(strict_types=1);

namespace App\Controllers\BotApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;

/**
 * Bot settings controller — getMe, profile texts (per language),
 * commands (per scope + language), default administrator rights and setMySettings.
 */
class BotSettingsController extends BotApiController
{
    private const SCOPE_TYPES = [
        'default', 'all_private_chats', 'all_group_chats', 'all_chat_administrators',
        'chat', 'chat_administrators', 'chat_member',
    ];

    private const RIGHTS_REQUIRED = [
        'is_anonymous', 'can_manage_chat', 'can_delete_messages', 'can_manage_video_chats',
        'can_restrict_members', 'can_promote_members', 'can_change_info', 'can_invite_users',
        'can_post_stories', 'can_edit_stories', 'can_delete_stories', 'can_send_welcome_messages',
    ];

    private const RIGHTS_OPTIONAL = [
        'can_post_messages', 'can_edit_messages', 'can_pin_messages', 'can_manage_topics',
        'can_manage_direct_messages', 'can_manage_tags',
    ];

    private const SETTINGS_BOOL_FIELDS = [
        'supports_inline_queries', 'needs_inline_query_location', 'can_join_groups',
        'can_read_all_group_messages', 'can_connect_to_business', 'can_manage_bots',
        'supports_guest_queries', 'supports_join_request_queries', 'has_topics_enabled',
        'allows_users_to_create_topics', 'has_topic_sidebar', 'can_communicate_with_bots',
    ];

    // ------------------------------------------------------------------
    // Basic bot info
    // ------------------------------------------------------------------

    /**
     * getMe — returns BotFullInfo for the calling bot.
     */
    public function getMe(Request $request): Response
    {
        return $this->ok($this->ser->botFullInfo($this->bot($request), $this->botUser($request)));
    }

    /**
     * logOut — the local server has no cloud session to log out from; nothing to revoke.
     */
    public function logOut(Request $request): Response
    {
        return $this->ok(true);
    }

    /**
     * close — closes the bot instance on this server. The caller is responsible
     * for deleting the webhook first (as documented by Telegram).
     */
    public function close(Request $request): Response
    {
        $bot = $this->bot($request);
        $this->db->table('bot_accounts')->where('id', $bot['id'])->update(['is_closed' => 1]);
        return $this->ok(true);
    }

    // ------------------------------------------------------------------
    // Name / description / short description (per language_code)
    // ------------------------------------------------------------------

    public function getMyName(Request $request): Response
    {
        $bot = $this->bot($request);
        $lang = (string) $this->strParam($request, 'language_code', '');
        $user = $this->botUser($request);
        $fallback = (string) ($user['first_name'] ?? '') ?: 'Bot';
        return $this->ok(['name' => $this->resolveLocalized($bot, 'name', $lang, $fallback)]);
    }

    public function setMyName(Request $request): Response
    {
        return $this->setLocalized($request, 'name', 'name', 64);
    }

    public function getMyDescription(Request $request): Response
    {
        $bot = $this->bot($request);
        $lang = (string) $this->strParam($request, 'language_code', '');
        return $this->ok(['description' => $this->resolveLocalized($bot, 'description', $lang, '')]);
    }

    public function setMyDescription(Request $request): Response
    {
        return $this->setLocalized($request, 'description', 'description', 512);
    }

    public function getMyShortDescription(Request $request): Response
    {
        $bot = $this->bot($request);
        $lang = (string) $this->strParam($request, 'language_code', '');
        return $this->ok(['short_description' => $this->resolveLocalized($bot, 'short_description', $lang, '')]);
    }

    public function setMyShortDescription(Request $request): Response
    {
        return $this->setLocalized($request, 'short_description', 'short_description', 120);
    }

    // ------------------------------------------------------------------
    // Commands (scope + language_code)
    // ------------------------------------------------------------------

    public function getMyCommands(Request $request): Response
    {
        $botUserId = $this->botUserId($request);
        [$type, $chatId, $userId] = $this->normalizeScope($request);
        $lang = (string) $this->strParam($request, 'language_code', '');

        $rows = $this->fetchCommands($botUserId, $type, $chatId, $userId, $lang);
        if ($rows === [] && $lang !== '') {
            $rows = $this->fetchCommands($botUserId, $type, $chatId, $userId, '');
        }

        $commands = [];
        foreach ($rows as $row) {
            $command = [
                'command' => (string) $row['command'],
                'description' => (string) $row['description'],
            ];
            if (!empty($row['is_ephemeral'])) {
                $command['is_ephemeral'] = true;
            }
            $commands[] = $command;
        }

        return $this->ok($commands);
    }

    public function setMyCommands(Request $request): Response
    {
        $botUserId = $this->botUserId($request);
        $commands = $this->arrayParam($request, 'commands');
        if (count($commands) > 100) {
            throw TelegramApiException::badRequest('too many commands (max 100)');
        }
        [$type, $chatId, $userId] = $this->normalizeScope($request);
        $lang = (string) $this->strParam($request, 'language_code', '');

        $clean = [];
        foreach (array_values($commands) as $index => $cmd) {
            if (!is_array($cmd)) {
                throw TelegramApiException::badRequest("can't parse commands: object expected");
            }
            $command = (string) ($cmd['command'] ?? '');
            $description = (string) ($cmd['description'] ?? '');
            if (!preg_match('/^[a-z0-9_]{1,32}$/', $command)) {
                throw TelegramApiException::badRequest("can't parse command: {$command}");
            }
            if ($description === '' || mb_strlen($description) > 256) {
                throw TelegramApiException::badRequest('command description must be 1-256 characters');
            }
            $clean[] = [
                'command' => $command,
                'description' => $description,
                'is_ephemeral' => !empty($cmd['is_ephemeral']) ? 1 : 0,
                'sort' => $index,
            ];
        }

        $this->db->transaction(function () use ($botUserId, $type, $chatId, $userId, $lang, $clean): void {
            $this->scopeQuery($this->db->table('bot_commands'), $botUserId, $type, $chatId, $userId, $lang)->delete();
            foreach ($clean as $row) {
                $row['bot_id'] = $botUserId;
                $row['scope_type'] = $type;
                $row['scope_chat_id'] = $chatId;
                $row['scope_user_id'] = $userId;
                $row['language_code'] = $lang;
                $row['created_at'] = now();
                $this->db->table('bot_commands')->insert($row);
            }
        });

        return $this->ok(true);
    }

    public function deleteMyCommands(Request $request): Response
    {
        $botUserId = $this->botUserId($request);
        [$type, $chatId, $userId] = $this->normalizeScope($request);
        $lang = (string) $this->strParam($request, 'language_code', '');

        $this->scopeQuery($this->db->table('bot_commands'), $botUserId, $type, $chatId, $userId, $lang)->delete();

        return $this->ok(true);
    }

    // ------------------------------------------------------------------
    // Default administrator rights
    // ------------------------------------------------------------------

    public function getMyDefaultAdministratorRights(Request $request): Response
    {
        $bot = $this->bot($request);
        $column = $this->boolParam($request, 'for_channels', false)
            ? 'default_admin_rights_channels'
            : 'default_admin_rights';
        $stored = json_decode_array($bot[$column] ?? null, []);
        return $this->ok($this->normalizeRights(is_array($stored) ? $stored : []));
    }

    public function setMyDefaultAdministratorRights(Request $request): Response
    {
        $bot = $this->bot($request);
        $column = $this->boolParam($request, 'for_channels', false)
            ? 'default_admin_rights_channels'
            : 'default_admin_rights';

        $raw = $request->has('rights') ? $request->input('rights') : null;
        if ($raw === null || $raw === '' || $raw === []) {
            // "If not specified, the default administrator rights will be cleared."
            $value = null;
        } else {
            $rights = is_string($raw) ? json_decode($raw, true) : $raw;
            if (!is_array($rights)) {
                throw TelegramApiException::badRequest("can't parse rights: object expected");
            }
            $value = json_encode($this->normalizeRights($rights), JSON_UNESCAPED_UNICODE);
        }

        $this->db->table('bot_accounts')->where('id', $bot['id'])->update([$column => $value]);

        return $this->ok(true);
    }

    // ------------------------------------------------------------------
    // setMySettings (Bot API 10.5)
    // ------------------------------------------------------------------

    public function setMySettings(Request $request): Response
    {
        $bot = $this->bot($request);
        $updates = [];

        foreach (self::SETTINGS_BOOL_FIELDS as $field) {
            if ($request->has($field)) {
                $updates[$field] = $this->boolParam($request, $field) ? 1 : 0;
            }
        }

        if ($request->has('inline_query_placeholder')) {
            $placeholder = (string) $this->strParam($request, 'inline_query_placeholder', '');
            $updates['inline_query_placeholder'] = $placeholder === '' ? null : $placeholder;
        }

        if ($request->has('inline_feedback_share_denominator')) {
            $denominator = $this->intParam($request, 'inline_feedback_share_denominator');
            if (!in_array($denominator, [0, 1, 10, 100, 1000], true)) {
                throw TelegramApiException::badRequest('inline_feedback_share_denominator must be one of 0, 1, 10, 100, or 1000');
            }
            $updates['inline_feedback_share_denominator'] = $denominator;
        }

        if ($request->has('callback_query_mode')) {
            $mode = (string) $this->strParam($request, 'callback_query_mode', '');
            if (!in_array($mode, ['default', 'auto', 'inline'], true)) {
                throw TelegramApiException::badRequest('callback_query_mode must be one of "default", "auto", or "inline"');
            }
            $updates['callback_query_mode'] = $mode;
        }

        if ($updates !== []) {
            $this->db->table('bot_accounts')->where('id', $bot['id'])->update($updates);

            // Keep the bot's User row in sync for the overlapping User flags.
            $userUpdates = [];
            foreach (['can_join_groups', 'can_read_all_group_messages', 'supports_inline_queries', 'can_connect_to_business'] as $field) {
                if (array_key_exists($field, $updates)) {
                    $userUpdates[$field] = $updates[$field];
                }
            }
            if ($userUpdates !== []) {
                $this->db->table('users')->where('id', $bot['user_id'])->update($userUpdates);
            }
        }

        return $this->ok(true);
    }

    // ------------------------------------------------------------------
    // Internal helpers
    // ------------------------------------------------------------------

    /** @return array<string, array<string, string>> */
    private function localized(array $bot): array
    {
        $localized = json_decode_array($bot['localized'] ?? null, []);
        return is_array($localized) ? $localized : [];
    }

    /** Resolve a localized value: language override first, then the default column, then fallback. */
    private function resolveLocalized(array $bot, string $field, string $lang, string $fallback): string
    {
        $localized = $this->localized($bot);
        if ($lang !== '' && isset($localized[$field][$lang]) && $localized[$field][$lang] !== '') {
            return (string) $localized[$field][$lang];
        }
        $default = (string) ($bot[$field] ?? '');
        return $default !== '' ? $default : $fallback;
    }

    private function setLocalized(Request $request, string $field, string $param, int $maxLength): Response
    {
        $bot = $this->bot($request);
        $lang = (string) $this->strParam($request, 'language_code', '');
        $value = $this->strParam($request, $param);

        if ($value !== null && mb_strlen($value) > $maxLength) {
            throw TelegramApiException::badRequest("{$param} must be at most {$maxLength} characters");
        }

        if ($lang === '') {
            // Empty or omitted value clears the default value for the given language bucket.
            $this->db->table('bot_accounts')->where('id', $bot['id'])->update([$field => $value ?? '']);
            return $this->ok(true);
        }

        $localized = $this->localized($bot);
        if ($value === null || $value === '') {
            unset($localized[$field][$lang]);
        } else {
            $localized[$field][$lang] = $value;
        }
        $this->db->table('bot_accounts')->where('id', $bot['id'])->update([
            'localized' => json_encode($localized, JSON_UNESCAPED_UNICODE),
        ]);

        return $this->ok(true);
    }

    /**
     * Parse the BotCommandScope parameter.
     *
     * @return array{0: string, 1: ?int, 2: ?int} [scope_type, scope_chat_id, scope_user_id]
     */
    private function normalizeScope(Request $request): array
    {
        $scope = $request->has('scope') ? $this->jsonParam($request, 'scope') : null;
        if ($scope === null) {
            return ['default', null, null];
        }
        if (!is_array($scope)) {
            throw TelegramApiException::badRequest("can't parse scope: object expected");
        }
        $type = (string) ($scope['type'] ?? '');
        if (!in_array($type, self::SCOPE_TYPES, true)) {
            throw TelegramApiException::badRequest("can't parse scope: unknown type");
        }

        $chatId = null;
        $userId = null;
        if (in_array($type, ['chat', 'chat_administrators', 'chat_member'], true)) {
            if (!isset($scope['chat_id']) || $scope['chat_id'] === '') {
                throw TelegramApiException::badRequest("can't parse scope: chat_id is missing");
            }
            $chatId = $this->access->resolveChatId(is_int($scope['chat_id']) ? $scope['chat_id'] : (string) $scope['chat_id']);
            if (!$this->access->findChat($chatId)) {
                throw TelegramApiException::badRequest('chat not found');
            }
        }
        if ($type === 'chat_member') {
            if (!isset($scope['user_id']) || $scope['user_id'] === '') {
                throw TelegramApiException::badRequest("can't parse scope: user_id is missing");
            }
            $userId = (int) $scope['user_id'];
        }

        return [$type, $chatId, $userId];
    }

    private function scopeQuery($query, int $botUserId, string $type, ?int $chatId, ?int $userId, string $lang)
    {
        $query = $query->where('bot_id', $botUserId)
            ->where('scope_type', $type)
            ->where('language_code', $lang);
        $query = $chatId === null ? $query->whereNull('scope_chat_id') : $query->where('scope_chat_id', $chatId);
        $query = $userId === null ? $query->whereNull('scope_user_id') : $query->where('scope_user_id', $userId);
        return $query;
    }

    /** @return array<int, array<string, mixed>> */
    private function fetchCommands(int $botUserId, string $type, ?int $chatId, ?int $userId, string $lang): array
    {
        return $this->scopeQuery($this->db->table('bot_commands'), $botUserId, $type, $chatId, $userId, $lang)
            ->orderBy('sort', 'ASC')
            ->orderBy('id', 'ASC')
            ->get();
    }

    /**
     * Normalize a ChatAdministratorRights object: all required flags are always present.
     *
     * @param array<string, mixed> $rights
     * @return array<string, bool>
     */
    private function normalizeRights(array $rights): array
    {
        $out = [];
        foreach (self::RIGHTS_REQUIRED as $flag) {
            $out[$flag] = !empty($rights[$flag]);
        }
        foreach (self::RIGHTS_OPTIONAL as $flag) {
            if (!empty($rights[$flag])) {
                $out[$flag] = true;
            }
        }
        return $out;
    }
}
