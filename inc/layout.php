<?php
// Frame of the attendance pages (Dashboard, Input Cepat, Laporan, ...) and of the settings pages: both sit inside the HR shell (inc/hris.php).

function settings_tabs()
{
    $tabs = [
        'company' => ['Perusahaan', [
            ['master.php?t=pembagian1', 'Jabatan', 'Daftar jabatan karyawan'],
            ['master.php?t=pembagian2', 'Departemen', 'Departemen / divisi'],
            ['master.php?t=pembagian3', 'Kantor', 'Kantor dan cabang'],
            ['company.php?p=org', 'Struktur organisasi', 'Atasan dan bawahan'],
            ['master.php?t=cuti_normatif', 'Cuti normatif', 'Jenis cuti normatif dan hak harinya'],
        ]],
        'time' => ['Waktu', [
            ['workhours.php', 'Jam kerja', 'Jam masuk, pulang, toleransi terlambat / pulang awal, rentang scan'],
            ['schedules.php', 'Jadwal kerja', 'Jam kerja tiap hari dan pegawai yang memakai'],
            ['holidays.php', 'Hari libur', 'Hari libur dan cuti bersama'],
            ['master.php?t=kategori_izin', 'Kategori izin', 'Jenis izin yang bisa diajukan'],
        ]],
        'payroll' => ['Penggajian', [
            ['payroll.php?p=settings', 'Pengaturan gaji', 'Tarif BPJS, UMR/UMK, lembur, potongan, akun jurnal'],
            ['payroll.php?p=components', 'Komponen gaji', 'Tunjangan dan potongan tetap'],
            ['payalloc.php', 'Alokasi biaya gaji', 'Pembagian biaya gaji ke departemen / akun'],
            ['payroll.php?p=setup', 'Data gaji karyawan', 'Gaji pokok, PTKP, NPWP, BPJS tiap karyawan'],
        ]],
        'users' => ['Pengguna', [
            ['users.php', 'User aplikasi', 'Akun admin / HR dan log perubahan'],
            ['activity.php', 'Log aktivitas', 'Siapa mengubah apa, dan riwayat login'],
        ]],
        'integration' => ['Integrasi', [
            ['cloud.php', 'Fingerspot.io (unduh scan)', 'Unduh scan dari cloud: Cloud ID mesin, jadwal unduh otomatis'],
            ['sync.php', 'Fingerspot Personnel (sinkron)', 'Sinkron data karyawan dengan Fingerspot Personnel'],
            ['devices.php', 'Daftar mesin', 'Mesin absensi, scan terakhir, arsipkan mesin yang tidak dipakai'],
            ['gps.php', 'Scan GPS (FiO)', 'Absen lewat ponsel (Fingerspot Online) dan titik lokasinya'],
        ]],
    ];
    return $tabs;
}

/** [tab key, item index] of the settings page being shown (matched on file name and query), or [null, null]. */
function settings_where()
{
    $path = basename(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
    foreach (settings_tabs() as $k => $t) foreach ($t[1] as $n => $i) {
        $u = parse_url($i[0]);
        if ($u['path'] !== $path) continue;
        parse_str(isset($u['query']) ? $u['query'] : '', $need);
        foreach ($need as $nk => $nv) if ((isset($_GET[$nk]) ? $_GET[$nk] : (isset($_POST[$nk]) ? $_POST[$nk] : '')) !== $nv) continue 2;
        return [$k, $n];
    }
    return [null, null];
}

/** Settings page frame: the HR shell with the pages of every settings group on the left. */
function settings_header($title, $active = 'settings.php')
{
    hris_header($title, 'settings', 'settings.php', '<a href="settings.php">Pengaturan</a>');
    list($tab, $cur) = settings_where();
    if ($tab === null) $tab = isset($_GET['tab']) && isset(settings_tabs()[$_GET['tab']]) ? $_GET['tab'] : 'company';
    echo '<div class="setshell"><button type="button" class="setmob" aria-label="Menu pengaturan" onclick="this.parentNode.classList.toggle(\'open\')">Pengaturan' . ($cur !== null ? ' · ' . h(settings_tabs()[$tab][1][$cur][1]) : '') . '</button><nav class="setnav" aria-label="Pengaturan"><div class="settitle">Pengaturan</div>';
    foreach (settings_tabs() as $k => $t) {
        echo '<details' . ($k === $tab ? ' open' : '') . '><summary>' . h($t[0]) . '</summary>';
        foreach ($t[1] as $n => $i) echo '<a href="' . h($i[0]) . '"' . ($k === $tab && $n === $cur ? ' class="on" aria-current="page"' : '') . '>' . h($i[1]) . '</a>';
        echo '</details>';
    }
    echo '</nav><div class="setmain"><script>document.body.classList.add("setpage")</script>';
}

function settings_footer()
{
    echo '</div></div>';
    hris_footer();
}

/** Attendance page inside the HR shell. The .fs box carries the attendance layout (filter bars, scrolling grids, frozen columns). */
function page_header($title, $active = '')
{
    require_once __DIR__ . '/portal.php';
    require_once __DIR__ . '/hris.php';
    $current = basename(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
    if ($current === 'scans.php' && (isset($_GET['add']) || isset($_POST['action']) && $_POST['action'] === 'add')) $current = 'scans.php?add=1#add';
    if (!isset(hris_attendance()[$current]) && !isset(hris_machines()[$current])) $current = $active;
    hris_header($title, isset(hris_machines()[$current]) ? 'machines' : 'absensi', $current, 'Absensi');
    echo '<div class="fs">';
}

function page_footer()
{
    global $CONFIG;
    $u = current_user();
    ?>
<footer class="fs-foot no-print">
  <span><?= h($u['username']) ?> · <a href="logout.php">Keluar</a></span>
  <span>DB: <?= h($CONFIG['db_name']) ?></span>
  <span>Server: <?= h(preg_replace('/;.*/', '', $CONFIG['db_host'])) ?>:<?= (int)(isset($CONFIG['db_port']) ? $CONFIG['db_port'] : 3306) ?></span>
  <span id="clock"><?= date('d-m-Y H:i') ?></span>
</footer>
</div>
<script>
  (function () {
    var c = document.getElementById('clock');
    function tick() { var d = new Date(), p = function (n) { return (n < 10 ? '0' : '') + n; };
      c.textContent = p(d.getDate()) + '-' + p(d.getMonth() + 1) + '-' + d.getFullYear() + ' ' + p(d.getHours()) + ':' + p(d.getMinutes()) + ':' + p(d.getSeconds()); }
    tick(); setInterval(tick, 1000);
    // filter bars refresh by themselves when a date, list or number changes (typed text still waits for Enter)
    document.querySelectorAll('form.inline[method=get]').forEach(function (f) {
      var timer;
      f.addEventListener('change', function (e) {
        var t = e.target;
        if (!t.matches('select, input[type=date], input[type=month], input[type=number]')) return;
        if (t.value === '' && t.type !== 'select-one') return;
        clearTimeout(timer);
        timer = setTimeout(function () { f.requestSubmit ? f.requestSubmit() : f.submit(); }, t.tagName === 'SELECT' ? 0 : 500);
      });
      f.addEventListener('submit', function () { document.body.classList.add('busy'); });
    });
    window.addEventListener('pageshow', function () { document.body.classList.remove('busy'); });
    // freeze the first N columns of tables marked data-freeze="N"
    function freeze(t) {
      var n = +t.dataset.freeze; if (!n) return;
      var ref = t.rows[0]; for (var r = 0; r < t.rows.length; r++) { if (t.rows[r].querySelector('th') && t.rows[r].cells.length >= n) ref = t.rows[r]; }
      t.querySelectorAll('.fz').forEach(function (c) { c.style.left = ''; c.classList.remove('fz', 'fz-edge'); });
      var lefts = [], x = function (c) { return c.getBoundingClientRect().left; }, base = x(ref.cells[0]);   // exact widths: rounded ones leave slits between the columns
      for (var i = 0; i < n && i < ref.cells.length; i++) lefts[i] = x(ref.cells[i]) - base;
      // on a phone the frozen columns would fill the screen: freeze only the name
      var only = -1;
      if (ref.cells[n] && x(ref.cells[n]) - base > t.parentElement.clientWidth * .7) only = Math.max(0, [].slice.call(ref.cells, 0, n).findIndex(function (c) { return /^nama/i.test(c.textContent.trim()); }));
      for (var r = 0; r < t.rows.length; r++) {
        var col = 0, cells = t.rows[r].cells;
        for (var c = 0; c < cells.length && col < n; c++) {
          var cell = cells[c], span = cell.colSpan || 1;
          if (only >= 0 && col !== only) { col += span; continue; }
          cell.classList.add('fz'); cell.style.left = (only >= 0 ? 0 : lefts[col] || 0) + 'px';
          cell.classList.toggle('fz-edge', only >= 0 || col + span >= n);
          col += span;
        }
      }
    }
    var frozen = document.querySelectorAll('table[data-freeze]');
    frozen.forEach(freeze);
    window.addEventListener('resize', function () { frozen.forEach(freeze); });
    // click a grid row to highlight it, like the desktop program
    document.addEventListener('click', function (e) {
      if (e.target.closest('a, button, input, select, label')) return;
      var tr = e.target.closest('main table tr');
      if (!tr || tr.querySelector('th')) return;
      var t = tr.closest('table'); var o = t.querySelector('tr.sel'); if (o) o.classList.remove('sel'); tr.classList.add('sel');
    });
  })();
</script>
<?php
    hris_footer();
}

function employee_select($name, $selected = '', $all = false, $required = true)
{
    $out = '<select name="' . h($name) . '"' . ($required ? ' required' : '') . '>';
    $out .= '<option value="">' . ($all ? 'Semua pegawai' : 'Pilih pegawai…') . '</option>';
    foreach (employees(true) as $e) {
        $out .= '<option value="' . (int)$e['pegawai_id'] . '"' . ((string)$selected === (string)$e['pegawai_id'] ? ' selected' : '') . '>'
              . h($e['pegawai_nama'] . ' (' . $e['pegawai_pin'] . ')') . '</option>';
    }
    return $out . '</select>';
}

function options($map, $selected = '', $blank = null)
{
    $out = $blank !== null ? '<option value="">' . h($blank) . '</option>' : '';
    foreach ($map as $k => $v) {
        $out .= '<option value="' . h($k) . '"' . ((string)$selected === (string)$k ? ' selected' : '') . '>' . h($v) . '</option>';
    }
    return $out;
}
