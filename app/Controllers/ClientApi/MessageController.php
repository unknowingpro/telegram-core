<?php
declare(strict_types=1);

namespace App\Controllers\ClientApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;

/**
 * Client API — message history, sending, editing, deleting and reactions.
 */
class MessageController extends ClientApiController
{
    /** GET /api/chats/{id}/messages?limit=&before_id=&after_id= */
    public function index(Request $request, string $id): Response
    {
        [$chat] = $this->requireMember($request, $id);
        $chatId = (int) $chat['id'];

        $limit = (int) $request->input('limit', 50);
        $limit = max(1, min(100, $limit));
        $before = $request->input('before_id');
        $after = $request->input('after_id');

        $query = $this->db->table('messages')
            ->where('chat_id', $chatId)
            ->whereNull('deleted_at')
            ->where('is_ephemeral', 0);

        if ($before !== null && $before !== '' && is_numeric($before)) {
            $rows = $query->where('message_id', '<', (int) $before)
                ->orderBy('message_id', 'DESC')
                ->limit($limit)
                ->get();
            $rows = array_reverse($rows);
        } elseif ($after !== null && $after !== '' && is_numeric($after)) {
            $rows = $query->where('message_id', '>', (int) $after)
                ->orderBy('message_id', 'ASC')
                ->limit($limit)
                ->get();
        } else {
            $rows = $query->orderBy('message_id', 'DESC')->limit($limit)->get();
            $rows = array_reverse($rows);
        }

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->ser->message($row);
        }
        return $this->ok($out);
    }

    /** POST /api/chats/{id}/messages — send a text message as the authenticated user. */
    public function store(Request $request, string $id): Response
    {
        $request->all(); // surface malformed JSON body as 400
        [$chat, $member] = $this->requireMember($request, $id);
        $uid = $this->userId($request);
        $chatId = (int) $chat['id'];

        $this->assertCanSend($chat, $member);

        $text = $request->input('text');
        if (!is_string($text) || trim($text) === '') {
            throw TelegramApiException::badRequest('message text is empty');
        }
        if (mb_strlen($text) > 4096) {
            throw TelegramApiException::badRequest('message is too long');
        }

        $payload = ['text' => $text];

        $replyRaw = $request->input('reply_to_message_id');
        if ($replyRaw !== null && $replyRaw !== '') {
            if (!is_numeric($replyRaw)) {
                throw TelegramApiException::badRequest('invalid reply_to_message_id');
            }
            $reply = $this->access->messageByApiId($chatId, (int) $replyRaw);
            if (!$reply) {
                throw TelegramApiException::badRequest('reply message not found');
            }
            $payload['reply_to_message_id'] = (int) $replyRaw;
        }

        $replyMarkup = $this->jsonArrayInput($request, 'reply_markup');
        if ($replyMarkup !== null) {
            $payload['reply_markup'] = $this->sanitizeReplyMarkup($replyMarkup);
        }
        $entities = $this->jsonArrayInput($request, 'entities');
        if ($entities !== null) {
            $payload['entities'] = $this->sanitizeEntities($entities, $text);
        }
        $linkPreview = $this->jsonArrayInput($request, 'link_preview_options');
        if ($linkPreview !== null) {
            $payload['link_preview_options'] = $linkPreview;
        }
        if ($request->has('protect_content') && $request->bool('protect_content', false)) {
            $payload['has_protected_content'] = true;
        }

        $stored = $this->messages->create($chatId, $uid, $payload, ['content_type' => 'text']);
        return $this->ok($this->ser->message($stored));
    }

    private function assertCanSend(array $chat, array $member): void
    {
        if ($chat['type'] === 'channel') {
            if (!$this->isAdmin($member)) {
                throw TelegramApiException::forbidden("you can't post messages in this channel");
            }
            if ($member['status'] === 'administrator' && !$this->hasRight($member, 'can_post_messages')) {
                $rights = json_decode_array($member['permissions'] ?? null, []);
                if (array_key_exists('can_post_messages', $rights) && !$rights['can_post_messages']) {
                    throw TelegramApiException::forbidden('not enough rights to post messages in this channel');
                }
            }
            return;
        }

        if ($member['status'] === 'restricted') {
            $rights = json_decode_array($member['permissions'] ?? null, []);
            if (array_key_exists('can_send_messages', $rights) && !$rights['can_send_messages']) {
                throw TelegramApiException::forbidden('not enough rights to send text messages to the chat');
            }
        }

        $chatPermissions = json_decode_array($chat['permissions'] ?? null, []);
        if ($chatPermissions !== []
            && array_key_exists('can_send_messages', $chatPermissions)
            && !$chatPermissions['can_send_messages']
            && !$this->isAdmin($member)) {
            throw TelegramApiException::forbidden('not enough rights to send text messages to the chat');
        }
    }

    /** POST|PATCH|PUT /api/chats/{id}/messages/{messageId} {text} */
    public function update(Request $request, string $id, string $messageId): Response
    {
        $request->all(); // surface malformed JSON body as 400
        [$chat] = $this->requireMember($request, $id);
        $uid = $this->userId($request);
        $chatId = (int) $chat['id'];
        $mid = $this->routeInt($messageId, 'message id');

        $row = $this->access->requireMessage($chatId, $mid, 'message not found');
        if ((int) $row['sender_id'] !== $uid || !empty($row['sender_chat_id'])) {
            throw TelegramApiException::forbidden("message can't be edited");
        }

        $text = $request->input('text');
        if (!is_string($text) || trim($text) === '') {
            throw TelegramApiException::badRequest('message text is empty');
        }
        if (mb_strlen($text) > 4096) {
            throw TelegramApiException::badRequest('message is too long');
        }

        $update = ['text' => $text, 'edit_date' => time()];

        $entities = $this->jsonArrayInput($request, 'entities');
        if ($entities !== null) {
            $update['entities'] = json_encode($this->sanitizeEntities($entities, $text), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $replyMarkup = $this->jsonArrayInput($request, 'reply_markup');
        if ($replyMarkup !== null) {
            $update['reply_markup'] = json_encode($this->sanitizeReplyMarkup($replyMarkup), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $this->db->table('messages')->where('id', $row['id'])->update($update);
        $fresh = $this->db->table('messages')->where('id', $row['id'])->first();
        $this->queue->queueMessage($fresh, true);

        return $this->ok($this->ser->message($fresh));
    }

    /** DELETE /api/chats/{id}/messages/{messageId} */
    public function delete(Request $request, string $id, string $messageId): Response
    {
        [$chat, $member] = $this->requireMember($request, $id);
        $uid = $this->userId($request);
        $chatId = (int) $chat['id'];
        $mid = $this->routeInt($messageId, 'message id');

        $row = $this->access->requireMessage($chatId, $mid, 'message not found');
        $own = (int) $row['sender_id'] === $uid && empty($row['sender_chat_id']);
        if (!$own && !$this->isAdmin($member)) {
            throw TelegramApiException::forbidden("message can't be deleted");
        }

        $this->db->table('messages')->where('id', $row['id'])->update(['deleted_at' => now()]);
        return $this->ok(true);
    }

    /** POST /api/chats/{id}/messages/{messageId}/react */
    public function react(Request $request, string $id, string $messageId): Response
    {
        $request->all(); // surface malformed JSON body as 400
        [$chat] = $this->requireMember($request, $id);
        $uid = $this->userId($request);
        $chatId = (int) $chat['id'];
        $mid = $this->routeInt($messageId, 'message id');

        $row = $this->access->requireMessage($chatId, $mid, 'message not found');

        $reactions = [];
        $input = $request->input('reaction');
        if (is_string($input)) {
            $input = json_decode($input, true);
        }
        if ($input === null || $input === []) {
            $emoji = $request->input('emoji');
            if (!is_string($emoji) || trim($emoji) === '') {
                throw TelegramApiException::badRequest('reaction is required');
            }
            $reactions = [['type' => 'emoji', 'emoji' => trim($emoji)]];
        } else {
            if (!is_array($input)) {
                throw TelegramApiException::badRequest("can't parse reaction");
            }
            foreach ($input as $react) {
                if (!is_array($react) || empty($react['type'])) {
                    throw TelegramApiException::badRequest("can't parse reaction");
                }
                $type = (string) $react['type'];
                if ($type === 'emoji') {
                    if (!isset($react['emoji']) || !is_string($react['emoji']) || $react['emoji'] === '') {
                        throw TelegramApiException::badRequest('invalid emoji reaction');
                    }
                    $reactions[] = ['type' => 'emoji', 'emoji' => $react['emoji']];
                } elseif ($type === 'custom_emoji') {
                    if (empty($react['custom_emoji_id'])) {
                        throw TelegramApiException::badRequest('invalid custom_emoji reaction');
                    }
                    $reactions[] = ['type' => 'custom_emoji', 'custom_emoji_id' => (string) $react['custom_emoji_id']];
                } elseif ($type === 'paid') {
                    $reactions[] = ['type' => 'paid'];
                } else {
                    throw TelegramApiException::badRequest('invalid reaction type');
                }
            }
        }
        if (count($reactions) > 3) {
            throw TelegramApiException::badRequest('too many reactions');
        }

        $json = json_encode($reactions, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $existing = $this->db->table('message_reactions')
            ->where('message_id', $row['id'])
            ->where('user_id', $uid)
            ->whereNull('actor_chat_id')
            ->first();

        if ($existing) {
            $this->db->table('message_reactions')->where('id', $existing['id'])->update([
                'chat_id' => $chatId,
                'reactions' => $json,
                'date' => time(),
            ]);
        } else {
            $this->db->table('message_reactions')->insert([
                'message_id' => $row['id'],
                'chat_id' => $chatId,
                'user_id' => $uid,
                'actor_chat_id' => null,
                'reactions' => $json,
                'is_big' => 0,
                'date' => time(),
            ]);
        }

        return $this->ok(true);
    }

    /** GET /api/chats/{id}/messages/{messageId}/reactions */
    public function reactions(Request $request, string $id, string $messageId): Response
    {
        [$chat] = $this->requireMember($request, $id);
        $chatId = (int) $chat['id'];
        $mid = $this->routeInt($messageId, 'message id');

        $row = $this->access->requireMessage($chatId, $mid, 'message not found');
        $rows = $this->db->table('message_reactions')->where('message_id', $row['id'])->get();

        $counts = [];
        $order = [];
        foreach ($rows as $reactionRow) {
            foreach (json_decode_array($reactionRow['reactions'] ?? null, []) as $react) {
                if (!is_array($react) || empty($react['type'])) {
                    continue;
                }
                $key = json_encode($react, JSON_UNESCAPED_UNICODE);
                if (!isset($counts[$key])) {
                    $counts[$key] = ['reaction' => [$react], 'total_count' => 0];
                    $order[] = $key;
                }
                $counts[$key]['total_count']++;
            }
        }

        $out = [];
        foreach ($order as $key) {
            $out[] = $counts[$key];
        }
        return $this->ok($out);
    }

    private const ENTITY_TYPES = [
        'mention', 'hashtag', 'cashtag', 'bot_command', 'url', 'email', 'phone_number',
        'bold', 'italic', 'underline', 'strikethrough', 'spoiler', 'blockquote',
        'expandable_blockquote', 'pre', 'text_link', 'text_mention', 'custom_emoji', 'date_time',
    ];

    /**
     * Validate client-supplied MessageEntity[] before storing it: known types only,
     * non-empty ranges inside the text, and whitelisted per-type fields.
     */
    private function sanitizeEntities(array $entities, string $text): array
    {
        if (count($entities) > 100) {
            throw TelegramApiException::badRequest('too many entities');
        }
        $textLength = intdiv(strlen((string) mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
        $out = [];
        foreach (array_values($entities) as $entity) {
            if (!is_array($entity)) {
                throw TelegramApiException::badRequest("can't parse entities: object expected");
            }
            $type = $entity['type'] ?? null;
            if (!is_string($type) || !in_array($type, self::ENTITY_TYPES, true)) {
                throw TelegramApiException::badRequest("can't parse entities: invalid entity type");
            }
            $offset = $entity['offset'] ?? null;
            $length = $entity['length'] ?? null;
            if (!is_int($offset) && !(is_string($offset) && preg_match('/^\d+$/', $offset) === 1)) {
                throw TelegramApiException::badRequest("can't parse entities: invalid offset");
            }
            if (!is_int($length) && !(is_string($length) && preg_match('/^\d+$/', $length) === 1)) {
                throw TelegramApiException::badRequest("can't parse entities: invalid length");
            }
            $offset = (int) $offset;
            $length = (int) $length;
            if ($offset < 0 || $length <= 0 || $offset + $length > $textLength) {
                throw TelegramApiException::badRequest("can't parse entities: entity out of range");
            }
            $clean = ['type' => $type, 'offset' => $offset, 'length' => $length];
            if (in_array($type, ['pre', 'code'], true) && isset($entity['language']) && is_string($entity['language'])) {
                $clean['language'] = $entity['language'];
            }
            if ($type === 'text_link') {
                $url = $entity['url'] ?? null;
                if (!is_string($url) || preg_match('#^https?://#i', $url) !== 1) {
                    throw TelegramApiException::badRequest("can't parse entities: text_link requires a valid url");
                }
                $clean['url'] = $url;
            } elseif ($type === 'text_mention') {
                $user = $entity['user'] ?? null;
                if (!is_array($user) || empty($user['id']) || !is_numeric($user['id'])) {
                    throw TelegramApiException::badRequest("can't parse entities: text_mention requires a user");
                }
                $clean['user'] = [
                    'id' => (int) $user['id'],
                    'is_bot' => !empty($user['is_bot']),
                    'first_name' => (string) ($user['first_name'] ?? 'User'),
                ];
            } elseif ($type === 'custom_emoji') {
                $emojiId = $entity['custom_emoji_id'] ?? null;
                if (!is_string($emojiId) && !is_int($emojiId)) {
                    throw TelegramApiException::badRequest("can't parse entities: custom_emoji requires custom_emoji_id");
                }
                $clean['custom_emoji_id'] = (string) $emojiId;
            } elseif ($type === 'date_time') {
                $clean['unix_time'] = (int) ($entity['unix_time'] ?? 0);
                if (isset($entity['date_time_format']) && is_string($entity['date_time_format'])) {
                    $clean['date_time_format'] = $entity['date_time_format'];
                }
            }
            $out[] = $clean;
        }
        return $out;
    }

    /** Validate client-supplied ReplyMarkup before storing it (known shapes and fields only). */
    private function sanitizeReplyMarkup(array $markup): array
    {
        if ($markup === []) {
            return [];
        }
        if (isset($markup['inline_keyboard'])) {
            $rows = $markup['inline_keyboard'];
            if (!is_array($rows) || count($rows) > 100) {
                throw TelegramApiException::badRequest("can't parse reply keyboard markup: invalid inline_keyboard");
            }
            $cleanRows = [];
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    throw TelegramApiException::badRequest("can't parse reply keyboard markup: invalid row");
                }
                $cleanRow = [];
                foreach ($row as $button) {
                    if (!is_array($button) || !isset($button['text']) || !is_string($button['text'])
                        || mb_strlen($button['text']) === 0 || mb_strlen($button['text']) > 64) {
                        throw TelegramApiException::badRequest("can't parse reply keyboard markup: invalid button");
                    }
                    $clean = ['text' => $button['text']];
                    if (isset($button['url'])) {
                        if (!is_string($button['url']) || preg_match('#^https?://#i', $button['url']) !== 1) {
                            throw TelegramApiException::badRequest("can't parse reply keyboard markup: invalid button url");
                        }
                        $clean['url'] = $button['url'];
                    }
                    if (isset($button['callback_data'])) {
                        if (!is_string($button['callback_data']) || strlen($button['callback_data']) > 64) {
                            throw TelegramApiException::badRequest("can't parse reply keyboard markup: invalid callback_data");
                        }
                        $clean['callback_data'] = $button['callback_data'];
                    }
                    foreach (['web_app', 'login_url', 'switch_inline_query', 'switch_inline_query_current_chat', 'switch_inline_query_chosen_chat', 'copy_text'] as $field) {
                        if (array_key_exists($field, $button)) {
                            $clean[$field] = $button[$field];
                        }
                    }
                    $cleanRow[] = $clean;
                }
                $cleanRows[] = $cleanRow;
            }
            return ['inline_keyboard' => $cleanRows];
        }
        if (isset($markup['keyboard'])) {
            $rows = $markup['keyboard'];
            if (!is_array($rows) || count($rows) > 100) {
                throw TelegramApiException::badRequest("can't parse reply keyboard markup: invalid keyboard");
            }
            $cleanRows = [];
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    throw TelegramApiException::badRequest("can't parse reply keyboard markup: invalid row");
                }
                $cleanRow = [];
                foreach ($row as $key) {
                    if (is_string($key) && $key !== '' && mb_strlen($key) <= 64) {
                        $cleanRow[] = $key;
                    } elseif (is_array($key) && isset($key['text']) && is_string($key['text']) && $key['text'] !== '' && mb_strlen($key['text']) <= 64) {
                        $cleanRow[] = $key;
                    } else {
                        throw TelegramApiException::badRequest("can't parse reply keyboard markup: invalid button");
                    }
                }
                $cleanRows[] = $cleanRow;
            }
            $out = ['keyboard' => $cleanRows];
            foreach (['is_persistent', 'resize_keyboard', 'one_time_keyboard', 'selective', 'input_field_placeholder'] as $field) {
                if (array_key_exists($field, $markup)) {
                    $out[$field] = $markup[$field];
                }
            }
            return $out;
        }
        foreach (['force_reply', 'remove_keyboard'] as $type) {
            if (isset($markup[$type])) {
                $out = [$type => (bool) $markup[$type]];
                foreach (['input_field_placeholder', 'selective'] as $field) {
                    if ($type === 'force_reply' && array_key_exists($field, $markup)) {
                        $out[$field] = $markup[$field];
                    }
                }
                if ($type === 'remove_keyboard' && array_key_exists('selective', $markup)) {
                    $out['selective'] = (bool) $markup['selective'];
                }
                return $out;
            }
        }
        throw TelegramApiException::badRequest("can't parse reply keyboard markup JSON object");
    }
}
