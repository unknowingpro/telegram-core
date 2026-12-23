<?php
declare(strict_types=1);

namespace App\Services\ClientApi;

use App\Core\TelegramApiException;

/**
 * Validates and trims client-supplied message formatting inputs
 * (MessageEntity[] and ReplyMarkup) before they are stored.
 */
class ClientInputSanitizer
{
    private const ENTITY_TYPES = [
        'mention', 'hashtag', 'cashtag', 'bot_command', 'url', 'email', 'phone_number',
        'bold', 'italic', 'underline', 'strikethrough', 'spoiler', 'blockquote',
        'expandable_blockquote', 'pre', 'text_link', 'text_mention', 'custom_emoji', 'date_time',
    ];

    /**
     * Validate client-supplied MessageEntity[] before storing it: known types only,
     * non-empty ranges inside the text, and whitelisted per-type fields.
     */
    public function sanitizeEntities(array $entities, string $text): array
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
    public function sanitizeReplyMarkup(array $markup): array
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
