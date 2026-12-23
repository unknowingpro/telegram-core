<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\TelegramApiException;

/**
 * Webhook destination policy shared by setWebhook and the delivery worker.
 *
 * HTTPS is required unless WEBHOOK_ALLOW_HTTP is enabled. Loopback, private,
 * link-local, multicast and reserved destinations are rejected unless
 * WEBHOOK_ALLOW_PRIVATE_URLS is enabled. Hostnames are resolved and every
 * resolved address is checked, so a public-looking name cannot point the
 * webhook at an internal address. The worker re-checks and pins the vetted
 * address at delivery time to block DNS rebinding.
 */
class WebhookUrlPolicy
{
    public static function allowHttp(): bool
    {
        return (bool) env('WEBHOOK_ALLOW_HTTP', false);
    }

    public static function allowPrivate(): bool
    {
        return (bool) env('WEBHOOK_ALLOW_PRIVATE_URLS', false);
    }

    /** Validate a webhook URL. Throws TelegramApiException::badRequest on failure. */
    public static function validateUrl(string $url): void
    {
        if (strlen($url) > 1024) {
            throw TelegramApiException::badRequest('bad webhook: URL is too long');
        }
        $parts = parse_url($url);
        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            throw TelegramApiException::badRequest('bad webhook: invalid URL');
        }
        $scheme = strtolower((string) $parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw TelegramApiException::badRequest('bad webhook: URL must use http or https');
        }
        if ($scheme !== 'https' && !self::allowHttp()) {
            throw TelegramApiException::badRequest('bad webhook: HTTPS url must be provided for webhook');
        }
        if (!empty($parts['user']) || !empty($parts['pass'])) {
            throw TelegramApiException::badRequest('bad webhook: credentials in URL are not allowed');
        }

        $host = self::normalizeHost((string) $parts['host']);
        if ($host === '') {
            throw TelegramApiException::badRequest('bad webhook: invalid URL');
        }
        if (self::allowPrivate()) {
            return;
        }
        if (self::isPrivateHostname($host)) {
            throw TelegramApiException::badRequest('bad webhook: Webhook URL must be public');
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (self::isPrivateIp($host)) {
                throw TelegramApiException::badRequest('bad webhook: Webhook URL must be public');
            }
            return;
        }
        $ips = self::resolveHost($host);
        if ($ips === []) {
            throw TelegramApiException::badRequest("bad webhook: can't resolve host");
        }
        foreach ($ips as $ip) {
            if (self::isPrivateIp($ip)) {
                throw TelegramApiException::badRequest('bad webhook: Webhook URL must be public');
            }
        }
    }

    /** Validate an optional ip_address override. */
    public static function validateIpAddress(string $ip): void
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            throw TelegramApiException::badRequest('bad webhook: ip_address must be a valid IP address');
        }
        if (!self::allowPrivate() && self::isPrivateIp($ip)) {
            throw TelegramApiException::badRequest('bad webhook: ip_address must be a public IP address');
        }
    }

    /**
     * Addresses to pin the delivery connection to (CURLOPT_RESOLVE), or [] when no
     * pinning is needed. Re-validates the destination at delivery time.
     *
     * @return list<array{host:string, ip:string}>
     */
    public static function resolvePins(string $url, ?string $ipOverride): array
    {
        $parts = parse_url($url);
        $host = self::normalizeHost((string) ($parts['host'] ?? ''));
        if ($host === '') {
            return [];
        }
        $override = $ipOverride !== null ? trim($ipOverride) : '';
        $allowPrivate = self::allowPrivate();
        if ($override !== '') {
            if (filter_var($override, FILTER_VALIDATE_IP) === false || (!$allowPrivate && self::isPrivateIp($override))) {
                throw TelegramApiException::badRequest('bad webhook: ip_address is not allowed');
            }
            if (filter_var($host, FILTER_VALIDATE_IP) === false) {
                return [['host' => $host, 'ip' => $override]];
            }
            return [];
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (!$allowPrivate && self::isPrivateIp($host)) {
                throw TelegramApiException::badRequest('bad webhook: Webhook URL must be public');
            }
            return [];
        }
        $ips = self::resolveHost($host);
        if ($ips === []) {
            if ($allowPrivate) {
                return []; // let curl resolve local service names (e.g. Docker compose services)
            }
            throw TelegramApiException::badRequest("bad webhook: can't resolve host");
        }
        if (!$allowPrivate) {
            foreach ($ips as $ip) {
                if (self::isPrivateIp($ip)) {
                    throw TelegramApiException::badRequest('bad webhook: Webhook URL must be public');
                }
            }
        }
        return [['host' => $host, 'ip' => $ips[0]]];
    }

    private static function normalizeHost(string $host): string
    {
        return strtolower(trim($host, "[] \t\n\r\0\x0B"));
    }

    private static function isPrivateHostname(string $host): bool
    {
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return true;
        }
        // Single-label names (Docker services, intranet hosts) are never public.
        return !str_contains($host, '.') && filter_var($host, FILTER_VALIDATE_IP) === false;
    }

    /** @return list<string> */
    public static function resolveHost(string $host): array
    {
        $ips = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                if (!empty($record['ip'])) {
                    $ips[] = (string) $record['ip'];
                }
                if (!empty($record['ipv6'])) {
                    $ips[] = (string) $record['ipv6'];
                }
            }
        }
        if ($ips === []) {
            $v4 = @gethostbynamel($host);
            if (is_array($v4)) {
                $ips = $v4;
            }
        }
        return array_values(array_unique($ips));
    }

    public static function isPrivateIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return self::isPrivateIpv4($ip);
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $bin = @inet_pton($ip);
            if ($bin === false) {
                return true;
            }
            // IPv4-mapped (::ffff:a.b.c.d) and NAT64 (64:ff9b::/96): check the embedded IPv4 address.
            if (strlen($bin) === 16
                && (str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff") || str_starts_with($bin, "\x00\x64\xff\x9b" . str_repeat("\0", 8)))) {
                $v4 = inet_ntop(substr($bin, 12, 4));
                return $v4 === false || self::isPrivateIpv4($v4);
            }
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return true;
            }
            $b0 = ord($bin[0]);
            $b1 = ord($bin[1]);
            if (($b0 & 0xFE) === 0xFC) { // unique local fc00::/7
                return true;
            }
            if ($b0 === 0xFE && ($b1 & 0xC0) === 0x80) { // link-local fe80::/10
                return true;
            }
            if ($b0 === 0xFF) { // multicast ff00::/8
                return true;
            }
            if ($b0 === 0x20 && $b1 === 0x01 && ord($bin[2]) === 0x0D && ord($bin[3]) === 0xB8) { // documentation 2001:db8::/32
                return true;
            }
            return false;
        }
        return true;
    }

    private static function isPrivateIpv4(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return true;
        }
        $long = ip2long($ip);
        if ($long === false) {
            return true;
        }
        $long = (int) sprintf('%u', $long);
        // 100.64.0.0/10 (CGNAT), 198.18.0.0/15 (benchmarking), 224.0.0.0/4 and above (multicast/reserved)
        if ($long >= (int) sprintf('%u', ip2long('100.64.0.0')) && $long <= (int) sprintf('%u', ip2long('100.127.255.255'))) {
            return true;
        }
        if ($long >= (int) sprintf('%u', ip2long('198.18.0.0')) && $long <= (int) sprintf('%u', ip2long('198.19.255.255'))) {
            return true;
        }
        if ($long >= (int) sprintf('%u', ip2long('224.0.0.0'))) {
            return true;
        }
        return false;
    }
}
