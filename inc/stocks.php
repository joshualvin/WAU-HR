<?php
// Harga saham: share prices of the Indonesian exchange from Yahoo Finance's public chart feed (free, no key, a few minutes late).
// shortcut: an unofficial feed that can change or stop without notice, replace stock_quotes() with a paid source if that happens.

/** "bbca", " BBCA.JK" => "BBCA"; '' when it is not a 4-letter share code. */
function stock_code($s)
{
    $s = preg_replace('/\.JK$/', '', strtoupper(trim($s)));
    return preg_match('/^[A-Z]{4}$/', $s) ? $s : '';
}

/** One chart answer => ['name', 'price', 'prev' (yesterday's close), 'time', 'points' (today's prices)], or null without a price. */
function stock_parse($json)
{
    $d = json_decode((string)$json, true);
    $r = isset($d['chart']['result'][0]) ? $d['chart']['result'][0] : null;
    if (!isset($r['meta']['regularMarketPrice'])) return null;
    $m = $r['meta'];
    $pts = isset($r['indicators']['quote'][0]['close']) ? $r['indicators']['quote'][0]['close'] : [];
    return ['name' => isset($m['longName']) ? $m['longName'] : (isset($m['shortName']) ? $m['shortName'] : ''), 'price' => (float)$m['regularMarketPrice'],
            'prev' => (float)(isset($m['chartPreviousClose']) ? $m['chartPreviousClose'] : $m['regularMarketPrice']),
            'time' => isset($m['regularMarketTime']) ? (int)$m['regularMarketTime'] : 0,
            'points' => array_values(array_filter($pts, function ($p) { return $p !== null; }))];
}

/** [code => quote or null]. Kept for a minute for all users; when the feed does not answer, the last known price is shown. */
function stock_quotes($codes)
{
    $file = function ($c) { return sys_get_temp_dir() . "/wauhr_saham_$c.json"; };
    $mh = curl_multi_init();
    $hs = [];
    foreach ($codes as $c) {
        if (is_file($file($c)) && time() - filemtime($file($c)) < 60) continue;
        $hs[$c] = curl_init("https://query1.finance.yahoo.com/v8/finance/chart/$c.JK?interval=5m&range=1d");
        curl_setopt_array($hs[$c], [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 7, CURLOPT_USERAGENT => 'Mozilla/5.0']);
        curl_multi_add_handle($mh, $hs[$c]);
    }
    do { curl_multi_exec($mh, $busy); if ($busy) curl_multi_select($mh, 0.5); } while ($busy);
    foreach ($hs as $c => $h) {
        $body = curl_multi_getcontent($h);
        if (stock_parse($body)) @file_put_contents($file($c), $body, LOCK_EX);
        curl_multi_remove_handle($mh, $h);
    }
    $out = [];
    foreach ($codes as $c) $out[$c] = is_file($file($c)) ? stock_parse(file_get_contents($file($c))) : null;
    return $out;
}

/** Trend line of the day as SVG, with yesterday's close as a dashed line. */
function stock_spark($points, $prev, $w = 100, $h = 36)
{
    if (count($points) < 2) return '';
    $lo = min(min($points), $prev);
    $span = max(max($points), $prev) - $lo ?: 1;
    $y = function ($p) use ($lo, $span, $h) { return round($h - 2 - ($p - $lo) / $span * ($h - 4), 1); };
    $xy = [];
    foreach ($points as $i => $p) $xy[] = round($i / (count($points) - 1) * $w, 1) . ',' . $y($p);
    return "<svg class=\"spark\" viewBox=\"0 0 $w $h\" aria-hidden=\"true\"><path d=\"M0 {$y($prev)}H$w\"/><polyline points=\"" . implode(' ', $xy) . '"/></svg>';
}

/** "+50 (+0,89%)" */
function stock_change($price, $prev)
{
    $d = $price - $prev;
    $s = $d > 0 ? '+' : ($d < 0 ? '-' : '');
    return $s . number_format(abs($d), 0, ',', '.') . ' (' . $s . number_format($prev ? abs($d) / $prev * 100 : 0, 2, ',', '.') . '%)';
}

function ensure_stock_tables()
{
    db()->exec("CREATE TABLE IF NOT EXISTS web_watchlist (
        username VARCHAR(50) NOT NULL, code CHAR(4) NOT NULL,
        PRIMARY KEY (username, code)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
}

/** The user's share codes; an empty list starts again from these examples. */
function stock_list($user)
{
    return q('SELECT code FROM web_watchlist WHERE username = ? ORDER BY code', [$user])->fetchAll(PDO::FETCH_COLUMN) ?: ['ANTM', 'ASII', 'BBCA', 'BBRI', 'BLES', 'BMAS'];
}
