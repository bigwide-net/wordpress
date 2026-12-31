<?php
// Other sites for the tests, as a must-use plugin (run.sh): requests to `*.example` get what tests.php has put into the
// folder `remote`, and what is posted there is logged.
add_filter('pre_http_request', function ($response, $args, $url) {
    $host = (string) parse_url($url, PHP_URL_HOST);
    if (!str_ends_with($host, '.example'))
        return $response;
    $dir = ABSPATH . 'remote/';
    if ($args['method'] === 'POST')
        file_put_contents($dir . 'log', json_encode([$url, $args['body']]) . "\n", FILE_APPEND);
    $r = json_decode(@file_get_contents($dir . md5($url)) ?: '{"status": 404}', true);
    return ['response' => ['code' => $r['status'], 'message' => ''], 'headers' => $r['headers'] ?? [], 'body' => $r['body'] ?? '', 'cookies' => [], 'filename' => null];
}, 10, 3);
// Their domains don't exist.
add_filter('bigwide_resolve_host', fn($ips, $host) => str_ends_with($host, '.example') ? ['1.1.1.1'] : $ips, 10, 2);
// Mails are logged, too.
add_filter('pre_wp_mail', fn($_, $mail) => (bool) file_put_contents(ABSPATH . 'remote/mail', json_encode($mail) . "\n", FILE_APPEND), 10, 2);
// A database from before utf8mb4, which can't store emoji (BIGWIDE_CHARSET=utf8): WordPress refuses to write them.
if (getenv('BIGWIDE_CHARSET')) {
    add_filter('pre_get_table_charset', fn() => getenv('BIGWIDE_CHARSET'));
    add_filter('pre_get_col_charset', fn() => getenv('BIGWIDE_CHARSET'));
}
