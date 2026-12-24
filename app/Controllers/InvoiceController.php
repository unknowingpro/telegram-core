<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\BaseController;
use App\Core\Request;
use App\Core\Response;

/**
 * Public invoice page served at the link returned by createInvoiceLink.
 *
 *   GET /invoice/{start_parameter}/{id}
 */
class InvoiceController extends BaseController
{
    public function show(Request $request, string $startParameter, string $id): Response
    {
        $headers = ['Content-Type' => 'text/html; charset=utf-8'];

        if (!ctype_digit($id)) {
            return $this->notFound($headers);
        }

        $invoice = $this->db->table('invoices')->where('id', (int) $id)->first();
        if (
            !$invoice
            || !is_string($invoice['start_parameter'] ?? null)
            || $invoice['start_parameter'] === ''
            || !hash_equals((string) $invoice['start_parameter'], $startParameter)
        ) {
            return $this->notFound($headers);
        }

        $esc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $currency = (string) ($invoice['currency'] ?? '');
        $prices = json_decode_array($invoice['prices'] ?? null, []);

        $rows = '';
        foreach (is_array($prices) ? $prices : [] as $price) {
            if (!is_array($price)) {
                continue;
            }
            $label = (string) ($price['label'] ?? '');
            $amount = (int) ($price['amount'] ?? 0);
            $rows .= '<tr><td>' . $esc($label) . '</td><td class="amount">'
                . $esc(number_format($amount)) . ' ' . $esc($currency) . '</td></tr>';
        }

        $from = '';
        if (!empty($invoice['bot_id'])) {
            $bot = $this->db->table('bot_accounts')->where('user_id', (int) $invoice['bot_id'])->first();
            if ($bot) {
                $name = trim((string) ($bot['name'] ?? ''));
                $username = trim((string) ($bot['username'] ?? ''));
                if ($username !== '') {
                    $name = $name !== '' ? $name . ' (@' . $username . ')' : '@' . $username;
                }
                if ($name !== '') {
                    $from = '<p class="from">' . $esc($name) . '</p>';
                }
            }
        }

        $description = trim((string) ($invoice['description'] ?? ''));
        $descHtml = $description !== '' ? '<p class="description">' . nl2br($esc($description)) . '</p>' : '';
        $total = (int) ($invoice['total_amount'] ?? 0);
        $status = !empty($invoice['is_paid']) ? 'Paid' : 'Not paid yet';

        $body = $from
            . $descHtml
            . '<table class="items">' . $rows . '</table>'
            . '<p class="total"><span>Total</span><strong>' . $esc(number_format($total)) . ' ' . $esc($currency) . '</strong></p>'
            . '<p class="status">' . $esc($status) . '</p>';

        return new Response(200, $this->page((string) ($invoice['title'] ?? 'Invoice'), $body), $headers);
    }

    /** @param array<string, string> $headers */
    private function notFound(array $headers): Response
    {
        return new Response(404, $this->page('Invoice not found', '<p>This invoice link is not valid.</p>'), $headers);
    }

    private function page(string $title, string $bodyHtml): string
    {
        $escapedTitle = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return '<!DOCTYPE html>'
            . '<html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . $escapedTitle . '</title>'
            . '<style>'
            . 'body{margin:0;padding:24px;font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:#f4f4f5;color:#18181b}'
            . 'main{max-width:480px;margin:0 auto;background:#fff;border-radius:12px;padding:24px;box-shadow:0 1px 3px rgba(0,0,0,.12)}'
            . 'h1{font-size:20px;margin:0 0 8px}.from{margin:0 0 16px;color:#71717a;font-size:14px}'
            . '.description{line-height:1.5;overflow-wrap:anywhere}'
            . 'table{width:100%;border-collapse:collapse;margin:16px 0}td{padding:8px 0;border-bottom:1px solid #e4e4e7}'
            . '.amount{text-align:right;white-space:nowrap}'
            . '.total{display:flex;justify-content:space-between;margin:16px 0 8px}'
            . '.status{color:#71717a;font-size:14px;margin:0}'
            . '</style></head><body><main>'
            . '<h1>' . $escapedTitle . '</h1>'
            . $bodyHtml
            . '</main></body></html>';
    }
}
