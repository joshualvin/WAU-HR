<?php
// Self-check for the ‹ › period arrows: php tests/period_test.php  (no network or database)
require __DIR__ . '/../inc/portal.php';
$ok = 0;
foreach ([
    ['2026-11-21', '2026-12-20', 1, '2026-12-21', '2027-01-20'],    // pay period, into the new year
    ['2026-12-21', '2027-01-20', -1, '2026-11-21', '2026-12-20'],
    ['2027-01-21', '2027-02-20', 1, '2027-02-21', '2027-03-20'],    // February is short
    ['2026-09-21', '2026-12-20', 1, '2026-12-21', '2027-03-20'],    // a quarter
    ['2027-02-01', '2027-02-28', -1, '2027-01-01', '2027-01-31'],   // calendar months
    ['2027-02-01', '2027-02-28', 1, '2027-03-01', '2027-03-31'],
    ['2026-12-21', '2026-12-28', 1, '2026-12-29', '2027-01-05'],    // any other range: the same number of days
    ['2026-12-28', '2026-12-28', -1, '2026-12-27', '2026-12-27'],
] as $c) {
    $got = shift_period($c[0], $c[1], $c[2]);
    if ($got !== [$c[3], $c[4]]) { fwrite(STDERR, "FAIL $c[0]..$c[1] $c[2]: got " . implode('..', $got) . "\n"); exit(1); }
    $ok++;
}
echo "period: $ok checks passed\n";
