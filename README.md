# IoT-logging

A small website that shows temperature and humidity from a Raspberry Pi Pico
(DHT22), read from a Supabase table. PHP and plain JavaScript, no build step and
no database on the web server.

- Current values, plus lowest, highest and average for the selected period
- 6 h, 24 h, 7 d, 30 d, 90 d, all, or any start and end; drag across a chart to zoom in
- Time axis in the configured time zone; periods without readings are shaded, not bridged
- Refreshes every minute; warns when the sensor has been silent for 15 minutes

It runs on your own Windows PC (below) or on a web host.

> **There is no login yet.** On your own PC only you can open the site. On a web
> host, anyone who knows the address can see the data.

## Requirements

PHP 7.4 or newer with the cURL extension. Expected columns in the table: `id`
(ascending), `recorded_at` (timestamptz), `temperature`, `humidity`, `location`.
The key needs read access to the table.

## Run on Windows

1. **Install PHP once.** Open the Terminal app and run:

   ```
   winget install PHP.PHP.8.5
   ```

   Nothing needs to be configured. `start-website.bat` switches on the cURL extension
   itself, and the site uses the certificates built into Windows.
2. **Config file.** Copy `config.example.php`, fill it in and save it as
   `iot-logging-config.php` in this folder, next to `start-website.bat`. Git ignores it.
3. **Start.** Double-click `start-website.bat`. The browser opens
   <http://127.0.0.1:8000/>. Close the black window to stop the site.

Without winget: download the "x64 Thread Safe" ZIP from <https://www.php.net/downloads.php>,
extract it to `C:\php`, and install the Microsoft Visual C++ runtime linked on that page.
An existing XAMPP in `C:\xampp` is found too.

## Deploy on Hostinger

1. **Config file.** Copy `config.example.php`, fill it in and save it as
   `iot-logging-config.php`. Upload it with the File Manager to the folder that
   *contains* `public_html`, not into it:

   ```
   domains/example.com/
   ├── iot-logging-config.php     you upload this once
   ├── iot-logging-cache/         created automatically
   └── public_html/               deployed from public/ in this repo
   ```

   The site looks for the file up to four folders above itself, so a subfolder or
   subdomain below `public_html` works too.

2. **Connect the repo.** hPanel → your website → Advanced → GIT → Connect with GitHub.
   - Branch: `main`
   - Source directory: `public`
   - Deploy directory: the site's folder, e.g. `public_html`. A deploy replaces
     files there, so do not point it at a folder that holds another site.

3. **Open the site.** The first visit copies the whole history, which can take
   several seconds. After that only new readings are fetched.

Every push to `main` is then deployed automatically.

## How it works

`public/api.php` keeps a copy of the readings in `iot-logging-cache/` and asks
Supabase only for rows with a higher `id`, at most every 30 seconds. Periods up to
2 days show every reading. Longer ones are averaged in PHP to at most about 600
points, and a pale band shows the lowest and highest reading behind each average.

If you edit or delete old rows in Supabase, delete `iot-logging-cache/` so that the
copy is rebuilt.

## Troubleshooting

| Message | Cause |
|---|---|
| `iot-logging-config.php was not found` | The file is missing, misnamed or not above the site folder |
| `Supabase refused access` | Wrong key, or no read permission on the table |
| `Cannot create the cache folder` | PHP may not write there; set `cache_dir` in the config |

## Run on macOS or Linux

Put `iot-logging-config.php` in the repo folder (it is in `.gitignore`), then:

```
php -S localhost:8000 -t public
```

## Licence note

Charts are drawn with [uPlot](https://github.com/leeoniya/uPlot) 1.6.32 (MIT), included in
`public/assets/vendor/`.
