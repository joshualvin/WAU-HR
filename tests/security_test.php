<?php
// Self-check for the CSV export guard: php tests/security_test.php  (no database)
if (!is_file(__DIR__ . '/../config.php')) { echo "security_test: skipped (no config.php)\n"; exit; }
require __DIR__ . '/../inc/bootstrap.php';
$ok = 0;
function check($label, $got, $want) { global $ok; if ($got !== $want) { fwrite(STDERR, "FAIL $label: got " . var_export($got, true) . ', want ' . var_export($want, true) . "\n"); exit(1); } $ok++; }
$line = function ($cell) { $f = fopen('php://memory', 'w+'); csv_row($f, [$cell]); rewind($f); return str_getcsv(rtrim(stream_get_contents($f), "\n"), ',', '"', '\\')[0]; };

foreach (['=1+1', '@SUM(A1)', '+cmd|x', '-2+HYPERLINK("a")', "\t=1"] as $bad) check("formula $bad", $line($bad), "'" . $bad);
foreach (['Budi', '-15', '-1.250.000', '+62 812-3456', '(021) 555', '08:15', '-', 'a=b', '21-09-2026'] as $good) check("plain $good", $line($good), $good);
check('a number stays a number', $line(-15), '-15');
check('password mark hides the hash', [strlen(password_mark('x')), password_mark('x') === password_mark('y')], [16, false]);
echo "security_test: $ok checks passed\n";
