<?php
// Self-check for the warehouse open / close state: php tests/gudang_test.php  (no database)
require __DIR__ . '/../inc/gudang.php';
$ok = 0;
function check($label, $got, $want) { global $ok; if ($got !== $want) { fwrite(STDERR, "FAIL $label: got " . var_export($got, true) . ', want ' . var_export($want, true) . "\n"); exit(1); } $ok++; }
check('no scan before the expected time', gudang_state([], '07:30'), ['state' => 'not_yet', 'open' => null, 'close' => null]);
check('no scan after the expected time', gudang_state([], '09:15')['state'], 'late');
check('one scan = open', gudang_state(['07:02'], '10:00'), ['state' => 'open', 'open' => '07:02', 'close' => null]);
check('scans out of order, a second scan soon after is still open', gudang_state(['07:10', '07:02'], '08:00'), ['state' => 'open', 'open' => '07:02', 'close' => null]);
check('a scan 2h or more later is the closing time', gudang_state(['07:02', '12:00', '17:05'], '18:00'), ['state' => 'closed', 'open' => '07:02', 'close' => '17:05']);
check('exactly 2 hours counts', gudang_state(['08:00', '10:00'], '10:30')['state'], 'closed');
check('normal: late after the tolerance', late_minutes(8 * 60 + 12, 8 * 60, 5), 12);
check('normal: within the tolerance', late_minutes(8 * 60 + 4, 8 * 60, 5), 0);
check('warehouse opened 08:20, scanned 08:24: within the 5-minute queue grace', late_minutes(8 * 60 + 24, 8 * 60, 0, 8 * 60 + 20), 0);
check('warehouse opened 08:20, scanned 08:32: 12 minutes late', late_minutes(8 * 60 + 32, 8 * 60, 0, 8 * 60 + 20), 12);
check('grace 0 counts every minute after opening', late_minutes(8 * 60 + 22, 8 * 60, 0, 8 * 60 + 20, 0), 2);
check('warehouse opened 08:20, arrived 08:15: not late', late_minutes(8 * 60 + 15, 8 * 60, 0, 8 * 60 + 20), 0);
check('warehouse opened early: normal start counts', late_minutes(8 * 60 + 10, 8 * 60, 0, 7 * 60 + 40), 10);
$op = ['9001', '9008', '9005'];
check('Heni scanned at Margo: she opened, even if a backup scanned earlier', gudang_pick(['9008' => ['07:40'], '9001' => ['08:05']], $op), '9001');
check('Heni absent: the backup who scanned first opened', gudang_pick(['9005' => ['08:10'], '9008' => ['08:02', '16:00']], $op), '9008');
check('machine name shown as the warehouse', array_map('gudang_name', ['Margo_AF2', 'Margo_AF4', 'Margo_Old', 'Gudang Margomulyo AF-2']), ['Gudang Margomulyo AF-2', 'Gudang Margomulyo AF-4', 'Gudang Margomulyo Old', 'Gudang Margomulyo AF-2']);
check('nobody of them at Margo', gudang_pick(['1234' => ['08:00']], $op), null);
check('early 07:00 for an 08:00 start: 60 minutes lembur', early_ot_minutes(7 * 60, 8 * 60, 30, 240), 60);
check('a few minutes early is below the minimum', early_ot_minutes(7 * 60 + 50, 8 * 60, 30, 240), 0);
check('on time or late: no early lembur', [early_ot_minutes(8 * 60, 8 * 60, 30, 240), early_ot_minutes(8 * 60 + 5, 8 * 60, 30, 240)], [0, 0]);
check('capped at the maximum', early_ot_minutes(5 * 60, 8 * 60, 30, 120), 120);
$part = function ($pin) { return $pin >= 9200 ? 'Gudang' : 'Kantor'; };
check('office first, the order inside a part stays, people counted once', report_sections([['9201', 'a'], ['9002', 'b'], ['9201', 'c']], ['Kantor', 'Gudang'], $part),
      [[['9002', 'b'], ['9201', 'a'], ['9201', 'c']], [0 => 'Kantor (1 orang)', 1 => 'Gudang (1 orang)']]);
check('only one part: no titles', report_sections([['9201', 'a']], ['Kantor', 'Gudang'], $part), [[['9201', 'a']], []]);
check('no rows', report_sections([], ['Kantor', 'Gudang'], $part), [[], []]);

// KPI Gudang
check('quarter after 20 December', gudang_quarter('2026-12-24'), ['2026-09-21', '2026-12-20']);
check('quarter on its last day is not finished yet', gudang_quarter('2026-06-20'), ['2025-12-21', '2026-03-20']);
check('quarter just finished', gudang_quarter('2026-06-21'), ['2026-03-21', '2026-06-20']);
check('quarter in January', gudang_quarter('2027-01-05'), ['2026-09-21', '2026-12-20']);
check('the quarter a day falls in, first and last day too', array_map(function ($d) { return implode(' ', gudang_quarter_of($d)); }, ['2025-12-21', '2026-01-31', '2026-03-20', '2026-06-21', '2026-08-31', '2026-11-30', '2026-12-20', '2026-12-21']),
      ['2025-12-21 2026-03-20', '2025-12-21 2026-03-20', '2025-12-21 2026-03-20', '2026-06-21 2026-09-20', '2026-06-21 2026-09-20', '2026-09-21 2026-12-20', '2026-09-21 2026-12-20', '2026-12-21 2027-03-20']);
$qs = gudang_quarters('2026-12-24', '2026-09-21');
check('quarters to choose from', [count($qs), array_slice($qs, 0, 2), isset($qs['2025-03-21']), count(gudang_quarters('2026-12-24', '2023-12-21'))],
      [8, ['2026-12-21' => 'Kuartal 1 2027 (21 Des 2026 – 20 Mar 2027), berjalan', '2026-09-21' => 'Kuartal 4 2026 (21 Sep 2026 – 20 Des 2026)'], true, 13]);
$ln = function ($d, $doc, $kind, $code, $by = '', $rec = '', $rolls = 10) { return ['date' => $d, 'doc' => $doc, 'kind' => $kind, 'code' => $code, 'rolls' => $rolls, 'kg' => 100, 'by' => $by, 'received' => $rec]; };
$k = gudang_kpi(['1' => ['H08', 'K04'], '2' => ['H11']], [
    $ln('2026-04-01', 'SH1', 'kirim', 'K04'), $ln('2026-04-01', 'TB1', 'terima', 'H08', 'Henny', '2026-04-01', 2.5), $ln('2026-04-01', 'SH1', 'kirim', 'H99'),
    $ln('2026-04-02', 'TB2', 'terima', 'H08', 'SUSI', '2026-04-02'), $ln('2026-04-02', 'TB3', 'terima', 'H08', 'Guest', '2026-04-02'),   // a manager says present
    $ln('2026-04-03', 'MS1', 'terima', 'H08', 'Henny'),                    // transfer without a receipt date
    $ln('2026-04-01', 'TB4', 'terima', 'H11', 'Henny', '2026-04-02'),      // received a day later, and scanned that day: nothing to check
    $ln('2026-04-05', 'TB5', 'terima', 'H11', 'Henny', '2026-04-05')],     // nobody scanned that day
    ['1' => ['2026-04-01' => 1], '2' => ['2026-04-02' => 1, '2026-04-03' => 1]], ['Henny', 'susi']);
check('working days = days anyone scanned', $k['days'], 3);
check('both codes add up, others are left out', [$k['rows'][1]['kirim'], $k['rows'][1]['terima'], $k['rows'][1]['kg']], [10, 32.5, 500]);
$f = function ($k, $pin) { return array_map(function ($x) { return [$x['count'], $x['ok'], $x['why']]; }, $k['rows'][$pin]['flags']); };
check('a manager record counts until decided', [$k['rows'][1]['here'], $f($k, 1)], [3, ['2026-04-02' => [true, null, 'Tidak scan, dicatat kepala gudang (SUSI); Tidak scan, dicatat oleh Guest'], '2026-04-03' => [true, null, 'Tidak scan, dicatat kepala gudang (Henny)']]]);
check('other work without a scan is only marked', [$k['rows'][2]['here'], $f($k, 2)], [2, ['2026-04-05' => [false, null, 'Tidak ada tim gudang yang scan hari itu']]]);
$k = gudang_kpi(['1' => ['H08'], '2' => ['H11']], [$ln('2026-04-02', 'TB2', 'terima', 'H08', 'susi', '2026-04-02'), $ln('2026-04-05', 'TB5', 'terima', 'H11', 'Guest', '2026-04-05')],
    ['2' => ['2026-04-02' => 1]], ['susi'], ['1' => ['2026-04-02' => '0'], '2' => ['2026-04-05' => '1']]);
check('a decision wins over the rule', [$k['rows'][1]['here'], $k['rows'][2]['here']], [0, 2]);
check('a day confirmed as present is a working day', $k['days'], 2);
$k = gudang_kpi(['1' => ['H08'], '2' => ['H11']], [$ln('2026-06-19', 'TB8', 'terima', 'H08', 'susi', '2026-06-22'), $ln('2026-06-22', 'TB9', 'terima', 'H08', 'susi', '2026-06-20'), $ln('2026-06-18', 'TB10', 'terima', 'H08', 'susi', '2026-06-19')],
    ['1' => ['2026-06-18' => '08:00'], '2' => ['2026-06-19' => '08:00', '2026-06-20' => '08:00']], ['susi'], [], [], '2026-03-21', '2026-06-20');
check('rolls go by the document date, the presence check by the tanggal terima, both only inside the quarter', [$k['rows'][1]['terima'], $k['rows'][1]['here'], array_map(function ($x) { return $x['docs']; }, $k['rows'][1]['flags'])],
      [20, 3, ['2026-06-19' => ['TB10'], '2026-06-20' => ['TB9']]]);
$pj = ['note' => 'PINJAM FISIK UNTUK X'];
$k = gudang_kpi(['1' => ['H08'], '2' => ['H11']], [$ln('2026-04-02', 'TB1', 'terima', 'H08', 'susi', '2026-04-02') + $pj, $ln('2026-04-03', 'TB2', 'terima', 'H08', 'susi', '2026-04-03') + $pj, $ln('2026-04-03', 'TB3', 'terima', 'H08', 'susi', '2026-04-03')],
    ['2' => ['2026-04-02' => '08:00', '2026-04-03' => '08:00']], ['susi']);
check('borrowed stock is not checked, a normal receipt the same day is; its rolls count', [$k['rows'][1]['terima'], $k['rows'][1]['here'], $f($k, 1)],
      [30, 1, ['2026-04-03' => [true, null, 'Tidak scan, dicatat kepala gudang (susi)']]]);
$k = gudang_kpi(['1' => ['H08', 'K04']], [$ln('2026-04-01', 'SH1', 'kirim', 'K04'), $ln('2026-04-01', 'TB1', 'terima', 'H08', 'susi', '2026-04-02'), $ln('2026-04-03', 'TB2', 'terima', 'H08', 'Guest', '2026-04-03'), $ln('2026-04-04', 'TB3', 'terima', 'H08', 'susi', '2026-04-04') + $pj, $ln('2026-04-05', 'SH2', 'kirim', 'K04')],
    ['1' => ['2026-04-01' => '08:00', '2026-04-02' => '08:00', '2026-04-04' => '08:00', '2026-04-05' => '08:00']], ['susi'], [], ['1' => ['2026-04-05' => 'Hari Minggu']]);
check('days delivering or unloading: working days only, with or without a scan, borrowed stock left out', [$k['rows'][1]['here'], $k['rows'][1]['did'], array_keys($k['rows'][1]['flags'])], [3, 3, ['2026-04-03', '2026-04-05']]);
$lostTest = function ($decided) use ($ln) {
    $k = gudang_kpi(['1' => ['H08'], '2' => ['H11']], [$ln('2026-07-27', 'SH1', 'kirim', 'H08'), $ln('2026-07-27', 'SH1', 'kirim', 'H11'), $ln('2026-07-28', 'SH2', 'kirim', 'H11')], ['1' => ['2026-07-24' => '08:00']], ['susi'], $decided);
    return [$k['lost'], $k['days'], $k['rows'][1]['kirim'], array_keys($k['rows'][1]['flags']), array_keys($k['rows'][2]['flags'])];
};
check('two worked, nobody scanned: the scans are missing, nobody is marked; one alone is still marked', $lostTest([]), [['2026-07-27'], 1, 10, [], ['2026-07-28']]);
check('a day someone decided by hand is handled per person again', $lostTest(['1' => ['2026-07-27' => '1']]), [[], 2, 10, ['2026-07-27'], ['2026-07-27', '2026-07-28']]);
$offTest = function ($decided) use ($ln) {
    $o = ['2026-05-28' => 'Cuti bersama', '2026-05-31' => 'Hari Minggu'];
    $k = gudang_kpi(['1' => ['H08'], '2' => ['H11']], [$ln('2026-05-28', 'TB7', 'terima', 'H08', 'susi', '2026-05-28'), $ln('2026-05-31', 'TB6', 'terima', 'H11', 'susi', '2026-05-31')],
        ['1' => ['2026-05-28' => '08:00–17:00', '2026-05-29' => '08:00']], ['susi'], $decided, ['1' => $o, '2' => $o]);
    return [$k['days'], $k['rows'][1]['here'], $k['rows'][1]['offdays'], $k['rows'][2]['here'], $k['rows'][2]['offdays'], $k['rows'][1]['flags'], $k['rows'][2]['flags']];
};
$flag = function ($doc, $why, $ok) { return ['docs' => [$doc], 'why' => $why, 'count' => false, 'off' => true, 'ok' => $ok]; };
check('a non-working day is lembur only and marked; a Sunday document without a scan is a wrong date, not marked', $offTest([]),
      [1, 1, 1, 0, 0, ['2026-05-28' => $flag('TB7', 'Cuti bersama: scan 08:00–17:00', null)], []]);
$k = gudang_kpi(['1' => ['H08']], [$ln('2026-05-28', 'TB7', 'terima', 'H08', 'susi', '2026-05-28')], ['1' => ['2026-05-31' => '08:00']], ['susi'], [], ['1' => ['2026-05-28' => 'Cuti bersama', '2026-05-31' => 'Hari Minggu']]);
check('still marked: a document on a holiday without a scan, a scan on a Sunday', $k['rows'][1]['flags'], ['2026-05-28' => $flag('TB7', 'Cuti bersama: tidak scan', null), '2026-05-31' => ['docs' => []] + $flag('', 'Hari Minggu: scan 08:00', null)]);
check('deciding a non-working day changes the lembur days only', array_slice($offTest(['1' => ['2026-05-28' => '0'], '2' => ['2026-05-31' => '1']]), 0, 5), [1, 1, 0, 0, 1]);
echo "gudang_test: $ok checks passed\n";
