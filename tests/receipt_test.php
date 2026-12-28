<?php
// Self-check for the receipt check of reimbursements: php tests/receipt_test.php  (no network or database)
if (!function_exists('rupiah')) { function rupiah($n) { return 'Rp' . number_format((float)$n, 0, ',', '.'); } }
require __DIR__ . '/../inc/claims.php';
require __DIR__ . '/../inc/receipt.php';
$n = 0;
function check($name, $got, $want) { global $n; if ($got !== $want) { fwrite(STDERR, "FAIL $name: " . json_encode($got) . "\n"); exit(1); } $n++; }
$claim = ['tgl' => '2026-12-28', 'kategori' => 'Bensin', 'jumlah' => 200000, 'vendor' => 'Pertamina 44.501.23 Kaligawe'];
$read = ['is_receipt' => true, 'what' => 'Struk SPBU', 'readable' => true, 'vendor' => 'SPBU PERTAMINA 4450123', 'address' => 'Jl. Kaligawe', 'number' => 'TRX-88123', 'date' => '2026-12-28', 'time' => '08:10',
         'total' => 200000, 'category' => 'Bensin', 'payment' => 'Tunai', 'items' => [['name' => 'Pertalite', 'amount' => 200000]], 'liters' => 20.0, 'price_per_liter' => 10000, 'suspicious' => []];
$lv = function ($c, $r, $same = []) { return implode(',', array_column(receipt_findings($c, $r, $same), 0)); };
check('all matches', $lv($claim, $read), '');
check('claims more than the receipt', $lv(['jumlah' => 250000] + $claim, $read), 'bad');
check('claims less', $lv(['jumlah' => 150000] + $claim, $read), 'warn');
check('other date', $lv(['tgl' => '2026-12-27'] + $claim, $read), 'warn');
check('other station', $lv(['vendor' => 'Shell Pandanaran'] + $claim, $read), 'warn');
check('no place typed (older claims)', $lv(['vendor' => ''] + $claim, $read), '');
check('other category', $lv(['kategori' => 'Makan'] + $claim, $read), 'warn');
check('liters do not add up', $lv($claim, ['liters' => 12.0] + $read), 'warn');
check('edited', $lv($claim, ['suspicious' => ['angka total beda huruf']] + $read), 'bad');
check('not a receipt: nothing else matters', $lv($claim, ['is_receipt' => false, 'total' => 0] + $read), 'bad');
check('used before, also without reading', $lv($claim, null, ['klaim Oerip']), 'bad');
check('station words alone are not the same place', same_vendor('SPBU Shell', 'SPBU Pertamina'), false);
$ok = function ($text, $stop = 'end_turn', $http = 200) { return receipt_parse($http, json_encode(['stop_reason' => $stop, 'content' => [['type' => 'thinking', 'thinking' => ''], ['type' => 'text', 'text' => $text]]])); };
check('answer read', $ok(json_encode($read))[0]['number'], 'TRX-88123');
check('cut off', $ok(json_encode($read), 'max_tokens')[0], null);
check('incomplete', $ok('{"vendor":"x"}')[0], null);
check('refused key', receipt_parse(401, '{"error":{"message":"invalid x-api-key"}}')[0], null);
echo "receipt: $n checks passed\n";
