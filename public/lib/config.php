<?php
declare(strict_types=1);

const CONFIG_NAME = 'iot-logging-config.php';

/**
 * Looks for the config file in the folders above the site, nearest first.
 * The site folder itself is skipped on purpose: a deploy may overwrite it.
 */
function load_config(): array
{
    $dir = dirname(__DIR__);
    for ($i = 0; $i < 4; $i++) {
        $parent = dirname($dir);
        if ($parent === $dir) {
            break;
        }
        $dir  = $parent;
        $file = $dir . '/' . CONFIG_NAME;
        if (@is_file($file)) {      // @: open_basedir may forbid the upper folders
            $config = require $file;
            if (!is_array($config)) {
                throw new RuntimeException(CONFIG_NAME . ' must return an array.');
            }
            foreach (['supabase_url', 'supabase_key', 'table', 'location'] as $key) {
                if (empty($config[$key])) {
                    throw new RuntimeException("'$key' is missing in " . CONFIG_NAME . '.');
                }
            }
            return $config + [
                'title'     => 'Climate',
                'timezone'  => 'Europe/Zurich',
                'cache_dir' => $dir . '/iot-logging-cache',
            ];
        }
    }
    throw new RuntimeException(CONFIG_NAME . ' was not found in any folder above the site. See README.md.');
}
