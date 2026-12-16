<?php
declare(strict_types=1);
/**
 * Social Media and SEO tile for the WashMe ops app (PHP 8.x, no framework).
 *
 * INSTALL: see README.md. This file stays locked until you connect it to the
 * ops app's own login in ops_require_login() below.
 * Storage: SQLite file next to this script (PDO sqlite). Move the DB file
 * outside the web root (see $DB_PATH) before going live.
 */

// ---- 1. CONNECT TO THE OPS APP LOGIN (required) -------------------------
// Replace the body with your app's check, e.g. require its auth include and
// call its "is logged in / has role" function. Until then the tile refuses
// to run, so it can never be exposed by accident.
function ops_require_login(): void
{
    http_response_code(403);
    exit('Locked: connect ops_require_login() in social_seo.php to the ops app login.');
}

ops_require_login();

// ---- 2. Setup -----------------------------------------------------------
$CONFIG_FILE = __DIR__ . '/../social_seo_config.php'; // same file the cron script uses
$CFG     = is_file($CONFIG_FILE) ? (require $CONFIG_FILE) : [];
$DB_PATH = (string)($CFG['db_path'] ?? (__DIR__ . '/social_seo.sqlite')); // better: outside the web root
$SEED    = __DIR__ . '/seo_checks.json';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
if (empty($_SESSION['ss_csrf'])) {
    $_SESSION['ss_csrf'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['ss_csrf'];

header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; style-src 'unsafe-inline'; img-src data:; base-uri 'none'; form-action 'self'");

$db = new PDO('sqlite:' . $DB_PATH, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec('CREATE TABLE IF NOT EXISTS reviews(id INTEGER PRIMARY KEY, d TEXT NOT NULL, rating REAL NOT NULL, cnt INTEGER NOT NULL)');
$db->exec('CREATE TABLE IF NOT EXISTS ranks(id INTEGER PRIMARY KEY, d TEXT NOT NULL, keyword TEXT NOT NULL, position REAL NOT NULL)');
$db->exec('CREATE TABLE IF NOT EXISTS social(id INTEGER PRIMARY KEY, d TEXT NOT NULL, platform TEXT NOT NULL, followers INTEGER NOT NULL)');
$db->exec('CREATE TABLE IF NOT EXISTS seo_checks(d TEXT NOT NULL, metric TEXT NOT NULL, value INTEGER NOT NULL, detail TEXT NOT NULL, PRIMARY KEY(d, metric))');
$db->exec('CREATE TABLE IF NOT EXISTS fixes(id TEXT PRIMARY KEY, done INTEGER NOT NULL)');
$db->exec('CREATE TABLE IF NOT EXISTS runs(id INTEGER PRIMARY KEY, started TEXT NOT NULL, task TEXT NOT NULL, ok INTEGER NOT NULL, msg TEXT NOT NULL)');

if ((int)$db->query('SELECT COUNT(*) FROM seo_checks')->fetchColumn() === 0 && is_file($SEED)) {
    $rows = json_decode((string)file_get_contents($SEED), true);
    if (is_array($rows)) {
        $ins = $db->prepare('INSERT OR REPLACE INTO seo_checks(d,metric,value,detail) VALUES(?,?,?,?)');
        foreach ($rows as $r) {
            $ins->execute([(string)$r['date'], (string)$r['metric'], (int)$r['value'], (string)$r['detail']]);
        }
    }
}

// ---- 3. Helpers ---------------------------------------------------------
function h(mixed $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function valid_date(string $s): bool
{
    $d = DateTime::createFromFormat('Y-m-d', $s);
    return $d !== false && $d->format('Y-m-d') === $s;
}
function line_chart(array $series, bool $invert = false, ?float $min = null, ?float $max = null, string $label = 'chart'): string
{
    $pts = [];
    foreach ($series as $s) {
        foreach ($s['pts'] as $p) {
            $pts[] = $p;
        }
    }
    if (!$pts) {
        return '<div class="empty">No entries yet.</div>';
    }
    $W = 520; $H = 200; $L = 38; $R = 12; $T = 10; $B = 26;
    $xs = array_map(fn($p) => strtotime($p[0] . ' UTC'), $pts);
    $ys = array_map(fn($p) => (float)$p[1], $pts);
    $x0 = min($xs); $x1 = max($xs);
    if ($x1 === $x0) { $x1 = $x0 + 86400; }
    $y0 = $min ?? min($ys); $y1 = $max ?? max($ys);
    if ($min === null) {
        $pad = (($y1 - $y0) * 0.15) ?: 1.0;
        $y0 = max(0.0, $y0 - $pad); $y1 += $pad;
    }
    $X = fn($t) => $L + ($t - $x0) / ($x1 - $x0) * ($W - $L - $R);
    $Y = function ($v) use ($y0, $y1, $invert, $T, $H, $B) {
        $f = ($v - $y0) / (($y1 - $y0) ?: 1);
        if ($invert) { $f = 1 - $f; }
        return $T + (1 - $f) * ($H - $T - $B);
    };
    $colors = ['#0b6bcb', '#17803d', '#b26a00', '#8e44ad', '#c62828', '#00838f'];
    $o = '<svg viewBox="0 0 ' . $W . ' ' . $H . '" role="img" aria-label="' . h($label) . '">';
    for ($i = 0; $i <= 4; $i++) {
        $v = $y0 + ($y1 - $y0) * $i / 4;
        $yy = $Y($v);
        $o .= '<line x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . round($yy, 1) . '" y2="' . round($yy, 1) . '" stroke="#e1e5ea"/>'
            . '<text x="' . ($L - 5) . '" y="' . round($yy + 4, 1) . '" text-anchor="end" font-size="10" fill="#5d6b7a">' . h(round($v, 1)) . '</text>';
    }
    $o .= '<text x="' . $L . '" y="' . ($H - 6) . '" font-size="10" fill="#5d6b7a">' . h(date('n/j', $x0)) . '</text>'
        . '<text x="' . ($W - $R) . '" y="' . ($H - 6) . '" text-anchor="end" font-size="10" fill="#5d6b7a">' . h(date('n/j', $x1)) . '</text>';
    $legend = '';
    foreach (array_values($series) as $i => $s) {
        $c = $colors[$i % count($colors)];
        usort($s['pts'], fn($a, $b) => strcmp($a[0], $b[0]));
        $d = '';
        foreach ($s['pts'] as $k => $p) {
            $d .= ($k ? 'L' : 'M') . round($X(strtotime($p[0] . ' UTC')), 1) . ' ' . round($Y((float)$p[1]), 1) . ' ';
        }
        $o .= '<path d="' . $d . '" fill="none" stroke="' . $c . '" stroke-width="2"/>';
        foreach ($s['pts'] as $p) {
            $o .= '<circle cx="' . round($X(strtotime($p[0] . ' UTC')), 1) . '" cy="' . round($Y((float)$p[1]), 1) . '" r="3" fill="' . $c . '"><title>'
                . h($s['name'] . ' ' . $p[0] . ': ' . $p[1]) . '</title></circle>';
        }
        $legend .= '<span><i style="background:' . $c . '"></i>' . h($s['name']) . '</span>';
    }
    return $o . '</svg>' . (count($series) > 0 ? '<div class="legend">' . $legend . '</div>' : '');
}

// ---- 4. Actions (POST only, CSRF-checked, parameterized SQL) -------------
$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        exit('Bad request token. Reload the page and try again.');
    }
    $act = (string)($_POST['act'] ?? '');
    $date = (string)($_POST['d'] ?? '');
    try {
        if ($act === 'add_review' && valid_date($date)) {
            $r = (float)($_POST['rating'] ?? 0); $c = (int)($_POST['cnt'] ?? -1);
            if ($r >= 1 && $r <= 5 && $c >= 0) {
                $db->prepare('INSERT INTO reviews(d,rating,cnt) VALUES(?,?,?)')->execute([$date, $r, $c]);
                $msg = 'Review reading saved.';
            }
        } elseif ($act === 'add_rank' && valid_date($date)) {
            $k = mb_substr(trim((string)($_POST['keyword'] ?? '')), 0, 80); $p = (float)($_POST['position'] ?? 0);
            if ($k !== '' && $p >= 1 && $p <= 1000) {
                $db->prepare('INSERT INTO ranks(d,keyword,position) VALUES(?,?,?)')->execute([$date, mb_strtolower($k), $p]);
                $msg = 'Rank reading saved.';
            }
        } elseif ($act === 'add_social' && valid_date($date)) {
            $pl = (string)($_POST['platform'] ?? ''); $n = (int)($_POST['followers'] ?? -1);
            if (in_array($pl, ['Facebook', 'Instagram', 'Google', 'TikTok', 'YouTube', 'X'], true) && $n >= 0) {
                $db->prepare('INSERT INTO social(d,platform,followers) VALUES(?,?,?)')->execute([$date, $pl, $n]);
                $msg = 'Follower count saved.';
            }
        } elseif ($act === 'del') {
            $t = (string)($_POST['t'] ?? ''); $id = (int)($_POST['id'] ?? 0);
            if (in_array($t, ['reviews', 'ranks', 'social'], true)) { // table name from allow-list
                $db->prepare("DELETE FROM $t WHERE id = ?")->execute([$id]);
                $msg = 'Entry removed.';
            }
        } elseif ($act === 'fix') {
            $id = (string)($_POST['id'] ?? ''); $done = !empty($_POST['done']) ? 1 : 0;
            if (preg_match('/^[a-z]{2,12}$/', $id)) {
                $db->prepare('INSERT OR REPLACE INTO fixes(id,done) VALUES(?,?)')->execute([$id, $done]);
            }
        }
    } catch (Throwable $e) {
        error_log('social_seo: ' . $e->getMessage());
        $msg = 'Could not save. Check the server log.';
    }
    if ($msg !== '') { $_SESSION['ss_msg'] = $msg; }
    header('Location: ' . strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?'), true, 303);
    exit;
}
$flash = (string)($_SESSION['ss_msg'] ?? ''); unset($_SESSION['ss_msg']);

// ---- 5. Data for the page ------------------------------------------------
$latestDate = (string)$db->query('SELECT MAX(d) FROM seo_checks')->fetchColumn();
$cur = $db->prepare('SELECT metric,value,detail FROM seo_checks WHERE d = ?');
$cur->execute([$latestDate]);
$checks = [];
foreach ($cur as $r) { $checks[$r['metric']] = $r; }
$healthSeries = [['name' => 'Health', 'pts' => array_map(fn($r) => [$r['d'], $r['value']],
    $db->query("SELECT d,value FROM seo_checks WHERE metric='health' ORDER BY d")->fetchAll())]];
$ageDays = $latestDate ? (int)floor((time() - strtotime($latestDate . ' UTC')) / 86400) : 0;

$labels = ['title_pct' => 'Page titles', 'desc_pct' => 'Meta descriptions', 'canonical_pct' => 'Canonical links', 'og_pct' => 'Social share tags (og)',
    'schema_pct' => 'Local business schema', 'sitemap' => 'sitemap.xml', 'robots' => 'robots.txt', 'alt_pct' => 'Image alt text'];

$fixes = [
    ['schema', 'high', 'Add LocalBusiness (AutoWash) JSON-LD to the homepage', 'Name, address, phone, hours, geo, service area and social links. Validate with Google Rich Results Test.'],
    ['gbp', 'high', 'Complete and verify the Google Business Profile', 'Categories, services, hours, 10+ photos, weekly post.'],
    ['reviews', 'high', 'Ask happy customers for Google reviews and reply to every review', 'QR code or short link at the pay station and on receipts.'],
    ['placeholder', 'high', 'Replace placeholder text on booking, location, blog and team pages', '"123 Street, New York", Lorem ipsum posts dated 2045, duplicated team list.'],
    ['alt', 'medium', 'Add alt text on washpass.html, service.html, detail_service.html', 'Describe what each photo shows; leave decorative icons empty on purpose.'],
    ['emp', 'medium', 'Fix employment.html', 'Add canonical and og tags, and list it in sitemap.xml.'],
    ['coupons', 'medium', 'Update or remove expired coupons', 'Two coupons say "Valid Until October 1, 2022".'],
    ['nap', 'medium', 'Make name, address, phone and hours identical everywhere', 'Sunday hours differ between pages (8-6 vs 9-5).'],
    ['gsc', 'medium', 'Connect Google Search Console and submit the sitemap', 'Source of the real rank data.'],
    ['speed', 'later', 'Test mobile speed with PageSpeed Insights', 'Compress gallery images and lazy-load photos below the fold.'],
];
$doneFix = [];
foreach ($db->query('SELECT id,done FROM fixes') as $r) { $doneFix[$r['id']] = (int)$r['done']; }

$lastRuns = $db->query('SELECT task, ok, msg, started FROM runs WHERE id IN (SELECT MAX(id) FROM runs GROUP BY task) ORDER BY task')->fetchAll();
$rev  = $db->query('SELECT * FROM reviews ORDER BY d DESC, id DESC')->fetchAll();
$rank = $db->query('SELECT * FROM ranks ORDER BY d DESC, id DESC')->fetchAll();
$soc  = $db->query('SELECT * FROM social ORDER BY d DESC, id DESC')->fetchAll();

$revChart = line_chart([['name' => 'Rating', 'pts' => array_map(fn($r) => [$r['d'], $r['rating']], array_reverse($rev))]], false, 1.0, 5.0, 'Google rating over time');
$byKw = [];
foreach (array_reverse($rank) as $r) { $byKw[$r['keyword']][] = [$r['d'], $r['position']]; }
$rankSeries = []; foreach ($byKw as $k => $p) { $rankSeries[] = ['name' => $k, 'pts' => $p]; }
$rankChart = line_chart($rankSeries, true, null, null, 'Google position over time (lower is better)');
$byPl = [];
foreach (array_reverse($soc) as $r) { $byPl[$r['platform']][] = [$r['d'], $r['followers']]; }
$socSeries = []; foreach ($byPl as $k => $p) { $socSeries[] = ['name' => $k, 'pts' => $p]; }
$socChart = line_chart($socSeries, false, null, null, 'Followers over time');
$today = date('Y-m-d');

function hidden(string $csrf, string $act): string
{
    return '<input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="act" value="' . h($act) . '">';
}
function recent(array $rows, array $cols, string $table, string $csrf): string
{
    if (!$rows) { return ''; }
    $o = '<table><tr>';
    foreach ($cols as $c) { $o .= '<th>' . h($c[0]) . '</th>'; }
    $o .= '<th></th></tr>';
    foreach (array_slice($rows, 0, 8) as $r) {
        $o .= '<tr>';
        foreach ($cols as $c) { $o .= '<td>' . h($r[$c[1]]) . '</td>'; }
        $o .= '<td><form method="post" class="inl">' . hidden($csrf, 'del') . '<input type="hidden" name="t" value="' . h($table) . '"><input type="hidden" name="id" value="' . (int)$r['id'] . '"><button class="ghost" type="submit">Remove</button></form></td></tr>';
    }
    return $o . '</table>';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Social Media and SEO</title>
<style>
:root{--bg:#f6f7f9;--card:#fff;--ink:#16202b;--mute:#5d6b7a;--line:#e1e5ea;--brand:#0b6bcb;--good:#17803d;--warn:#b26a00;--bad:#c62828;--chip:#eef2f7}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.5 system-ui,-apple-system,Segoe UI,Roboto,sans-serif}
header,main{max-width:1100px;margin:0 auto;padding:16px 20px}main{display:grid;gap:16px;padding-top:0}
h1{font-size:22px;margin:0}.sub{color:var(--mute);font-size:13px}
.card{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:16px}.card h2{font-size:16px;margin:0 0 4px}
.note{color:var(--mute);font-size:13px;margin:0 0 12px}.grid2{display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:16px}
.banner{background:var(--card);border:1px solid var(--line);border-left:4px solid var(--warn);border-radius:8px;padding:10px 14px;font-size:13px}
.big{font-size:52px;font-weight:700;line-height:1}.big small{font-size:18px;color:var(--mute);font-weight:400}
table{width:100%;border-collapse:collapse;font-size:14px}th,td{text-align:left;padding:7px 6px;border-bottom:1px solid var(--line);vertical-align:top}th{color:var(--mute);font-size:12px}
.bar{height:8px;background:var(--chip);border-radius:4px;min-width:90px}.bar i{display:block;height:100%;border-radius:4px;background:var(--brand)}
.tag{font-size:11px;padding:1px 8px;border-radius:10px;background:var(--chip);color:var(--mute);white-space:nowrap}.tag.ok{color:var(--good)}.tag.un{color:var(--warn)}.tag.high{color:var(--bad)}
form.row{display:flex;flex-wrap:wrap;gap:8px;align-items:end;margin:0 0 12px}form.inl{display:inline;margin:0}
label{font-size:12px;color:var(--mute);display:grid;gap:2px}input,select,button{font:inherit;padding:7px 9px;border:1px solid var(--line);border-radius:8px;background:var(--bg);color:var(--ink)}
button{background:var(--brand);color:#fff;border:0;cursor:pointer}button.ghost{background:transparent;color:var(--mute);border:1px solid var(--line);padding:2px 8px;font-size:12px}
svg{width:100%;height:auto;display:block}.empty{color:var(--mute);font-size:13px;padding:18px 0;text-align:center}
.legend{display:flex;gap:12px;flex-wrap:wrap;font-size:12px;color:var(--mute);margin-top:6px}.legend i{display:inline-block;width:10px;height:10px;border-radius:2px;margin-right:4px}
.fix{display:flex;gap:10px;padding:9px 0;border-bottom:1px solid var(--line)}.fix:last-child{border:0}.fix .d{display:block;color:var(--mute);font-size:13px}
</style>
</head>
<body>
<header><h1>Social Media and SEO</h1><div class="sub">washmecarsalon.com &middot; WashMe Car Salon &amp; Lube, San Antonio</div></header>
<main>
<?php if ($flash !== ''): ?><div class="banner" role="status"><?= h($flash) ?></div><?php endif; ?>
<?php if ($lastRuns): ?><div class="banner" style="border-left-color:<?= array_sum(array_column($lastRuns, 'ok')) === count($lastRuns) ? '#17803d' : '#c62828' ?>">Automatic refresh:
<?php foreach ($lastRuns as $r): ?><b><?= h($r['task']) ?></b> <?= $r['ok'] ? 'ok' : 'FAILED' ?> (<?= h(substr($r['started'], 0, 16)) ?>) &mdash; <?= h($r['msg']) ?>. <?php endforeach; ?></div><?php endif; ?>
<?php if ($ageDays > 2): ?><div class="banner">Website readings are <?= (int)$ageDays ?> days old (latest <?= h($latestDate) ?>).</div><?php endif; ?>

<section class="card">
<h2>Website SEO health</h2>
<p class="note">Average of eight on-page checks. "Unverified" means the value was carried forward because the page text could not confirm it.</p>
<div style="display:flex;gap:20px;flex-wrap:wrap;align-items:center">
<div><div class="big"><?= h($checks['health']['value'] ?? '-') ?><small>/100</small></div><div class="sub">Latest reading <?= h($latestDate) ?></div></div>
<div style="flex:1;min-width:260px"><?= line_chart($healthSeries, false, 0.0, 100.0, 'Health score over time') ?></div>
</div>
<table style="margin-top:12px"><tr><th>Check</th><th>Score</th><th></th><th>Status</th><th>Detail</th></tr>
<?php foreach ($labels as $k => $name): $c = $checks[$k] ?? null; if (!$c) { continue; } $un = stripos($c['detail'], 'carried forward') !== false; ?>
<tr><td><?= h($name) ?></td><td><?= (int)$c['value'] ?>%</td><td><div class="bar"><i style="width:<?= (int)$c['value'] ?>%"></i></div></td>
<td><span class="tag <?= $un ? 'un' : 'ok' ?>"><?= $un ? 'unverified' : 'verified' ?></span></td><td><?= h($c['detail']) ?></td></tr>
<?php endforeach; ?>
</table>
</section>

<section class="card">
<h2>What to fix first</h2><p class="note">Tick an item when it is done.</p>
<?php foreach ($fixes as [$id, $pri, $title, $desc]): ?>
<div class="fix">
<form method="post" class="inl"><?= hidden($csrf, 'fix') ?><input type="hidden" name="id" value="<?= h($id) ?>">
<input type="checkbox" name="done" value="1" <?= !empty($doneFix[$id]) ? 'checked' : '' ?> onchange="this.form.submit()" aria-label="Done: <?= h($title) ?>"></form>
<div><b><?= h($title) ?></b> <span class="tag <?= $pri === 'high' ? 'high' : ($pri === 'medium' ? 'un' : '') ?>"><?= h($pri) ?></span><span class="d"><?= h($desc) ?></span></div>
</div>
<?php endforeach; ?>
</section>

<div class="grid2">
<section class="card"><h2>Google reviews</h2><p class="note">Rating and total review count from the Google Business Profile.</p>
<form method="post" class="row"><?= hidden($csrf, 'add_review') ?>
<label>Date<input type="date" name="d" value="<?= h($today) ?>" required></label>
<label>Rating<input type="number" name="rating" step="0.1" min="1" max="5" required style="width:80px"></label>
<label>Total reviews<input type="number" name="cnt" min="0" required style="width:100px"></label><button>Add</button></form>
<?= $revChart ?>
<?= recent($rev, [['Date', 'd'], ['Rating', 'rating'], ['Reviews', 'cnt']], 'reviews', $csrf) ?>
</section>
<section class="card"><h2>Google rank</h2><p class="note">Average position per search phrase (1 is the top). Source: Search Console.</p>
<form method="post" class="row"><?= hidden($csrf, 'add_rank') ?>
<label>Date<input type="date" name="d" value="<?= h($today) ?>" required></label>
<label>Search phrase<input type="text" name="keyword" maxlength="80" required placeholder="car wash san antonio" style="width:190px"></label>
<label>Position<input type="number" name="position" step="0.1" min="1" required style="width:80px"></label><button>Add</button></form>
<?= $rankChart ?>
<?= recent($rank, [['Date', 'd'], ['Phrase', 'keyword'], ['Position', 'position']], 'ranks', $csrf) ?>
</section>
</div>

<section class="card"><h2>Social media followers</h2><p class="note">Follower counts per platform, entered weekly.</p>
<form method="post" class="row"><?= hidden($csrf, 'add_social') ?>
<label>Date<input type="date" name="d" value="<?= h($today) ?>" required></label>
<label>Platform<select name="platform"><?php foreach (['Facebook', 'Instagram', 'Google', 'TikTok', 'YouTube', 'X'] as $p): ?><option><?= h($p) ?></option><?php endforeach; ?></select></label>
<label>Followers<input type="number" name="followers" min="0" required style="width:110px"></label><button>Add</button></form>
<?= $socChart ?>
<?= recent($soc, [['Date', 'd'], ['Platform', 'platform'], ['Followers', 'followers']], 'social', $csrf) ?>
</section>
</main>
</body>
</html>
