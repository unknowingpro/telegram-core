<?php
declare(strict_types=1);

namespace App\Services\BotApi;

use App\Core\Database;
use App\Core\Request;
use App\Core\TelegramApiException;

/**
 * Builds exact Telegram Bot API objects (User, Chat, ChatFullInfo, ChatMember,
 * Message, MessageId, Update, File, Poll, ...) from database rows.
 */
class TelegramSerializer
{
    private Database $db;
    private array $userCache = [];
    private array $chatCache = [];

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    public function clearCache(): void
    {
        $this->userCache = [];
        $this->chatCache = [];
    }

    public function findUser(int $userId): ?array
    {
        if (array_key_exists($userId, $this->userCache)) {
            return $this->userCache[$userId];
        }
        return $this->userCache[$userId] = $this->db->table('users')->where('id', $userId)->first();
    }

    public function findChat(int $chatId): ?array
    {
        if (array_key_exists($chatId, $this->chatCache)) {
            return $this->chatCache[$chatId];
        }
        return $this->chatCache[$chatId] = $this->db->table('chats')->where('id', $chatId)->first();
    }

    /**
     * User object (id, is_bot, first_name required; last_name, username, language_code,
     * is_premium, added_to_attachment_menu optional).
     */
    public function user(array|int|null $user): ?array
    {
        if ($user === null) {
            return null;
        }
        if (is_int($user) || is_string($user)) {
            $user = $this->findUser((int) $user);
            if (!$user) {
                return null;
            }
        }
        $out = [
            'id' => (int) $user['id'],
            'is_bot' => (bool) ($user['is_bot'] ?? false),
            'first_name' => (string) ($user['first_name'] ?? ''),
        ];
        if (isset($user['last_name']) && $user['last_name'] !== '') {
            $out['last_name'] = (string) $user['last_name'];
        }
        if (isset($user['username']) && $user['username'] !== '') {
            $out['username'] = (string) $user['username'];
        }
        if (isset($user['language_code']) && $user['language_code'] !== '') {
            $out['language_code'] = (string) $user['language_code'];
        }
        if (!empty($user['is_premium'])) {
            $out['is_premium'] = true;
        }
        if (!empty($user['added_to_attachment_menu'])) {
            $out['added_to_attachment_menu'] = true;
        }
        return $out;
    }

    /**
     * BotFullInfo as returned by getMe (15 required fields + optional username fields).
     */
    public function botFullInfo(array $bot, array $user): array
    {
        $out = [
            'id' => (int) $user['id'],
            'is_bot' => true,
            'first_name' => (string) ($user['first_name'] ?? $bot['name'] ?? 'Bot'),
            'can_join_groups' => (bool) ($bot['can_join_groups'] ?? true),
            'can_read_all_group_messages' => (bool) ($bot['can_read_all_group_messages'] ?? false),
            'supports_guest_queries' => (bool) ($bot['supports_guest_queries'] ?? false),
            'supports_inline_queries' => (bool) ($bot['supports_inline_queries'] ?? false),
            'needs_inline_query_location' => (bool) ($bot['needs_inline_query_location'] ?? false),
            'can_connect_to_business' => (bool) ($bot['can_connect_to_business'] ?? false),
            'has_main_web_app' => (bool) ($bot['has_main_web_app'] ?? false),
            'has_topics_enabled' => (bool) ($bot['has_topics_enabled'] ?? false),
            'allows_users_to_create_topics' => (bool) ($bot['allows_users_to_create_topics'] ?? true),
            'has_topic_sidebar' => (bool) ($bot['has_topic_sidebar'] ?? true),
            'can_manage_bots' => (bool) ($bot['can_manage_bots'] ?? false),
            'supports_join_request_queries' => (bool) ($bot['supports_join_request_queries'] ?? false),
        ];
        if (!empty($user['username'])) {
            $out['username'] = (string) $user['username'];
        }
        if (!empty($bot['username']) && empty($out['username'])) {
            $out['username'] = (string) $bot['username'];
        }
        if (!empty($bot['inline_query_placeholder'])) {
            $out['inline_query_placeholder'] = (string) $bot['inline_query_placeholder'];
        }
        $out['active_usernames'] = array_values(array_filter([$out['username'] ?? null]));
        return $out;
    }

    /** Short Chat object. */
    public function chat(array|int $chat): ?array
    {
        if (is_int($chat) || is_string($chat)) {
            $chat = $this->findChat((int) $chat);
            if (!$chat) {
                return null;
            }
        }
        $out = [
            'id' => (int) $chat['id'],
            'type' => (string) $chat['type'],
        ];
        if (!empty($chat['title'])) {
            $out['title'] = (string) $chat['title'];
        }
        if (!empty($chat['username'])) {
            $out['username'] = (string) $chat['username'];
        }
        if (!empty($chat['first_name'])) {
            $out['first_name'] = (string) $chat['first_name'];
        }
        if (!empty($chat['last_name'])) {
            $out['last_name'] = (string) $chat['last_name'];
        }
        if (($chat['type'] ?? '') === 'private' && empty($out['first_name'])) {
            $peer = $this->findUser((int) $chat['id']);
            if ($peer) {
                $out['first_name'] = (string) ($peer['first_name'] ?? '');
                if (!empty($peer['last_name'])) {
                    $out['last_name'] = (string) $peer['last_name'];
                }
                if (!empty($peer['username']) && empty($out['username'])) {
                    $out['username'] = (string) $peer['username'];
                }
            }
        }
        if (!empty($chat['is_forum'])) {
            $out['is_forum'] = true;
        }
        if (!empty($chat['is_direct_messages'])) {
            $out['is_direct_messages'] = true;
        }
        return $out;
    }

    /** ChatFullInfo as returned by getChat (adds the required fields + stored extras). */
    public function chatFullInfo(array $chat): array
    {
        $out = $this->chat($chat) ?? [];
        $out['accent_color_id'] = (int) ($chat['accent_color_id'] ?? 0);
        $out['max_reaction_count'] = (int) ($chat['max_reaction_count'] ?? 11);

        $giftTypes = json_decode_array($chat['accepted_gift_types'] ?? null, []);
        $out['accepted_gift_types'] = array_merge(ChatAccessService::defaultAcceptedGiftTypes(), is_array($giftTypes) ? $giftTypes : []);

        if (!empty($chat['description'])) {
            $out['description'] = (string) $chat['description'];
        }
        if (!empty($chat['invite_link'])) {
            $out['invite_link'] = (string) $chat['invite_link'];
        }
        if (!empty($chat['sticker_set_name'])) {
            $out['sticker_set_name'] = (string) $chat['sticker_set_name'];
        }
        if (!empty($chat['photo_file_id']) || !empty($chat['photo'])) {
            $photo = json_decode_array($chat['photo'] ?? null, []);
            if (!$photo && !empty($chat['photo_file_id'])) {
                $media = $this->db->table('media')->where('file_id', $chat['photo_file_id'])->first();
                if ($media) {
                    $photo = [
                        'small_file_id' => $media['file_id'],
                        'small_file_unique_id' => $media['file_unique_id'],
                        'big_file_id' => $media['file_id'],
                        'big_file_unique_id' => $media['file_unique_id'],
                    ];
                }
            }
            if ($photo) {
                $out['photo'] = $photo;
            }
        }

        // Permissions: explicit chat permissions or defaults.
        $perms = json_decode_array($chat['permissions'] ?? null, []);
        if (!$perms) {
            $row = $this->db->table('chat_permissions')->where('chat_id', $chat['id'])->first();
            if ($row) {
                $perms = [];
                foreach (array_keys(ChatAccessService::defaultPermissions()) as $flag) {
                    $perms[$flag] = (bool) ($row[$flag] ?? true);
                }
            }
        }
        if ($perms) {
            $out['permissions'] = array_merge(ChatAccessService::defaultPermissions(), $perms);
        }

        $extra = json_decode_array($chat['extra'] ?? null, []);
        foreach ($extra as $key => $value) {
            if ($value !== null && !array_key_exists($key, $out)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /** ChatMember object (owner / administrator / member / restricted / left / banned). */
    public function chatMember(array $member, ?array $userRow = null): array
    {
        $userRow ??= $this->findUser((int) $member['user_id']);
        $user = $this->user($userRow) ?? ['id' => (int) $member['user_id'], 'is_bot' => false, 'first_name' => 'Unknown'];
        $status = (string) $member['status'];
        $rights = json_decode_array($member['permissions'] ?? null, []);

        switch ($status) {
            case 'creator':
                $out = [
                    'status' => 'creator',
                    'user' => $user,
                    'is_anonymous' => (bool) ($member['is_anonymous'] ?? false),
                ];
                if (!empty($member['custom_title'])) {
                    $out['custom_title'] = (string) $member['custom_title'];
                }
                return $out;

            case 'administrator':
                $required = [
                    'can_manage_chat', 'can_delete_messages', 'can_manage_video_chats',
                    'can_restrict_members', 'can_promote_members', 'can_change_info',
                    'can_invite_users', 'can_post_stories', 'can_edit_stories',
                    'can_delete_stories', 'can_send_welcome_messages',
                ];
                $out = [
                    'status' => 'administrator',
                    'user' => $user,
                    'can_be_edited' => false,
                    'is_anonymous' => (bool) ($member['is_anonymous'] ?? false),
                ];
                $defaults = ChatAccessService::defaultAdminRights();
                foreach ($required as $flag) {
                    $out[$flag] = (bool) ($rights[$flag] ?? $defaults[$flag] ?? false);
                }
                foreach (['can_post_messages', 'can_edit_messages', 'can_pin_messages', 'can_manage_topics', 'can_manage_direct_messages', 'can_manage_tags'] as $flag) {
                    if (!empty($rights[$flag])) {
                        $out[$flag] = true;
                    }
                }
                if (!empty($member['custom_title'])) {
                    $out['custom_title'] = (string) $member['custom_title'];
                }
                return $out;

            case 'restricted':
                $flags = [
                    'can_send_messages', 'can_send_audios', 'can_send_documents', 'can_send_photos',
                    'can_send_videos', 'can_send_video_notes', 'can_send_voice_notes', 'can_send_polls',
                    'can_send_other_messages', 'can_add_web_page_previews', 'can_react_to_messages',
                    'can_edit_tag', 'can_change_info', 'can_invite_users', 'can_pin_messages', 'can_manage_topics',
                ];
                $out = [
                    'status' => 'restricted',
                    'user' => $user,
                    'is_member' => (bool) ($member['is_member'] ?? true),
                ];
                foreach ($flags as $flag) {
                    $out[$flag] = (bool) ($rights[$flag] ?? true);
                }
                $out['until_date'] = (int) ($member['until_date'] ?? 0);
                if (!empty($member['tag'])) {
                    $out['tag'] = (string) $member['tag'];
                }
                return $out;

            case 'kicked':
                return [
                    'status' => 'kicked',
                    'user' => $user,
                    'until_date' => (int) ($member['until_date'] ?? 0),
                ];

            case 'left':
                return ['status' => 'left', 'user' => $user];

            default:
                $out = ['status' => 'member', 'user' => $user];
                if (!empty($member['tag'])) {
                    $out['tag'] = (string) $member['tag'];
                }
                if (!empty($member['until_date'])) {
                    $out['until_date'] = (int) $member['until_date'];
                }
                return $out;
        }
    }

    /**
     * Full Message object built from a messages row.
     */
    public function message(array $row, int $depth = 0): array
    {
        $chat = $this->findChat((int) $row['chat_id']);
        $out = [
            'message_id' => (int) $row['message_id'],
            'date' => (int) ($row['date'] ?: strtotime((string) ($row['created_at'] ?? 'now'))),
            'chat' => $chat ? $this->chat($chat) : ['id' => (int) $row['chat_id'], 'type' => 'private'],
        ];

        if (!empty($row['message_thread_id'])) {
            $out['message_thread_id'] = (int) $row['message_thread_id'];
            $out['is_topic_message'] = true;
        }
        if (!empty($row['sender_chat_id'])) {
            $senderChat = $this->findChat((int) $row['sender_chat_id']);
            if ($senderChat) {
                $out['sender_chat'] = $this->chat($senderChat);
            }
        } elseif (!empty($row['sender_id'])) {
            $from = $this->user((int) $row['sender_id']);
            if ($from) {
                $out['from'] = $from;
            }
        }
        if (isset($row['sender_boost_count']) && $row['sender_boost_count'] !== null) {
            $out['sender_boost_count'] = (int) $row['sender_boost_count'];
        }
        if (!empty($row['sender_business_bot_id'])) {
            $sbb = $this->user((int) $row['sender_business_bot_id']);
            if ($sbb) {
                $out['sender_business_bot'] = $sbb;
            }
        }
        if (!empty($row['sender_tag'])) {
            $out['sender_tag'] = (string) $row['sender_tag'];
        }
        if (!empty($row['business_connection_id'])) {
            $out['business_connection_id'] = (string) $row['business_connection_id'];
        }
        if (!empty($row['forward_origin'])) {
            $fo = json_decode_array($row['forward_origin'], []);
            if ($fo) {
                $out['forward_origin'] = $fo;
            }
        }
        if (!empty($row['is_automatic_forward'])) {
            $out['is_automatic_forward'] = true;
        }
        if (!empty($row['reply_to_message_id']) && $depth < 1) {
            $reply = $this->db->table('messages')
                ->where('chat_id', $row['chat_id'])
                ->where('message_id', $row['reply_to_message_id'])
                ->whereNull('deleted_at')
                ->first();
            if ($reply) {
                $out['reply_to_message'] = $this->message($reply, $depth + 1);
            }
        }
        if (!empty($row['external_reply'])) {
            $out['external_reply'] = json_decode_array($row['external_reply'], []);
        }
        if (!empty($row['quote'])) {
            $out['quote'] = json_decode_array($row['quote'], []);
        }
        if (!empty($row['reply_to_story'])) {
            $out['reply_to_story'] = json_decode_array($row['reply_to_story'], []);
        }
        if (!empty($row['via_bot_id'])) {
            $via = $this->user((int) $row['via_bot_id']);
            if ($via) {
                $out['via_bot'] = $via;
            }
        }
        if (!empty($row['edit_date'])) {
            $out['edit_date'] = (int) $row['edit_date'];
        }
        if (!empty($row['has_protected_content'])) {
            $out['has_protected_content'] = true;
        }
        if (!empty($row['is_paid_post'])) {
            $out['is_paid_post'] = true;
        }
        if (!empty($row['media_group_id'])) {
            $out['media_group_id'] = (string) $row['media_group_id'];
        }
        if (!empty($row['author_signature'])) {
            $out['author_signature'] = (string) $row['author_signature'];
        }
        if (isset($row['paid_star_count']) && $row['paid_star_count'] !== null) {
            $out['paid_star_count'] = (int) $row['paid_star_count'];
        }
        if (isset($row['ephemeral_message_id']) && $row['ephemeral_message_id'] !== null) {
            $out['ephemeral_message_id'] = (int) $row['ephemeral_message_id'];
        }
        if (!empty($row['effect_id'])) {
            $out['effect_id'] = (string) $row['effect_id'];
        }

        if (isset($row['text']) && $row['text'] !== null && $row['text'] !== '') {
            $out['text'] = (string) $row['text'];
        }
        $entities = json_decode_array($row['entities'] ?? null, []);
        if ($entities) {
            $out['entities'] = $entities;
        }
        $lpo = json_decode_array($row['link_preview_options'] ?? null, []);
        if ($lpo) {
            $out['link_preview_options'] = $lpo;
        }

        $contentType = (string) ($row['content_type'] ?? 'text');
        if ($contentType !== 'text' && $contentType !== '') {
            $content = json_decode_array($row['content_data'] ?? null, []);
            if ($content !== []) {
                if ($contentType === 'live_photo' || $contentType === 'photo') {
                    $out[$contentType] = $content;
                } else {
                    $out[$contentType] = $content;
                }
            }
        }

        if (isset($row['caption']) && $row['caption'] !== null && $row['caption'] !== '') {
            $out['caption'] = (string) $row['caption'];
        }
        $captionEntities = json_decode_array($row['caption_entities'] ?? null, []);
        if ($captionEntities) {
            $out['caption_entities'] = $captionEntities;
        }
        if (!empty($row['show_caption_above_media'])) {
            $out['show_caption_above_media'] = true;
        }
        if (!empty($row['has_media_spoiler'])) {
            $out['has_media_spoiler'] = true;
        }

        $replyMarkup = json_decode_array($row['reply_markup'] ?? null, []);
        if ($replyMarkup) {
            $out['reply_markup'] = $replyMarkup;
        }

        $extra = json_decode_array($row['extra'] ?? null, []);
        foreach ($extra as $key => $value) {
            if ($value !== null && !array_key_exists($key, $out)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    public function messageId(array $row): array
    {
        return ['message_id' => (int) $row['message_id']];
    }

    public function update(array $row): array
    {
        $payload = is_array($row['payload']) ? $row['payload'] : (json_decode((string) $row['payload'], true) ?? []);
        return [
            'update_id' => (int) $row['id'],
            $row['update_type'] => $payload,
        ];
    }

    /** File object (getFile). */
    public function file(array $media, bool $includePath = true): array
    {
        $out = [
            'file_id' => (string) $media['file_id'],
            'file_unique_id' => (string) $media['file_unique_id'],
        ];
        if (isset($media['file_size']) && $media['file_size'] !== null) {
            $out['file_size'] = (int) $media['file_size'];
        }
        if ($includePath && !empty($media['file_path'])) {
            $out['file_path'] = (string) $media['file_path'];
        }
        return $out;
    }

    public function photoSize(array $media): array
    {
        $out = [
            'file_id' => (string) $media['file_id'],
            'file_unique_id' => (string) $media['file_unique_id'],
            'width' => (int) ($media['width'] ?? 0),
            'height' => (int) ($media['height'] ?? 0),
        ];
        if (isset($media['file_size']) && $media['file_size'] !== null) {
            $out['file_size'] = (int) $media['file_size'];
        }
        return $out;
    }

    public function poll(array $row): array
    {
        $options = json_decode_array($row['options'] ?? null, []);
        $out = [
            'id' => (string) $row['id'],
            'question' => (string) $row['question'],
            'options' => $options,
            'total_voter_count' => (int) ($row['total_voter_count'] ?? 0),
            'is_closed' => (bool) ($row['is_closed'] ?? false),
            'is_anonymous' => (bool) ($row['is_anonymous'] ?? true),
            'type' => (string) ($row['type'] ?? 'regular'),
            'allows_multiple_answers' => (bool) ($row['allows_multiple_answers'] ?? false),
            'allows_revoting' => (bool) ($row['allows_revoting'] ?? true),
            'members_only' => (bool) ($row['members_only'] ?? false),
        ];
        $questionEntities = json_decode_array($row['question_entities'] ?? null, []);
        if ($questionEntities) {
            $out['question_entities'] = $questionEntities;
        }
        if (!empty($row['country_codes'])) {
            $out['country_codes'] = json_decode_array($row['country_codes'], []);
        }
        if (isset($row['correct_option_id']) && $row['correct_option_id'] !== null) {
            $out['correct_option_id'] = (int) $row['correct_option_id'];
            $out['correct_option_ids'] = [(int) $row['correct_option_id']];
        } elseif (!empty($row['correct_option_ids'])) {
            $out['correct_option_ids'] = json_decode_array($row['correct_option_ids'], []);
        }
        if (!empty($row['explanation'])) {
            $out['explanation'] = (string) $row['explanation'];
        }
        $explanationEntities = json_decode_array($row['explanation_entities'] ?? null, []);
        if ($explanationEntities) {
            $out['explanation_entities'] = $explanationEntities;
        }
        if (!empty($row['explanation_media'])) {
            $out['explanation_media'] = json_decode_array($row['explanation_media'], []);
        }
        if (!empty($row['description'])) {
            $out['description'] = (string) $row['description'];
        }
        if (isset($row['open_period']) && $row['open_period'] !== null) {
            $out['open_period'] = (int) $row['open_period'];
        }
        if (isset($row['close_date']) && $row['close_date'] !== null) {
            $out['close_date'] = (int) $row['close_date'];
        }
        return $out;
    }

    /** ChatInviteLink object. */
    public function chatInviteLink(array $row, ?array $creator = null): array
    {
        $creator ??= $this->findUser((int) $row['creator_id']);
        $out = [
            'invite_link' => (string) $row['invite_link'],
            'creator' => $this->user($creator) ?? ['id' => (int) $row['creator_id'], 'is_bot' => false, 'first_name' => 'Unknown'],
            'creates_join_request' => (bool) ($row['creates_join_request'] ?? false),
            'is_primary' => (bool) ($row['is_primary'] ?? false),
            'is_revoked' => (bool) ($row['is_revoked'] ?? false),
        ];
        if (!empty($row['name'])) {
            $out['name'] = (string) $row['name'];
        }
        if (isset($row['expire_date']) && $row['expire_date'] !== null) {
            $out['expire_date'] = (int) $row['expire_date'];
        }
        if (isset($row['member_limit']) && $row['member_limit'] !== null) {
            $out['member_limit'] = (int) $row['member_limit'];
        }
        if (isset($row['pending_join_request_count']) && (int) $row['pending_join_request_count'] > 0) {
            $out['pending_join_request_count'] = (int) $row['pending_join_request_count'];
        }
        if (isset($row['subscription_period']) && $row['subscription_period'] !== null) {
            $out['subscription_period'] = (int) $row['subscription_period'];
        }
        if (isset($row['subscription_price']) && $row['subscription_price'] !== null) {
            $out['subscription_price'] = (int) $row['subscription_price'];
        }
        return $out;
    }

    /** Sticker object from a stickers row. */
    public function sticker(array $row): array
    {
        $media = null;
        if (!empty($row['file_id'])) {
            $media = $this->db->table('media')->where('file_id', $row['file_id'])->first();
        }
        $out = [
            'file_id' => (string) $row['file_id'],
            'file_unique_id' => (string) $row['file_unique_id'],
            'type' => (string) ($row['type'] ?? 'regular'),
            'width' => (int) ($row['width'] ?? 512),
            'height' => (int) ($row['height'] ?? 512),
            'is_animated' => (bool) ($row['is_animated'] ?? false),
            'is_video' => (bool) ($row['is_video'] ?? false),
        ];
        if (!empty($row['emoji'])) {
            $out['emoji'] = (string) $row['emoji'];
        }
        $emojiList = json_decode_array($row['emoji_list'] ?? null, []);
        if ($emojiList) {
            $out['emoji_list'] = $emojiList;
        }
        if (!empty($row['set_name'] ?? null)) {
            $out['set_name'] = (string) $row['set_name'];
        }
        $keywords = json_decode_array($row['keywords'] ?? null, []);
        if ($keywords) {
            $out['keywords'] = $keywords;
        }
        $mask = json_decode_array($row['mask_position'] ?? null, []);
        if ($mask) {
            $out['mask_position'] = $mask;
        }
        if (isset($row['file_size']) && $row['file_size'] !== null) {
            $out['file_size'] = (int) $row['file_size'];
        }
        if ($media) {
            $out['file_size'] = (int) ($row['file_size'] ?? $media['file_size'] ?? 0);
            if (!empty($media['thumbnail'])) {
                $out['thumbnail'] = json_decode_array($media['thumbnail'], []);
            } elseif (!empty($row['thumbnail'])) {
                $out['thumbnail'] = json_decode_array($row['thumbnail'], []);
            }
        }
        if (!empty($row['custom_emoji_id'])) {
            $out['custom_emoji_id'] = (string) $row['custom_emoji_id'];
        }
        if (!empty($row['needs_repainting'])) {
            $out['needs_repainting'] = true;
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Gifts (Stars / business gifts)
    // ------------------------------------------------------------------

    /** Normalize a Gift object from a `gifts` row. */
    public function gift(array $row): array
    {
        $giftId = (string) ($row['gift_id'] ?? ($row['id'] ?? 'gift'));
        $sticker = json_decode_array($row['sticker'] ?? null, []);
        if (!$sticker) {
            $sticker = [
                'file_id' => 'gift_sticker_' . $giftId,
                'file_unique_id' => 'gs_' . substr(md5($giftId), 0, 16),
            ];
        }
        $out = [
            'id' => $giftId,
            'sticker' => $this->giftSticker($sticker),
            'star_count' => (int) ($row['star_count'] ?? 0),
        ];
        foreach (['upgrade_star_count' => 'int', 'total_count' => 'int', 'remaining_count' => 'int', 'personal_total_count' => 'int', 'personal_remaining_count' => 'int', 'unique_gift_variant_count' => 'int', 'published_date' => 'int'] as $field => $type) {
            if (isset($row[$field]) && $row[$field] !== null) {
                $out[$field] = (int) $row[$field];
            }
        }
        if (!empty($row['is_premium'])) {
            $out['is_premium'] = true;
        }
        if (!empty($row['has_colors'])) {
            $out['has_colors'] = true;
        }
        $background = json_decode_array($row['background'] ?? null, []);
        if ($background) {
            $out['background'] = $background;
        }
        return $out;
    }

    /** Normalize a UniqueGift object from a `unique_gifts` row. */
    public function uniqueGift(array $row): array
    {
        $model = json_decode_array($row['model'] ?? null, []);
        $symbol = json_decode_array($row['symbol'] ?? null, []);
        $backdrop = json_decode_array($row['backdrop'] ?? null, []);

        $modelOut = [
            'name' => (string) ($model['name'] ?? 'Model'),
            'sticker' => $this->giftSticker(is_array($model['sticker'] ?? null) ? $model['sticker'] : []),
            'rarity_per_mille' => (int) ($model['rarity_per_mille'] ?? 0),
            'rarity' => (string) ($model['rarity'] ?? 'Common'),
        ];
        $symbolOut = [
            'name' => (string) ($symbol['name'] ?? 'Symbol'),
            'sticker' => $this->giftSticker(is_array($symbol['sticker'] ?? null) ? $symbol['sticker'] : []),
            'rarity_per_mille' => (int) ($symbol['rarity_per_mille'] ?? 0),
        ];
        $colors = is_array($backdrop['colors'] ?? null) ? $backdrop['colors'] : [];
        $backdropOut = [
            'name' => (string) ($backdrop['name'] ?? 'Backdrop'),
            'colors' => [
                'center_color' => (int) ($colors['center_color'] ?? 0),
                'edge_color' => (int) ($colors['edge_color'] ?? 0),
                'symbol_color' => (int) ($colors['symbol_color'] ?? 0),
                'text_color' => (int) ($colors['text_color'] ?? 0),
            ],
            'rarity_per_mille' => (int) ($backdrop['rarity_per_mille'] ?? 0),
        ];

        $out = [
            'gift_id' => (string) ($row['gift_id'] ?? ''),
            'base_name' => (string) ($row['base_name'] ?? 'Gift'),
            'name' => (string) ($row['name'] ?? 'Gift #1'),
            'number' => (int) ($row['number'] ?? 1),
            'model' => $modelOut,
            'symbol' => $symbolOut,
            'backdrop' => $backdropOut,
        ];
        if (!empty($row['is_premium'])) {
            $out['is_premium'] = true;
        }
        if (!empty($row['is_burned'])) {
            $out['is_burned'] = true;
        }
        if (!empty($row['is_from_blockchain'])) {
            $out['is_from_blockchain'] = true;
        }
        $giftColors = json_decode_array($row['colors'] ?? null, []);
        if ($giftColors && isset($giftColors['light_theme_main_color'])) {
            $out['colors'] = $giftColors;
        }
        if (!empty($row['publisher_chat_id'])) {
            $chat = $this->chat((int) $row['publisher_chat_id']);
            if ($chat) {
                $out['publisher_chat'] = $chat;
            }
        }
        return $out;
    }

    /** Minimal valid Sticker object (sticker, model/symbol stickers in gifts). */
    public function giftSticker(array $sticker): array
    {
        $out = [
            'file_id' => (string) ($sticker['file_id'] ?? ''),
            'file_unique_id' => (string) ($sticker['file_unique_id'] ?? ''),
            'type' => (string) ($sticker['type'] ?? 'regular'),
            'width' => (int) ($sticker['width'] ?? 512),
            'height' => (int) ($sticker['height'] ?? 512),
            'is_animated' => (bool) ($sticker['is_animated'] ?? false),
            'is_video' => (bool) ($sticker['is_video'] ?? false),
        ];
        foreach (['emoji', 'set_name', 'custom_emoji_id'] as $field) {
            if (!empty($sticker[$field])) {
                $out[$field] = (string) $sticker[$field];
            }
        }
        if (!empty($sticker['emoji_list'])) {
            $out['emoji_list'] = is_array($sticker['emoji_list']) ? $sticker['emoji_list'] : json_decode_array($sticker['emoji_list'], []);
        }
        if (!empty($sticker['keywords'])) {
            $out['keywords'] = is_array($sticker['keywords']) ? $sticker['keywords'] : json_decode_array($sticker['keywords'], []);
        }
        if (!empty($sticker['mask_position'])) {
            $out['mask_position'] = is_array($sticker['mask_position']) ? $sticker['mask_position'] : json_decode_array($sticker['mask_position'], []);
        }
        if (isset($sticker['file_size']) && $sticker['file_size'] !== null) {
            $out['file_size'] = (int) $sticker['file_size'];
        }
        if (!empty($sticker['thumbnail']) && is_array($sticker['thumbnail'])) {
            $out['thumbnail'] = $sticker['thumbnail'];
        }
        return $out;
    }

    /** Serialize one user_gifts row into OwnedGiftRegular / OwnedGiftUnique. */
    public function ownedGift(array $row, ?array $meta = null): array
    {
        $giftId = (string) ($row['gift_id'] ?? '');
        if ($meta === null && $giftId !== '') {
            $meta = $this->db->table('gifts')->where('gift_id', $giftId)->first();
        }
        $isUnique = ($row['gift_type'] ?? 'regular') === 'unique' || !empty($row['unique_gift']);
        $sendDate = (int) (strtotime((string) ($row['created_at'] ?? '')) ?: time());

        if ($isUnique) {
            $unique = json_decode_array($row['unique_gift'] ?? null, []);
            if (!$unique) {
                $catalog = $this->db->table('unique_gifts')->where('gift_id', $giftId)->first();
                if ($catalog) {
                    $unique = $this->uniqueGift($catalog);
                }
            }
            if (!$unique) {
                $unique = $this->uniqueGift([
                    'gift_id' => $giftId ?: 'gift',
                    'base_name' => 'Gift',
                    'name' => 'Gift #1',
                    'number' => 1,
                ]);
            }
            $out = ['type' => 'unique', 'gift' => $unique, 'send_date' => $sendDate];
        } else {
            $gift = $meta !== null
                ? $this->gift($meta)
                : $this->gift([
                    'gift_id' => $giftId ?: 'gift',
                    'sticker' => json_decode_array($row['sticker'] ?? null, []),
                    'star_count' => (int) ($row['star_count'] ?? 0),
                ]);
            $out = ['type' => 'regular', 'gift' => $gift, 'send_date' => $sendDate];
        }

        if (!empty($row['owned_gift_id'])) {
            $out['owned_gift_id'] = (string) $row['owned_gift_id'];
        }
        if (!empty($row['sender_user_id'])) {
            $sender = $this->findUser((int) $row['sender_user_id']);
            if ($sender) {
                $out['sender_user'] = $this->user($sender);
            }
        }
        if (isset($row['text']) && $row['text'] !== null && $row['text'] !== '') {
            $out['text'] = (string) $row['text'];
        }
        $entities = json_decode_array($row['text_entities'] ?? null, []);
        if ($entities) {
            $out['entities'] = $entities;
        }
        if ((int) ($row['is_private'] ?? 0) === 1) {
            $out['is_private'] = true;
        }
        if ((int) ($row['is_saved'] ?? 0) === 1) {
            $out['is_saved'] = true;
        }
        if ($isUnique) {
            if ((int) ($row['is_transferred'] ?? 0) === 0) {
                $out['can_be_transferred'] = true;
            }
        } else {
            if ((int) ($row['is_upgradeable'] ?? 0) === 1) {
                $out['can_be_upgraded'] = true;
            }
            if (!empty($row['unique_gift_number'])) {
                $out['unique_gift_number'] = (int) $row['unique_gift_number'];
            }
        }

        return $out;
    }

    /**
     * Build OwnedGifts {total_count, gifts, next_offset?} applying all spec filters.
     *
     * @param array<int, array<string, mixed>> $rows user_gifts rows
     * @return array<string, mixed>
     */
    public function ownedGifts(Request $request, array $rows): array
    {
        $flag = static function (Request $r, string $key): bool {
            $value = $r->input($key, false);
            if (is_bool($value)) {
                return $value;
            }
            if (is_string($value)) {
                return filter_var($value, FILTER_VALIDATE_BOOLEAN);
            }
            return (bool) $value;
        };

        $excludeUnsaved = $flag($request, 'exclude_unsaved');
        $excludeSaved = $flag($request, 'exclude_saved');
        $excludeUnlimited = $flag($request, 'exclude_unlimited');
        $excludeLimitedUpgradable = $flag($request, 'exclude_limited_upgradable');
        $excludeLimitedNonUpgradable = $flag($request, 'exclude_limited_non_upgradable');
        $excludeUnique = $flag($request, 'exclude_unique');
        $excludeFromBlockchain = $flag($request, 'exclude_from_blockchain');
        $sortByPrice = $flag($request, 'sort_by_price');

        $metaCache = [];
        $filtered = [];
        foreach ($rows as $row) {
            if ((int) ($row['is_converted'] ?? 0) === 1) {
                continue;
            }
            $giftId = (string) ($row['gift_id'] ?? '');
            if (!array_key_exists($giftId, $metaCache)) {
                $metaCache[$giftId] = $this->db->table('gifts')->where('gift_id', $giftId)->first();
            }
            $meta = $metaCache[$giftId];
            $isUnique = ($row['gift_type'] ?? 'regular') === 'unique' || !empty($row['unique_gift']);

            if ($excludeUnique && $isUnique) {
                continue;
            }
            $isSaved = (int) ($row['is_saved'] ?? 0) === 1;
            if ($excludeUnsaved && !$isSaved) {
                continue;
            }
            if ($excludeSaved && $isSaved) {
                continue;
            }

            if (!$isUnique) {
                $isUnlimited = $meta === null || $meta['total_count'] === null;
                $isUpgradable = $meta !== null && $meta['upgrade_star_count'] !== null;
                if ($excludeUnlimited && $isUnlimited) {
                    continue;
                }
                if ($excludeLimitedUpgradable && !$isUnlimited && $isUpgradable) {
                    continue;
                }
                if ($excludeLimitedNonUpgradable && !$isUnlimited && !$isUpgradable) {
                    continue;
                }
            } elseif ($excludeFromBlockchain) {
                $unique = json_decode_array($row['unique_gift'] ?? null, []);
                if (!empty($unique['is_from_blockchain'])) {
                    continue;
                }
            }

            $filtered[] = ['row' => $row, 'meta' => $meta];
        }

        if ($sortByPrice) {
            usort($filtered, static function (array $a, array $b): int {
                $pa = (int) ($a['meta']['star_count'] ?? $a['row']['star_count'] ?? 0);
                $pb = (int) ($b['meta']['star_count'] ?? $b['row']['star_count'] ?? 0);
                return $pb <=> $pa;
            });
        }

        $offset = max(0, (int) ($request->input('offset', '') !== '' ? $request->input('offset', 0) : 0));
        $limit = $request->input('limit');
        $limit = $limit === null || $limit === '' ? 100 : (int) $limit;
        if ($limit < 1 || $limit > 100) {
            throw TelegramApiException::badRequest('limit must be between 1 and 100');
        }

        $total = count($filtered);
        $slice = array_slice($filtered, $offset, $limit);
        $gifts = array_map(
            fn (array $item): array => $this->ownedGift($item['row'], $item['meta']),
            $slice
        );

        $out = ['total_count' => $total, 'gifts' => $gifts];
        if ($offset + $limit < $total) {
            $out['next_offset'] = (string) ($offset + $limit);
        }
        return $out;
    }
}
