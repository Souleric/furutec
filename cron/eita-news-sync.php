<?php
/**
 * Furutec — EITA news sync (no AI, no database, no third-party service).
 *
 * WHAT IT DOES
 *   Fetches the latest News and Events posts from the EITA group website's
 *   public WordPress feed and saves them to  assets/eita-news.json.
 *   The homepage ("Events & Newsletter" section) reads that file and shows
 *   the cards.  If EITA's site is down or returns nothing usable, the last
 *   good copy is kept, so the section never goes blank.
 *
 * HOW IT RUNS
 *   1. cPanel > Cron Jobs, once a day (see README "EITA news feed"):
 *        php /home/<account>/public_html/cron/eita-news-sync.php
 *   2. Safety net: the homepage pings this file over the web when the saved
 *      copy is more than 3 days old (or missing).  A web call does nothing
 *      if the saved copy is younger than WEB_MIN_AGE, so it cannot be used
 *      to hammer EITA's server.
 *
 * IF EITA CHANGES THEIR WEBSITE
 *   Update the three settings below.  The category ids come from
 *   https://eita.com.my/wp-json/wp/v2/categories
 *
 * PHP 5.6 / 7.3-safe.  json_encode/json_decode are not compiled on this
 * host, so the editor's hand-rolled fx_json_* helpers are used.
 */

// ---- Settings --------------------------------------------------------------
$EITA_API      = 'https://eita.com.my/wp-json/wp/v2/posts';
$EITA_HOST     = 'eita.com.my';          // links/images must be on this host
$CATEGORIES    = array('news' => 11, 'events' => 12);
$PER_ROW       = 3;                      // cards per row on the homepage
$WEB_MIN_AGE   = 6 * 3600;               // web calls: skip if copy is younger
$HTTP_TIMEOUT  = 30;                     // EITA's feed takes 4-5 s per call
// Words kept in capitals when an ALL-CAPS headline is turned into Title Case.
$KEEP_UPPER    = array('EITA','LRT','MRT','KTM','AGM','EGM','CSR','ESG','HQ','KL','CEO','CFO','COO',
                       'IT','AI','EV','UPS','HVAC','M&E','Q1','Q2','Q3','Q4','SJK','SJKC','(C)','ISO','UL','IEC','TNB','MIDA');
// ----------------------------------------------------------------------------

$IS_CLI  = (php_sapi_name() === 'cli');
$ROOT    = dirname(__DIR__);
$OUT     = $ROOT . '/assets/eita-news.json';

require_once $ROOT . '/editor/lib/util.php';   // fx_json_encode / fx_json_decode

if (!$IS_CLI) {
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
}
function eita_say($msg) { echo $msg . "\n"; }

// Web calls are throttled; the cron (CLI) call always runs.
if (!$IS_CLI && is_file($OUT) && (time() - filemtime($OUT)) < $WEB_MIN_AGE) {
    eita_say('fresh');
    exit;
}

// One run at a time.
$lock = @fopen($ROOT . '/assets/eita-news.lock', 'c');
if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) { eita_say('busy'); exit; }

@set_time_limit(120);
@ignore_user_abort(true);

/** GET a URL.  Returns the body string, or null on any failure. */
function eita_http_get($url, $timeout) {
    $ua = 'FurutecNewsSync/1.0 (+https://furutec.com.my)';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_USERAGENT      => $ua,
            CURLOPT_HTTPHEADER     => array('Accept: application/json'),
        ));
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (PHP_VERSION_ID < 80000) curl_close($ch);   // no-op (and deprecated) on PHP 8+
        return ($body !== false && $code === 200) ? $body : null;
    }
    if (ini_get('allow_url_fopen')) {
        $ctx = stream_context_create(array('http' => array(
            'method' => 'GET', 'timeout' => $timeout, 'ignore_errors' => false,
            'header' => "User-Agent: $ua\r\nAccept: application/json\r\n",
        )));
        $body = @file_get_contents($url, false, $ctx);
        return ($body === false) ? null : $body;
    }
    return null;
}

/** True when $url is an https URL on the EITA host (or a subdomain). */
function eita_url_ok($url, $host) {
    if (!is_string($url) || strpos($url, 'https://') !== 0) return false;
    $h = strtolower((string)parse_url($url, PHP_URL_HOST));
    return $h === $host || substr($h, -strlen('.' . $host)) === '.' . $host;
}

/** Plain-text headline: decode entities, drop tags, tidy spaces, fix ALL CAPS. */
function eita_clean_title($raw, $keepUpper) {
    $t = html_entity_decode(strip_tags((string)$raw), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $t = trim(preg_replace('/\s+/u', ' ', $t));
    // Only touch headlines that are entirely upper-case ASCII letters;
    // anything with lower-case or non-Latin text (e.g. Chinese) is left alone.
    // Curly quotes, dashes and the ellipsis are allowed as punctuation.
    if ($t !== '' && preg_match('/[A-Z]/', $t) && !preg_match('/[a-z]/', $t)
        && !preg_match('/[^\x00-\x7F\x{2018}\x{2019}\x{201C}\x{201D}\x{2013}\x{2014}\x{2026}]/u', $t)) {
        $small = array('a','an','and','as','at','but','by','for','in','of','on','or','the','to','with','from');
        $words = explode(' ', $t);
        foreach ($words as $i => $w) {
            $core = trim($w, ".,:;!?'\"()[]");
            if ($core === '' || in_array($core, $keepUpper, true) || in_array($w, $keepUpper, true) || preg_match('/\d/', $core)) continue;
            $lw = strtolower($w);
            if ($i > 0 && in_array(strtolower($core), $small, true)) { $words[$i] = $lw; continue; }
            // Capitalise the first letter, and the letter after a hyphen.
            $words[$i] = preg_replace_callback('/(^[^a-z]*|-)([a-z])/', function ($m) { return $m[1] . strtoupper($m[2]); }, $lw);
        }
        $t = implode(' ', $words);
    }
    if (strlen($t) > 300) $t = substr($t, 0, 300);
    return $t;
}

/** Fetch one category.  Returns a list of card arrays, or null on failure. */
function eita_fetch_category($api, $catId, $count, $host, $timeout, $keepUpper) {
    $url = $api . '?categories=' . (int)$catId . '&per_page=' . (int)$count
         . '&orderby=date&order=desc&_embed=wp:featuredmedia&_fields=date,title,link,_links,_embedded';
    $body = eita_http_get($url, $timeout);
    if ($body === null) return null;
    $posts = fx_json_decode($body);
    if (!is_array($posts)) return null;

    $out = array();
    foreach ($posts as $p) {
        if (!is_array($p)) continue;
        $link  = isset($p['link']) ? $p['link'] : '';
        $title = isset($p['title']['rendered']) ? eita_clean_title($p['title']['rendered'], $keepUpper) : '';
        $ts    = isset($p['date']) ? strtotime($p['date']) : false;
        if ($title === '' || !$ts || !eita_url_ok($link, $host)) continue;

        // Prefer a ~768px rendition; fall back to whatever exists.
        $img = '';
        if (isset($p['_embedded']['wp:featuredmedia'][0]) && is_array($p['_embedded']['wp:featuredmedia'][0])) {
            $m = $p['_embedded']['wp:featuredmedia'][0];
            $sizes = isset($m['media_details']['sizes']) && is_array($m['media_details']['sizes']) ? $m['media_details']['sizes'] : array();
            foreach (array('medium_large', 'large', 'medium', 'full') as $k) {
                if (isset($sizes[$k]['source_url']) && eita_url_ok($sizes[$k]['source_url'], $host)) { $img = $sizes[$k]['source_url']; break; }
            }
            if ($img === '' && isset($m['source_url']) && eita_url_ok($m['source_url'], $host)) $img = $m['source_url'];
        }

        $out[] = array(
            'title' => $title,
            'url'   => $link,
            'date'  => date('M j, Y', $ts),      // e.g. "Nov 21, 2026"
            'iso'   => date('Y-m-d', $ts),
            'image' => $img,
        );
        if (count($out) >= $count) break;
    }
    return $out;
}

// Start from the last good copy so a failed category keeps its old cards.
$data = array('news' => array(), 'events' => array());
if (is_file($OUT)) {
    $prev = fx_json_decode((string)@file_get_contents($OUT));
    if (is_array($prev)) {
        foreach (array('news', 'events') as $k) {
            if (isset($prev[$k]) && is_array($prev[$k])) $data[$k] = $prev[$k];
        }
    }
}

$updated = array();
foreach ($CATEGORIES as $key => $catId) {
    $items = eita_fetch_category($EITA_API, $catId, $PER_ROW, $EITA_HOST, $HTTP_TIMEOUT, $KEEP_UPPER);
    if (is_array($items) && count($items) > 0) { $data[$key] = $items; $updated[] = $key; }
}

if (count($updated) === 0) {
    // Nothing usable came back: leave the saved copy exactly as it was.
    eita_say('failed: EITA feed gave nothing usable; kept the last good copy');
    if ($IS_CLI) exit(1);
    exit;
}

$data['source']     = 'https://' . $EITA_HOST . '/';
$data['fetched_at'] = gmdate('Y-m-d\TH:i:s\Z');
$data['status']     = (count($updated) === count($CATEGORIES)) ? 'ok' : 'partial';

// Write atomically so the homepage never reads a half-written file.
$tmp = $OUT . '.tmp';
if (@file_put_contents($tmp, fx_json_encode($data), LOCK_EX) === false || !@rename($tmp, $OUT)) {
    @unlink($tmp);
    eita_say('failed: could not write assets/eita-news.json (check folder permissions)');
    if ($IS_CLI) exit(1);
    exit;
}
@chmod($OUT, 0644);
eita_say($data['status'] . ': ' . count($data['news']) . ' news, ' . count($data['events']) . ' events (updated: ' . implode(', ', $updated) . ')');
