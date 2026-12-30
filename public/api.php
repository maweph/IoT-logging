<?php
declare(strict_types=1);

// GET api.php?range=6h|24h|7d|30d|90d|all
// GET api.php?from=2026-12-24T00:00&to=2026-12-26T23:59   (local time of the site, or unix seconds)

require __DIR__ . '/lib/config.php';
require __DIR__ . '/lib/ReadingStore.php';
require __DIR__ . '/lib/series.php';

const RANGES = ['6h' => 21600, '24h' => 86400, '7d' => 604800, '30d' => 2592000, '90d' => 7776000, 'all' => 0];

ini_set('display_errors', '0');
ini_set('serialize_precision', '-1');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-LiteSpeed-Cache-Control: no-cache');

function reply(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
    exit;
}

function parse_time($value, DateTimeZone $tz): ?int
{
    if (!is_string($value)) {
        return null;
    }
    if (preg_match('/^\d{9,10}$/', $value)) {
        return (int) $value;
    }
    $d = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, $tz);
    return $d !== false && $d->format('Y-m-d\TH:i') === $value ? $d->getTimestamp() : null;
}

try {
    $cfg = load_config();
    $tz  = new DateTimeZone($cfg['timezone']);
    $now = time();

    if (isset($_GET['from']) || isset($_GET['to'])) {
        $range = 'custom';
        $from  = parse_time($_GET['from'] ?? null, $tz);
        $to    = parse_time($_GET['to'] ?? null, $tz);
        if ($from === null || $to === null) {
            reply(400, ['error' => 'Please enter a valid start and end.']);
        }
        $to = min($to, $now);
        if ($from >= $to) {
            reply(400, ['error' => 'The start must be before the end, and not in the future.']);
        }
    } else {
        $range = $_GET['range'] ?? '24h';
        if (!is_string($range) || !isset(RANGES[$range])) {
            reply(400, ['error' => 'Unknown range.']);
        }
        $to   = $now;
        $from = $now - RANGES[$range];
    }

    $store = new ReadingStore($cfg);
    $sync  = $store->sync();

    // One pass for the first and the latest reading, one for the chart.
    $first = $latest = null;
    foreach ($store->readings() as $r) {
        $first  = $first ?? $r[0];
        $latest = $r;
    }
    if ($range === 'all') {
        $from = min($first ?? $now - 86400, $now - 3600);
    }

    $slot = slot_for($to - $from);
    reply(200, [
        'range'    => $range,
        'from'     => $from,
        'to'       => $to,
        'now'      => $now,
        'slot'     => $slot,
        'latest'   => $latest,
        'progress' => $sync['progress'],
        'warning'  => $sync['error'],
    ] + build_series($store->readings(), $from, $to, $slot));
} catch (Throwable $e) {
    error_log('IoT-logging: ' . $e->getMessage());
    // Setup problems are ours to explain; they never contain the key.
    reply(500, ['error' => $e instanceof RuntimeException && !($e instanceof UpstreamError)
        ? preg_replace('~/\S*/~', '', $e->getMessage())
        : 'Internal error, see the PHP error log.']);
}
