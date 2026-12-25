<?php
// Warehouse (gudang) open / close time: the head of the warehouse clocks in at the Margo machines (inside the warehouse) when she opens it,
// so her first scan of the day there is the opening time and a late scan the closing time. When she does not come, one of the backups
// opens it: config 'gudang_openers' = PINs, the head first (default Heni 9001, then Andhy 9008 and Susi 9005).

/** PINs that can open the warehouse, the head first. */
function gudang_openers()
{
    global $CONFIG;
    if (!empty($CONFIG['gudang_openers'])) return array_map('strval', (array)$CONFIG['gudang_openers']);
    return isset($CONFIG['gudang_opener_pin']) ? [(string)$CONFIG['gudang_opener_pin']] : ['9001', '9008', '9005'];
}

function gudang_pin()
{
    return gudang_openers()[0];
}

/** Who opened on a day: the head when she scanned at Margo, otherwise the backup who scanned there first. $byPin = [pin => [HH:MM, ...]]. */
function gudang_pick($byPin, $openers)
{
    if (!empty($byPin[$openers[0]])) return $openers[0];
    $best = null;
    foreach (array_slice($openers, 1) as $p) if (!empty($byPin[$p]) && ($best === null || min($byPin[$p]) < min($byPin[$best]))) $best = $p;
    return $best;
}

/** The warehouse a Margo machine stands in, named as in the main system: Margo_AF2 = Gudang Margomulyo AF-2. */
function gudang_name($device)
{
    return trim('Gudang Margomulyo ' . preg_replace(['/^.*margo(mulyo)?[\s_-]*/i', '/^AF[\s_-]*(?=\d)/i'], ['', 'AF-'], $device));
}

/** Scans of the opener of each day on the Margo machines: ['margo' => [sn => name], 'days' => [Y-m-d => ['t' => [HH:MM...], 'm' => [warehouse => 1], 'pin' => opener PIN, 'who' => name]]]. */
function gudang_scans($from, $to)
{
    $margo = q("SELECT sn, device_name FROM device WHERE device_name LIKE '%margo%'")->fetchAll(PDO::FETCH_KEY_PAIR);
    $margo = array_map('gudang_name', $margo);
    $openers = gudang_openers();
    $raw = [];
    if ($margo) {
        $in = implode(',', array_fill(0, count($margo), '?'));
        $inP = implode(',', array_fill(0, count($openers), '?'));
        foreach (q("SELECT pin, scan_date, sn FROM att_log WHERE pin IN ($inP) AND sn IN ($in) AND scan_date >= ? AND scan_date < ? + INTERVAL 1 DAY ORDER BY scan_date", array_merge($openers, array_keys($margo), [$from, $to])) as $r)
            $raw[substr($r['scan_date'], 0, 10)][(string)$r['pin']][] = [substr($r['scan_date'], 11, 5), $margo[$r['sn']]];
    }
    $names = $raw ? q('SELECT pegawai_pin, pegawai_nama FROM pegawai WHERE pegawai_pin IN (' . implode(',', array_fill(0, count($openers), '?')) . ')', $openers)->fetchAll(PDO::FETCH_KEY_PAIR) : [];
    $days = [];
    foreach ($raw as $d => $byPin) {
        $times = array_map(function ($l) { return array_column($l, 0); }, $byPin);
        $pin = gudang_pick($times, $openers);
        $days[$d] = ['t' => $times[$pin], 'm' => array_fill_keys(array_column($byPin[$pin], 1), 1), 'pin' => $pin, 'who' => isset($names[$pin]) ? $names[$pin] : $pin];
    }
    return ['margo' => $margo, 'days' => $days];
}

/**
 * Warehouse state for one day from its scan times and the current time: 'state' is open (first scan = opening time),
 * closed (a scan at least 2 hours after the first = closing time), not_yet (no scan; before $expect), late (no scan after $expect) or none.
 */
function gudang_state($times, $now, $expect = '08:00')
{
    if (!$times) return ['state' => $now > $expect ? 'late' : 'not_yet', 'open' => null, 'close' => null];
    sort($times);
    $open = $times[0];
    $last = end($times);
    $mins = function ($t) { return (int)substr($t, 0, 2) * 60 + (int)substr($t, 3, 2); };
    $closed = $mins($last) - $mins($open) >= 120;
    return ['state' => $closed ? 'closed' : 'open', 'open' => $open, 'close' => $closed ? $last : null];
}

/**
 * Late minutes of a check-in. Warehouse staff cannot start before the warehouse is opened, so when it opened ($openM) after the
 * scheduled start their lateness is counted from the opening time instead. Minutes from midnight; null $openM = normal rule.
 */
function late_minutes($inM, $startM, $tolerance, $openM = null, $grace = 5)
{
    if ($openM !== null && $openM > $startM) {   // the machine is inside the warehouse: staff queue behind the opener, so a few minutes after opening is on time
        return $inM - $openM > max((int)$tolerance, (int)$grace) ? $inM - $openM : 0;
    }
    return $inM - $startM > (int)$tolerance ? $inM - $startM : 0;
}

/**
 * Report rows grouped into named parts, in the order of $order (the order inside a part stays): [rows, [first row index => "Kantor (9 orang)"]].
 * $partOf gets the PIN in column 0. With rows in only one part there is nothing to separate, so no titles.
 */
function report_sections($rows, $order, $partOf)
{
    $parts = array_fill_keys($order, []);
    foreach ($rows as $r) $parts[$partOf($r[0])][] = $r;
    $parts = array_filter($parts);
    $out = $titles = [];
    foreach ($parts as $name => $p) {
        if (count($parts) > 1) $titles[count($out)] = $name . ' (' . count(array_unique(array_column($p, 0))) . ' orang)';
        $out = array_merge($out, $p);
    }
    return [$out, $titles];
}

/** [Y-m-d => ['m' => opening minute, 'pin' => who opened]] for the days in the range, and the ids of warehouse staff (department or office named gudang). */
function gudang_open_minutes($from, $to)
{
    $open = [];
    foreach (gudang_scans($from, $to)['days'] as $d => $v) { $t = min($v['t']); $open[$d] = ['m' => (int)substr($t, 0, 2) * 60 + (int)substr($t, 3, 2), 'pin' => $v['pin']]; }
    $staff = q("SELECT p.pegawai_id FROM pegawai p LEFT JOIN pembagian2 d ON d.pembagian2_id = p.pembagian2_id LEFT JOIN pembagian3 k ON k.pembagian3_id = p.pembagian3_id
                WHERE d.pembagian2_nama LIKE '%gudang%' OR k.pembagian3_nama LIKE '%gudang%'")->fetchAll(PDO::FETCH_COLUMN);
    return [$open, array_fill_keys(array_map('intval', $staff), true)];
}

/**
 * Overtime before the shift for staff who must come in early (config 'early_ot_pins', e.g. Heni and Yanuar collecting documents
 * at the office before going to the warehouse): minutes between the check-in and the scheduled start, counted like overtime after
 * work (at least $minEot minutes, at most $maxEot). 0 for a check-in at or after the start.
 */
function early_ot_minutes($inM, $startM, $minEot, $maxEot)
{
    $m = $startM - $inM;
    return $m >= max(1, (int)$minEot) ? min($m, (int)$maxEot ?: $m) : 0;
}

// ---------- KPI Gudang (quarterly: rolls and weight from WAU ERP, attendance from the scans) ----------

/** Warehouse team of the KPI: PIN => codes in the main system (masterkaryawan). Someone who drives and helps has a code for each. Config 'gudang_crew'. */
function gudang_crew()
{
    global $CONFIG;
    return !empty($CONFIG['gudang_crew']) ? $CONFIG['gudang_crew'] : [
        '9201' => ['H02', 'K05'], '9203' => ['H06'], '9205' => ['H08', 'K04'], '9204' => ['H09'],                   // Son, Rahmat, Ferdy, Mustari
        '9207' => ['H11', 'K41'], '9206' => ['H13'], '9211' => ['H14'], '9212' => ['H01']];                         // Rofik, Primus, Heriyanto, Wahyudi
}

/** Last finished pay quarter on $today: 21-12 to 20-03, 21-03 to 20-06, 21-06 to 20-09 or 21-09 to 20-12. */
function gudang_quarter($today)
{
    $y = (int)substr($today, 0, 4);
    $to = ($y - 1) . '-12-20';
    foreach (['03', '06', '09', '12'] as $m) if ("$y-$m-20" < $today) $to = "$y-$m-20";
    return [date('Y-m-21', strtotime(substr($to, 0, 7) . '-01 -3 months')), $to];
}

/** The pay quarter a day falls in. */
function gudang_quarter_of($day)
{
    return gudang_quarter(date('Y-m-d', strtotime($day . ' +3 months')));
}

/** Quarters to choose from, newest first: [first day => "Kuartal 1 2026 (21 Des 2025 – 20 Mar 2026)"]: the running one and the ones before, 8 or as far back as $from. */
function gudang_quarters($today, $from)
{
    $months = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    $day = function ($d) use ($months) { return (int)substr($d, 8, 2) . ' ' . $months[(int)substr($d, 5, 2) - 1] . ' ' . substr($d, 0, 4); };
    $out = [];
    for ($d = max($today, $from); count($out) < 8 || $d >= $from; $d = date('Y-m-d', strtotime("$a -1 day"))) {
        list($a, $b) = gudang_quarter_of($d);
        $out[$a] = 'Kuartal ' . (int)substr($b, 5, 2) / 3 . ' ' . substr($b, 0, 4) . ' (' . $day($a) . ' – ' . $day($b) . ')' . ($a <= $today && $today <= $b ? ', berjalan' : '');
    }
    return $out;
}

/** Decisions on the marked days of the KPI (work in the main system, no scan): ok 1 = present, 0 = not present; no row = not confirmed yet. */
function ensure_kpi_table()
{
    db()->exec("CREATE TABLE IF NOT EXISTS web_kpi_day (
        pin VARCHAR(32) NOT NULL,
        tgl DATE NOT NULL,
        ok TINYINT NOT NULL,
        decided_by VARCHAR(50) NOT NULL DEFAULT '',
        decided_at DATETIME NOT NULL,
        PRIMARY KEY (pin, tgl)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
}

/**
 * KPI per PIN for $from..$to. $lines = erp_crew() lines, some days wider than the period: rolls and kg go by the document's date (as the main system's
 * report), but the presence check of an unloading goes by the tanggal terima, because the record itself often carries the earlier RPB date. $scans = [pin => [Y-m-d => scan times]], $managers = ERP sign-ins of the warehouse managers (Heni AF2, Susi AF4),
 * $decided = [pin => [Y-m-d => 1 present | 0 not present]], $off = [pin => [Y-m-d => name]] non-working days (holiday or free in the schedule).
 * Coming in on a non-working day is lembur: not a working day and not a day present, only counted in 'offdays' and marked to be checked.
 * Every working day with work but no scan, and every non-working day with a scan or work, is a flag on the person. Until it is decided it counts as present only when a manager's unloading record names the
 * person, on a day someone of the team scanned.
 * A receipt with 'pinjam' in its note (pinjam fisik / stok: stock borrowed from another warehouse or customer, booked as arrived to be able to deliver) is left out of the
 * check: nothing was unloaded that day, the goods come another day. Its rolls and kg do count, as in the main system.
 * Working days = days anyone of the team scanned on a working day, plus days confirmed as present.
 * A working day on which two or more of them worked but nobody of the team has a scan = the machine's scans are missing ('lost'): left out of the count, nobody is marked.
 * Days present and days with a trip or unloading ('did') should match: a difference is a flag, or a day in 'idle' (scan, but no trip or unloading recorded).
 * Returns ['days' => n, 'lost' => [date, ...], 'rows' => [pin => ['terima', 'kirim', 'kg', 'here' => days present, 'did' => n, 'idle' => [date, ...], 'offdays' => n, 'flags' => [date => ['docs', 'why', 'count', 'off', 'ok' => 1|0|null]]]]].
 */
function gudang_kpi($crew, $lines, $scans, $managers, $decided = [], $off = [], $from = '', $to = '9999-12-31')
{
    $managers = array_map('strtolower', $managers);
    $pinOf = $rows = $open = $work = $did = [];
    foreach ($crew as $pin => $codes) {
        foreach ($codes as $c) $pinOf[$c] = $pin;
        $mine = isset($scans[$pin]) ? $scans[$pin] : [];
        $onDuty = array_diff_key($mine, isset($off[$pin]) ? $off[$pin] : []);
        $open += $onDuty;
        $rows[$pin] = ['terima' => 0, 'kirim' => 0, 'kg' => 0, 'here' => count($onDuty), 'offdays' => 0, 'flags' => []];
        foreach (array_diff_key($mine, $onDuty) as $d => $x) $work[$pin][$d] = [];
    }
    foreach ($lines as $l) {
        if (!isset($pinOf[$l['code']])) continue;
        $pin = $pinOf[$l['code']];
        if ($l['date'] >= $from && $l['date'] <= $to) {
            $rows[$pin][$l['kind']] += $l['rolls'];
            $rows[$pin]['kg'] += $l['kg'];
        }
        if (isset($l['note']) && stripos($l['note'], 'pinjam') !== false) continue;
        $d = $l['received'] !== '' ? $l['received'] : $l['date'];   // a trip or transfer has no tanggal terima
        if ($d < $from || $d > $to) continue;
        $did[$pin][$d] = 1;
        if (!isset($scans[$pin][$d]) || isset($off[$pin][$d])) $work[$pin][$d][] = $l;
    }
    $lost = $settled = [];
    foreach ($work as $pin => $dates) foreach ($dates as $d => $ls) {
        if (isset($open[$d]) || isset($off[$pin][$d])) continue;
        $lost[$d][$pin] = 1;
        if (isset($decided[$pin][$d])) $settled[$d] = 1;
    }
    $lost = array_filter(array_diff_key($lost, $settled), function ($pins) { return count($pins) > 1; });
    ksort($lost);
    foreach ($rows as $pin => $r) {
        $my = isset($did[$pin]) ? $did[$pin] : [];
        $free = isset($off[$pin]) ? $off[$pin] : [];
        $rows[$pin]['did'] = count(array_diff_key($my, $free, $lost));
        $rows[$pin]['idle'] = array_keys(array_diff_key(isset($scans[$pin]) ? $scans[$pin] : [], $free, $my));
        sort($rows[$pin]['idle']);
    }
    $days = $open;
    foreach ($work as $pin => $dates) {
        ksort($dates);
        foreach ($dates as $d => $ls) {
            $docs = $why = [];
            $count = false;
            $ok = isset($decided[$pin][$d]) ? (int)$decided[$pin][$d] : null;
            if (isset($off[$pin][$d])) {
                $scan = isset($scans[$pin][$d]) ? $scans[$pin][$d] : '';
                if ($ok === null ? $scan !== '' : $ok === 1) $rows[$pin]['offdays']++;
                $rows[$pin]['flags'][$d] = ['docs' => array_values(array_unique(array_column($ls, 'doc'))), 'why' => $off[$pin][$d] . ': ' . ($scan === '' ? 'tidak scan' : "scan $scan"), 'count' => false, 'off' => true, 'ok' => $ok];
                continue;
            }
            if (isset($lost[$d])) continue;
            foreach ($ls as $l) {
                $docs[] = $l['doc'];
                if (!isset($open[$d])) $why[] = 'Tidak ada tim gudang yang scan hari itu';
                elseif ($l['kind'] === 'kirim') $why[] = 'Trip tanpa scan';
                elseif (!in_array(strtolower($l['by']), $managers, true)) $why[] = 'Tidak scan, dicatat oleh ' . $l['by'];
                else { $count = true; $why[] = 'Tidak scan, dicatat kepala gudang (' . $l['by'] . ')'; }
            }
            if ($ok !== null) $count = $ok === 1;
            if ($ok === 1) $days[$d] = 1;
            if ($count) $rows[$pin]['here']++;
            $rows[$pin]['flags'][$d] = ['docs' => array_values(array_unique($docs)), 'why' => implode('; ', array_unique($why)), 'count' => $count, 'off' => false, 'ok' => $ok];
        }
    }
    return ['days' => count($days), 'lost' => array_keys($lost), 'rows' => $rows];
}
