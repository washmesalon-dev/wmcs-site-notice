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
