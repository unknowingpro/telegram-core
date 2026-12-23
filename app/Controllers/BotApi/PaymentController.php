<?php
declare(strict_types=1);

namespace App\Controllers\BotApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\BotApi\MessageStore;

/**
 * Payments controller — invoices, shipping/pre-checkout answers, Stars ledger.
 * Implements the Bot API 10.5 payment methods with local persistence.
 */
class PaymentController extends BotApiController
{
    /** sendInvoice — create a local invoice and send it as an invoice message. */
    public function sendInvoice(Request $request, string $token = ''): Response
    {
        $chat = $this->requireBotChat($request);
        $businessConnectionId = $this->assertBusinessConnection($request);
        $data = $this->invoiceData($request, true);
        $botId = $this->botUserId($request);

        $invoiceId = (int) $this->db->table('invoices')->insert([
            'user_id' => $botId,
            'bot_id' => $botId,
            'chat_id' => (int) $chat['id'],
            'title' => $data['title'],
            'description' => $data['description'],
            'payload' => $data['payload'],
            'currency' => $data['currency'],
            'total_amount' => $data['total_amount'],
            'prices' => json_encode($data['prices'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'max_tip_amount' => $data['max_tip_amount'],
            'suggested_tip_amounts' => $data['suggested_tip_amounts'] !== null
                ? json_encode($data['suggested_tip_amounts'])
                : null,
            'provider_token' => $data['provider_token'],
            'start_parameter' => $data['start_parameter'],
            'subscription_period' => $data['subscription_period'],
            'is_paid' => 0,
            'created_at' => now(),
        ]);

        $invoiceObject = [
            'title' => $data['title'],
            'description' => $data['description'],
            'start_parameter' => $data['start_parameter'],
            'currency' => $data['currency'],
            'total_amount' => $data['total_amount'],
        ];

        $payload = [
            'content_data' => $invoiceObject,
            'message_thread_id' => $this->intParam($request, 'message_thread_id'),
            'business_connection_id' => $businessConnectionId,
            'has_protected_content' => $this->boolParam($request, 'protect_content'),
            'effect_id' => $this->strParam($request, 'message_effect_id'),
        ];
        $replyTo = $this->replyToMessageId($request);
        if ($replyTo !== null) {
            $payload['reply_to_message_id'] = $replyTo;
        }
        if ($request->has('reply_markup')) {
            $payload['reply_markup'] = $this->jsonParam($request, 'reply_markup');
        }

        $row = (new MessageStore($this->db))->create((int) $chat['id'], $botId, $payload, ['content_type' => 'invoice']);
        $this->db->table('invoices')->where('id', $invoiceId)->update(['message_id' => $row['id']]);

        return $this->ok($this->ser->message($row));
    }

    /** createInvoiceLink — store an invoice and return its local payment link. */
    public function createInvoiceLink(Request $request, string $token = ''): Response
    {
        $this->assertBusinessConnection($request);
        $data = $this->invoiceData($request, false);
        $botId = $this->botUserId($request);

        $invoiceId = (int) $this->db->table('invoices')->insert([
            'user_id' => $botId,
            'bot_id' => $botId,
            'chat_id' => null,
            'title' => $data['title'],
            'description' => $data['description'],
            'payload' => $data['payload'],
            'currency' => $data['currency'],
            'total_amount' => $data['total_amount'],
            'prices' => json_encode($data['prices'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'max_tip_amount' => $data['max_tip_amount'],
            'suggested_tip_amounts' => $data['suggested_tip_amounts'] !== null
                ? json_encode($data['suggested_tip_amounts'])
                : null,
            'provider_token' => $data['provider_token'],
            'start_parameter' => $data['start_parameter'],
            'subscription_period' => $data['subscription_period'],
            'is_paid' => 0,
            'created_at' => now(),
        ]);

        $base = rtrim((string) env('APP_URL', 'http://127.0.0.1:8080'), '/');
        return $this->ok($base . '/invoice/' . $data['start_parameter'] . '/' . $invoiceId);
    }

    /** answerShippingQuery — answer a shipping query (records the answer; unknown ids are accepted). */
    public function answerShippingQuery(Request $request, string $token = ''): Response
    {
        $queryId = (string) $this->strParam($request, 'shipping_query_id');
        $ok = $this->boolParam($request, 'ok');
        $options = $request->has('shipping_options') ? $this->arrayParam($request, 'shipping_options') : [];
        $errorMessage = $this->strParam($request, 'error_message');
        $botId = $this->botUserId($request);

        if ($ok) {
            foreach ($options as $option) {
                if (!is_array($option) || !isset($option['id'], $option['title'], $option['prices']) || !is_array($option['prices'])) {
                    throw TelegramApiException::badRequest('shipping_options are invalid');
                }
            }
        }

        $answer = [
            'ok' => $ok,
            'shipping_options' => $ok ? array_values($options) : [],
            'error_message' => $errorMessage,
        ];

        $existing = $this->db->table('shipping_queries')->where('query_id', $queryId)->first();
        if ($existing) {
            $this->assertQueryOwner($existing, $botId);
            $this->db->table('shipping_queries')->where('id', $existing['id'])->update([
                'answered' => 1,
                'answer' => json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
        } else {
            $this->db->table('shipping_queries')->insert([
                'query_id' => $queryId,
                'bot_id' => $botId,
                'answered' => 1,
                'answer' => json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'created_at' => now(),
            ]);
        }

        return $this->ok(true);
    }

    /** answerPreCheckoutQuery — answer a pre-checkout query. */
    public function answerPreCheckoutQuery(Request $request, string $token = ''): Response
    {
        $queryId = (string) $this->strParam($request, 'pre_checkout_query_id');
        $ok = $this->boolParam($request, 'ok');
        $errorMessage = $this->strParam($request, 'error_message');
        $botId = $this->botUserId($request);

        $answer = ['ok' => $ok, 'error_message' => $errorMessage];
        $existing = $this->db->table('pre_checkout_queries')->where('query_id', $queryId)->first();
        if ($existing) {
            $this->assertQueryOwner($existing, $botId);
            $this->db->table('pre_checkout_queries')->where('id', $existing['id'])->update([
                'answered' => 1,
                'answer' => json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
        } else {
            $this->db->table('pre_checkout_queries')->insert([
                'query_id' => $queryId,
                'bot_id' => $botId,
                'answered' => 1,
                'answer' => json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'created_at' => now(),
            ]);
        }

        return $this->ok(true);
    }

    /** getStarTransactions — list the bot's Star transactions. */
    public function getStarTransactions(Request $request, string $token = ''): Response
    {
        $botId = $this->botUserId($request);
        $offset = max(0, (int) $this->intParam($request, 'offset', 0));
        $limit = $this->intParam($request, 'limit', 100) ?? 100;
        if ($limit < 1 || $limit > 100) {
            throw TelegramApiException::badRequest('limit must be between 1 and 100');
        }

        $rows = $this->db->table('star_transactions')
            ->whereRaw('(user_id = ? OR receiver_id = ?)', [$botId, $botId])
            ->orderBy('id', 'DESC')
            ->limit($limit)
            ->offset($offset)
            ->get();

        $transactions = array_map(function (array $row): array {
            $item = [
                'id' => (string) $row['id'],
                'amount' => (int) $row['amount'],
                'date' => (int) (strtotime((string) $row['created_at']) ?: time()),
            ];
            $payload = json_decode_array($row['payload'] ?? null, []);
            if (isset($payload['source']) && is_array($payload['source'])) {
                $item['source'] = $payload['source'];
            }
            if (isset($payload['receiver']) && is_array($payload['receiver'])) {
                $item['receiver'] = $payload['receiver'];
            }
            return $item;
        }, $rows);

        return $this->ok(['transactions' => $transactions]);
    }

    /** refundStarPayment — refund a Star payment, reversing balances and writing ledger rows. */
    public function refundStarPayment(Request $request, string $token = ''): Response
    {
        $userId = (int) $this->intParam($request, 'user_id');
        $chargeId = (string) $this->strParam($request, 'telegram_payment_charge_id');
        $botId = $this->botUserId($request);
        if (!$this->ser->findUser($userId)) {
            throw TelegramApiException::badRequest('user not found');
        }

        // Locate the original charge (by ledger id or payload charge id) when it exists.
        $original = null;
        if (ctype_digit($chargeId)) {
            $original = $this->db->table('star_transactions')->where('id', (int) $chargeId)->first();
        }
        if (!$original) {
            $original = $this->db->table('star_transactions')
                ->whereRaw('payload LIKE ?', ['%' . $chargeId . '%'])
                ->orderBy('id', 'ASC')
                ->first();
        }

        $alreadyRefunded = $this->db->table('star_transactions')
            ->where('type', 'refund')
            ->whereRaw('payload LIKE ?', ['%' . $chargeId . '%'])
            ->exists();
        if ($alreadyRefunded) {
            throw TelegramApiException::badRequest('payment already refunded');
        }

        $amount = $original ? abs((int) $original['amount']) : 0;
        $partner = $original ? (int) ($original['receiver_id'] ?: $original['user_id']) : 0;
        if ($partner === $botId || $partner === 0) {
            $partner = $userId;
        }

        $this->db->transaction(function ($db) use ($userId, $botId, $partner, $amount, $chargeId, $original): void {
            if ($amount > 0) {
                $db->table('users')->where('id', $userId)->increment('star_balance', $amount);
                $bot = $db->table('bot_accounts')->where('user_id', $botId)->first();
                if ($bot) {
                    $db->table('bot_accounts')->where('id', $bot['id'])->increment('star_balance', -$amount);
                }
                $db->table('star_transactions')->insert([
                    'user_id' => $userId,
                    'receiver_id' => $partner,
                    'amount' => $amount,
                    'type' => 'refund',
                    'source' => 'refund_star_payment',
                    'description' => 'Refund for charge ' . $chargeId,
                    'payload' => json_encode([
                        'telegram_payment_charge_id' => $chargeId,
                        'original_transaction_id' => $original['id'] ?? null,
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'created_at' => now(),
                ]);
            } else {
                $db->table('star_transactions')->insert([
                    'user_id' => $userId,
                    'receiver_id' => $botId,
                    'amount' => 0,
                    'type' => 'refund',
                    'source' => 'refund_star_payment',
                    'description' => 'Refund for charge ' . $chargeId,
                    'payload' => json_encode(['telegram_payment_charge_id' => $chargeId], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'created_at' => now(),
                ]);
            }
        });

        return $this->ok(true);
    }

    /**
     * Validate invoice parameters shared by sendInvoice and createInvoiceLink.
     *
     * @return array<string, mixed>
     */
    private function invoiceData(Request $request, bool $forSend): array
    {
        $title = (string) $this->strParam($request, 'title');
        $description = (string) $this->strParam($request, 'description');
        $payload = (string) $this->strParam($request, 'payload');
        $currency = strtoupper((string) $this->strParam($request, 'currency'));
        $prices = $this->arrayParam($request, 'prices');

        if (mb_strlen($title) < 1 || mb_strlen($title) > 32) {
            throw TelegramApiException::badRequest('title must be 1-32 characters');
        }
        if (mb_strlen($description) < 1 || mb_strlen($description) > 255) {
            throw TelegramApiException::badRequest('description must be 1-255 characters');
        }
        if (strlen($payload) < 1 || strlen($payload) > 128) {
            throw TelegramApiException::badRequest('payload must be 1-128 bytes');
        }
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            throw TelegramApiException::badRequest('currency must be a three-letter ISO 4217 code');
        }
        if ($prices === []) {
            throw TelegramApiException::badRequest('prices must be a non-empty array');
        }

        $total = 0;
        $normalizedPrices = [];
        foreach ($prices as $price) {
            if (!is_array($price) || !isset($price['label'], $price['amount']) || !is_numeric($price['amount']) || (int) $price['amount'] < 0) {
                throw TelegramApiException::badRequest('prices are invalid');
            }
            $amount = (int) $price['amount'];
            $total += $amount;
            $normalizedPrices[] = ['label' => (string) $price['label'], 'amount' => $amount];
        }

        $maxTip = $this->intParam($request, 'max_tip_amount');
        if ($maxTip !== null && $maxTip < 0) {
            throw TelegramApiException::badRequest('max_tip_amount must be non-negative');
        }
        $suggestedTips = null;
        if ($request->has('suggested_tip_amounts')) {
            $suggestedTips = $this->arrayParam($request, 'suggested_tip_amounts');
            if ($maxTip === null || $maxTip < 1 || $maxTip > 10000 || count($suggestedTips) > 4) {
                throw TelegramApiException::badRequest('max_tip_amount and suggested_tip_amounts are invalid');
            }
            foreach ($suggestedTips as $tip) {
                if (!is_numeric($tip) || (int) $tip <= 0 || (int) $tip > $maxTip) {
                    throw TelegramApiException::badRequest('suggested_tip_amounts are invalid');
                }
            }
            $suggestedTips = array_map('intval', $suggestedTips);
        }

        $subscriptionPeriod = $this->intParam($request, 'subscription_period');
        if ($subscriptionPeriod !== null && $subscriptionPeriod !== 2592000 && $subscriptionPeriod !== 2678400) {
            throw TelegramApiException::badRequest('subscription_period must be 2592000 (30 days) or 2678400 (31 days)');
        }

        $startParameter = $this->strParam($request, 'start_parameter');
        if ($startParameter === null || $startParameter === '') {
            $startParameter = substr(bin2hex(random_bytes(8)), 0, 16);
        }
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $startParameter)) {
            throw TelegramApiException::badRequest('start_parameter is invalid');
        }

        $providerToken = $this->strParam($request, 'provider_token');
        if ($providerToken !== null && strlen($providerToken) > 0 && !preg_match('/^\d+:[A-Za-z0-9_-]+$/', $providerToken)) {
            // Accept arbitrary non-empty provider tokens only when they look like Telegram provider tokens.
            if ($providerToken !== '' && !preg_match('/^[A-Za-z0-9:_-]{1,255}$/', $providerToken)) {
                throw TelegramApiException::badRequest('provider_token is invalid');
            }
        }

        // Touch the remaining optional flags so they are validated as booleans.
        foreach (['need_name', 'need_phone_number', 'need_email', 'need_shipping_address', 'send_phone_number_to_provider', 'send_email_to_provider', 'is_flexible'] as $flag) {
            if ($request->has($flag)) {
                $this->boolParam($request, $flag);
            }
        }

        return [
            'title' => $title,
            'description' => $description,
            'payload' => $payload,
            'currency' => $currency,
            'prices' => $normalizedPrices,
            'total_amount' => $total,
            'max_tip_amount' => $maxTip,
            'suggested_tip_amounts' => $suggestedTips,
            'provider_token' => $providerToken,
            'start_parameter' => $startParameter,
            'subscription_period' => $subscriptionPeriod,
        ];
    }

    /** Validates an optional business_connection_id against the calling bot. */
    private function assertBusinessConnection(Request $request): ?string
    {
        $id = $this->strParam($request, 'business_connection_id');
        if ($id === null || $id === '') {
            return null;
        }
        $biz = $this->db->table('business_accounts')->where('business_connection_id', $id)->first();
        if (!$biz || (int) $biz['bot_id'] !== $this->botUserId($request)) {
            throw TelegramApiException::badRequest('BusinessConnection not found');
        }
        return $id;
    }

    private function replyToMessageId(Request $request): ?int
    {
        $reply = $this->jsonParam($request, 'reply_parameters');
        if (is_array($reply) && isset($reply['message_id']) && is_numeric($reply['message_id'])) {
            return (int) $reply['message_id'];
        }
        return null;
    }

    private function assertQueryOwner(array $row, int $botId): void
    {
        if (!empty($row['bot_id']) && (int) $row['bot_id'] !== $botId) {
            throw TelegramApiException::forbidden('query belongs to another bot');
        }
    }
}
