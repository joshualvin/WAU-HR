<?php
// HR → Perusahaan → Harga saham: a personal list of shares with today's price, change and trend line.
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/portal.php';
require __DIR__ . '/inc/hris.php';
require __DIR__ . '/inc/stocks.php';
$me = require_login();
ensure_web_tables();
ensure_stock_tables();
$user = $me['username'];
$codes = stock_list($user);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $code = stock_code(post('code'));
    if (post('action') === 'add') {
        if ($code === '') flash('Kode saham terdiri dari 4 huruf, misalnya BBCA.', 'err');
        elseif (count($codes) >= 30) flash('Paling banyak 30 saham.', 'err');
        elseif (!stock_quotes([$code])[$code]) flash("Harga $code tidak ditemukan. Periksa kodenya, atau coba lagi sebentar lagi.", 'err');
        else $codes[] = $code;
    } elseif (post('action') === 'remove') {
        $codes = array_diff($codes, [$code]);
    }
    q('DELETE FROM web_watchlist WHERE username = ?', [$user]);
    foreach (array_unique($codes) as $c) q('INSERT INTO web_watchlist (username, code) VALUES (?, ?)', [$user, $c]);
    redirect('saham.php');
}

$csrf = csrf_field();
session_write_close();   // do not hold up this user's other pages while the prices come in
$quotes = stock_quotes($codes);
$list = function () use ($quotes, $csrf) {
    $last = 0;
    foreach ($quotes as $code => $s) {
        $dir = !$s || $s['price'] == $s['prev'] ? '' : ($s['price'] > $s['prev'] ? 'up' : 'down');
        if ($s) $last = max($last, $s['time']); ?>
    <div class="li stock <?= $dir ?>">
      <div class="meta"><b><?= h($code) ?></b><small><?= h($s ? $s['name'] : '') ?></small></div>
      <?= $s ? stock_spark($s['points'], $s['prev']) : '' ?>
      <div class="price"><?php if ($s): ?><b><?= number_format($s['price'], 0, ',', '.') ?></b><small><?= h(stock_change($s['price'], $s['prev'])) ?></small><?php else: ?><small>Harga belum tersedia</small><?php endif; ?></div>
      <form method="post"><?= $csrf ?><input type="hidden" name="action" value="remove"><input type="hidden" name="code" value="<?= h($code) ?>"><button class="x" title="Hapus dari daftar" aria-label="Hapus <?= h($code) ?> dari daftar">×</button></form>
    </div>
    <?php }
    echo '<p class="muted">' . ($last ? 'Harga terakhir ' . date('d-m-Y H:i', $last) . '. ' : 'Harga tidak bisa diambil; periksa internet server. ') . 'Sumber: Yahoo Finance, terlambat beberapa menit. Garis putus-putus = harga penutupan sebelumnya.</p>';
};
if (get('part') === '1') { $list(); exit; }

session_start();
hris_header('Harga saham', 'company', 'saham.php', 'Perusahaan'); ?>
  <div class="card stocks">
    <form class="toolbar" method="post"><?= $csrf ?><input type="hidden" name="action" value="add">
      <input type="text" name="code" placeholder="Kode, mis. BBCA" aria-label="Kode saham" maxlength="7" required style="width:170px"><button class="btn primary">Tambah</button></form>
    <div class="list" id="saham"><?php $list(); ?></div>
  </div>
  <script>
    setInterval(function () {   // new prices every minute while the page is in view
      if (document.hidden) return;
      fetch('saham.php?part=1').then(function (r) { return r.ok && !r.redirected ? r.text() : Promise.reject(); }).then(function (t) { document.getElementById('saham').innerHTML = t; }).catch(function () {});
    }, 60000);
  </script>
<?php
hris_footer();
