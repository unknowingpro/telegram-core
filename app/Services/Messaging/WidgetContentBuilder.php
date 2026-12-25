<?php
declare(strict_types=1);

namespace App\Services\Messaging;

use App\Core\Database;
use App\Core\TelegramApiException;

/**
 * Builds widgets-table rows for widgets attached to inline messages
 * (InputWidgetMessageContent and InputSharedWidgetMessageContent).
 */
class WidgetContentBuilder
{
    use JsonHelper;

    private Database $db;
    private TextEntityParser $parser;

    public function __construct(?Database $db = null, ?TextEntityParser $parser = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->parser = $parser ?? new TextEntityParser();
    }

    /**
     * Create a widgets row when the inline result carries widget input content.
     * Returns null for results whose input_message_content is not a widget.
     *
     * @param array<string,mixed> $result InlineQueryResult
     * @return array<string,mixed>|null widgets table row
     */
    public function inlineWidgetRow(array $result, int $botId, string $inlineMessageId): ?array
    {
        $imc = $result['input_message_content'] ?? null;
        if (!is_array($imc)) {
            return null;
        }
        $hasHtml = array_key_exists('html', $imc);
        $hasWidgetId = array_key_exists('widget_id', $imc);
        if (!$hasHtml && !$hasWidgetId) {
            return null;
        }
        if ($hasHtml && $hasWidgetId) {
            throw TelegramApiException::badRequest("can't parse input_message_content: expected either html or widget_id");
        }

        $widgetId = null;
        if ($hasHtml) {
            $html = $imc['html'];
            if (!is_string($html) || $html === '' || strlen($html) > 32768) {
                throw TelegramApiException::badRequest('widget html must be 1-32768 bytes');
            }
            $compressed = function_exists('gzcompress') ? @gzcompress($html, 9) : false;
            if (is_string($compressed) && strlen($compressed) > 4096) {
                throw TelegramApiException::badRequest('widget html is too large after compression');
            }
            $width = $this->optionalInt($imc, 'width');
            $height = $this->optionalInt($imc, 'height');
            $publicData = $this->optionalData($imc, 'public_data');
            $allowQueries = !empty($imc['allow_queries']);
            $isShared = !empty($imc['is_shared']);
            if ($isShared) {
                $widgetId = 'w_' . bin2hex(random_bytes(12));
                $this->db->table('shared_widgets')->insert([
                    'widget_id' => $widgetId,
                    'bot_id' => $botId,
                    'html' => $html,
                    'width' => $width,
                    'height' => $height,
                    'public_data' => $publicData,
                    'allow_queries' => $allowQueries ? 1 : 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        } else {
            $rawWidgetId = $imc['widget_id'] ?? null;
            if (!is_scalar($rawWidgetId) || (string) $rawWidgetId === '') {
                throw TelegramApiException::badRequest('widget_id is empty');
            }
            $widgetId = (string) $rawWidgetId;
            $shared = $this->db->table('shared_widgets')
                ->where('widget_id', $widgetId)
                ->where('bot_id', $botId)
                ->first();
            if (!$shared) {
                throw TelegramApiException::badRequest('widget not found');
            }
            $html = (string) $shared['html'];
            $width = $shared['width'] !== null ? (int) $shared['width'] : null;
            $height = $shared['height'] !== null ? (int) $shared['height'] : null;
            $publicData = !empty($shared['public_data']) ? (string) $shared['public_data'] : null;
            $allowQueries = !empty($shared['allow_queries']);
            $isShared = true;
        }

        $chatData = $this->optionalData($imc, 'chat_data');

        $caption = null;
        $captionEntities = null;
        if (isset($imc['caption']) && $imc['caption'] !== '') {
            if (!is_string($imc['caption'])) {
                throw TelegramApiException::badRequest("can't parse caption");
            }
            [$caption, $captionEntities] = $this->parser->parseTextEntities(
                $imc['caption'],
                isset($imc['parse_mode']) && is_string($imc['parse_mode']) ? $imc['parse_mode'] : null,
                isset($imc['caption_entities']) && is_array($imc['caption_entities']) ? $imc['caption_entities'] : null
            );
            if (mb_strlen($caption) > 1024) {
                throw TelegramApiException::badRequest('widget caption is too long');
            }
        }

        return [
            'widget_id' => $isShared ? $widgetId : null,
            'bot_id' => $botId,
            'chat_id' => null,
            'message_id' => null,
            'inline_message_id' => $inlineMessageId,
            'is_shared' => $isShared ? 1 : 0,
            'html' => $html,
            'width' => $width,
            'height' => $height,
            'public_data' => $publicData,
            'chat_data' => $chatData,
            'caption' => $caption,
            'caption_entities' => $captionEntities ? $this->encodeJson($captionEntities) : null,
            'show_caption_above_media' => !empty($imc['show_caption_above_media']) ? 1 : 0,
            'allow_queries' => $allowQueries ? 1 : 0,
            'created_at' => now(),
        ];
    }

    /** @param array<string,mixed> $imc */
    private function optionalInt(array $imc, string $field): ?int
    {
        if (!isset($imc[$field]) || $imc[$field] === '') {
            return null;
        }
        if (!is_int($imc[$field]) && !(is_string($imc[$field]) && preg_match('/^-?\d+$/', $imc[$field]) === 1)) {
            throw TelegramApiException::badRequest("can't parse {$field}: Integer expected");
        }
        return (int) $imc[$field];
    }

    /** @param array<string,mixed> $imc */
    private function optionalData(array $imc, string $field): ?string
    {
        if (!array_key_exists($field, $imc) || $imc[$field] === null) {
            return null;
        }
        if (!is_scalar($imc[$field])) {
            throw TelegramApiException::badRequest("can't parse {$field}: String expected");
        }
        $value = (string) $imc[$field];
        if (strlen($value) > 1024) {
            throw TelegramApiException::badRequest($field . ' is too long');
        }
        return $value === '' ? null : $value;
    }
}
