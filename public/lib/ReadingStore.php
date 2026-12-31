<?php
declare(strict_types=1);

/**
 * Keeps a local copy of the readings and only asks Supabase for new rows.
 *
 * Supabase returns at most 1000 rows per request, so reading months of data on
 * every page view would take many requests. The table is append-only, so a row
 * that has been copied once never needs to be fetched again.
 *
 * readings.csv  one line per reading: unix time, temperature, humidity
 * state.json    last_id: highest table id copied, bytes: valid length of the csv
 */
final class ReadingStore
{
    private const PAGE      = 1000;  // ids per request, Supabase's default row limit
    private const PARALLEL  = 6;
    private const MIN_AGE   = 30;    // seconds between two checks for new rows
    private const TIME_LEFT = 12;    // stop copying after this many seconds, resume on the next call

    private array $cfg;
    private string $csv;
    private string $stateFile;
    private string $lockFile;

    public function __construct(array $cfg)
    {
        $this->cfg = $cfg;
        $dir = $cfg['cache_dir'];
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException("Cannot create the cache folder $dir.");
        }
        if (!is_file("$dir/.htaccess")) {
            // Only matters if the folder ends up inside public_html.
            @file_put_contents("$dir/.htaccess", "Require all denied\n");
        }
        // Another project, table or location gets its own files.
        $id = substr(sha1($cfg['supabase_url'] . '|' . $cfg['table'] . '|' . $cfg['location']), 0, 12);
        $this->csv       = "$dir/$id-readings.csv";
        $this->stateFile = "$dir/$id-state.json";
        $this->lockFile  = "$dir/$id.lock";
    }

    /**
     * Copies new rows. Returns ['progress' => 0..1, 'error' => ?string].
     * A failure is reported, not thrown, so that existing data can still be shown.
     */
    public function sync(): array
    {
        $lock = fopen($this->lockFile, 'c');
        if ($lock === false) {
            throw new RuntimeException('Cannot write to the cache folder.');
        }
        // Somebody else is copying: use what is there.
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            $s = $this->state();
            return ['progress' => $s['progress'], 'error' => $s['error']];
        }
        try {
            return $this->copyNewRows();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Yields [time, temperature|null, humidity|null], oldest first. */
    public function readings(): Generator
    {
        $left = $this->state()['bytes'];
        if ($left === 0 || !($f = @fopen($this->csv, 'r'))) {
            return;
        }
        while ($left > 0 && ($line = fgets($f)) !== false) {
            $left -= strlen($line);
            [$t, $temp, $hum] = explode(',', rtrim($line, "\n"));
            yield [(int) $t, $temp === '' ? null : (float) $temp, $hum === '' ? null : (float) $hum];
        }
        fclose($f);
    }

    private function state(): array
    {
        $s = json_decode((string) @file_get_contents($this->stateFile), true);
        return (is_array($s) ? $s : []) +
            ['last_id' => 0, 'bytes' => 0, 'checked' => 0, 'progress' => 0.0, 'error' => null];
    }

    private function saveState(array $s): void
    {
        $tmp = $this->stateFile . '.tmp';
        if (file_put_contents($tmp, json_encode($s)) === false || !rename($tmp, $this->stateFile)) {
            throw new RuntimeException('Cannot write to the cache folder.');
        }
    }

    private function copyNewRows(): array
    {
        $s = $this->state();
        if ($s['progress'] >= 1 && time() - $s['checked'] < self::MIN_AGE) {
            return ['progress' => $s['progress'], 'error' => $s['error']];
        }

        $start = microtime(true);
        try {
            $loc    = 'location=eq.' . rawurlencode($this->cfg['location']);
            $newest = $this->fetch(["select=id&$loc&order=id.desc&limit=1"])[0];
            $maxId  = $newest ? (int) $newest[0]['id'] : 0;

            $out = fopen($this->csv, 'c');
            if ($out === false) {
                throw new RuntimeException('Cannot write to the cache folder.');
            }
            // Drop anything an interrupted run wrote after the last saved state.
            ftruncate($out, $s['bytes']);
            fseek($out, 0, SEEK_END);

            while ($s['last_id'] < $maxId && microtime(true) - $start < self::TIME_LEFT) {
                $queries = [];
                $upTo    = $s['last_id'];
                while (count($queries) < self::PARALLEL && $upTo < $maxId) {
                    $from = $upTo;
                    $upTo = min($upTo + self::PAGE, $maxId);
                    $queries[] = "select=id,recorded_at,temperature,humidity&$loc"
                               . "&id=gt.$from&id=lte.$upTo&order=id.asc&limit=" . self::PAGE;
                }
                $text = '';
                foreach ($this->fetch($queries) as $rows) {
                    foreach ($rows as $r) {
                        $t    = strtotime((string) ($r['recorded_at'] ?? ''));
                        $temp = is_numeric($r['temperature'] ?? null) ? (string) (float) $r['temperature'] : '';
                        $hum  = is_numeric($r['humidity'] ?? null) ? (string) (float) $r['humidity'] : '';
                        if ($t !== false && ($temp !== '' || $hum !== '')) {
                            $text .= "$t,$temp,$hum\n";
                        }
                    }
                }
                if (fwrite($out, $text) !== strlen($text) || !fflush($out)) {
                    throw new RuntimeException('Cannot write to the cache folder.');
                }
                $s['last_id'] = $upTo;
                $s['bytes']  += strlen($text);
                $s['progress'] = min(1.0, $upTo / $maxId);
                $this->saveState($s);
            }
            fclose($out);

            $s['progress'] = $maxId > 0 ? min(1.0, $s['last_id'] / $maxId) : 1.0;
            $s['error']    = null;
        } catch (UpstreamError $e) {
            error_log('IoT-logging: ' . $e->getMessage());
            $s['error'] = in_array($e->getCode(), [401, 403], true)
                ? 'Supabase refused access. Check the key and the table permissions.'
                : 'Supabase could not be reached.';
        }
        $s['checked'] = time();
        $this->saveState($s);
        return ['progress' => $s['progress'], 'error' => $s['error']];
    }

    /**
     * PHP for Windows comes without a list of trusted certificates, so every HTTPS
     * request fails unless php.ini names one. Use the list built into Windows then.
     */
    private function tlsOptions(): array
    {
        if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')
            && !ini_get('curl.cainfo') && !ini_get('openssl.cafile')) {
            return [CURLOPT_SSL_OPTIONS => CURLSSLOPT_NATIVE_CA];
        }
        return [];
    }

    /** Runs the queries in parallel and returns their rows in the same order. */
    private function fetch(array $queries): array
    {
        $multi   = curl_multi_init();
        $handles = [];
        foreach ($queries as $q) {
            $h = curl_init(rtrim($this->cfg['supabase_url'], '/') . '/rest/v1/' . rawurlencode($this->cfg['table']) . '?' . $q);
            curl_setopt_array($h, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT        => 15,
                CURLOPT_ENCODING       => '',
                CURLOPT_HTTPHEADER     => [
                    'apikey: ' . $this->cfg['supabase_key'],
                    'Authorization: Bearer ' . $this->cfg['supabase_key'],
                ],
            ] + $this->tlsOptions());
            curl_multi_add_handle($multi, $h);
            $handles[] = $h;
        }
        do {
            $status = curl_multi_exec($multi, $running);
            if ($running) {
                curl_multi_select($multi, 1.0);
            }
        } while ($running && $status === CURLM_OK);

        $results = [];
        $problem = null;
        $failed  = 0;
        foreach ($handles as $h) {
            $code = curl_getinfo($h, CURLINFO_RESPONSE_CODE);
            $body = (string) curl_multi_getcontent($h);
            $rows = json_decode($body, true);
            if ($code !== 200 || !is_array($rows)) {
                $failed  = $failed ?: $code;
                $problem = $problem ?? "HTTP $code " . curl_error($h) . ' ' . substr($body, 0, 200);
            }
            $results[] = $rows;
            curl_multi_remove_handle($multi, $h);
        }
        curl_multi_close($multi);
        if ($problem !== null) {
            throw new UpstreamError($problem, $failed);
        }
        return $results;
    }
}

final class UpstreamError extends RuntimeException
{
}
