<?php
declare(strict_types=1);

require __DIR__ . '/lib/config.php';

try {
    $cfg = load_config();
} catch (Throwable $e) {
    $cfg = ['title' => 'Climate', 'timezone' => 'Europe/Zurich'];   // api.php reports the reason
}
$h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES);
// The file time in the address makes browsers and the CDN load a new version after each deploy.
$asset = static fn(string $p): string => $p . '?v=' . filemtime(__DIR__ . '/' . $p);

header('Cache-Control: no-cache');
header('X-LiteSpeed-Cache-Control: no-cache');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="color-scheme" content="light dark">
<title><?= $h($cfg['title']) ?></title>
<link rel="icon" href="assets/icon.svg" type="image/svg+xml">
<link rel="stylesheet" href="<?= $asset('assets/vendor/uPlot.min.css') ?>">
<link rel="stylesheet" href="<?= $asset('assets/style.css') ?>">
</head>
<body data-timezone="<?= $h($cfg['timezone']) ?>">
<main>
  <header>
    <h1><?= $h($cfg['title']) ?></h1>
    <p id="last-reading">Loading…</p>
  </header>

  <p id="message" role="status" hidden></p>

  <form id="controls">
    <div class="presets" role="group" aria-label="Period">
      <button type="button" data-range="6h">6 h</button>
      <button type="button" data-range="24h">24 h</button>
      <button type="button" data-range="7d">7 d</button>
      <button type="button" data-range="30d">30 d</button>
      <button type="button" data-range="90d">90 d</button>
      <button type="button" data-range="all">All</button>
    </div>
    <div class="custom">
      <label>From <input type="datetime-local" id="from" required></label>
      <label>To <input type="datetime-local" id="to" required></label>
      <button type="submit">Show</button>
    </div>
  </form>

  <div id="charts">
    <section class="card" data-measure="temp">
      <div class="card-head">
        <div>
          <h2>Temperature</h2>
          <p class="now">–</p>
        </div>
        <dl class="stats"></dl>
      </div>
      <div class="plot" role="img" aria-label="Temperature over time"></div>
    </section>
    <section class="card" data-measure="hum">
      <div class="card-head">
        <div>
          <h2>Humidity</h2>
          <p class="now">–</p>
        </div>
        <dl class="stats"></dl>
      </div>
      <div class="plot" role="img" aria-label="Humidity over time"></div>
    </section>
  </div>

  <footer id="note"></footer>
</main>
<script src="<?= $asset('assets/vendor/uPlot.iife.min.js') ?>"></script>
<script src="<?= $asset('assets/app.js') ?>"></script>
</body>
</html>
