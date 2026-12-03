<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Only public https endpoints. Every resolved address must be public; the first one is returned so the
 * caller can pin the connection to it (defeats DNS rebinding between check and send).
 */
class SafeWebhook
{
    /** @return array{host: string, port: int, ip: string} */
    public static function pin(string $url): array
    {
        $p = parse_url($url);
        if (($p['scheme'] ?? '') !== 'https' || empty($p['host']) || isset($p['user']) || isset($p['pass'])) {
            throw new InvalidArgumentException('Webhook URL must be a public https address without credentials.');
        }
        $host = trim($p['host'], '[]'); // parse_url keeps IPv6 brackets
        $ips = filter_var($host, FILTER_VALIDATE_IP)
            ? [$host]
            // @: resolver failures emit warnings, which Laravel would turn into a 500; treat them as "does not resolve".
            : array_merge(@gethostbynamel($host) ?: [], array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'));
        if ($ips === []) {
            throw new InvalidArgumentException('Webhook host does not resolve.');
        }
        foreach ($ips as $ip) {
            // Reject private, loopback, link-local, reserved and IPv4-mapped IPv6 (which can wrap a private v4).
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) || str_starts_with(strtolower($ip), '::ffff:')) {
                throw new InvalidArgumentException('Webhook host resolves to a non-public address.');
            }
        }

        return ['host' => $host, 'port' => $p['port'] ?? 443, 'ip' => $ips[0]];
    }
}
