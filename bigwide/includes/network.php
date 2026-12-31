<?php

namespace BigWide;

defined('ABSPATH') || exit;

/**
 * Requests to addresses that other people name. Anybody can make the site load a URL, by a webmention, so it must never
 * reach the server's own network, such as the metadata service of a cloud at 169.254.169.254. WordPress's own check isn't
 * enough: before 7.2 it lacks many ranges, it doesn't look at IPv6, and the name is resolved again for the request.
 */

/** Ranges of IPv4 that aren't public (IANA's special-purpose registry). */
const SPECIAL_IPV4 = ['0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24',
    '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4'];
/** In IPv6, only 2000::/3 is public, without these: protocol assignments and tunnels, documentation, 6to4. */
const SPECIAL_IPV6 = ['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20'];

function inRange(string $address, string $range): bool
{
    [$net, $bits] = explode('/', $range);
    $net = inet_pton($net);
    $bytes = intdiv((int) $bits, 8);
    $mask = 0xff00 >> $bits % 8 & 0xff;
    return strlen($address) === strlen($net) && !strncmp($address, $net, $bytes) && (!$mask || (ord($address[$bytes]) & $mask) === (ord($net[$bytes]) & $mask));
}

function isPublicAddress(string $ip): bool
{
    $address = @inet_pton($ip);
    if ($address === false)
        return false;
    // IPv4 inside of IPv6: mapped, or for networks that have only IPv6 (NAT64).
    if (inRange($address, '::ffff:0:0/96') || inRange($address, '64:ff9b::/96'))
        $address = substr($address, 12);
    $v4 = strlen($address) === 4;
    foreach ($v4 ? SPECIAL_IPV4 : SPECIAL_IPV6 as $range)
        if (inRange($address, $range))
            return false;
    return $v4 || inRange($address, '2000::/3');
}

/** All addresses of a host, IPv4 first. */
function resolveHost(string $host): array
{
    if (filter_var($host, FILTER_VALIDATE_IP))
        return [$host];
    /** Filters the addresses of a host, e.g. for tests. Null looks them up. */
    $ips = apply_filters('bigwide_resolve_host', null, $host);
    if (is_array($ips))
        return $ips;
    // This one also knows /etc/hosts, and works where dns_get_record() is turned off.
    $ips = @gethostbynamel($host) ?: [];
    if (function_exists('dns_get_record'))
        foreach ([DNS_A, DNS_AAAA] as $type)
            foreach (@dns_get_record($host, $type) ?: [] as $r)
                $ips[] = $r['ip'] ?? $r['ipv6'] ?? '';
    return array_values(array_unique(array_filter($ips)));
}

/**
 * Like wp_safe_remote_request() without redirects, but only to public addresses, and to the very address that was
 * checked. As in WordPress, the site itself is allowed, and so are hosts for which the filter `http_request_host_is_external`
 * says so. Without cURL, PHP resolves the name again.
 */
function publicRequest(string $url, array $args): array|\WP_Error
{
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    if ($host === ownHost())
        return wp_safe_remote_request($url, ['redirection' => 0] + $args);
    $ips = resolveHost($host);
    if (!$ips)
        /* translators: %s: a domain */
        return new \WP_Error('bigwide_unknown_host', sprintf(__('%s was not found.', 'bigwide'), $host));
    // One is enough to refuse: who names a private address along with a public one has a reason.
    if (array_filter($ips, fn($ip) => !isPublicAddress($ip)) && !apply_filters('http_request_host_is_external', false, $host, $url))
        /* translators: %s: a domain */
        return new \WP_Error('bigwide_private_host', sprintf(__('%s is not a public server.', 'bigwide'), $host));
    $port = parse_url($url, PHP_URL_PORT) ?: (stripos($url, 'https:') === 0 ? 443 : 80);
    $pin = fn($curl) => curl_setopt($curl, CURLOPT_RESOLVE, ["$host:$port:$ips[0]"]);
    add_action('http_api_curl', $pin, PHP_INT_MAX);
    try {
        return wp_safe_remote_request($url, ['redirection' => 0] + $args);
    } finally {
        remove_action('http_api_curl', $pin, PHP_INT_MAX);
    }
}

/** Where a response redirects to, or null. */
function redirectOf(array|\WP_Error $r, string $url): ?string
{
    $location = wp_remote_retrieve_header($r, 'location');
    return in_array(wp_remote_retrieve_response_code($r), [301, 302, 303, 307, 308], true) && is_string($location) && $location !== '' ? resolveUrl($url, $location) : null;
}
