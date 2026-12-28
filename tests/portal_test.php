<?php
// Self-check for Akses Portal (who signs in with which WAU ERP user): php tests/portal_test.php  (no network or database)
require __DIR__ . '/../inc/portal.php';
require __DIR__ . '/../inc/dl.php';
$now = [1 => 'andhy', 2 => 'susi', 9 => 'lama'];   // 9 is not on the page (no longer active)
$ok = 0;
foreach ([
    'nothing changed'         => [[1 => 'andhy', 2 => 'susi', 3 => ''], [[], null]],
    'new, changed, unlinked'  => [[1 => '', 2 => 'susi2', 3 => 'yos'], [[1 => '', 2 => 'susi2', 3 => 'yos'], null]],
    'two people swap'         => [[1 => 'susi', 2 => 'andhy'], [[1 => 'susi', 2 => 'andhy'], null]],
    'same name twice'         => [[1 => 'andhy', 3 => 'Andhy'], [[], 'Andhy']],
    'taken by someone hidden' => [[3 => 'LAMA'], [[], 'LAMA']],
] as $name => $c) {
    $got = erp_links_plan($c[0], $now);
    if ($got != $c[1]) { fwrite(STDERR, "FAIL $name: " . json_encode($got) . "\n"); exit(1); }
    $ok++;
}
if (month_short('2026-08-05') !== 'Agu' || month_short('2026-12-31') !== 'Des') { fwrite(STDERR, "FAIL month_short\n"); exit(1); }
foreach ([['Penjualan', 'Head Office', true], ['Gudang', 'Gudang', false], ['Penjualan', 'Gudang', false], ['Kabag Gudang', 'Head Office', false]] as $c) {   // who may clock in from a phone on a DL day
    if (is_office_staff(['dep' => $c[0], 'kan' => $c[1]]) !== $c[2]) { fwrite(STDERR, "FAIL office staff $c[0] / $c[1]\n"); exit(1); }
    $ok++;
}
function status_badge($s) { return $s; }
foreach ([['2026-12-28', 'absent', null, [], 'Belum absen'], ['2026-12-27', 'absent', null, [], 'absent'], ['2026-12-28', 'absent', null, ['Cuti pribadi'], 'absent'],
          ['2026-12-28', 'incomplete', '07:44', [], 'Sudah masuk'], ['2026-12-27', 'incomplete', '07:44', [], 'incomplete'], ['2026-12-28', 'off', null, [], 'off']] as $c) {   // today is not over yet
    if (strip_tags(day_badge(['date' => $c[0], 'status' => $c[1], 'first' => $c[2], 'leave' => $c[3]], '2026-12-28')) !== $c[4]) { fwrite(STDERR, "FAIL day badge $c[0] $c[1]\n"); exit(1); }
    $ok++;
}
echo 'portal: ' . ($ok + 1) . " checks passed\n";
