<?php
declare(strict_types=1);

const RAW_UP_TO  = 2 * 86400;   // ranges up to 2 days show every reading
const MAX_POINTS = 600;         // longer ranges are averaged to about this many points
const GAP        = 1800;        // no reading for 30 minutes counts as missing data
const SLOTS      = [600, 900, 1800, 3600, 7200, 10800, 21600, 43200, 86400, 172800, 604800];

/** Averaging slot in seconds, 0 = no averaging. */
function slot_for(int $span): int
{
    if ($span <= RAW_UP_TO) {
        return 0;
    }
    foreach (SLOTS as $slot) {
        if ($span / $slot <= MAX_POINTS) {
            return $slot;
        }
    }
    return SLOTS[count(SLOTS) - 1];
}

/**
 * Averages the readings between $from and $to.
 *
 * points: [time, temp avg, min, max, hum avg, min, max]. The time is the mean
 *         time of the readings in the slot, so a half-empty slot is not shifted.
 *         A point with only nulls marks missing data and breaks the line.
 * gaps:   [start, end] of periods without readings.
 */
function build_series(iterable $readings, int $from, int $to, int $slot): array
{
    $gapLimit = max(GAP, $slot);
    $points = $gaps = [];
    $stats  = ['temp' => null, 'hum' => null];
    $bin    = null;
    $prev   = null;

    $flush = static function () use (&$bin, &$points): void {
        if ($bin !== null) {
            $points[] = array_merge([intdiv($bin['t'], $bin['n'])], bin_values($bin['temp']), bin_values($bin['hum']));
            $bin = null;
        }
    };

    foreach ($readings as [$t, $temp, $hum]) {
        if ($t < $from) {
            continue;
        }
        if ($t > $to) {
            break;
        }
        if ($t - ($prev ?? $from) > $gapLimit) {
            $flush();
            $gaps[] = [$prev ?? $from, $t];
            if ($prev !== null) {
                $points[] = [intdiv($prev + $t, 2), null, null, null, null, null, null];
            }
        }
        $key = $slot > 0 ? intdiv($t, $slot) : $t;
        if ($bin !== null && $bin['key'] !== $key) {
            $flush();
        }
        $bin = $bin ?? ['key' => $key, 't' => 0, 'n' => 0, 'temp' => null, 'hum' => null];
        $bin['t'] += $t;
        $bin['n']++;
        foreach (['temp' => $temp, 'hum' => $hum] as $name => $v) {
            if ($v !== null) {
                add_value($bin[$name], $v, $t);
                add_value($stats[$name], $v, $t);
            }
        }
        $prev = $t;
    }
    $flush();
    if ($to - ($prev ?? $from) > $gapLimit) {
        $gaps[] = [$prev ?? $from, $to];
    }

    foreach ($stats as $name => $s) {
        if ($s !== null) {
            $stats[$name] = [
                'min' => $s['min'], 'min_at' => $s['min_at'],
                'max' => $s['max'], 'max_at' => $s['max_at'],
                'avg' => round($s['sum'] / $s['n'], 1),
            ];
        }
    }
    return ['points' => $points, 'gaps' => $gaps, 'stats' => $stats];
}

function add_value(?array &$acc, float $v, int $t): void
{
    if ($acc === null) {
        $acc = ['sum' => $v, 'n' => 1, 'min' => $v, 'min_at' => $t, 'max' => $v, 'max_at' => $t];
        return;
    }
    $acc['sum'] += $v;
    $acc['n']++;
    if ($v < $acc['min']) {
        $acc['min'] = $v;
        $acc['min_at'] = $t;
    }
    if ($v > $acc['max']) {
        $acc['max'] = $v;
        $acc['max_at'] = $t;
    }
}

function bin_values(?array $acc): array
{
    return $acc === null ? [null, null, null] : [round($acc['sum'] / $acc['n'], 2), $acc['min'], $acc['max']];
}
