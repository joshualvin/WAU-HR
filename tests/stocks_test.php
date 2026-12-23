<?php
// Self-check for the share prices: php tests/stocks_test.php  (no database, no internet)
require __DIR__ . '/../inc/stocks.php';
$ok = 0;
function check($label, $got, $want) { global $ok; if ($got !== $want) { fwrite(STDERR, "FAIL $label: got " . var_export($got, true) . ', want ' . var_export($want, true) . "\n"); exit(1); } $ok++; }
check('codes', array_map('stock_code', ['bbca', ' BBCA.JK ', 'BBC', '../X', 'BB1A', '']), ['BBCA', 'BBCA', '', '', '', '']);
$j = json_encode(['chart' => ['result' => [['meta' => ['longName' => 'PT Astra', 'regularMarketPrice' => 5650, 'chartPreviousClose' => 5600, 'regularMarketTime' => 100], 'indicators' => ['quote' => [['close' => [5625, null, 5650]]]]]]]]);
check('answer, empty moments skipped', stock_parse($j), ['name' => 'PT Astra', 'price' => 5650.0, 'prev' => 5600.0, 'time' => 100, 'points' => [5625, 5650]]);
check('unknown code or broken answer', [stock_parse('{"chart":{"result":null,"error":{"code":"Not Found"}}}'), stock_parse('Too Many Requests'), stock_parse(false)], [null, null, null]);
check('change', [stock_change(5650, 5600), stock_change(278, 284), stock_change(2530, 2530), stock_change(50, 0)], ['+50 (+0,89%)', '-6 (-2,11%)', '0 (0,00%)', '+50 (+0,00%)']);
check('line: low at the bottom, high on top, close dashed', stock_spark([100, 200], 100, 100, 36), '<svg class="spark" viewBox="0 0 100 36" aria-hidden="true"><path d="M0 34H100"/><polyline points="0,34 100,2"/></svg>');
check('flat day does not divide by zero', strpos(stock_spark([50, 50], 50), 'points="0,34 100,34"') !== false, true);
check('too few points: no line', stock_spark([100], 100), '');
echo "stocks_test: $ok checks passed\n";
