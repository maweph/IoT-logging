<?php
// Copy this file, fill it in and save it as "iot-logging-config.php" on the
// server, ideally one level ABOVE public_html. See README.md. Never commit it.
return [
    'supabase_url' => 'https://YOUR-PROJECT.supabase.co',
    'supabase_key' => 'YOUR-ANON-KEY',
    'table'        => 'climate_readings',
    'location'     => 'office',            // must match what the Pico sends
    'title'        => 'Office climate',
    'timezone'     => 'Europe/Zurich',

    // Optional: where the local copy of the readings is kept.
    // Default: a folder "iot-logging-cache" next to this file.
    // 'cache_dir' => '/home/USER/iot-logging-cache',
];
