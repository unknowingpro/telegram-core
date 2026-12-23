<?php
declare(strict_types=1);

namespace App\Services\Messaging;

use App\Core\TelegramApiException;

/**
 * Message text entity parser: normalizes explicit entities and parses
 * HTML, MarkdownV2 and legacy Markdown into plain text + MessageEntity lists.
 */
class TextEntityParser
{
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
}
