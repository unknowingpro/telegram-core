<?php
declare(strict_types=1);

namespace App\Services\Messaging;

use App\Core\TelegramApiException;

/**
 * Builders for checklist and rich_message content objects.
 */
class RichContentBuilder
{
    private TextEntityParser $parser;

    public function __construct(?TextEntityParser $parser = null)
    {
        $this->parser = $parser ?? new TextEntityParser();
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
    public function buildRichMessage(mixed $input): array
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
        } else {
            $source = $hasHtml ? $input['html'] : $input['markdown'];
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
}
