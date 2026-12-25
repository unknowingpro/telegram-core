<?php
declare(strict_types=1);

namespace App\Services\Messaging;

use App\Core\Request;
use App\Core\TelegramApiException;
use App\Services\BotApi\SpecRegistry;

/**
 * Builders for checklist and rich_message content objects.
 */
class RichContentBuilder
{
    private TextEntityParser $parser;
    private MediaContentBuilder $media;

    public function __construct(?TextEntityParser $parser = null, ?MediaContentBuilder $media = null)
    {
        $this->parser = $parser ?? new TextEntityParser();
        $this->media = $media ?? new MediaContentBuilder();
    }

    /** @return array<string,mixed> Checklist object */
    public function buildChecklist(mixed $input): array
    {
        if (!is_array($input)) {
            throw TelegramApiException::badRequest("can't parse checklist");
        }
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 255) {
            throw TelegramApiException::badRequest('checklist title must be 1-255 characters');
        }
        [$titleText, $titleEntities] = $this->parser->parseTextEntities(
            $title,
            isset($input['parse_mode']) && is_string($input['parse_mode']) ? $input['parse_mode'] : null,
            isset($input['title_entities']) && is_array($input['title_entities']) ? $input['title_entities'] : null
        );

        $tasksIn = $input['tasks'] ?? null;
        if (!is_array($tasksIn) || count($tasksIn) < 1 || count($tasksIn) > 30) {
            throw TelegramApiException::badRequest('checklist must contain 1-30 tasks');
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
            [$tt, $te] = $this->parser->parseTextEntities(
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

    /** @return array<string,mixed> RichMessage object */
    public function buildRichMessage(mixed $input, Request $r, int $botId): array
    {
        if (!is_array($input)) {
            throw TelegramApiException::badRequest("can't parse rich_message");
        }
        $hasBlocks = array_key_exists('blocks', $input) && $input['blocks'] !== null;
        $hasHtml = array_key_exists('html', $input) && $input['html'] !== null;
        $hasMarkdown = array_key_exists('markdown', $input) && $input['markdown'] !== null;
        if ((int) $hasBlocks + (int) $hasHtml + (int) $hasMarkdown !== 1) {
            throw TelegramApiException::badRequest('rich_message must contain exactly one of blocks, html or markdown');
        }
        if ($hasBlocks) {
            $blocks = $input['blocks'];
            if (!is_array($blocks) || $blocks === []) {
                throw TelegramApiException::badRequest('rich_message blocks must be a non-empty array');
            }
            foreach ($blocks as $block) {
                $this->validateBlock($block);
            }
        } else {
            $source = $hasHtml ? $input['html'] : $input['markdown'];
            if (!is_string($source) || $source === '') {
                throw TelegramApiException::badRequest('rich_message ' . ($hasHtml ? 'html' : 'markdown') . ' must be non-empty');
            }
            $blocks = [['type' => 'paragraph', 'text' => $source]];
        }
        $out = ['blocks' => array_values($blocks)];
        if (!empty($input['is_rtl'])) {
            $out['is_rtl'] = true;
        }
        if (!empty($input['skip_entity_detection'])) {
            $out['skip_entity_detection'] = true;
        }
        if (array_key_exists('media', $input) && $input['media'] !== null) {
            $out['media'] = $this->buildMediaAttachments($input['media'], $r, $botId);
        }
        return $out;
    }

    /**
     * Validate InputRichMessageMedia items, resolve every media file and return the stored list.
     *
     * @return array<int, array{id: string, type: string, media: array<int|string, mixed>}>
     */
    private function buildMediaAttachments(mixed $items, Request $r, int $botId): array
    {
        if (!is_array($items) || !array_is_list($items)) {
            throw TelegramApiException::badRequest("can't parse rich_message media: Array of InputRichMessageMedia expected");
        }
        if (count($items) > 50) {
            throw TelegramApiException::badRequest('rich_message media must contain at most 50 items');
        }
        $seen = [];
        $out = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw TelegramApiException::badRequest("can't parse rich_message media");
            }
            $id = $item['id'] ?? null;
            if (!is_string($id) || preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) !== 1) {
                throw TelegramApiException::badRequest("can't parse rich_message media: id must be 1-64 characters A-Z, a-z, 0-9, _ or -");
            }
            if (isset($seen[$id])) {
                throw TelegramApiException::badRequest("can't parse rich_message media: duplicate id \"{$id}\"");
            }
            $seen[$id] = true;

            $mediaIn = $item['media'] ?? null;
            if (!is_array($mediaIn)) {
                throw TelegramApiException::badRequest("can't parse rich_message media: media is empty");
            }
            $type = strtolower((string) ($mediaIn['type'] ?? ''));
            if (!in_array($type, ['animation', 'audio', 'document', 'photo', 'video', 'voice_note'], true)) {
                throw TelegramApiException::badRequest("can't parse rich_message media: unsupported type \"{$type}\"");
            }
            $mediaValue = $mediaIn['media'] ?? null;
            if ($mediaValue === null || $mediaValue === '' || $mediaValue === []) {
                throw TelegramApiException::badRequest("can't parse rich_message media: media is empty");
            }

            // Captions and other properties of the inner InputMedia are ignored by the rich message.
            $built = $this->media->buildMediaContent($type, $mediaIn, $r, $botId);
            $out[] = ['id' => $id, 'type' => $type, 'media' => $built['content_data']];
        }
        return $out;
    }

    /**
     * Validate one InputRichBlock against the pinned spec: the block type must be a known
     * variant and every required field of that variant must be present with a usable value.
     */
    private function validateBlock(mixed $block): void
    {
        if (!is_array($block) || !isset($block['type']) || !is_string($block['type']) || $block['type'] === '') {
            throw TelegramApiException::badRequest("can't parse rich_message blocks");
        }
        $type = $block['type'];
        $schema = $this->blockSchema();
        if (!isset($schema[$type])) {
            throw TelegramApiException::badRequest("can't parse rich_message blocks: unknown block type \"{$type}\"");
        }
        foreach ($schema[$type] as $field => $kind) {
            $value = $block[$field] ?? null;
            if ($value === null || $value === '') {
                throw TelegramApiException::badRequest("can't parse rich_message blocks: field \"{$field}\" is required for block \"{$type}\"");
            }
            if ($kind === 'int') {
                if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
                    throw TelegramApiException::badRequest("can't parse rich_message blocks: field \"{$field}\" must be an integer");
                }
                continue;
            }
            if ($kind === 'blocks' || $kind === 'list_items' || $kind === 'array') {
                if (!is_array($value) || $value === []) {
                    throw TelegramApiException::badRequest("can't parse rich_message blocks: field \"{$field}\" must be a non-empty array");
                }
                if ($kind === 'blocks') {
                    foreach ($value as $child) {
                        $this->validateBlock($child);
                    }
                } elseif ($kind === 'list_items') {
                    foreach ($value as $item) {
                        if (!is_array($item) || !isset($item['blocks']) || !is_array($item['blocks']) || $item['blocks'] === []) {
                            throw TelegramApiException::badRequest("can't parse rich_message blocks: list item blocks are required");
                        }
                        foreach ($item['blocks'] as $child) {
                            $this->validateBlock($child);
                        }
                    }
                }
                continue;
            }
            if ($kind === 'object' && !is_array($value)) {
                throw TelegramApiException::badRequest("can't parse rich_message blocks: field \"{$field}\" must be an object");
            }
            if ($kind === 'text' && is_array($value) && $value === []) {
                throw TelegramApiException::badRequest("can't parse rich_message blocks: field \"{$field}\" must not be empty");
            }
        }
    }

    /** @return array<string, array<string, string>> block type => [required field => kind] */
    private function blockSchema(): array
    {
        static $schema = null;
        if ($schema !== null) {
            return $schema;
        }
        $schema = [];
        $types = [];
        foreach (SpecRegistry::instance()->types() as $type) {
            $types[$type['name']] = $type;
        }
        foreach ($types['inputrichblock']['variants'] ?? [] as $variantName) {
            $variant = $types[$variantName] ?? null;
            if ($variant === null) {
                continue;
            }
            $constant = null;
            $required = [];
            foreach ($variant['fields'] ?? [] as $field) {
                if ($field['name'] === 'type') {
                    if (preg_match('/always “([^”]+)”/u', (string) $field['description'], $match)) {
                        $constant = $match[1];
                    }
                    continue;
                }
                if (empty($field['required'])) {
                    continue;
                }
                $fieldType = (string) $field['type'];
                if ($fieldType === 'Array of InputRichBlock') {
                    $kind = 'blocks';
                } elseif ($fieldType === 'Array of InputRichBlockListItem') {
                    $kind = 'list_items';
                } elseif (str_starts_with($fieldType, 'Array of ')) {
                    $kind = 'array';
                } elseif (strtolower($fieldType) === 'integer') {
                    $kind = 'int';
                } elseif (in_array($fieldType, ['RichText', 'String'], true)) {
                    $kind = 'text';
                } else {
                    $kind = 'object';
                }
                $required[$field['name']] = $kind;
            }
            if ($constant !== null) {
                $schema[$constant] = $required;
            }
        }
        return $schema;
    }
}
