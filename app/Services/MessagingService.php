<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Request;
use App\Core\TelegramApiException;
use App\Services\BotApi\ChatAccessService;
use App\Services\BotApi\MessageStore;
use App\Services\BotApi\TelegramSerializer;
use App\Services\BotApi\UpdateQueue;

/**
 * Messaging helpers shared by MessagingController:
 * entity parsing (HTML / MarkdownV2 / Markdown), media object building,
 * poll / checklist / rich message / widget construction, send payloads,
 * forwarding and copy helpers.
 */
class MessagingService
{
    private Database $db;
    private TelegramSerializer $ser;
    private ChatAccessService $access;
    private MessageStore $store;
    private UpdateQueue $queue;
    private FileService $files;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->ser = new TelegramSerializer($this->db);
        $this->access = new ChatAccessService($this->db);
        $this->queue = new UpdateQueue($this->db, $this->ser);
        $this->store = new MessageStore($this->db, $this->queue);
        $this->files = new FileService();
    }

    public function db(): Database
    {
        return $this->db;
    }

    // ------------------------------------------------------------------
    // Small parameter helpers
    // ------------------------------------------------------------------

    public function str(Request $r, string $key): ?string
    {
        $v = $r->input($key);
        return is_scalar($v) && $v !== '' ? (string) $v : null;
    }

    public function intVal(Request $r, string $key): ?int
    {
        $v = $r->input($key);
        if ($v === null || $v === '') {
            return null;
        }
        return is_numeric($v) ? (int) $v : null;
    }

    public function boolVal(Request $r, string $key, bool $default = false): bool
    {
        if (!$r->has($key)) {
            return $default;
        }
        $v = $r->input($key);
        if (is_bool($v)) {
            return $v;
        }
        return filter_var($v, FILTER_VALIDATE_BOOLEAN);
    }

    public function arrayOrNull(Request $r, string $key): ?array
    {
        $v = $r->input($key);
        return is_array($v) ? $v : null;
    }

    // ------------------------------------------------------------------
    // Chat / business connection resolution
    // ------------------------------------------------------------------

    /**
     * Resolve the target chat for a send* method. chat_id is optional in 10.5 when
     * ephemeral_message_parameters is present (callback query / receiver user).
     */
    public function resolveSendChat(Request $r, int $botId): array
    {
        $chat = null;
        $raw = $r->input('chat_id');
        if ($raw === null || $raw === '') {
            $eph = $r->input('ephemeral_message_parameters');
            if (is_array($eph)) {
                $chatId = $this->chatIdFromEphemeral($eph);
                if ($chatId !== null) {
                    $chat = $this->access->requireChat($chatId);
                }
            }
            if ($chat === null) {
                throw TelegramApiException::badRequest('chat_id is empty');
            }
        } else {
            $chat = $this->access->requireChat(is_int($raw) ? $raw : (string) $raw);
        }

        $this->access->requireBotMember($chat, $botId);
        return $chat;
    }

    private function chatIdFromEphemeral(array $eph): ?int
    {
        if (!empty($eph['callback_query_id'])) {
            $cb = $this->db->table('callback_queries')
                ->where('callback_query_id', (string) $eph['callback_query_id'])
                ->first();
            if ($cb) {
                $msg = json_decode_array($cb['message'] ?? null, []);
                if (!empty($msg['chat']['id'])) {
                    return (int) $msg['chat']['id'];
                }
            }
        }
        if (!empty($eph['receiver_user_id'])) {
            return (int) $eph['receiver_user_id'];
        }
        return null;
    }

    public function assertBusinessConnection(?string $bc, int $botId): void
    {
        if ($bc === null || $bc === '') {
            return;
        }
        $row = $this->db->table('business_accounts')
            ->where('business_connection_id', $bc)
            ->where('bot_id', $botId)
            ->first();
        if (!$row) {
            throw TelegramApiException::badRequest('business connection not found');
        }
        if (!(int) ($row['is_enabled'] ?? 1)) {
            throw TelegramApiException::badRequest('business connection is disabled');
        }
    }

    // ------------------------------------------------------------------
    // Common send payload (globals shared by all send* / forward / copy)
    // ------------------------------------------------------------------

    public function buildSendPayload(Request $r, int $chatId, int $botId, ?array &$options = null): array
    {
        $options ??= [];
        $payload = [];
        $extra = [];

        $bc = $this->str($r, 'business_connection_id');
        if ($bc !== null) {
            $this->assertBusinessConnection($bc, $botId);
            $payload['business_connection_id'] = $bc;
        }

        $thread = $this->intVal($r, 'message_thread_id');
        if ($thread !== null) {
            $payload['message_thread_id'] = $thread;
        }

        $dm = $this->intVal($r, 'direct_messages_topic_id');
        if ($dm !== null) {
            $extra['direct_messages_topic'] = ['topic_id' => $dm];
        }

        if ($this->boolVal($r, 'protect_content')) {
            $payload['has_protected_content'] = true;
            $payload['is_protected'] = true;
        }

        $effect = $this->str($r, 'message_effect_id');
        if ($effect !== null) {
            $payload['effect_id'] = $effect;
        }

        $rm = $r->input('reply_markup');
        if (is_array($rm) && $rm !== []) {
            $payload['reply_markup'] = $rm;
        }

        $rp = $r->input('reply_parameters');
        if (is_array($rp)) {
            $this->applyReplyParameters($payload, $rp, $chatId, $botId);
        }

        $spp = $r->input('suggested_post_parameters');
        if (is_array($spp)) {
            $info = ['state' => 'pending'];
            $price = $spp['price'] ?? null;
            if (is_array($price) && isset($price['currency'], $price['amount'])) {
                $info['price'] = ['currency' => (string) $price['currency'], 'amount' => (int) $price['amount']];
            }
            $sendDate = isset($spp['send_date']) ? (int) $spp['send_date'] : null;
            if ($sendDate !== null) {
                $info['send_date'] = $sendDate;
            }
            $extra['suggested_post_info'] = $info;
            $options['suggested_post'] = ['price' => $info['price'] ?? null, 'send_date' => $sendDate];
        }

        if ($extra !== []) {
            $payload['extra'] = $extra;
        }

        $eph = $r->input('ephemeral_message_parameters');
        if (is_array($eph)) {
            $options['ephemeral'] = $eph;
        }

        return $payload;
    }

    private function applyReplyParameters(array &$payload, array $rp, int $chatId, int $botId): void
    {
        $rpChatId = $chatId;
        if (isset($rp['chat_id']) && $rp['chat_id'] !== '' && $rp['chat_id'] !== null) {
            $rpChatId = $this->access->resolveChatId(is_int($rp['chat_id']) ? $rp['chat_id'] : (string) $rp['chat_id']);
        }
        $allowMissing = !empty($rp['allow_sending_without_reply']);

        if (isset($rp['ephemeral_message_id']) && $rp['ephemeral_message_id'] !== null) {
            $eph = $this->db->table('ephemeral_messages')
                ->where('chat_id', $rpChatId)
                ->where('ephemeral_message_id', (int) $rp['ephemeral_message_id'])
                ->whereNull('deleted_at')
                ->first();
            if (!$eph && !$allowMissing) {
                throw TelegramApiException::badRequest('message to be replied not found');
            }
        } elseif (isset($rp['message_id']) && $rp['message_id'] !== null) {
            $target = $this->access->messageByApiId($rpChatId, (int) $rp['message_id']);
            if ($target) {
                $payload['reply_to_message_id'] = (int) $rp['message_id'];
            } elseif (!$allowMissing) {
                throw TelegramApiException::badRequest('message to be replied not found');
            }
        } else {
            throw TelegramApiException::badRequest('message_id is empty');
        }

        if (isset($rp['quote']) && is_string($rp['quote']) && $rp['quote'] !== '') {
            [$qText, $qEntities] = $this->parseTextEntities(
                $rp['quote'],
                isset($rp['quote_parse_mode']) && is_string($rp['quote_parse_mode']) ? $rp['quote_parse_mode'] : null,
                isset($rp['quote_entities']) && is_array($rp['quote_entities']) ? $rp['quote_entities'] : null
            );
            $quote = ['text' => $qText, 'position' => (int) ($rp['quote_position'] ?? 0)];
            if ($qEntities) {
                $quote['entities'] = $qEntities;
            }
            $payload['quote'] = $quote;
        }

        unset($rp['quote'], $rp['quote_parse_mode'], $rp['quote_entities'], $rp['quote_position']);
        $payload['reply_parameters'] = $rp;
    }

    // ------------------------------------------------------------------
    // Message creation (handles ephemeral + suggested posts)
    // ------------------------------------------------------------------

    public function createMessage(int $chatId, int $botId, string $contentType, array $payload, array $options = []): array
    {
        $ephemeral = $options['ephemeral'] ?? null;
        unset($options['ephemeral']);
        $suggestedPost = $options['suggested_post'] ?? null;
        unset($options['suggested_post']);

        $ephemeralId = null;
        if (is_array($ephemeral)) {
            $ephemeralId = $this->nextEphemeralId($chatId);
            $payload['ephemeral_message_id'] = $ephemeralId;
            $options['skip_queue'] = true;
        }

        $options['content_type'] = $contentType;
        $row = $this->store->create($chatId, $botId, $payload, $options);

        if ($ephemeralId !== null) {
            $this->db->table('messages')->where('id', $row['id'])->update(['is_ephemeral' => 1]);
            $row['is_ephemeral'] = 1;
            $this->db->table('ephemeral_messages')->insert([
                'chat_id' => $chatId,
                'ephemeral_message_id' => $ephemeralId,
                'receiver_user_id' => isset($ephemeral['receiver_user_id']) ? (int) $ephemeral['receiver_user_id'] : null,
                'callback_query_id' => isset($ephemeral['callback_query_id']) ? (string) $ephemeral['callback_query_id'] : null,
                'content_type' => $contentType,
                'text' => $payload['text'] ?? null,
                'caption' => $payload['caption'] ?? null,
                'content_data' => isset($payload['content_data']) ? $this->json($payload['content_data']) : null,
                'entities' => isset($payload['entities']) ? $this->json($payload['entities']) : null,
                'caption_entities' => isset($payload['caption_entities']) ? $this->json($payload['caption_entities']) : null,
                'reply_markup' => isset($payload['reply_markup']) ? $this->json($payload['reply_markup']) : null,
                'link_preview_options' => isset($payload['link_preview_options']) ? $this->json($payload['link_preview_options']) : null,
                'payload' => $this->json($ephemeral),
                'created_at' => now(),
            ]);
        }

        if (is_array($suggestedPost)) {
            $this->db->table('suggested_posts')->insert([
                'chat_id' => $chatId,
                'message_db_id' => $row['id'],
                'suggested_by' => $botId,
                'state' => 'pending',
                'send_date' => $suggestedPost['send_date'] ?? null,
                'created_at' => now(),
            ]);
        }

        $fresh = $this->db->table('messages')->where('id', $row['id'])->first();
        return $fresh ?? $row;
    }

    public function nextEphemeralId(int $chatId): int
    {
        $max = (int) ($this->db->rawFetch(
            'SELECT COALESCE(MAX(ephemeral_message_id), 0) AS m FROM ephemeral_messages WHERE chat_id = ?',
            [$chatId]
        )['m'] ?? 0);
        return $max + 1;
    }

    public function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
    }

    // ------------------------------------------------------------------
    // Entity parsing
    // ------------------------------------------------------------------

    /**
     * Parse text with optional parse_mode / entities.
     *
     * @return array{0: string, 1: ?array} [plain text, entities or null]
     */
    public function parseTextEntities(string $text, ?string $parseMode = null, ?array $entities = null): array
    {
        if (is_array($entities) && $entities !== []) {
            $normalized = [];
            foreach ($entities as $e) {
                if (is_array($e)) {
                    $normalized[] = $this->normalizeEntity($e);
                }
            }
            return [$text, $normalized ?: null];
        }
        if ($parseMode === null || trim($parseMode) === '') {
            return [$text, null];
        }
        [$parsed, $parsedEntities] = match (strtolower(trim($parseMode))) {
            'html' => $this->parseHtml($text),
            'markdownv2' => $this->parseMarkdownV2($text),
            'markdown' => $this->parseMarkdownLegacy($text),
            default => throw TelegramApiException::badRequest("can't parse entities: unsupported parse_mode"),
        };
        $parsedEntities = array_values(array_filter(
            $parsedEntities,
            static fn (array $e): bool => ($e['length'] ?? 0) > 0
        ));
        return [$parsed, $parsedEntities ?: null];
    }

    private function normalizeEntity(array $e): array
    {
        $allowed = ['type', 'offset', 'length', 'url', 'user', 'language', 'custom_emoji_id', 'unix_time', 'date_time_format'];
        $out = [];
        foreach ($allowed as $k) {
            if (array_key_exists($k, $e)) {
                $out[$k] = $e[$k];
            }
        }
        $out['type'] = (string) ($out['type'] ?? 'bold');
        $out['offset'] = (int) ($out['offset'] ?? 0);
        $out['length'] = (int) ($out['length'] ?? 0);
        return $out;
    }

    private function utf16Len(string $s): int
    {
        if ($s === '') {
            return 0;
        }
        return intdiv(strlen(mb_convert_encoding($s, 'UTF-16LE', 'UTF-8')), 2);
    }

    // ----- HTML -----

    /** @return array{0: string, 1: array} */
    private function parseHtml(string $html): array
    {
        // Normalize <pre><code class="language-x"> ... </code></pre> into a single pre frame.
        $html = (string) preg_replace('#<pre>\s*<code(?:\s+class\s*=\s*["\']language-([^"\']*)["\'])?\s*>#i', '<pre data-lang="$1">', $html);
        $html = (string) preg_replace('#</code>\s*</pre>#i', '</pre>', $html);

        $tokens = preg_split('/(<[^>]*>)/u', $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        if ($tokens === false) {
            throw TelegramApiException::badRequest("can't parse entities");
        }

        $out = '';
        $outLen = 0;
        $stack = [];
        $entities = [];

        $closeMap = [
            'b' => ['b', 'strong'], 'strong' => ['b', 'strong'],
            'i' => ['i', 'em'], 'em' => ['i', 'em'],
            'u' => ['u', 'ins'], 'ins' => ['u', 'ins'],
            's' => ['s', 'strike', 'del'], 'strike' => ['s', 'strike', 'del'], 'del' => ['s', 'strike', 'del'],
            'code' => ['code'], 'pre' => ['pre'], 'a' => ['a'], 'tg-spoiler' => ['tg-spoiler'],
            'span' => ['span'], 'blockquote' => ['blockquote'], 'tg-emoji' => ['tg-emoji'],
        ];

        foreach ($tokens as $tok) {
            if ($tok !== '' && $tok[0] === '<' && str_ends_with($tok, '>')) {
                $inner = trim(substr($tok, 1, -1));
                if ($inner === '') {
                    continue;
                }
                if ($inner[0] === '/') {
                    $tag = strtolower(trim(substr($inner, 1)));
                    if ($tag === '') {
                        continue;
                    }
                    if ($stack === []) {
                        throw TelegramApiException::badRequest("can't parse entities: unexpected end tag \"{$tag}\"");
                    }
                    $frame = array_pop($stack);
                    $allowed = $closeMap[$tag] ?? [$tag];
                    if (!in_array($frame['tag'], $allowed, true)) {
                        throw TelegramApiException::badRequest("can't parse entities: unexpected end tag \"{$tag}\"");
                    }
                    if ($frame['type'] === 'noop') {
                        continue;
                    }
                    $entity = array_merge($frame['extra'], [
                        'type' => $frame['type'],
                        'offset' => $frame['offset'],
                        'length' => $outLen - $frame['offset'],
                    ]);
                    $entities[] = $entity;
                    continue;
                }

                $selfClosing = str_ends_with($inner, '/');
                $inner = $selfClosing ? rtrim(substr($inner, 0, -1)) : $inner;
                $parts = preg_split('/\s+/', $inner, 2);
                $tag = strtolower((string) ($parts[0] ?? ''));
                $attrs = $this->parseHtmlAttrs((string) ($parts[1] ?? ''));

                if ($tag === 'br') {
                    $out .= "\n";
                    $outLen += 1;
                    continue;
                }

                $type = match ($tag) {
                    'b', 'strong' => 'bold',
                    'i', 'em' => 'italic',
                    'u', 'ins' => 'underline',
                    's', 'strike', 'del' => 'strikethrough',
                    'code' => 'code',
                    'pre' => 'pre',
                    'a' => 'text_link',
                    'tg-spoiler' => 'spoiler',
                    'span' => 'spoiler',
                    'blockquote' => 'blockquote',
                    'tg-emoji' => 'custom_emoji',
                    default => throw TelegramApiException::badRequest("can't parse entities: unsupported start tag \"{$tag}\""),
                };

                $extra = [];
                if ($tag === 'span') {
                    $class = strtolower($attrs['class'] ?? '');
                    if ($class !== 'tg-spoiler') {
                        $type = 'noop';
                    }
                }
                if ($tag === 'a') {
                    if (!isset($attrs['href']) || $attrs['href'] === '') {
                        throw TelegramApiException::badRequest("can't parse entities: empty href attribute");
                    }
                    $extra['url'] = $this->decodeHtmlText($attrs['href']);
                }
                if ($tag === 'blockquote' && isset($attrs['expandable']) && in_array(strtolower($attrs['expandable']), ['true', '1'], true)) {
                    $extra['is_expandable'] = true;
                }
                if ($tag === 'pre' && isset($attrs['data-lang']) && $attrs['data-lang'] !== '') {
                    $extra['language'] = $this->decodeHtmlText($attrs['data-lang']);
                }
                if ($tag === 'code' && isset($attrs['class']) && str_starts_with($attrs['class'], 'language-')) {
                    $extra['language'] = substr($attrs['class'], 9);
                }
                if ($tag === 'tg-emoji') {
                    if (empty($attrs['emoji-id'])) {
                        throw TelegramApiException::badRequest("can't parse entities: custom emoji without emoji-id");
                    }
                    $extra['custom_emoji_id'] = $attrs['emoji-id'];
                }
                if ($tag === 'blockquote' && !empty($attrs['class']) && str_contains($attrs['class'], 'expandable')) {
                    $extra['is_expandable'] = true;
                }

                if (!$selfClosing) {
                    $stack[] = ['tag' => $tag, 'type' => $type, 'offset' => $outLen, 'extra' => $extra];
                }
                continue;
            }

            $decoded = $this->decodeHtmlText($tok);
            $out .= $decoded;
            $outLen += $this->utf16Len($decoded);
        }

        if ($stack !== []) {
            $top = end($stack);
            throw TelegramApiException::badRequest("can't parse entities: can't find end of the entity starting at offset {$top['offset']}");
        }

        return [$out, $entities];
    }

    private function decodeHtmlText(string $s): string
    {
        return html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** @return array<string, string> */
    private function parseHtmlAttrs(string $s): array
    {
        $attrs = [];
        if (preg_match_all('/([a-zA-Z0-9_:-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/u', $s, $m, PREG_SET_ORDER)) {
            foreach ($m as $match) {
                $value = $match[2] !== '' ? $match[2] : ($match[3] !== '' ? $match[3] : ($match[4] ?? ''));
                $attrs[strtolower($match[1])] = $value;
            }
        }
        return $attrs;
    }

    // ----- MarkdownV2 -----

    /** @return array{0: string, 1: array} */
    private function parseMarkdownV2(string $md, int $depth = 0): array
    {
        if ($depth > 32) {
            throw TelegramApiException::badRequest("can't parse entities: markup is nested too deeply");
        }
        $chars = preg_split('//u', $md, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $n = count($chars);
        $out = '';
        $outLen = 0;
        $entities = [];
        $i = 0;

        while ($i < $n) {
            $ch = $chars[$i];

            if ($ch === '\\') {
                if ($i + 1 < $n && ord($chars[$i + 1]) <= 126) {
                    $out .= $chars[$i + 1];
                    $outLen += $this->utf16Len($chars[$i + 1]);
                    $i += 2;
                    continue;
                }
                throw TelegramApiException::badRequest("can't parse entities: character '\\' is reserved and must be escaped");
            }

            $mark = null;
            if ($ch === '*') {
                $mark = ['*', 'bold'];
            } elseif ($ch === '_' && ($chars[$i + 1] ?? '') === '_') {
                $mark = ['__', 'underline'];
            } elseif ($ch === '_') {
                $mark = ['_', 'italic'];
            } elseif ($ch === '~') {
                $mark = ['~', 'strikethrough'];
            } elseif ($ch === '|' && ($chars[$i + 1] ?? '') === '|') {
                $mark = ['||', 'spoiler'];
            }

            if ($mark !== null) {
                [$delim, $type] = $mark;
                $pos = $this->findClosingDelimiter($chars, $i + strlen($delim), $delim);
                if ($pos === null) {
                    throw TelegramApiException::badRequest("can't parse entities: can't find end of the {$type} entity");
                }
                $inner = implode('', array_slice($chars, $i + strlen($delim), $pos - $i - strlen($delim)));
                [$innerText, $innerEntities] = $this->parseMarkdownV2($inner, $depth + 1);
                $offset = $outLen;
                $out .= $innerText;
                $outLen += $this->utf16Len($innerText);
                foreach ($innerEntities as $e) {
                    $e['offset'] += $offset;
                    $entities[] = $e;
                }
                $entities[] = ['type' => $type, 'offset' => $offset, 'length' => $outLen - $offset];
                $i = $pos + strlen($delim);
                continue;
            }

            if ($ch === '`') {
                if (($chars[$i + 1] ?? '') === '`' && ($chars[$i + 2] ?? '') === '`') {
                    $j = $i + 3;
                    $lang = '';
                    while ($j < $n) {
                        if ($chars[$j] === '`' && ($chars[$j + 1] ?? '') === '`' && ($chars[$j + 2] ?? '') === '`') {
                            break;
                        }
                        if ($chars[$j] === "\n") {
                            if ($lang !== '') {
                                $j++;
                                break;
                            }
                        }
                        $lang .= $chars[$j];
                        $j++;
                    }
                    $lang = trim($lang);
                    $end = $j;
                    while ($end + 2 < $n && !($chars[$end] === '`' && $chars[$end + 1] === '`' && $chars[$end + 2] === '`')) {
                        $end++;
                    }
                    if ($end + 2 >= $n) {
                        throw TelegramApiException::badRequest("can't parse entities: can't find end of the pre entity");
                    }
                    $code = implode('', array_slice($chars, $j, $end - $j));
                    $offset = $outLen;
                    $out .= $code;
                    $outLen += $this->utf16Len($code);
                    $ent = ['type' => 'pre', 'offset' => $offset, 'length' => $outLen - $offset];
                    if ($lang !== '') {
                        $ent['language'] = $lang;
                    }
                    $entities[] = $ent;
                    $i = $end + 3;
                    continue;
                }

                $end = $i + 1;
                while ($end < $n && $chars[$end] !== '`') {
                    if ($chars[$end] === '\\' && $end + 1 < $n) {
                        $end++;
                    }
                    $end++;
                }
                if ($end >= $n) {
                    throw TelegramApiException::badRequest("can't parse entities: can't find end of the code entity");
                }
                $code = implode('', array_slice($chars, $i + 1, $end - $i - 1));
                $code = (string) preg_replace('/\\\\(.)/us', '$1', $code);
                $offset = $outLen;
                $out .= $code;
                $outLen += $this->utf16Len($code);
                $entities[] = ['type' => 'code', 'offset' => $offset, 'length' => $outLen - $offset];
                $i = $end + 1;
                continue;
            }

            $isEmoji = false;
            $labelStart = null;
            if ($ch === '[') {
                $labelStart = $i + 1;
            } elseif ($ch === '!' && ($chars[$i + 1] ?? '') === '[') {
                $isEmoji = true;
                $labelStart = $i + 2;
            }

            if ($labelStart !== null) {
                $closeLabel = $this->findClosingBracket($chars, $labelStart);
                if ($closeLabel !== null && ($chars[$closeLabel + 1] ?? '') === '(') {
                    $closeUrl = $this->findClosingParen($chars, $closeLabel + 2);
                    if ($closeUrl !== null) {
                        $label = implode('', array_slice($chars, $labelStart, $closeLabel - $labelStart));
                        $url = implode('', array_slice($chars, $closeLabel + 2, $closeUrl - $closeLabel - 2));
                        $url = (string) preg_replace('/\\\\(.)/us', '$1', $url);
                        [$labelText, $labelEntities] = $this->parseMarkdownV2($label, $depth + 1);
                        $offset = $outLen;
                        $out .= $labelText;
                        $outLen += $this->utf16Len($labelText);
                        foreach ($labelEntities as $e) {
                            $e['offset'] += $offset;
                            $entities[] = $e;
                        }
                        if ($isEmoji) {
                            if (!preg_match('#^tg://emoji\?id=(-?\d+)$#', $url, $mm)) {
                                throw TelegramApiException::badRequest("can't parse entities: invalid custom emoji link");
                            }
                            $entities[] = [
                                'type' => 'custom_emoji',
                                'offset' => $offset,
                                'length' => $outLen - $offset,
                                'custom_emoji_id' => $mm[1],
                            ];
                        } else {
                            $entities[] = ['type' => 'text_link', 'offset' => $offset, 'length' => $outLen - $offset, 'url' => $url];
                        }
                        $i = $closeUrl + 1;
                        continue;
                    }
                }
            }

            if ($ch === '>' && ($i === 0 || $chars[$i - 1] === "\n")) {
                $lines = [];
                $j = $i;
                while ($j < $n && $chars[$j] === '>') {
                    $lineStart = $j + 1;
                    $lineEnd = $lineStart;
                    while ($lineEnd < $n && $chars[$lineEnd] !== "\n") {
                        $lineEnd++;
                    }
                    $line = implode('', array_slice($chars, $lineStart, $lineEnd - $lineStart));
                    $lines[] = ltrim($line, ' ');
                    $j = $lineEnd;
                    if ($j < $n && $chars[$j] === "\n" && ($chars[$j + 1] ?? '') === '>') {
                        $j++;
                        continue;
                    }
                    break;
                }
                $innerMd = implode("\n", $lines);
                [$innerText, $innerEntities] = $this->parseMarkdownV2($innerMd, $depth + 1);
                $offset = $outLen;
                $out .= $innerText;
                $outLen += $this->utf16Len($innerText);
                foreach ($innerEntities as $e) {
                    $e['offset'] += $offset;
                    $entities[] = $e;
                }
                $entities[] = ['type' => 'blockquote', 'offset' => $offset, 'length' => $outLen - $offset];
                $i = $j;
                continue;
            }

            $out .= $ch;
            $outLen += $this->utf16Len($ch);
            $i++;
        }

        return [$out, $entities];
    }

    private function findClosingDelimiter(array $chars, int $from, string $delim): ?int
    {
        $n = count($chars);
        $dlen = strlen($delim);
        if ($dlen === 1) {
            for ($k = $from; $k < $n; $k++) {
                if ($chars[$k] === '\\') {
                    $k++;
                    continue;
                }
                if ($chars[$k] === $delim) {
                    return $k;
                }
            }
            return null;
        }
        for ($k = $from; $k < $n - 1; $k++) {
            if ($chars[$k] === '\\') {
                $k++;
                continue;
            }
            if ($chars[$k] === $delim[0] && $chars[$k + 1] === $delim[1]) {
                return $k;
            }
        }
        return null;
    }

    private function findClosingBracket(array $chars, int $from): ?int
    {
        $depth = 0;
        $n = count($chars);
        for ($k = $from; $k < $n; $k++) {
            if ($chars[$k] === '\\') {
                $k++;
                continue;
            }
            if ($chars[$k] === '[') {
                $depth++;
            } elseif ($chars[$k] === ']') {
                if ($depth === 0) {
                    return $k;
                }
                $depth--;
            }
        }
        return null;
    }

    private function findClosingParen(array $chars, int $from): ?int
    {
        $depth = 0;
        $n = count($chars);
        for ($k = $from; $k < $n; $k++) {
            if ($chars[$k] === '\\') {
                $k++;
                continue;
            }
            if ($chars[$k] === '(') {
                $depth++;
            } elseif ($chars[$k] === ')') {
                if ($depth === 0) {
                    return $k;
                }
                $depth--;
            }
        }
        return null;
    }

    // ----- legacy Markdown -----

    /** @return array{0: string, 1: array} */
    private function parseMarkdownLegacy(string $md, int $depth = 0): array
    {
        if ($depth > 32) {
            return [$md, []];
        }
        $chars = preg_split('//u', $md, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $n = count($chars);
        $out = '';
        $outLen = 0;
        $entities = [];
        $i = 0;

        while ($i < $n) {
            $ch = $chars[$i];

            if ($ch === '`' && ($chars[$i + 1] ?? '') === '`' && ($chars[$i + 2] ?? '') === '`') {
                $end = $i + 3;
                while ($end + 2 < $n && !($chars[$end] === '`' && $chars[$end + 1] === '`' && $chars[$end + 2] === '`')) {
                    $end++;
                }
                if ($end + 2 >= $n) {
                    return [$md, []];
                }
                $code = implode('', array_slice($chars, $i + 3, $end - $i - 3));
                $offset = $outLen;
                $out .= $code;
                $outLen += $this->utf16Len($code);
                $entities[] = ['type' => 'pre', 'offset' => $offset, 'length' => $outLen - $offset];
                $i = $end + 3;
                continue;
            }

            if ($ch === '`') {
                $end = $i + 1;
                while ($end < $n && $chars[$end] !== '`') {
                    $end++;
                }
                if ($end >= $n) {
                    return [$md, []];
                }
                $code = implode('', array_slice($chars, $i + 1, $end - $i - 1));
                $offset = $outLen;
                $out .= $code;
                $outLen += $this->utf16Len($code);
                $entities[] = ['type' => 'code', 'offset' => $offset, 'length' => $outLen - $offset];
                $i = $end + 1;
                continue;
            }

            if ($ch === '[') {
                $closeLabel = $this->findClosingBracket($chars, $i + 1);
                if ($closeLabel !== null && ($chars[$closeLabel + 1] ?? '') === '(') {
                    $closeUrl = $this->findClosingParen($chars, $closeLabel + 2);
                    if ($closeUrl !== null) {
                        $label = implode('', array_slice($chars, $i + 1, $closeLabel - $i - 1));
                        $url = implode('', array_slice($chars, $closeLabel + 2, $closeUrl - $closeLabel - 2));
                        [$labelText, $labelEntities] = $this->parseMarkdownLegacy($label, $depth + 1);
                        $offset = $outLen;
                        $out .= $labelText;
                        $outLen += $this->utf16Len($labelText);
                        foreach ($labelEntities as $e) {
                            $e['offset'] += $offset;
                            $entities[] = $e;
                        }
                        $entities[] = ['type' => 'text_link', 'offset' => $offset, 'length' => $outLen - $offset, 'url' => $url];
                        $i = $closeUrl + 1;
                        continue;
                    }
                }
            }

            if ($ch === '*' || $ch === '_') {
                $type = $ch === '*' ? 'bold' : 'italic';
                $end = $i + 1;
                while ($end < $n && $chars[$end] !== $ch) {
                    $end++;
                }
                if ($end < $n && $end > $i + 1) {
                    $inner = implode('', array_slice($chars, $i + 1, $end - $i - 1));
                    [$innerText, $innerEntities] = $this->parseMarkdownLegacy($inner, $depth + 1);
                    $offset = $outLen;
                    $out .= $innerText;
                    $outLen += $this->utf16Len($innerText);
                    foreach ($innerEntities as $e) {
                        $e['offset'] += $offset;
                        $entities[] = $e;
                    }
                    $entities[] = ['type' => $type, 'offset' => $offset, 'length' => $outLen - $offset];
                    $i = $end + 1;
                    continue;
                }
            }

            $out .= $ch;
            $outLen += $this->utf16Len($ch);
            $i++;
        }

        return [$out, $entities];
    }

    // ------------------------------------------------------------------
    // Media helpers
    // ------------------------------------------------------------------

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
            [$caption, $captionEntities] = $this->parseTextEntities(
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

    // ------------------------------------------------------------------
    // Polls
    // ------------------------------------------------------------------

    /**
     * Validate and persist a poll. Returns ['poll_id' => int, 'poll' => Poll object].
     *
     * @param array<string,mixed> $input
     * @return array{poll_id: int, poll: array<string,mixed>}
     */
    public function buildPoll(array $input, int $chatId): array
    {
        $question = trim((string) ($input['question'] ?? ''));
        if ($question === '' || mb_strlen($question) > 300) {
            throw TelegramApiException::badRequest('poll question must be 1-300 characters');
        }
        [$questionText, $questionEntities] = $this->parseTextEntities(
            $question,
            isset($input['question_parse_mode']) && is_string($input['question_parse_mode']) ? $input['question_parse_mode'] : null,
            isset($input['question_entities']) && is_array($input['question_entities']) ? $input['question_entities'] : null
        );

        $optionsIn = $input['options'] ?? null;
        if (!is_array($optionsIn) || count($optionsIn) < 2 || count($optionsIn) > 12) {
            throw TelegramApiException::badRequest('poll must contain 2-12 options');
        }
        $options = [];
        foreach (array_values($optionsIn) as $i => $opt) {
            if (!is_array($opt) || !isset($opt['text'])) {
                throw TelegramApiException::badRequest('poll option text is empty');
            }
            $optText = (string) $opt['text'];
            if ($optText === '' || mb_strlen($optText) > 100) {
                throw TelegramApiException::badRequest('poll option text must be 1-100 characters');
            }
            [$t, $e] = $this->parseTextEntities(
                $optText,
                isset($opt['text_parse_mode']) && is_string($opt['text_parse_mode']) ? $opt['text_parse_mode'] : null,
                isset($opt['text_entities']) && is_array($opt['text_entities']) ? $opt['text_entities'] : null
            );
            $option = [
                'persistent_id' => (string) ($i + 1),
                'text' => $t,
                'voter_count' => 0,
            ];
            if ($e) {
                $option['text_entities'] = $e;
            }
            if (isset($opt['media']) && is_array($opt['media'])) {
                $option['media'] = $opt['media'];
            }
            $options[] = $option;
        }

        $type = strtolower((string) ($input['type'] ?? 'regular'));
        if (!in_array($type, ['regular', 'quiz'], true)) {
            throw TelegramApiException::badRequest("can't parse poll type: must be regular or quiz");
        }
        $correctIds = [];
        if (isset($input['correct_option_ids']) && is_array($input['correct_option_ids'])) {
            foreach ($input['correct_option_ids'] as $cid) {
                $cid = (int) $cid;
                if ($cid < 0 || $cid >= count($options)) {
                    throw TelegramApiException::badRequest('correct option id is out of range');
                }
                $correctIds[] = $cid;
            }
            $correctIds = array_values(array_unique($correctIds));
        }
        if ($type === 'quiz' && $correctIds === []) {
            throw TelegramApiException::badRequest('quiz polls must have a correct option');
        }
        if ($type === 'regular' && $correctIds !== []) {
            throw TelegramApiException::badRequest('correct option ids can be set only for quiz polls');
        }
        if (count($correctIds) > 1 && empty($input['allows_multiple_answers'])) {
            throw TelegramApiException::badRequest('multiple correct options require allows_multiple_answers');
        }

        $openPeriod = isset($input['open_period']) ? (int) $input['open_period'] : null;
        $closeDate = isset($input['close_date']) ? (int) $input['close_date'] : null;
        if ($openPeriod !== null && $closeDate !== null) {
            throw TelegramApiException::badRequest('open_period and close_date cannot be used together');
        }
        if ($openPeriod !== null && ($openPeriod < 5 || $openPeriod > 600)) {
            throw TelegramApiException::badRequest('open_period must be between 5 and 600 seconds');
        }
        if ($closeDate !== null && ($closeDate < time() + 5 || $closeDate > time() + 600)) {
            throw TelegramApiException::badRequest('close_date must be 5-600 seconds from now');
        }

        $anonymous = array_key_exists('is_anonymous', $input) ? (bool) $input['is_anonymous'] : true;
        $multiple = !empty($input['allows_multiple_answers']);
        $revoting = array_key_exists('allows_revoting', $input) ? (bool) $input['allows_revoting'] : true;
        $membersOnly = !empty($input['members_only']);
        $isClosed = !empty($input['is_closed']);

        $explanation = null;
        $explanationEntities = null;
        if (isset($input['explanation']) && $input['explanation'] !== '') {
            [$explanation, $explanationEntities] = $this->parseTextEntities(
                (string) $input['explanation'],
                isset($input['explanation_parse_mode']) && is_string($input['explanation_parse_mode']) ? $input['explanation_parse_mode'] : null,
                isset($input['explanation_entities']) && is_array($input['explanation_entities']) ? $input['explanation_entities'] : null
            );
        }
        $description = null;
        $descriptionEntities = null;
        if (isset($input['description']) && $input['description'] !== '') {
            [$description, $descriptionEntities] = $this->parseTextEntities(
                (string) $input['description'],
                isset($input['description_parse_mode']) && is_string($input['description_parse_mode']) ? $input['description_parse_mode'] : null,
                isset($input['description_entities']) && is_array($input['description_entities']) ? $input['description_entities'] : null
            );
        }

        $row = [
            'chat_id' => $chatId,
            'question' => $questionText,
            'question_entities' => $questionEntities ? $this->json($questionEntities) : null,
            'options' => $this->json($options),
            'total_voter_count' => 0,
            'is_anonymous' => $anonymous ? 1 : 0,
            'type' => $type,
            'allows_multiple_answers' => $multiple ? 1 : 0,
            'allows_revoting' => $revoting ? 1 : 0,
            'members_only' => $membersOnly ? 1 : 0,
            'correct_option_id' => $correctIds[0] ?? null,
            'correct_option_ids' => $correctIds ? $this->json($correctIds) : null,
            'explanation' => $explanation,
            'explanation_entities' => $explanationEntities ? $this->json($explanationEntities) : null,
            'explanation_media' => isset($input['explanation_media']) && is_array($input['explanation_media']) ? $this->json($input['explanation_media']) : null,
            'description' => $description,
            'description_entities' => $descriptionEntities ? $this->json($descriptionEntities) : null,
            'open_period' => $openPeriod,
            'close_date' => $closeDate ?? ($openPeriod !== null ? time() + $openPeriod : null),
            'country_codes' => isset($input['country_codes']) && is_array($input['country_codes']) ? $this->json($input['country_codes']) : null,
            'is_closed' => $isClosed ? 1 : 0,
            'created_at' => now(),
        ];

        $pollId = (int) $this->db->table('polls')->insert($row);
        $stored = $this->db->table('polls')->where('id', $pollId)->first();
        $poll = $this->ser->poll($stored);

        // Attach optional non-persistent poll media for the outgoing object.
        if (isset($input['media']) && is_array($input['media'])) {
            $poll['media'] = $input['media'];
        }

        return ['poll_id' => $pollId, 'poll' => $poll];
    }

    // ------------------------------------------------------------------
    // Checklists
    // ------------------------------------------------------------------

    /** @return array<string,mixed> Checklist object */
    public function buildChecklist(mixed $input): array
    {
        if (!is_array($input)) {
            throw TelegramApiException::badRequest("can't parse checklist");
        }
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 256) {
            throw TelegramApiException::badRequest('checklist title must be 1-256 characters');
        }
        [$titleText, $titleEntities] = $this->parseTextEntities(
            $title,
            isset($input['parse_mode']) && is_string($input['parse_mode']) ? $input['parse_mode'] : null,
            isset($input['title_entities']) && is_array($input['title_entities']) ? $input['title_entities'] : null
        );

        $tasksIn = $input['tasks'] ?? null;
        if (!is_array($tasksIn) || count($tasksIn) < 1 || count($tasksIn) > 100) {
            throw TelegramApiException::badRequest('checklist must contain 1-100 tasks');
        }
        $tasks = [];
        $seen = [];
        foreach ($tasksIn as $t) {
            if (!is_array($t)) {
                throw TelegramApiException::badRequest("can't parse checklist task");
            }
            $id = (int) ($t['id'] ?? 0);
            if ($id < 1 || isset($seen[$id])) {
                throw TelegramApiException::badRequest('invalid checklist task id');
            }
            $seen[$id] = true;
            $text = trim((string) ($t['text'] ?? ''));
            if ($text === '' || mb_strlen($text) > 100) {
                throw TelegramApiException::badRequest('checklist task text must be 1-100 characters');
            }
            [$tt, $te] = $this->parseTextEntities(
                $text,
                isset($t['parse_mode']) && is_string($t['parse_mode']) ? $t['parse_mode'] : null,
                isset($t['text_entities']) && is_array($t['text_entities']) ? $t['text_entities'] : null
            );
            $task = ['id' => $id, 'text' => $tt];
            if ($te) {
                $task['text_entities'] = $te;
            }
            $tasks[] = $task;
        }

        $out = ['title' => $titleText, 'tasks' => $tasks];
        if ($titleEntities) {
            $out['title_entities'] = $titleEntities;
        }
        if (!empty($input['others_can_add_tasks'])) {
            $out['others_can_add_tasks'] = true;
        }
        if (!empty($input['others_can_mark_tasks_as_done'])) {
            $out['others_can_mark_tasks_as_done'] = true;
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Rich messages
    // ------------------------------------------------------------------

    /** @return array<string,mixed> RichMessage object */
    public function buildRichMessage(mixed $input): array
    {
        if (!is_array($input)) {
            throw TelegramApiException::badRequest("can't parse rich_message");
        }
        $blocks = $input['blocks'] ?? null;
        if (!is_array($blocks) || $blocks === []) {
            $source = $input['html'] ?? $input['markdown'] ?? null;
            if (!is_string($source) || $source === '') {
                throw TelegramApiException::badRequest('rich_message must contain blocks or html/markdown');
            }
            $blocks = [['type' => 'paragraph', 'text' => $source]];
        }
        foreach ($blocks as $block) {
            if (!is_array($block) || !isset($block['type']) || !is_string($block['type'])) {
                throw TelegramApiException::badRequest("can't parse rich_message blocks");
            }
        }
        $out = ['blocks' => array_values($blocks)];
        if (!empty($input['is_rtl'])) {
            $out['is_rtl'] = true;
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Forward / copy
    // ------------------------------------------------------------------

    /** Build a MessageOrigin object for a forwarded message. */
    public function forwardOrigin(array $source, int $botId): array
    {
        $date = (int) ($source['date'] ?: time());
        if (!empty($source['sender_chat_id'])) {
            $chat = $this->ser->findChat((int) $source['sender_chat_id']);
            if ($chat && $chat['type'] === 'channel') {
                $origin = [
                    'type' => 'channel',
                    'date' => $date,
                    'chat' => $this->ser->chat($chat),
                    'message_id' => (int) $source['message_id'],
                ];
            } else {
                $origin = [
                    'type' => 'chat',
                    'date' => $date,
                    'sender_chat' => $chat ? $this->ser->chat($chat) : ['id' => (int) $source['sender_chat_id'], 'type' => 'supergroup'],
                ];
            }
            if (!empty($source['author_signature'])) {
                $origin['author_signature'] = (string) $source['author_signature'];
            }
            return $origin;
        }

        $sender = $this->ser->findUser((int) ($source['sender_id'] ?? 0));
        if ($sender) {
            return [
                'type' => 'user',
                'date' => $date,
                'sender_user' => $this->ser->user($sender),
            ];
        }
        return [
            'type' => 'hidden_user',
            'date' => $date,
            'sender_user_name' => 'Telegram User',
        ];
    }

    /**
     * Forward one message row into the target chat. Returns the new messages row.
     */
    public function forwardOne(array $source, int $toChatId, int $botId, Request $r, ?array $options = null): array
    {
        $options ??= [];
        $payload = $this->buildSendPayload($r, $toChatId, $botId, $opts);
        // buildSendPayload sets ephemeral/suggested options; forwards don't use ephemeral params.
        unset($opts['ephemeral'], $opts['suggested_post']);

        $payload['forward_origin'] = $this->forwardOrigin($source, $botId);
        if (!empty($source['content_type']) && $source['content_type'] !== 'text') {
            $payload['content_data'] = json_decode_array($source['content_data'] ?? null, []);
            $payload['text'] = $source['text'] ?? null;
            $payload['caption'] = $source['caption'] ?? null;
            $payload['entities'] = json_decode_array($source['entities'] ?? null, []) ?: null;
            $payload['caption_entities'] = json_decode_array($source['caption_entities'] ?? null, []) ?: null;
            $payload['show_caption_above_media'] = !empty($source['show_caption_above_media']);
            $payload['has_media_spoiler'] = !empty($source['has_media_spoiler']);
            $contentType = (string) $source['content_type'];
        } else {
            $payload['text'] = $source['text'] ?? '';
            $payload['entities'] = json_decode_array($source['entities'] ?? null, []) ?: null;
            $contentType = 'text';
        }
        $payload['author_signature'] = $source['author_signature'] ?? null;
        $payload['via_bot_id'] = $source['via_bot_id'] ?? null;
        if (!empty($source['media_group_id'])) {
            $payload['media_group_id'] = null; // forwarded messages start a new album-less message
        }

        $row = $this->createMessage($toChatId, $botId, $contentType, $payload, $opts);
        return $row;
    }

    /**
     * Copy one message row into the target chat (no forward origin). Returns the new messages row.
     */
    public function copyOne(array $source, int $toChatId, int $botId, Request $r, bool $removeCaption = false, ?array $override = null): array
    {
        $override ??= [];
        $payload = $this->buildSendPayload($r, $toChatId, $botId, $opts);
        unset($opts['ephemeral'], $opts['suggested_post']);

        $contentType = (string) ($source['content_type'] ?: 'text');
        if ($contentType !== 'text') {
            $payload['content_data'] = json_decode_array($source['content_data'] ?? null, []);
        }
        $payload['text'] = $source['text'] ?? null;
        $payload['entities'] = json_decode_array($source['entities'] ?? null, []) ?: null;
        $payload['caption'] = $source['caption'] ?? null;
        $payload['caption_entities'] = json_decode_array($source['caption_entities'] ?? null, []) ?: null;
        $payload['show_caption_above_media'] = !empty($source['show_caption_above_media']);
        $payload['has_media_spoiler'] = !empty($source['has_media_spoiler']);

        if ($removeCaption) {
            $payload['caption'] = null;
            $payload['caption_entities'] = null;
        }

        // copyMessage caption override (parse caption_entities with the requested parse_mode)
        if (array_key_exists('caption', $override) && $override['caption'] !== null) {
            [$cap, $capEnt] = $this->parseTextEntities(
                (string) $override['caption'],
                isset($override['parse_mode']) && is_string($override['parse_mode']) ? $override['parse_mode'] : null,
                isset($override['caption_entities']) && is_array($override['caption_entities']) ? $override['caption_entities'] : null
            );
            if (mb_strlen($cap) > 1024) {
                throw TelegramApiException::badRequest('message caption is too long');
            }
            $payload['caption'] = $cap;
            $payload['caption_entities'] = $capEnt;
        }
        if (array_key_exists('show_caption_above_media', $override) && $override['show_caption_above_media'] !== null) {
            $payload['show_caption_above_media'] = !empty($override['show_caption_above_media']);
        }

        return $this->createMessage($toChatId, $botId, $contentType, $payload, $opts);
    }

    // ------------------------------------------------------------------
    // Ephemeral message helpers
    // ------------------------------------------------------------------

    /**
     * Find an ephemeral message by (chat_id, receiver_user_id, ephemeral_message_id).
     *
     * @return array{chat: array<string,mixed>, meta: array<string,mixed>, message: ?array<string,mixed>}
     */
    public function findEphemeral(Request $r, int $botId): array
    {
        $chat = $this->access->requireChat($this->access->resolveChatId(
            is_int($r->input('chat_id')) ? $r->input('chat_id') : (string) $r->input('chat_id')
        ));
        $this->access->requireBotMember($chat, $botId);

        $receiverId = (int) $r->input('receiver_user_id');
        $ephemeralId = (int) $r->input('ephemeral_message_id');

        $meta = $this->db->table('ephemeral_messages')
            ->where('chat_id', $chat['id'])
            ->where('ephemeral_message_id', $ephemeralId)
            ->where('receiver_user_id', $receiverId)
            ->whereNull('deleted_at')
            ->first();
        if (!$meta) {
            throw TelegramApiException::badRequest('message not found');
        }
        $message = $this->db->table('messages')
            ->where('chat_id', $chat['id'])
            ->where('ephemeral_message_id', $ephemeralId)
            ->where('is_ephemeral', 1)
            ->whereNull('deleted_at')
            ->first();

        return ['chat' => $chat, 'meta' => $meta, 'message' => $message];
    }

    /**
     * Apply edits to both the messages row and the ephemeral_messages mirror.
     *
     * @param array<string,mixed> $changes column => value (arrays allowed for JSON columns)
     */
    public function updateEphemeral(array $found, array $changes): void
    {
        $metaChanges = [];
        foreach (['text', 'caption', 'entities' => 'entities', 'caption_entities', 'reply_markup', 'link_preview_options', 'content_data', 'content_type'] as $col) {
            if (array_key_exists($col, $changes)) {
                $value = $changes[$col];
                $metaChanges[$col] = in_array($col, ['entities', 'caption_entities', 'reply_markup', 'link_preview_options', 'content_data'], true)
                    ? ($value === null ? null : $this->json($value))
                    : $value;
            }
        }
        $metaChanges['updated_at'] = now();
        $this->db->table('ephemeral_messages')->where('id', $found['meta']['id'])->update($metaChanges);

        if ($found['message']) {
            $rowChanges = $changes;
            foreach (['entities', 'caption_entities', 'reply_markup', 'link_preview_options', 'content_data'] as $col) {
                if (array_key_exists($col, $rowChanges) && is_array($rowChanges[$col])) {
                    $rowChanges[$col] = $this->json($rowChanges[$col]);
                }
            }
            $this->db->table('messages')->where('id', $found['message']['id'])->update($rowChanges);
        }
    }

    // ------------------------------------------------------------------
    // Edit helpers
    // ------------------------------------------------------------------

    /**
     * Resolve the edit target from chat_id+message_id or inline_message_id.
     * Returns ['inline' => true] for inline edits, otherwise chat/member/message rows.
     *
     * @return array<string,mixed>
     */
    public function resolveEditTarget(Request $r, int $botId): array
    {
        $inline = $this->str($r, 'inline_message_id');
        if ($inline !== null) {
            return ['inline' => true];
        }

        $chatRaw = $r->input('chat_id');
        $messageId = $this->intVal($r, 'message_id');
        if ($chatRaw === null || $chatRaw === '' || $messageId === null) {
            throw TelegramApiException::badRequest('chat_id and message_id are required');
        }

        $chat = $this->access->requireChat(is_int($chatRaw) ? $chatRaw : (string) $chatRaw);
        $member = $this->access->requireBotMember($chat, $botId);
        $message = $this->access->messageByApiId((int) $chat['id'], $messageId);
        if (!$message) {
            throw TelegramApiException::badRequest('message to edit not found');
        }

        $isOwn = (int) ($message['sender_id'] ?? 0) === $botId && empty($message['sender_chat_id']);
        if (!$isOwn && !$this->access->hasPermission($member, 'can_edit_messages')) {
            throw TelegramApiException::badRequest("message can't be edited");
        }

        return [
            'inline' => false,
            'chat' => $chat,
            'member' => $member,
            'message' => $message,
            'chat_id' => (int) $chat['id'],
            'message_id' => $messageId,
        ];
    }

    /**
     * True when every requested change already matches the stored message.
     */
    public function isUnchanged(array $message, array $changes): bool
    {
        $jsonCols = ['entities', 'caption_entities', 'reply_markup', 'link_preview_options', 'content_data'];
        foreach ($changes as $col => $value) {
            $current = $message[$col] ?? null;
            if (in_array($col, $jsonCols, true)) {
                $curArr = $this->decodeNullableJson($current);
                $newArr = is_array($value) ? $value : $this->decodeNullableJson($value);
                if ($curArr != $newArr) {
                    return false;
                }
                continue;
            }
            if ($current === null && $value === null) {
                continue;
            }
            if ((string) $current !== (string) $value) {
                return false;
            }
        }
        return true;
    }

    private function decodeNullableJson(mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_array($value)) {
            return $value;
        }
        $decoded = json_decode((string) $value, true);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
    }

    /**
     * Persist message changes, set edit_date, queue the edited update and return the fresh row.
     */
    public function applyEdit(array $messageRow, array $changes): array
    {
        $jsonCols = ['entities', 'caption_entities', 'reply_markup', 'link_preview_options', 'content_data', 'forward_origin', 'quote', 'external_reply', 'reply_to_story', 'extra'];
        foreach ($jsonCols as $col) {
            if (array_key_exists($col, $changes) && is_array($changes[$col])) {
                $changes[$col] = $this->json($changes[$col]);
            }
        }
        $changes['edit_date'] = time();

        $this->db->table('messages')->where('id', $messageRow['id'])->update($changes);
        $fresh = $this->db->table('messages')->where('id', $messageRow['id'])->first() ?? $messageRow;
        $this->queue->queueMessage($fresh, true);
        return $fresh;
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
