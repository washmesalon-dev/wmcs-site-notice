<?php
declare(strict_types=1);
/**
 * Daily refresh for the Social Media and SEO tile. Run from IONOS cron (CLI only):
 *   php8.x /full/path/to/cron_refresh.php
 *
 * 1. Site checks: reads the live pages' raw HTML and writes today's 8 SEO checks + health.
 * 2. Google reviews: rating and review count from the Places API (needs API key + place id).
 * 3. Google rank: top search phrases and average position from the Search Console API
 *    (uses a stored OAuth refresh token for a read-only Search Console scope; run
 *    oauth_authorize.php once, from your own computer, to obtain it -- see README.md).
 * Read-only toward the website and Google. Steps whose settings are missing are skipped and logged.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const CONFIG_FILE = __DIR__ . '/../social_seo_config.php'; // keep OUTSIDE the web root; see config.sample.php

date_default_timezone_set('America/Chicago');
$cfg = is_file(CONFIG_FILE) ? require CONFIG_FILE : null;
if (!is_array($cfg)) {
    fwrite(STDERR, "Missing config file: " . CONFIG_FILE . "\n");
    exit(2);
}

$site   = rtrim((string)($cfg['site'] ?? 'https://www.washmecarsalon.com'), '/');
$dbPath = (string)($cfg['db_path'] ?? (__DIR__ . '/social_seo.sqlite'));
$today  = date('Y-m-d');

$db = new PDO('sqlite:' . $dbPath, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec('CREATE TABLE IF NOT EXISTS reviews(id INTEGER PRIMARY KEY, d TEXT NOT NULL, rating REAL NOT NULL, cnt INTEGER NOT NULL)');
$db->exec('CREATE TABLE IF NOT EXISTS ranks(id INTEGER PRIMARY KEY, d TEXT NOT NULL, keyword TEXT NOT NULL, position REAL NOT NULL)');
$db->exec('CREATE TABLE IF NOT EXISTS seo_checks(d TEXT NOT NULL, metric TEXT NOT NULL, value INTEGER NOT NULL, detail TEXT NOT NULL, PRIMARY KEY(d, metric))');
$db->exec('CREATE TABLE IF NOT EXISTS runs(id INTEGER PRIMARY KEY, started TEXT NOT NULL, task TEXT NOT NULL, ok INTEGER NOT NULL, msg TEXT NOT NULL)');

// One run at a time.
$lock = fopen($dbPath . '.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Another run is in progress.\n");
    exit(0);
}

$failures = [];
function log_run(PDO $db, string $task, bool $ok, string $msg): void
{
    global $failures;
    $db->prepare('INSERT INTO runs(started,task,ok,msg) VALUES(?,?,?,?)')
       ->execute([date('c'), $task, $ok ? 1 : 0, mb_substr($msg, 0, 500)]);
    $db->exec('DELETE FROM runs WHERE id NOT IN (SELECT id FROM runs ORDER BY id DESC LIMIT 200)');
    if (!$ok) { $failures[] = "$task: $msg"; }
    echo ($ok ? 'OK   ' : 'FAIL ') . "$task: $msg\n";
}

function http(string $url, array $opts = []): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_USERAGENT => 'WMCS-SEO-Check/1.0 (+own site audit)',
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
    ] + $opts);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$code, is_string($body) ? $body : ''];
}

function analyze_page(string $html): array
{
    $r = ['title' => '', 'desc' => '', 'canonical' => false, 'og' => false, 'types' => [], 'img_alt' => 0, 'img_noalt' => 0];
    if (trim($html) === '') { return $r; }
    $doc = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8" ?>' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    $x = new DOMXPath($doc);

    $t = $x->query('//title');
    if ($t && $t->length) { $r['title'] = trim($t->item(0)->textContent); }
    foreach ($x->query('//meta[@name]') as $m) {
        if (strtolower($m->getAttribute('name')) === 'description') { $r['desc'] = trim($m->getAttribute('content')); }
    }
    foreach ($x->query('//link[@rel]') as $l) {
        if (in_array('canonical', preg_split('/\s+/', strtolower($l->getAttribute('rel'))) ?: [], true) && trim($l->getAttribute('href')) !== '') {
            $r['canonical'] = true;
        }
    }
    $ogT = $ogD = false;
    foreach ($x->query('//meta[@property]') as $m) {
        $p = strtolower($m->getAttribute('property'));
        if ($p === 'og:title' && trim($m->getAttribute('content')) !== '') { $ogT = true; }
        if ($p === 'og:description' && trim($m->getAttribute('content')) !== '') { $ogD = true; }
    }
    $r['og'] = $ogT && $ogD;
    foreach ($x->query('//script[@type]') as $s) {
        if (strtolower(trim($s->getAttribute('type'))) !== 'application/ld+json') { continue; }
        $j = json_decode($s->textContent, true);
        $stack = is_array($j) ? [$j] : [];
        while ($stack) {
            $n = array_pop($stack);
            if (!is_array($n)) { continue; }
            if (isset($n['@type'])) { foreach ((array)$n['@type'] as $ty) { if (is_string($ty)) { $r['types'][] = $ty; } } }
            foreach ($n as $v) { if (is_array($v)) { $stack[] = $v; } }
        }
    }
    foreach ($x->query('//img') as $i) {
        if (trim($i->getAttribute('alt')) !== '') { $r['img_alt']++; } else { $r['img_noalt']++; }
    }
    return $r;
}

// ================= 1. Site checks =================
try {
    $pages = ['', 'about.html', 'service.html', 'detail_service.html', 'gallery.html', 'coupons.html', 'giftcard.html', 'washpass.html',
        'loyaltyprogram.html', 'contact.html', 'location.html', 'faq.html', 'blog.html', 'team.html', 'booking.html', 'help.html',
        'privacy.html', 'terms.html', 'cookies.html', 'employment.html'];
    $ok = 0; $title = 0; $desc = 0; $canon = 0; $og = 0; $alt = 0; $noalt = 0; $schema = 0; $failed = [];
    $badAlt = [];
    foreach ($pages as $p) {
        [$code, $body] = http($site . '/' . $p);
        if ($code !== 200 || $body === '') { $failed[] = $p === '' ? 'index' : $p; continue; }
        $a = analyze_page($body);
        $ok++;
        if ($a['title'] !== '' && strcasecmp($a['title'], 'WasMeCarSalon') !== 0) { $title++; }
        if ($a['desc'] !== '' && stripos($a['desc'], 'Free Website Template') === false) { $desc++; }
        if ($a['canonical']) { $canon++; }
        if ($a['og']) { $og++; }
        $alt += $a['img_alt']; $noalt += $a['img_noalt'];
        if ($a['img_noalt'] > 0) { $badAlt[] = ($p === '' ? 'index' : $p) . ' (' . $a['img_noalt'] . ')'; }
        if ($p === '' && array_intersect($a['types'], ['LocalBusiness', 'AutoWash', 'AutomotiveBusiness', 'AutoRepair'])) { $schema = 100; }
    }
    if ($ok < 15) { throw new RuntimeException('Only ' . $ok . ' of 20 pages could be fetched; not saving checks. Failed: ' . implode(', ', $failed)); }
    [$sc, $sb] = http($site . '/sitemap.xml');
    $sitemap = ($sc === 200 && preg_match('/<(urlset|sitemapindex)/i', $sb) && stripos($sb, '<loc>') !== false) ? 100 : 0;
    [$rc, $rb] = http($site . '/robots.txt');
    $robots = ($rc === 200 && stripos($rb, 'user-agent') !== false) ? 100 : 0;
    $pct = fn(int $n, int $d): int => $d > 0 ? (int)round($n * 100 / $d) : 0;
    $vals = [
        'title_pct' => [$pct($title, $ok), "$title of $ok pages have a specific title"],
        'desc_pct' => [$pct($desc, $ok), "$desc of $ok pages have a real meta description"],
        'canonical_pct' => [$pct($canon, $ok), "$canon of $ok pages have a canonical link"],
        'og_pct' => [$pct($og, $ok), "$og of $ok pages have og:title and og:description"],
        'schema_pct' => [$schema, $schema ? 'Homepage has LocalBusiness/AutoWash JSON-LD' : 'Homepage has no LocalBusiness/AutoWash JSON-LD'],
        'sitemap' => [$sitemap, $sitemap ? 'sitemap.xml exists with entries' : 'sitemap.xml missing or empty'],
        'robots' => [$robots, $robots ? 'robots.txt exists with directives' : 'robots.txt missing or empty'],
        'alt_pct' => [$pct($alt, $alt + $noalt), "$alt of " . ($alt + $noalt) . ' images have alt text' . ($badAlt ? '; missing on ' . implode(', ', array_slice($badAlt, 0, 4)) : '')],
    ];
    $health = (int)round(array_sum(array_map(fn($v) => $v[0], $vals)) / 8);
    $vals['health'] = [$health, 'Average of the 8 checks above (raw HTML read by the server)'];
    $ins = $db->prepare('INSERT OR REPLACE INTO seo_checks(d,metric,value,detail) VALUES(?,?,?,?)');
    $db->beginTransaction();
    foreach ($vals as $m => [$v, $d]) { $ins->execute([$today, $m, $v, $d . ($failed ? ' (not fetched: ' . implode(', ', $failed) . ')' : '')]); }
    $db->commit();
    log_run($db, 'site_checks', true, "health $health, $ok pages read");
} catch (Throwable $e) {
    if ($db->inTransaction()) { $db->rollBack(); }
    log_run($db, 'site_checks', false, $e->getMessage());
}

// ================= 2. Google reviews (Places API) =================
try {
    $key = (string)($cfg['places_api_key'] ?? ''); $pid = (string)($cfg['place_id'] ?? '');
    if ($key === '' || $pid === '') {
        log_run($db, 'reviews', true, 'skipped: places_api_key or place_id not set');
    } else {
        [$code, $body] = http('https://places.googleapis.com/v1/places/' . rawurlencode($pid), [
            CURLOPT_HTTPHEADER => ['X-Goog-Api-Key: ' . $key, 'X-Goog-FieldMask: rating,userRatingCount'],
        ]);
        $j = json_decode($body, true);
        if ($code !== 200 || !isset($j['rating'], $j['userRatingCount'])) {
            throw new RuntimeException("Places API HTTP $code: " . mb_substr((string)($j['error']['message'] ?? 'no rating returned'), 0, 200));
        }
        $db->prepare('DELETE FROM reviews WHERE d = ?')->execute([$today]);
        $db->prepare('INSERT INTO reviews(d,rating,cnt) VALUES(?,?,?)')->execute([$today, (float)$j['rating'], (int)$j['userRatingCount']]);
        log_run($db, 'reviews', true, $j['rating'] . ' stars, ' . $j['userRatingCount'] . ' reviews');
    }
} catch (Throwable $e) {
    log_run($db, 'reviews', false, $e->getMessage());
}

// ================= 3. Search Console rank =================
// Auth: a stored OAuth refresh token (installed-app / loopback flow), not a service-account
// key file -- this project's Google Cloud org blocks service-account key creation.
// Run oauth_authorize.php once, from your own computer, to obtain sc_oauth_refresh_token.
try {
    $clientId = (string)($cfg['sc_oauth_client_id'] ?? '');
    $clientSecret = (string)($cfg['sc_oauth_client_secret'] ?? '');
    $refreshToken = (string)($cfg['sc_oauth_refresh_token'] ?? '');
    $scSite = (string)($cfg['sc_site'] ?? '');
    if ($clientId === '' || $clientSecret === '' || $refreshToken === '' || $scSite === '') {
        log_run($db, 'rank', true, 'skipped: sc_oauth_client_id/secret/refresh_token or sc_site not set');
    } else {
        [$tc, $tb] = http('https://oauth2.googleapis.com/token', [CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query([
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'refresh_token' => $refreshToken,
                'grant_type' => 'refresh_token',
            ])]);
        $tj = json_decode($tb, true);
        $tok = $tj['access_token'] ?? '';
        if ($tc !== 200 || $tok === '') {
            throw new RuntimeException("Google token HTTP $tc: " . mb_substr((string)($tj['error_description'] ?? $tj['error'] ?? ''), 0, 200)
                . ' (refresh token may be revoked -- rerun oauth_authorize.php)');
        }
        $end = date('Y-m-d', strtotime('-2 days')); $start = date('Y-m-d', strtotime('-29 days'));
        [$qc, $qb] = http('https://www.googleapis.com/webmasters/v3/sites/' . rawurlencode($scSite) . '/searchAnalytics/query', [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $tok, 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['startDate' => $start, 'endDate' => $end, 'dimensions' => ['query'], 'rowLimit' => 25]),
        ]);
        $q = json_decode($qb, true);
        if ($qc !== 200) {
            throw new RuntimeException("Search Console HTTP $qc: " . mb_substr((string)($q['error']['message'] ?? ''), 0, 200) . ' (is the signed-in Google account a verified user of this Search Console property?)');
        }
        $rows = $q['rows'] ?? [];
        if (!$rows) {
            log_run($db, 'rank', true, 'no search data yet for ' . "$start to $end");
        } else {
            usort($rows, fn($a, $b) => ($b['impressions'] ?? 0) <=> ($a['impressions'] ?? 0));
            $del = $db->prepare('DELETE FROM ranks WHERE d = ? AND keyword = ?');
            $add = $db->prepare('INSERT INTO ranks(d,keyword,position) VALUES(?,?,?)');
            $n = 0;
            foreach (array_slice($rows, 0, 5) as $r) {
                $kw = mb_substr(mb_strtolower((string)($r['keys'][0] ?? '')), 0, 80);
                if ($kw === '') { continue; }
                $del->execute([$today, $kw]);
                $add->execute([$today, $kw, round((float)$r['position'], 1)]);
                $n++;
            }
            log_run($db, 'rank', true, "$n phrases saved");
        }
    }
} catch (Throwable $e) {
    log_run($db, 'rank', false, $e->getMessage());
}

// Optional failure email (set alert_email in the config).
if ($failures && !empty($cfg['alert_email'])) {
    @mail((string)$cfg['alert_email'], 'Social Media and SEO refresh problem', implode("\n", $failures));
}
exit($failures ? 1 : 0);
