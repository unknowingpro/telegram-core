<?php
declare(strict_types=1);

namespace App\Services\Messaging;

use App\Core\Database;
use App\Core\TelegramApiException;
use App\Services\BotApi\TelegramSerializer;

/**
 * Validates and persists poll messages, returning the stored Poll object.
 */
class PollBuilder
{
    private Database $db;
    private TelegramSerializer $ser;
    private TextEntityParser $parser;

    public function __construct(?Database $db = null, ?TelegramSerializer $ser = null, ?TextEntityParser $parser = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->ser = $ser ?? new TelegramSerializer($this->db);
        $this->parser = $parser ?? new TextEntityParser();
    }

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
        [$questionText, $questionEntities] = $this->parser->parseTextEntities(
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
            [$t, $e] = $this->parser->parseTextEntities(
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
            [$explanation, $explanationEntities] = $this->parser->parseTextEntities(
                (string) $input['explanation'],
                isset($input['explanation_parse_mode']) && is_string($input['explanation_parse_mode']) ? $input['explanation_parse_mode'] : null,
                isset($input['explanation_entities']) && is_array($input['explanation_entities']) ? $input['explanation_entities'] : null
            );
        }
        $description = null;
        $descriptionEntities = null;
        if (isset($input['description']) && $input['description'] !== '') {
            [$description, $descriptionEntities] = $this->parser->parseTextEntities(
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

    private function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
    }
}
