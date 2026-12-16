# Social Media and SEO tile (PHP 8.x)

Files: `social_seo.php` (the whole tile) and `seo_checks.json` (seed history of site checks).

## Install
1. Copy both files to a folder in the ops app, for example `/tiles/social-seo/`.
2. In `social_seo.php`, replace the body of `ops_require_login()` with the ops app's own login/role check. Until you do, the tile answers 403 and shows nothing.
3. Point `$DB_PATH` to a folder outside the web root that PHP can write to (needs the `pdo_sqlite` extension).
4. Add a tile link named "Social Media and SEO" to the ops app menu.

## Notes
- SQLite file is created on first load and seeded from `seo_checks.json`.
- All forms use a CSRF token, parameterized SQL and escaped output.
- Reviews, rank and followers are entered by hand until Google data is connected.
- Nothing here changes the public website or social accounts.

## Automatic daily refresh (IONOS cron)
`cron_refresh.php` refreshes the tile without anyone running anything. It reads the site's raw HTML (so JSON-LD and image alt text are truly verified), the Google rating and review count (Places API) and top search phrases and positions (Search Console API).

1. Copy `config.sample.php` to `social_seo_config.php` one level above the tile folder (ideally outside the web root) and fill it in. The real file is never committed and its keys are never pasted into chat.
2. Google Cloud (free project): enable the **Places API (New)** and the **Search Console API**.
   - Create an API key, restrict it to the Places API (and to your server's IP if IONOS gives you a fixed one), and put it in `places_api_key`. The `place_id` is already filled in the sample.
   - Create a service account, download its JSON key to a private folder, set `sc_service_account_json`, then add the service account's email as a **Restricted** user in Search Console > Settings > Users and permissions.
3. Test by hand over SSH or the cron test run: `php8.x /full/path/ops-tile/cron_refresh.php`. It prints OK or FAIL for each step; steps without settings are skipped.
4. IONOS Hosting > Cron Jobs: add a daily job, for example at 05:30, command `php8.x /full/path/ops-tile/cron_refresh.php` (use the PHP CLI path IONOS shows).

Notes: runs are logged in the `runs` table and shown at the top of the tile. The script only reads from the website and Google. Search Console has no data before the property was verified (2026-12-16) and lags about two days. Windsor.ai and the Claude scheduled tasks become optional once this runs.
