<?php

namespace BigWide;

defined('ABSPATH') || exit;

/**
 * The endpoints for webmentions, at `/?bigwide=<name>`: query strings work with every permalink structure, and page
 * caches leave them alone. An endpoint does the cheap checks, queues the rest as a job, and answers. The jobs are worked
 * through after the response, since each loads documents from other sites; WP-Cron does what is left.
 *
 * A job is a row of the options table, `bigwide_job_<key>`, so that no two requests can overwrite each other's. Its
 * `kind` is `comment` (comments.php), `mention` (mentions.php) or `send` (notify.php).
 */

const JOB = 'bigwide_job_';
const LOCK = 'bigwide_lock';
const QUEUE_HOOK = 'bigwide_queue';
/** At most this many webmentions wait, in total and from one host, and one host sends at most this many an hour. */
const MAX_JOBS = 200;
const MAX_JOBS_PER_HOST = 5;
const MAX_JOBS_PER_HOUR = 100;
/** A job that was started this often without an end (it crashed, or another plugin ended the request) is dropped. */
const MAX_ATTEMPTS = 3;
/** Seconds that one request works on the queue, and after which a lock counts as left behind. */
const QUEUE_BUDGET = 40;
const LOCK_SECONDS = 300;

function initQueue(): void
{
    add_action('parse_request', __NAMESPACE__ . '\serveEndpoints', 1);
    add_action(QUEUE_HOOK, __NAMESPACE__ . '\runQueue');
}

/** The address of an endpoint or a comment feed. */
function endpoint(string $name, array $more = []): string
{
    return add_query_arg(['bigwide' => $name] + $more, home_url('/'));
}

function serveEndpoints(): void
{
    $query = wp_unslash($_GET);
    $s = settings();
    $name = is_string($query['bigwide'] ?? null) ? $query['bigwide'] : '';
    $serve = match (true) {
        $name === 'comments' && $s['comments'] => fn() => serveCommentFeed(absint($query['post'] ?? 0), absint($query['comment'] ?? 0)),
        $name === 'status' && $s['comments'] => fn() => serveStatus($query['id'] ?? null),
        $name === 'submit' && $s['comments'] => fn() => serveWebmention(__NAMESPACE__ . '\submitEndpoint'),
        $name === 'mention' && $s['mentions'] => fn() => serveWebmention(__NAMESPACE__ . '\mentionEndpoint'),
        default => null,
    };
    if ($serve)
        $serve();
}

/** Ends the request with a JSON document. */
function answer(int $status, array $body, array $headers = [], bool $work = false): never
{
    $text = wp_json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    nocache_headers();
    status_header($status);
    foreach ($headers + ['Content-Type' => 'application/json; charset=utf-8', 'X-Content-Type-Options' => 'nosniff', 'Access-Control-Allow-Origin' => '*',
        'Access-Control-Expose-Headers' => 'Location, Retry-After'] as $k => $v)
        header("$k: $v");
    if (!$work) {
        echo $text;
        exit;
    }
    // The sender doesn't wait for the work: PHP-FPM and LiteSpeed can end the response; elsewhere its length tells the client.
    ignore_user_abort(true);
    if (!function_exists('fastcgi_finish_request') && !function_exists('litespeed_finish_request') && !ini_get('zlib.output_compression')) {
        header('Content-Length: ' . strlen($text));
        header('Connection: close');
    }
    echo $text;
    while (ob_get_level() && ob_end_flush());
    flush();
    if (function_exists('fastcgi_finish_request'))
        fastcgi_finish_request();
    elseif (function_exists('litespeed_finish_request'))
        litespeed_finish_request();
    runQueue();
    exit;
}

/** Ends the request with an error. */
function refuse(int $status, string $error, string $message, array $headers = []): never
{
    answer($status, ['error' => $error, 'message' => $message], $headers);
}

/** Reads `source` and `target` from a form or JSON, does the checks that both endpoints share, and calls $accept with them. */
function serveWebmention(callable $accept): never
{
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if ($method === 'OPTIONS') {
        header('Access-Control-Allow-Methods: POST, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type');
        answer(200, []);
    }
    if ($method !== 'POST')
        refuse(405, 'method_not_allowed', 'Send a webmention with POST.', ['Allow' => 'POST, OPTIONS']);
    $in = str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') ? json_decode((string) file_get_contents('php://input', false, null, 0, 20000), true) : wp_unslash($_POST);
    foreach (['source', 'target'] as $k)
        if (!is_string($in[$k] ?? null) || strlen($in[$k]) > 2048 || !preg_match('#^https?://[^/?\#\s]+\S*$#iD', $in[$k]) || visible($in[$k]) !== $in[$k])
            refuse(400, 'invalid_request', "$k must be an absolute http(s) URL of at most 2048 characters.");
    if ($in['source'] === $in['target'])
        refuse(400, 'invalid_request', 'source and target must differ.');
    if (urlHost($in['source']) === '')
        refuse(400, 'invalid_request', 'source must be on a domain.');
    if (urlHost($in['source']) === ownHost())
        refuse(400, 'invalid_request', 'source is on this site.');
    $accept($in['source'], $in['target'], $in);
}

/** All jobs, oldest first: [option name => the job as stored]. Read past the cache: another request may have added some. */
function jobs(): array
{
    global $wpdb;
    $rows = $wpdb->get_results($wpdb->prepare("SELECT option_name, option_value FROM $wpdb->options WHERE option_name LIKE %s ORDER BY option_id", $wpdb->esc_like(JOB) . '%'));
    return array_column($rows, 'option_value', 'option_name');
}

/** Refuses a webmention if too many wait or came from its host. */
function checkRoom(string $key, string $host): void
{
    $waiting = array_map(fn($j) => json_decode($j, true)['from'] ?? '', jobs());
    $rate = 'bigwide_rate_' . md5($host . gmdate('YmdH'));
    $sent = (int) get_transient($rate);
    if (!isset($waiting[JOB . $key]) && (count($waiting) >= MAX_JOBS || count(array_keys($waiting, $host, true)) >= MAX_JOBS_PER_HOST) || $sent >= MAX_JOBS_PER_HOUR)
        refuse(429, 'too_many_requests', 'Too many webmentions. Try again later.', ['Retry-After' => '120']);
    set_transient($rate, $sent + 1, HOUR_IN_SECONDS);
}

/** Queues a job; one with the same $key is replaced. $host is where a webmention comes from. */
function enqueue(string $key, array $job, string $host = ''): void
{
    // The time makes every job different, so that one that is replaced while it runs is noticed.
    update_option(JOB . $key, wp_json_encode($job + ['from' => $host, 'attempts' => 0, 'at' => microtime(true)]), false);
    // This request works on a webmention itself; WP-Cron is only for what it leaves.
    scheduleQueue($host === '' ? 0 : MINUTE_IN_SECONDS);
}

/** Makes sure that WP-Cron works on the queue in $seconds, or earlier. */
function scheduleQueue(int $seconds): void
{
    $next = wp_next_scheduled(QUEUE_HOOK);
    if ($next && $next <= time() + $seconds)
        return;
    if ($next)
        wp_unschedule_event($next, QUEUE_HOOK);
    wp_schedule_single_event(time() + $seconds, QUEUE_HOOK);
}

/** Takes the lock of the queue, also one that a crashed request left. */
function lockQueue(): bool
{
    global $wpdb;
    if ($wpdb->query($wpdb->prepare("INSERT IGNORE INTO $wpdb->options (option_name, option_value, autoload) VALUES (%s, %s, 'off')", LOCK, (string) time())))
        return true;
    $since = (string) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM $wpdb->options WHERE option_name = %s", LOCK));
    return (int) $since < time() - LOCK_SECONDS
        && (bool) $wpdb->query($wpdb->prepare("UPDATE $wpdb->options SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) time(), LOCK, $since));
}

/** Works through the queue, one job at a time over all requests, so that threads and counts stay right. */
function runQueue(): void
{
    global $wpdb;
    if (!jobs() || !lockQueue())
        return;
    if (function_exists('set_time_limit'))
        @set_time_limit(LOCK_SECONDS);
    // What comes from other sites is never saved with the rights of whoever made this request.
    $user = get_current_user_id();
    wp_set_current_user(0);
    $start = time();
    $due = null;
    do {
        $done = false;
        $due = null;
        foreach (jobs() as $name => $stored) {
            $job = json_decode($stored, true);
            if (($job['due'] ?? 0) > time()) {
                $due = min($due ?? PHP_INT_MAX, $job['due']);
                continue;
            }
            if (time() - $start >= QUEUE_BUDGET) {
                $due = time();
                break;
            }
            $done = true;
            $wpdb->query($wpdb->prepare("UPDATE $wpdb->options SET option_value = %s WHERE option_name = %s", (string) time(), LOCK));
            $again = null;
            if (is_array($job) && $job['attempts'] < MAX_ATTEMPTS) {
                // Counted before the work.
                $started = wp_json_encode(['attempts' => $job['attempts'] + 1] + $job);
                if (!$wpdb->update($wpdb->options, ['option_value' => $started], ['option_name' => $name, 'option_value' => $stored]))
                    continue;
                $stored = $started;
                try {
                    $again = match ($job['kind']) {
                        'comment' => processComment($job),
                        'mention' => processMention($job),
                        'send' => processSend($job),
                        default => null,
                    };
                } catch (\Throwable $e) {
                    error_log('Big Wide: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
                    if ($job['kind'] === 'comment')
                        failed($job['id'], 'moderation-unavailable', __('The comment could not be processed.', 'bigwide'));
                }
            } elseif (($job['kind'] ?? '') === 'comment')
                failed($job['id'], 'moderation-unavailable', __('The comment could not be processed.', 'bigwide'));
            // Unless the job was queued again meanwhile.
            if ($again) {
                $wpdb->update($wpdb->options, ['option_value' => wp_json_encode($again)], ['option_name' => $name, 'option_value' => $stored]);
            } else
                $wpdb->delete($wpdb->options, ['option_name' => $name, 'option_value' => $stored]);
            wp_cache_delete($name, 'options');
        }
    } while ($done && time() - $start < QUEUE_BUDGET);
    $wpdb->delete($wpdb->options, ['option_name' => LOCK]);
    if ($due !== null)
        scheduleQueue(max(0, $due - time()));
    wp_set_current_user($user);
}
