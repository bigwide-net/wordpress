<?php
// Requests to other sites reach only public addresses (included by comments.php).

foreach (['169.254.169.254', '127.0.0.1', '10.1.2.3', '172.16.0.1', '172.31.255.255', '192.168.1.1', '100.64.0.1', '100.127.255.255', '0.0.0.0', '192.0.0.192', '192.0.2.1', '198.19.0.1', '224.0.0.1', '255.255.255.255',
    '::', '::1', 'fd00:ec2::254', 'fe80::1', 'fec0::1', 'ff02::1', '::ffff:169.254.169.254', '::127.0.0.1', '64:ff9b::a9fe:a9fe', '64:ff9b:1::1', '2002:a9fe:a9fe::1', '2001::1', '2001:db8::1', '3fff::1', 'nonsense', ''] as $ip)
    ok(!BigWide\isPublicAddress($ip), "not public: $ip");
foreach (['1.1.1.1', '172.15.0.1', '172.32.0.1', '100.63.0.1', '100.128.0.1', '169.253.1.1', '198.20.0.1', '223.255.255.255', '2606:4700::1111', '2001:4860:4860::8888', '2a00:1450::1', '::ffff:1.1.1.1', '64:ff9b::101:101'] as $ip)
    ok(BigWide\isPublicAddress($ip), "public: $ip");

// Hosts with other addresses than those of remote.php.
$addresses = ['metadata.example' => ['169.254.169.254'], 'both.example' => ['1.1.1.1', 'fd00::1'], 'none.example' => []];
add_filter('bigwide_resolve_host', $resolve = function ($ips, $host) use (&$addresses) { return $addresses[$host] ?? $ips; }, 20, 2);
$codeOf = function (string $url): string {
    $r = BigWide\publicRequest($url, []);
    return is_wp_error($r) ? (string) $r->get_error_code() : (string) wp_remote_retrieve_response_code($r);
};
foreach (['metadata', 'both', 'none'] as $h)
    remote("https://$h.example/f.json", ['version' => 'https://jsonfeed.org/version/1.1', 'title' => 'Secret', 'items' => []]);
same(['bigwide_private_host', 'bigwide_private_host', 'bigwide_unknown_host', 'bigwide_private_host', '404'],
    array_map($codeOf, ['https://metadata.example/f.json', 'https://both.example/f.json', 'https://none.example/f.json', 'http://169.254.169.254/latest/meta-data/', 'https://public.example/']), 'private addresses are refused');
remote('https://hop.example/f.json', '', 302, ['location' => 'https://metadata.example/f.json']);
$message = '';
try {
    BigWide\fetchDocument('https://hop.example/f.json');
} catch (BigWide\FetchError $e) {
    $message = $e->getMessage();
}
has('metadata.example is not a public server', $message, 'also after a redirect');
has('metadata.example is not a public server', (string) json_encode(BigWide\externalFeed('https://hop.example/f.json'), JSON_UNESCAPED_SLASHES), 'and for the feeds in the settings');
remote('https://moved.example/f.json', '', 301, ['location' => '/g.json']);
remote('https://moved.example/g.json', ['version' => 'https://jsonfeed.org/version/1.1', 'title' => 'Moved', 'items' => []]);
$moved = BigWide\externalFeed('https://moved.example/f.json');
same(['Moved', 'https://moved.example/f.json'], [$moved['title'] ?? $moved, $moved['url'] ?? null], 'whose redirects are followed');
remote('https://loop.example/f.json', '', 302, ['location' => '/f.json']);
ok(is_string(BigWide\externalFeed('https://loop.example/f.json')), 'but not without end');

// The request goes to the address that was checked, whatever the name means by then. The test server listens on one of two.
if (extension_loaded('curl')) {
    add_filter('pre_option_home', $home = fn() => 'https://own.example');
    add_filter('http_request_host_is_external', '__return_true');
    add_filter('http_allowed_safe_ports', $ports = fn($p) => [...$p, (int) parse_url($origin, PHP_URL_PORT)]);
    $got = [];
    foreach (['127.0.0.1', '::1'] as $ip) {
        $addresses['localhost'] = [$ip];
        $got[] = $codeOf("http://localhost:" . parse_url($origin, PHP_URL_PORT) . '/wp-includes/css/buttons.css');
    }
    sort($got);
    same(['200', 'http_request_failed'], $got, 'the request goes to the checked address');
    remove_filter('pre_option_home', $home);
    remove_filter('http_request_host_is_external', '__return_true');
    remove_filter('http_allowed_safe_ports', $ports);
}
remove_filter('bigwide_resolve_host', $resolve, 20);
