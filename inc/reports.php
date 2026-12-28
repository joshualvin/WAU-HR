<?php
// Report calculations shared by report.php (Fingerspot-style Laporan) and hr.php (HR → Laporan).
// Included at top level: reads the filters from the query string (tab, from, to, pegawai_id, dept, sort, jenis, min, year)
// and leaves $tabs, $tab, $from, $to, $headers, $data, $groups, $csvHeaders, $groupStart, $side, $plain in the caller's scope.
// get('csv') === '1' streams the report as CSV and exits.

require_once __DIR__ . '/portal.php';   // shift_period

$tabs = [
    'scanlog'   => 'Data Scanlog',
    'kartu'     => 'Kartu Scanlog',
    'harian'    => 'Rincian Harian',
    'rekap'     => 'Rekap Periode',
    'dl'        => 'Dinas Luar',
    'gudang'    => 'Jam Gudang',
    'antar'     => 'Antar Barang & Bensin',
    'kpigudang' => 'KPI Gudang',
    'awal'      => 'Datang Awal',
    'cutin'     => 'Cuti Normatif',
    'cutip'     => 'Cuti Pribadi',
    'terlambat' => 'Datang Terlambat',
    'pulang'    => 'Pulang Awal',
    'scan1x'    => 'Scan Kerja 1 x',
    'lembur'    => 'Lembur',
    'luar'      => 'Scan Di Luar Jadwal',
    'kartushift' => 'Kartu Shift',
    'tahunan'   => 'Rincian Tahunan',
];
// Datang Terlambat / Pulang Awal / Lembur: per-employee totals (Rekap) or every day (Detail), at least N minutes
$jenis = get('jenis', 'rekap') === 'detail' ? 'detail' : 'rekap';
$minDur = max(1, (int)get('min', 1));
// extra reports shown only in the HR area (hr.php → Laporan)
$hrTabs = ['izin' => 'Cuti & Izin', 'saldo' => 'Saldo Cuti', 'karyawan' => 'Data Karyawan'];
$tab = get('tab', 'rekap');
if (!isset($tabs[$tab]) && !isset($hrTabs[$tab])) $tab = 'rekap';

// default period: the 21st of last month to the 20th of this month (e.g. 21-09 to 20-10 in October)
$periodFrom = date('Y-m-21', strtotime('first day of last month'));
$periodTo = date('Y-m-20');
if ($tab === 'kpigudang') { require_once __DIR__ . '/gudang.php'; list($periodFrom, $periodTo) = gudang_quarter(date('Y-m-d')); }   // a KPI is per pay quarter
$from = get('from', $periodFrom);
$to = get('to', $periodTo);
if (!valid_date($from)) $from = $periodFrom;
if (!valid_date($to)) $to = $periodTo;
if ($from > $to) $to = $from;
$quarters = null;     // KPI Gudang is chosen per quarter: any date means the quarter it falls in
if ($tab === 'kpigudang') { list($from, $to) = gudang_quarter_of($from); $quarters = gudang_quarters(date('Y-m-d'), $from); }
$year = (int)get('year', substr($to, 0, 4));
if ($tab === 'tahunan') { $from = "$year-01-01"; $to = min("$year-12-31", date('Y-m-d')); }
elseif ((strtotime($to) - strtotime($from)) / 86400 > 92) $to = date('Y-m-d', strtotime($from . ' +92 days'));
$pid = get('pegawai_id');
$dept = get('dept');
$sort = get('sort', 'pin');

// employee details for the Jabatan / Departemen / Kantor columns
$info = [];
foreach (q('SELECT p.pegawai_id, p.pegawai_pin, p.pegawai_nip, p.pegawai_nama, p.pembagian2_id, p1.pembagian1_nama jab, p2.pembagian2_nama dep, p3.pembagian3_nama kan
            FROM pegawai p LEFT JOIN pembagian1 p1 ON p1.pembagian1_id = p.pembagian1_id
            LEFT JOIN pembagian2 p2 ON p2.pembagian2_id = p.pembagian2_id LEFT JOIN pembagian3 p3 ON p3.pembagian3_id = p.pembagian3_id') as $r) {
    $info[$r['pegawai_pin']] = $r;
}
$byId = [];
foreach ($info as $r) $byId[$r['pegawai_id']] = $r;
$wanted = function ($pin) use ($info, $pid, $dept) {
    if (!isset($info[$pin])) return $pid === '' && $dept === '';
    if ($pid !== '' && (string)$info[$pin]['pegawai_id'] !== $pid) return false;
    if ($dept !== '' && (string)$info[$pin]['pembagian2_id'] !== $dept) return false;
    return true;
};
$emp = function ($pin, $key) use ($info) { return isset($info[$pin]) ? $info[$pin][$key] : ''; };

$daily = function () use ($from, $to, $pid, $wanted, $sort) {
    $rows = array_values(array_filter(daily_attendance($from, $to, $pid !== '' ? (int)$pid : null), function ($r) use ($wanted) { return $wanted($r['pin']); }));
    usort($rows, function ($a, $b) use ($sort) {
        return $sort === 'date' ? [$a['date'], (int)$a['pin']] <=> [$b['date'], (int)$b['pin']] : [(int)$a['pin'], $a['date']] <=> [(int)$b['pin'], $b['date']];
    });
    return $rows;
};
/** Name of a non-working day of this person (Sunday, holiday, or free in the schedule), else null. */
$offName = function ($pin, $d) use ($info, $from, $to) {
    static $holidays = null;
    if ($holidays === null) $holidays = days_off($from, $to);
    $sunday = date('w', strtotime($d)) === '0';
    if (isset($holidays[$d])) return $sunday ? 'Hari Minggu' : $holidays[$d];
    list($jk, $free) = isset($info[$pin]) ? work_hours_for($info[$pin]['pegawai_id'], $d) : [null, false];
    return $free || (!$jk && $sunday) ? ($sunday ? 'Hari Minggu' : 'Libur jadwal') : null;
};
$cek = array_filter(holiday_work($from, $to), function ($w) { return $w['work'] && $w['by'] === null; });   // holidays counted as working days, not checked by hand yet
$offLegend = [['Keterangan', ['Warna', 'Arti'], [['Biru', 'Scan pada hari Minggu, hari libur atau cuti bersama: lembur.']]]];
$earlyPaid = early_ot_pins();   // early arrival counts as lembur
$note = function ($r) use ($earlyPaid, $cek) {
    $early = !empty($r['early_in']) && isset($earlyPaid[(string)$r['pin']]) ? ['Datang awal ' . fmt_minutes($r['early_in']) . ' dihitung sebagai lembur'] : [];
    return implode('; ', array_merge($r['leave'], $r['off'] ? [$r['off']] : [], isset($cek[$r['date']]) ? [$cek[$r['date']]['name'] . ': dihitung hari kerja, mohon dicek'] : [], $r['missing'] == 100 ? ['Tidak scan masuk'] : [], $r['missing'] == 101 ? ['Tidak scan pulang'] : [], $early));
};

/** A highlighted leave cell: ['izin' => full reason for the tooltip, 'text' => what the cell shows]. */
$izin = function ($why, $text) { return ['izin' => $why, 'text' => $text]; };

$headers = [];
$groups = null;      // optional first header row: [[label, colspan], ...]
$csvHeaders = null;  // flat column names for CSV when $groups is used
$groupStart = [];    // column indexes that start a group (drawn with a heavier left line)
$data = [];
$side = null;
$warn = null;         // Kartu Shift: which employees have a day with only one of In / Out
switch ($tab) {
    case 'scanlog':
        $headers = ['Tanggal scan', 'Tanggal', 'Jam', 'PIN', 'NIP', 'Nama', 'Jabatan', 'Departemen', 'Kantor', 'Verifikasi', 'I/O', 'Workcode', 'SN', 'Mesin'];
        $devices = lookup('device');
        $st = q('SELECT * FROM att_log WHERE scan_date >= ? AND scan_date < ? + INTERVAL 1 DAY ORDER BY ' . ($sort === 'date' ? 'scan_date, pin + 0' : 'pin + 0, scan_date'), [$from, $to]);
        $perDate = $perSn = [];
        foreach ($st as $r) {
            if (!$wanted($r['pin'])) continue;
            $mesin = isset($devices[$r['sn']]) ? $devices[$r['sn']] : (is_scan_type($r['sn']) ? 'Manual: ' . scan_types()[(int)$r['sn']][0] : '');
            $data[] = [date('d-m-Y H:i:s', strtotime($r['scan_date'])), date('d-m-Y', strtotime($r['scan_date'])), substr($r['scan_date'], 11, 8),
                       $r['pin'], $emp($r['pin'], 'pegawai_nip'), $emp($r['pin'], 'pegawai_nama'), $emp($r['pin'], 'jab'), $emp($r['pin'], 'dep'),
                       $emp($r['pin'], 'kan'), verify_label($r['verifymode'], $r['sn']), inout_label($r['inoutmode']), $r['work_code'], $r['sn'], $mesin];
            $perDate[$r['sn'] . '|' . substr($r['scan_date'], 0, 10)][$r['pin']] = 1;
            $perSn[$r['sn']][$r['pin']] = 1;
        }
        ksort($perDate);
        $side = [['Scanlog per tanggal', ['SN', 'Tanggal', 'Jumlah PIN yang scan'],
                  array_map(function ($k, $v) { list($sn, $d) = explode('|', $k); return [$sn, date('d-m-Y', strtotime($d)), count($v)]; }, array_keys($perDate), $perDate)],
                 ['Scanlog per SN', ['SN', 'Jumlah PIN yang scan'],
                  array_map(function ($k, $v) { return [$k, count($v)]; }, array_keys($perSn), $perSn)]];
        break;

    case 'kartu':
        $max = 0;
        $cards = [];
        $st = q('SELECT pin, scan_date FROM att_log WHERE scan_date >= ? AND scan_date < ? + INTERVAL 1 DAY ORDER BY scan_date', [$from, $to]);
        foreach ($st as $r) {
            if (!$wanted($r['pin'])) continue;
            $k = $r['pin'] . '|' . substr($r['scan_date'], 0, 10);
            $cards[$k][] = substr($r['scan_date'], 11, 5);
            $max = max($max, count($cards[$k]));
        }
        uksort($cards, function ($a, $b) use ($sort) {
            $x = explode('|', $a); $y = explode('|', $b);
            return $sort === 'date' ? [$x[1], (int)$x[0]] <=> [$y[1], (int)$y[0]] : [(int)$x[0], $x[1]] <=> [(int)$y[0], $y[1]];
        });
        $max = min(max($max, 2), 10);
        $headers = array_merge(['PIN', 'Nama', 'Tanggal'], array_map(function ($i) { return "Scan $i"; }, range(1, $max)));
        foreach ($cards as $k => $times) {
            list($pin, $d) = explode('|', $k);
            $row = array_merge([fmt_date($d)], array_slice($times, 0, $max));
            if ($why = $offName($pin, $d)) { $side = $offLegend; $row = array_map(function ($t) use ($why) { return ['libur' => $why, 'text' => $t]; }, $row); }
            elseif (isset($cek[$d])) $row = array_map(function ($t) use ($cek, $d) { return ['libur' => $cek[$d]['name'] . ': dihitung hari kerja', 'text' => $t, 'cek' => 1]; }, $row);
            $data[] = array_merge([$pin, $emp($pin, 'pegawai_nama')], array_pad($row, $max + 1, ''));
        }
        break;

    case 'lembur':   // per day like Datang Awal: scan times and the lembur in h:mm, with the per-employee recap under the table
        $hm = function ($m) { return $m ? ($m < 0 ? '-' : '') . fmt_minutes(abs($m)) : ''; };
        $headers = ['Tanggal', 'PIN', 'Nama', 'Departemen', 'Jam kerja', 'Masuk', 'Pulang', 'Lembur pulang', 'Datang awal', 'Hari libur', 'Total lembur', 'Telat', 'Lembur - telat'];
        $sum = [];
        foreach ($daily() as $r) {
            $after = $r['ot'] - (isset($r['ot_early']) ? (int)$r['ot_early'] : 0);
            $earlyOt = isset($r['ot_early']) ? (int)$r['ot_early'] : 0;
            $offWork = $r['off'] && $r['minutes'] ? (int)$r['minutes'] : 0;   // paid as lembur hari libur in payroll
            $tot = $after + $earlyOt + $offWork;
            if ($r['late']) { if (!isset($sum[$r['pin']])) $sum[$r['pin']] = [$r['name'], 0, 0, 0, 0, 0, 0]; $sum[$r['pin']][6] += $r['late']; }
            if ($tot < $minDur) continue;
            $data[] = [fmt_date($r['date']), $r['pin'], $r['name'], $emp($r['pin'], 'dep'), $r['jk'] ?: ($r['off'] ?: ''), $r['first'], $r['last'],
                       $hm($after), $hm($earlyOt), $hm($offWork), $hm($tot), $hm($r['late']), $hm($tot - $r['late'])];
            if (!isset($sum[$r['pin']])) $sum[$r['pin']] = [$r['name'], 0, 0, 0, 0, 0, 0];
            $sum[$r['pin']][1]++;
            $sum[$r['pin']][2] += $after; $sum[$r['pin']][3] += $earlyOt; $sum[$r['pin']][4] += $offWork; $sum[$r['pin']][5] += $tot;
        }
        $recap = [];
        foreach ($sum as $pin => $v) if ($v[1]) $recap[] = [$pin, $v[0], $v[1], $hm($v[2]), $hm($v[3]), $hm($v[4]), $hm($v[5]), $hm($v[6]), $hm($v[5] - $v[6])];
        $side = [['Rekap per karyawan', ['PIN', 'Nama', 'Hari', 'Lembur pulang', 'Datang awal', 'Hari libur', 'Total lembur', 'Telat', 'Lembur - telat'], $recap],
                 ['Keterangan', ['Hal', 'Penjelasan'], [
            ['Lembur pulang', 'Waktu setelah jam pulang jadwal (minimal sesuai Jam Kerja).'],
            ['Datang awal', 'Waktu sebelum jam masuk yang dibayar sebagai lembur (Heni, Yanuar dan Fredy).'],
            ['Hari libur', 'Seluruh jam kerja pada hari libur / di luar jadwal.'],
            ['Total lembur', 'Lembur pulang + datang awal + hari libur.'],
            ['Lembur - telat', 'Total lembur dikurangi waktu terlambat (rekap: dalam periode). Waktu dalam jam:menit.']]]];
        break;

    case 'terlambat':
    case 'pulang':
        $field = ['terlambat' => 'late', 'pulang' => 'early'][$tab];
        $hits = array_filter($daily(), function ($r) use ($field, $minDur) { return $r[$field] >= $minDur; });
        if ($jenis === 'rekap') {
            $headers = ['PIN', 'NIP', 'Nama', 'Jumlah', 'Durasi', 'Jabatan', 'Departemen', 'Kantor'];
            $sum = [];
            foreach ($hits as $r) {
                if (!isset($sum[$r['pin']])) $sum[$r['pin']] = [0, 0];
                $sum[$r['pin']][0]++;
                $sum[$r['pin']][1] += $r[$field];
            }
            foreach ($sum as $pin => $v) {
                $data[] = [$pin, $emp($pin, 'pegawai_nip'), $emp($pin, 'pegawai_nama'), $v[0], fmt_minutes($v[1]), $emp($pin, 'jab'), $emp($pin, 'dep'), $emp($pin, 'kan')];
            }
        } else {
            $headers = ['Tanggal', 'PIN', 'NIP', 'Nama', 'Jam kerja', 'Masuk', 'Pulang', 'Durasi', 'Jabatan', 'Departemen', 'Kantor'];
            foreach ($hits as $r) {
                $data[] = [fmt_date($r['date']), $r['pin'], $emp($r['pin'], 'pegawai_nip'), $r['name'], $r['jk'], $r['first'], $r['last'],
                           fmt_minutes($r[$field]), $emp($r['pin'], 'jab'), $emp($r['pin'], 'dep'), $emp($r['pin'], 'kan')];
            }
        }
        break;

    case 'kartushift':
        $dates = [];
        for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime($d . ' +1 day'))) $dates[] = $d;
        // two header rows like the desktop program: Pegawai | Jumlah | one date over each In / Out pair
        $headers = ['PIN', 'NIP', 'Nama', 'Jabatan', 'Departemen', 'Kantor', 'Kehadiran'];
        $csvHeaders = ['PIN', 'NIP', 'Nama', 'Jabatan', 'Departemen', 'Kantor', 'Jumlah Kehadiran'];
        $groups = [['Pegawai', 6], ['Jumlah', 1]];
        $groupStart = [6];
        foreach ($dates as $d) {
            $label = date('d-m-Y', strtotime($d));
            $dow = (int)date('N', strtotime($d));
            $groups[] = [$label, 2, ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'][$dow - 1], $dow === 7 ? 'min' : ($dow === 6 ? 'sab' : '')];
            $groupStart[] = count($headers);
            array_push($headers, 'In', 'Out');
            array_push($csvHeaders, "$label In", "$label Out");
        }
        $grid = $halfDays = $halfBy = [];
        foreach ($daily() as $r) $grid[$r['pin']][$r['date']] = $r;
        // inactive employees are listed too (with empty days), as in the program; resigned ones are not
        if ($pid === '') {
            foreach (q('SELECT pegawai_pin FROM pegawai WHERE pegawai_status = 0')->fetchAll(PDO::FETCH_COLUMN) as $pin) {
                if (!isset($grid[$pin]) && $wanted($pin)) $grid[$pin] = [];
            }
        }
        uksort($grid, function ($a, $b) { return (int)$a <=> (int)$b; });
        foreach ($grid as $pin => $days) {
            $count = 0;
            $cells = [];
            foreach ($dates as $d) {
                $r = isset($days[$d]) ? $days[$d] : null;
                if ($r && ($r['first'] || $r['last'])) $count++;
                // missing times stay blank; when only one of In / Out is there, the empty one is marked
                $half = $r && ($r['first'] xor $r['last']);
                // an empty time can be typed in the cell itself (assets/cells.js): on a half day, and on a working day without any scan
                $edit = function ($jenis) use ($r, $d, $half) { return ['text' => '', 'edit' => "{$r['pegawai_id']}|$d|$jenis"] + ($half ? ['miss' => true] : ($d < date('Y-m-d') ? ['cls' => 'absen'] : [])); };
                $open = $half || $r && $r['status'] === 'absent' && !$r['leave'] && $d <= date('Y-m-d');
                $in = $r && $r['first'] ? $r['first'] : ($open ? $edit(100) : '');
                $out = $r && $r['last'] ? $r['last'] : ($open ? $edit(101) : '');
                if ($half && !($d === date('Y-m-d') && $r['first'])) {   // today's check-out may still come
                    $halfBy[$r['name']] = ($halfBy[$r['name']] ?? 0) + 1;
                    $halfDays[] = [$pin, $r['name'], fmt_date($d), $r['first'] ?: $in, $r['last'] ?: $out,
                        ['text' => $r['first'] ? 'Pulang' : 'Masuk', 'add' => 'scans.php?' . http_build_query(['add' => 1, 'pegawai_id' => $r['pegawai_id'], 'date' => $d,
                            'jenis' => $r['first'] ? 101 : 100, 'back' => $_SERVER['REQUEST_URI'] ?? '']) . '#add'],
                        implode('; ', $r['leave']) ?: ($r['off'] ? $offName($pin, $d) ?: $r['off'] : '')];
                }
                if ($r && $r['leave']) {   // both cells of the day are highlighted; without scans the first one says which leave
                    $why = implode('; ', $r['leave']);
                    if ($in === '' && $out === '') $in = leave_short($why);
                    if (!is_array($in)) $in = $izin($why, $in);
                    if (!is_array($out)) $out = $izin($why, $out);
                }
                elseif ($r && $r['off'] && $r['scans']) {   // came in on a Sunday or holiday
                    $side = $offLegend;
                    $why = $offName($pin, $d) ?: $r['off'];
                    if (!is_array($in)) $in = ['libur' => $why, 'text' => $in];
                    if (!is_array($out)) $out = ['libur' => $why, 'text' => $out];
                }
                elseif ($r && isset($cek[$d])) {
                    $why = $cek[$d]['name'] . ': dihitung hari kerja';
                    if (!is_array($in)) $in = ['libur' => $why, 'text' => $in, 'cek' => 1];
                    if (!is_array($out)) $out = ['libur' => $why, 'text' => $out, 'cek' => 1];
                }
                array_push($cells, $in, $out);
            }
            $data[] = array_merge([$pin, $emp($pin, 'pegawai_nip'), $emp($pin, 'pegawai_nama'), $emp($pin, 'jab'), $emp($pin, 'dep'), $emp($pin, 'kan'), $count], $cells);
        }
        $side = [['Keterangan', ['Warna', 'Arti'], array_merge([
            ['Merah', 'Tidak hadir: hari kerja tanpa scan dan tanpa izin / cuti.'],
            ['Merah muda', 'Hanya ada satu scan: jam masuk atau pulang tidak ada.'],
        ], $side ? $side[0][2] : [], [['Sel kosong', 'Bisa diisi langsung: klik, ketik jam (mis. 0815), lalu Enter. Tersimpan sebagai scan manual.']])]];
        if ($halfDays) {
            arsort($halfBy);
            $warn = count($halfDays) . ' hari hanya punya satu scan (masuk atau pulang tidak ada): '
                  . implode(', ', array_map(function ($n, $x) { return "$n $x"; }, array_keys($halfBy), $halfBy)) . '.';
            $side = array_merge([['Scan masuk / pulang yang tidak ada', ['PIN', 'Nama', 'Tanggal', 'Masuk', 'Pulang', 'Yang tidak ada', 'Keterangan'], $halfDays, 'scan-kurang']], $side ?: []);
        }
        break;

    case 'harian':
    case 'scan1x':
    case 'luar':
        $headers = ['Tanggal', 'PIN', 'Nama', 'Jabatan', 'Departemen', 'Jam kerja', 'Masuk', 'Pulang', 'Datang awal', 'Terlambat', 'Pulang awal', 'Lembur', 'Durasi', 'Scan', 'Status', 'Keterangan'];
        foreach ($daily() as $r) {
            if ($tab === 'scan1x' && $r['status'] !== 'incomplete') continue;
            if ($tab === 'luar' && !($r['off'] && $r['scans'])) continue;
            $data[] = [fmt_date($r['date']), $r['pin'], $r['name'], $emp($r['pin'], 'jab'), $emp($r['pin'], 'dep'), $r['jk'] ?: ($r['off'] ? 'Libur' : ''),
                       $r['first'], $r['last'], !empty($r['early_in']) ? fmt_minutes($r['early_in']) : '', $r['late'] ? fmt_minutes($r['late']) : '', $r['early'] ? fmt_minutes($r['early']) : '',
                       $r['ot'] ? (!empty($r['ot_early']) ? fmt_minutes($r['ot'] - $r['ot_early']) . ' + ' . fmt_minutes($r['ot_early']) . ' awal = ' . fmt_minutes($r['ot']) : fmt_minutes($r['ot'])) : '', fmt_minutes($r['minutes']), $r['scans'] ?: '', ['status' => $r['status']], $r['leave'] ? $izin(implode('; ', $r['leave']), $note($r)) : $note($r)];
        }
        break;

    case 'rekap':
        $headers = ['PIN', 'Nama', 'Jabatan', 'Departemen', 'Hari kerja', 'Hadir', 'Datang awal (mnt)', 'Telat (x)', 'Telat (mnt)', 'Plg awal (x)', 'Plg awal (mnt)',
                    'Lembur (x)', 'Total lembur (mnt)', 'Lembur - telat (mnt)', 'Scan 1x', 'Tidak hadir', 'Izin / cuti', 'Izin / cuti tgl', 'Masuk libur', 'DL (hari)', 'DL tgl', 'Driver (hari)', 'Kirim sendiri', 'Insentif antar (Rp)', 'Bensin km', 'Bensin (Rp)', 'Durasi'];
        require_once __DIR__ . '/payroll.php';
        ensure_payroll_tables();
        $rps = payroll_settings();
        $tripOf = q('SELECT pegawai_id, trip_driver, trip_alone FROM web_bonus WHERE period_to = ?', [$to])->fetchAll(PDO::FETCH_UNIQUE);
        $fuelOf = [];
        foreach (q('SELECT pegawai_id, dest, trips FROM web_fuel WHERE period_to = ?', [$to]) as $fr) $fuelOf[$fr['pegawai_id']][$fr['dest']] = (int)$fr['trips'];   // Rekap gudang of the period ending on "s/d"
        require_once __DIR__ . '/dl.php';
        ensure_dl_tables();
        $dlMarked = dl_days($from, $to);
        $sum = [];
        foreach ($daily() as $r) {
            $k = $r['pin'];
            if (!isset($sum[$k])) $sum[$k] = ['work' => 0, 'ok' => 0, 'late' => 0, 'lateM' => 0, 'early' => 0, 'earlyM' => 0, 'incomplete' => 0, 'absent' => 0, 'leave' => 0, 'offWork' => 0, 'min' => 0, 'ot' => 0, 'otM' => 0, 'earlyIn' => 0];
            $s = &$sum[$k];
            if (!$r['off']) $s['work']++;
            if ($r['off'] && $r['scans']) $s['offWork']++;
            if ($r['status'] === 'ok') $s['ok']++;
            if ($r['status'] === 'incomplete') $s['incomplete']++;
            if ($r['status'] === 'absent') $s['absent']++;
            if ($r['leave']) { $s['leave']++; foreach ($r['leave'] as $lt) $s['leaveDays'][$lt][] = $r['date']; }
            if ($r['late']) { $s['late']++; $s['lateM'] += $r['late']; }
            if ($r['early']) { $s['early']++; $s['earlyM'] += $r['early']; }
            if ($r['ot']) { $s['ot']++; $s['otM'] += $r['ot']; $s['otE'] = (isset($s['otE']) ? $s['otE'] : 0) + (isset($r['ot_early']) ? (int)$r['ot_early'] : 0); }
            $s['min'] += (int)$r['minutes'];
            $s['earlyIn'] += isset($r['early_in']) ? (int)$r['early_in'] : 0;
            unset($s);
        }
        $names = [];
        foreach (array_keys($earlyPaid) as $ep) if (isset($info[$ep])) $names[] = $info[$ep]['pegawai_nama'];
        $side = [['Keterangan', ['Hal', 'Penjelasan'], [
            ['Datang awal', 'Menit sebelum jam masuk jadwal. Untuk ' . implode(' dan ', $names ?: ['(tidak ada)']) . ' datang awal sudah termasuk di Total lembur (lembur setelah pulang + datang awal), karena harus ke kantor dulu sebelum ke gudang; untuk karyawan lain hanya dicatat.'],
            ['Cuti pribadi', 'Ditandai Cuti di kolom Izin / cuti, tetapi tetap dihitung di Tidak hadir; hari cuti dihitung manual dari laporan ini.'],
            ['Lembur - telat', 'Total lembur dikurangi menit terlambat dalam periode (bisa minus). Semua waktu dalam menit, kecuali Durasi.'],
            ['Driver / kirim sendiri', 'Dari Penggajian › Rekap gudang untuk periode gaji yang berakhir pada tanggal "s/d": driver Rp' . number_format($rps['trip_driver'], 0, ',', '.') . '/hari, kirim sendiri (1 kernet) Rp' . number_format($rps['trip_alone'], 0, ',', '.') . '/trip.'],
            ['Bensin', 'Perjalanan kantor–gudang pulang-pergi dari Rekap gudang × km × 2 × Rp' . number_format($rps['fuel_per_km'], 0, ',', '.') . '/km; dibayar sebagai reimbursement (tidak kena pajak).'],
            ['Terlambat gudang', 'Karyawan gudang dihitung terlambat dari jam gudang dibuka (scan pertama pembuka di mesin Margo) bila lebih lambat dari jam masuk, dengan toleransi antre.']]]];
        foreach ($sum as $pin => $s) {
            $tr = isset($info[$pin], $tripOf[$info[$pin]['pegawai_id']]) ? $tripOf[$info[$pin]['pegawai_id']] : null;
            $fu = fuel_amount(isset($info[$pin], $fuelOf[$info[$pin]['pegawai_id']]) ? $fuelOf[$info[$pin]['pegawai_id']] : [], fuel_routes(), $rps['fuel_per_km']);   // bensin kantor-gudang (reimbursement)
            $data[] = [$pin, $emp($pin, 'pegawai_nama'), $emp($pin, 'jab'), $emp($pin, 'dep'), $s['work'], $s['ok'], $s['earlyIn'] ?: '',
                       $s['late'] ?: '', $s['lateM'] ?: '', $s['early'] ?: '', $s['earlyM'] ?: '',
                       $s['ot'] ?: '', $s['otM'] ?: '', $s['otM'] || $s['lateM'] ? $s['otM'] - $s['lateM'] : '',
                       $s['incomplete'] ?: '', $s['absent'] ?: '', $s['leave'] ? $izin('', $s['leave']) : '', isset($s['leaveDays']) ? $izin('', implode('; ', array_map(function ($lt, $ds) { return preg_replace('/\\s*\\([^)]*\\)/', '', $lt) . ' ' . short_ranges($ds); }, array_keys($s['leaveDays']), $s['leaveDays']))) : '', $s['offWork'] ?: '',
                       isset($info[$pin], $dlMarked[$info[$pin]['pegawai_id']]) ? count($dlMarked[$info[$pin]['pegawai_id']]) : '',
                       isset($info[$pin], $dlMarked[$info[$pin]['pegawai_id']]) ? short_ranges($dlMarked[$info[$pin]['pegawai_id']]) : '',
                       $tr ? ((int)$tr['trip_driver'] ?: '') : '', $tr ? ((int)$tr['trip_alone'] ?: '') : '',
                       $tr && ($tr['trip_driver'] || $tr['trip_alone']) ? number_format($tr['trip_driver'] * $rps['trip_driver'] + $tr['trip_alone'] * $rps['trip_alone'], 0, ',', '.') : '',
                       $fu[0] ? km_text($fu[0]) : '', $fu[1] ? number_format($fu[1], 0, ',', '.') : '', fmt_minutes($s['min'])];
        }
        break;

    case 'gudang':   // warehouse open / close time: the head of the warehouse's first and last scan of the day on the Margo machines
        require_once __DIR__ . '/gudang.php';
        $pin = gudang_pin();
        $headers = ['Tanggal', 'Hari', 'Dibuka oleh', 'Gudang buka', 'Gudang tutup', 'Lama buka', 'Jumlah scan', 'Mesin'];
        $g = gudang_scans($from, $to);
        $margo = $g['margo'];
        $days = $g['days'];
        $dn = [1 => 'Sen', 2 => 'Sel', 3 => 'Rab', 4 => 'Kam', 5 => 'Jum', 6 => 'Sab', 7 => 'Min'];
        $openMin = $closeMin = [];
        $hm = function ($t) { return (int)substr($t, 0, 2) * 60 + (int)substr($t, 3, 2); };
        foreach ($days as $d => $v) {
            $open = min($v['t']);
            $close = count($v['t']) > 1 ? max($v['t']) : null;
            $openMin[] = $hm($open);
            if ($close) $closeMin[] = $hm($close);
            $data[] = [date('d-m-Y', strtotime($d)), $dn[date('N', strtotime($d))], $v['who'], $open, $close ?: '(1 scan saja)', $close ? fmt_minutes($hm($close) - $hm($open)) : '', count($v['t']), implode(', ', array_keys($v['m']))];
        }
        $avg = function ($a) { return $a ? sprintf('%02d:%02d', intdiv((int)round(array_sum($a) / count($a)), 60), (int)round(array_sum($a) / count($a)) % 60) : '-'; };
        $work = 0;   // Monday-Saturday in the period without a scan of this person on the Margo machines
        for ($t = strtotime($from); $t <= strtotime($to) && $t <= time(); $t += 86400) if (date('N', $t) < 7 && !isset($days[date('Y-m-d', $t)])) $work++;
        $side = [['Ringkasan (pembuka PIN ' . implode(' / ', gudang_openers()) . ', mesin ' . ($margo ? implode(' / ', $margo) : 'Margo tidak ditemukan') . ')', ['Keterangan', 'Nilai'],
                  [['Hari dengan scan', count($days)], ['Rata-rata gudang buka', $avg($openMin)], ['Rata-rata gudang tutup', $avg($closeMin)], ['Senin-Sabtu tanpa pembuka scan di Margo', $work]]]];
        break;

    case 'antar':   // driver days, kirim sendiri trips and office-warehouse trips entered on Penggajian > Rekap gudang for the period ending on "s/d"
        require_once __DIR__ . '/payroll.php';
        ensure_payroll_tables();
        $ps = payroll_settings();
        $routes = fuel_routes();
        $headers = array_merge(['PIN', 'Nama', 'Departemen', 'Driver (hari)', 'Insentif driver', 'Kirim sendiri (trip)', 'Insentif kirim sendiri'], array_map(function ($d) { return "Kantor-$d (PP)"; }, array_keys($routes)), ['Km', 'Bensin', 'Total']);
        $trip = q('SELECT pegawai_id, trip_driver, trip_alone FROM web_bonus WHERE period_to = ?', [$to])->fetchAll(PDO::FETCH_UNIQUE);
        $fuel = [];
        foreach (q('SELECT pegawai_id, dest, trips FROM web_fuel WHERE period_to = ?', [$to]) as $r) $fuel[$r['pegawai_id']][$r['dest']] = (int)$r['trips'];
        $sum = array_fill(0, count($headers), 0);
        foreach ($byId as $id => $r) {
            $t = isset($trip[$id]) ? $trip[$id] : ['trip_driver' => 0, 'trip_alone' => 0];
            $f = isset($fuel[$id]) ? $fuel[$id] : [];
            if (!$t['trip_driver'] && !$t['trip_alone'] && !$f) continue;
            if (!$wanted($r['pegawai_pin'])) continue;
            list($km, $rp) = fuel_amount($f, $routes, $ps['fuel_per_km']);
            $dv = $t['trip_driver'] * $ps['trip_driver'];
            $al = $t['trip_alone'] * $ps['trip_alone'];
            $row = [$r['pegawai_pin'], $r['pegawai_nama'], $r['dep'], (int)$t['trip_driver'] ?: '', $dv ? rupiah($dv) : '', (int)$t['trip_alone'] ?: '', $al ? rupiah($al) : ''];
            foreach (array_keys($routes) as $d) $row[] = isset($f[$d]) ? $f[$d] : '';
            $data[] = array_merge($row, [$km ? km_text($km) : '', $rp ? rupiah($rp) : '', rupiah($dv + $al + $rp)]);
        }
        usort($data, function ($x, $y) { return strcmp($x[1], $y[1]); });
        $side = [['Keterangan', ['Hal', 'Nilai'], [['Periode gaji sampai', fmt_date($to)], ['Sumber', 'Penggajian › Rekap gudang (driver & bensin)'],
                  ['Tarif', 'Driver ' . rupiah($ps['trip_driver']) . '/hari, kirim sendiri ' . rupiah($ps['trip_alone']) . '/trip, bensin ' . rupiah($ps['fuel_per_km']) . '/km'],
                  ['Jarak', implode(', ', array_map(function ($d, $k) { return "$d " . km_text($k) . ' km'; }, array_keys($routes), $routes))]]]];
        break;

    case 'kpigudang':   // warehouse team: rolls and weight unloaded and delivered (WAU ERP) and attendance (scans)
        require_once __DIR__ . '/erp.php';
        global $CONFIG;
        $headers = ['PIN', 'Nama', 'Roll bongkar', 'Roll kirim', 'Jml roll', 'Berat (kg)', 'Hadir (hari)', 'Hari kirim / bongkar', 'Hari kerja', 'Kehadiran', 'Masuk hari libur', 'Perlu dicek'];
        list($lines, $err) = erp_crew(date('Y-m-d', strtotime("$from -14 days")), date('Y-m-d', strtotime("$to +14 days")));   // the tanggal terima can be days from the document's date
        if ($err) { $side = [['Data tidak lengkap', ['Keterangan'], [[$err]]]]; break; }   // no half-filled KPI
        $crew = gudang_crew();
        $scans = [];
        foreach (q('SELECT pin, DATE(scan_date) d, MIN(TIME(scan_date)) a, MAX(TIME(scan_date)) b FROM att_log WHERE scan_date >= ? AND scan_date < ? + INTERVAL 1 DAY AND pin IN (' . implode(',', array_fill(0, count($crew), '?')) . ') GROUP BY pin, d',
                   array_merge([$from, $to], array_map('strval', array_keys($crew)))) as $r) $scans[$r['pin']][$r['d']] = substr($r['a'], 0, 5) . ($r['a'] === $r['b'] ? '' : '–' . substr($r['b'], 0, 5));
        ensure_kpi_table();
        $decided = $by = [];
        foreach (q('SELECT pin, tgl, ok, decided_by FROM web_kpi_day WHERE tgl BETWEEN ? AND ?', [$from, $to]) as $r) { $decided[$r['pin']][$r['tgl']] = $r['ok']; $by[$r['pin']][$r['tgl']] = $r['decided_by']; }
        $off = [];
        foreach (array_keys($crew) as $pin) {
            for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime($d . ' +1 day'))) if ($name = $offName($pin, $d)) $off[$pin][$d] = $name;
        }
        $kpi = gudang_kpi($crew, $lines, $scans, !empty($CONFIG['gudang_managers']) ? (array)$CONFIG['gudang_managers'] : ['Henny', 'susi'], $decided, $off, $from, $to);
        $num = function ($x) { return number_format($x, 2, ',', '.'); };
        $tot = [0, 0, 0];
        $flags = [];
        foreach ($kpi['rows'] as $pin => $k) {
            if (!$wanted($pin)) continue;
            $open = [];
            foreach ($k['flags'] as $d => $f) {
                if ($f['ok'] === null) $open[] = $f['off'] ? substr(fmt_date($d), 0, 9) . ' (libur)' : date('d-m', strtotime($d));
                $state = $f['ok'] === null ? 'Belum dikonfirmasi' : ($f['ok'] ? 'Hadir' : 'Tidak hadir') . ' (' . $by[$pin][$d] . ')';
                $flags[] = [$emp($pin, 'pegawai_nama'), fmt_date($d), implode(', ', $f['docs']), $f['why'], $f['scan'] && $f['ok'] !== 0 ? 'Lembur' : 'Tidak', ['kpi' => [$pin, $d, $f['ok'], $f['scan']], 'text' => $state]];
            }
            $data[] = [$pin, $emp($pin, 'pegawai_nama'), $num($k['terima']), $num($k['kirim']), $num($k['terima'] + $k['kirim']), $num($k['kg']), $k['here'], $k['did'], $kpi['days'],
                       $kpi['days'] ? $num($k['here'] / $kpi['days'] * 100) . '%' . ($kpi['lost'] ? ' *' : '') : '', $k['offdays'] ?: '', $open ? count($open) . ' hari: ' . implode(', ', $open) : ''];
            $tot = [$tot[0] + $k['terima'], $tot[1] + $k['kirim'], $tot[2] + $k['kg']];
        }
        $lost = $kpi['lost'] ? '* ' . count($kpi['lost']) . ' hari kerja tanpa scan mesin (' . date('d-m', strtotime($kpi['lost'][0])) . ' s/d ' . date('d-m-Y', strtotime(end($kpi['lost']))) . ')' : '';   // in the total row, so it is in the CSV too
        if ($data) $data[] = ['', 'Total', $num($tot[0]), $num($tot[1]), $num($tot[0] + $tot[1]), $num($tot[2]), '', '', '', '', '', $lost];
        if ($flags) $side[] = ['Hari yang perlu dicek: ada pekerjaan tetapi tidak ada scan, atau masuk pada hari Minggu / libur', ['Nama', 'Tanggal', 'Dokumen', 'Masalah', 'Dihitung hadir', 'Konfirmasi'], $flags];
        $side[] = ['Keterangan', ['Hal', 'Penjelasan'], [
            ['Hari kirim / bongkar', 'Hari kerja dengan trip atau bongkar di WAU ERP. Tidak bisa lebih dari Hadir; lebih sedikit itu wajar, karena tidak setiap hari semua orang ikut kirim atau bongkar. Hari dengan pekerjaan tetapi tanpa scan ada di daftar yang perlu dicek.'],
            ['Roll dan berat', 'Dari WAU ERP: barang dibongkar ditambah trip kirim. Driver dihitung seluruh isi trip, helper dibagi rata.'],
            ['Hari kerja', 'Hari kerja dengan scan dari minimal satu orang tim gudang. Hari libur dan cuti bersama tidak dihitung, kecuali lebih dari separuh karyawan (kantor dan gudang) masuk.'],
            ['Masuk hari libur', 'Hari scan pada hari Minggu, hari libur atau di luar jadwal: hanya lembur, tidak menambah hari kerja atau hadir, juga setelah dikonfirmasi. Dokumen bertanggal hari Minggu tanpa scan tidak ditandai: tidak ada kirim atau terima barang pada hari Minggu, jadi tanggalnya salah.'],
            ['Hadir', 'Hanya hari dengan scan, sama dengan kartu absensi. Kerja tanpa scan hanya ditandai: bila lupa scan, masukkan lewat Tambah Scan Manual; bila memang tidak masuk, pilih Tidak hadir. Bongkar dicek pada tanggal terima barang, bukan tanggal RPB. Penerimaan dan mutasi dengan keterangan pinjam (pinjam fisik / stok) tidak dicek, karena barangnya tidak dibongkar pada hari itu; roll dan beratnya tetap dihitung.']]];
        if ($lost) $side[count($side) - 1][2][] = [$lost, 'Tidak ada satu pun scan tim gudang, padahal WAU ERP mencatat pekerjaan. Hari itu belum dihitung: kehadiran di atas baru dari ' . $kpi['days'] . ' hari yang ada scannya. Begitu scannya dimasukkan, hari itu ikut dihitung sendiri. Roll dan berat sudah lengkap.'];
        break;

    case 'awal':   // arrived before the scheduled start; paid as lembur only for early_ot_pins (Heni, Yanuar, Fredy)
        global $CONFIG;
        $paid = early_ot_pins();
        $headers = ['Tanggal', 'PIN', 'Nama', 'Departemen', 'Jam kerja', 'Masuk', 'Datang awal', 'Dibayar lembur'];
        $tot = [];
        foreach ($daily() as $r) {
            if (empty($r['early_in'])) continue;
            $data[] = [fmt_date($r['date']), $r['pin'], $r['name'], $emp($r['pin'], 'dep'), $r['jk'], $r['first'], fmt_minutes($r['early_in']), isset($paid[(string)$r['pin']]) ? 'Ya' : ''];
            if (!isset($tot[$r['pin']])) $tot[$r['pin']] = [$r['pin'], $r['name'], 0, 0];
            $tot[$r['pin']][2]++;
            $tot[$r['pin']][3] += $r['early_in'];
        }
        $side = [['Rekap per karyawan', ['PIN', 'Nama', 'Hari', 'Total datang awal'], array_map(function ($t) { return [$t[0], $t[1], $t[2], fmt_minutes($t[3])]; }, array_values($tot))]];
        break;

    case 'dl':
        require_once __DIR__ . '/dl.php';
        ensure_dl_tables();
        $headers = ['PIN', 'NIP', 'Nama', 'Jabatan', 'Departemen', 'Hari DL', 'Sabtu', 'Tanggal'];
        $dlRows = [];
        foreach (dl_days($from, $to) as $id => $dates) {
            if (!isset($byId[$id]) || !$wanted($byId[$id]['pegawai_pin'])) continue;
            $dlRows[] = [$byId[$id]['pegawai_pin'], $byId[$id]['pegawai_nip'], $byId[$id]['pegawai_nama'], $byId[$id]['jab'], $byId[$id]['dep'],
                         count($dates), count(array_filter($dates, function ($d) { return date('N', strtotime($d)) == 6; })) ?: '', dl_ranges($dates)];
        }
        usort($dlRows, function ($a, $b) { return (int)$a[0] <=> (int)$b[0]; });
        $data = $dlRows;
        break;

    case 'cutin':
    case 'cutip':
        $jenis = $tab === 'cutin' ? 80 : 90;
        $headers = ['Tanggal', 'PIN', 'Nama', 'Departemen', 'Jenis', 'Alasan', 'Catatan', 'Status', 'Diajukan'];
        $st = q('SELECT i.*, p.pegawai_pin, k.kat_izin_nama, c.cuti_n_nama FROM izin i JOIN pegawai p ON p.pegawai_id = i.pegawai_id
                 LEFT JOIN kategori_izin k ON k.kat_izin_id = i.kat_izin_id LEFT JOIN cuti_normatif c ON c.cuti_n_id = i.cuti_n_id AND i.cuti_n_id > 0
                 WHERE i.izin_jenis_id = ? AND i.izin_tgl BETWEEN ? AND ? ORDER BY ' . ($sort === 'date' ? 'i.izin_tgl, p.pegawai_pin + 0' : 'p.pegawai_pin + 0, i.izin_tgl'),
            [$jenis, $from, $to]);
        foreach ($st as $r) {
            if (!$wanted($r['pegawai_pin'])) continue;
            $data[] = [fmt_date($r['izin_tgl']), $r['pegawai_pin'], $emp($r['pegawai_pin'], 'pegawai_nama'), $emp($r['pegawai_pin'], 'dep'),
                       $r['cuti_n_nama'] ?: ($jenis === 80 ? 'Cuti normatif' : 'Cuti pribadi'), $r['kat_izin_nama'], $r['izin_catatan'],
                       $r['izin_status'] ? 'Disetujui' : 'Belum disetujui', $r['izin_tgl_pengajuan']];
        }
        break;

    case 'izin':
        require_once __DIR__ . '/portal.php';
        $headers = ['Tanggal', 'PIN', 'Nama', 'Departemen', 'Jenis', 'Kategori', 'Catatan', 'Diajukan', 'Status'];
        $st = q('SELECT i.*, p.pegawai_pin, j.izin_jenis_name, k.kat_izin_nama FROM izin i JOIN pegawai p ON p.pegawai_id = i.pegawai_id
                 LEFT JOIN jns_izin j ON j.izin_jenis_id = i.izin_jenis_id LEFT JOIN kategori_izin k ON k.kat_izin_id = i.kat_izin_id
                 WHERE i.izin_jenis_id NOT BETWEEN 100 AND 105 AND i.izin_tgl BETWEEN ? AND ? ORDER BY ' . ($sort === 'date' ? 'i.izin_tgl, p.pegawai_pin + 0' : 'p.pegawai_pin + 0, i.izin_tgl'),
            [$from, $to]);
        $label = ['approved' => 'Disetujui', 'pending' => 'Menunggu', 'rejected' => 'Ditolak'];
        foreach ($st as $r) {
            if (!$wanted($r['pegawai_pin'])) continue;
            $data[] = [fmt_date($r['izin_tgl']), $r['pegawai_pin'], $emp($r['pegawai_pin'], 'pegawai_nama'), $emp($r['pegawai_pin'], 'dep'), $r['izin_jenis_name'],
                       $r['kat_izin_nama'], $r['izin_catatan'], $r['izin_tgl_pengajuan'] ? date('d-m-Y', strtotime($r['izin_tgl_pengajuan'])) : '', $label[request_state($r)]];
        }
        break;

    case 'saldo':
        require_once __DIR__ . '/portal.php';
        $headers = ['PIN', 'NIP', 'Nama', 'Departemen', 'Jatah cuti ' . date('Y'), 'Diambil', 'Menunggu', 'Sisa'];
        foreach (employees(true) as $e) {
            if (!$wanted($e['pegawai_pin'])) continue;
            list($quota, $taken, $pend) = leave_balance($e['pegawai_id']);
            $data[] = [$e['pegawai_pin'], $e['pegawai_nip'], $e['pegawai_nama'], $emp($e['pegawai_pin'], 'dep'), $quota === null ? '' : $quota, $taken, $pend, $quota === null ? '' : $quota - $taken];
        }
        break;

    case 'karyawan':
        $headers = ['PIN', 'NIP', 'Nama', 'Jabatan', 'Departemen', 'Kantor', 'Jenis kelamin', 'Tempat lahir', 'Tanggal lahir', 'Mulai bekerja', 'Masa kerja', 'Status', 'No. telp'];
        $statusName = ['0' => 'Non aktif', '1' => 'Aktif', '2' => 'Berhenti'];
        foreach (q('SELECT * FROM pegawai ORDER BY pegawai_pin + 0') as $r) {
            if (!$wanted($r['pegawai_pin']) || ($r['pegawai_status'] == 2 && get('all') !== '1')) continue;
            $tenure = '';
            if ($r['tgl_mulai_kerja']) {
                $d = (new DateTime($r['tgl_mulai_kerja']))->diff(new DateTime($r['tgl_resign'] ?: 'today'));
                $tenure = $d->y . ' th ' . $d->m . ' bln';
            }
            $data[] = [$r['pegawai_pin'], $r['pegawai_nip'], $r['pegawai_nama'], $emp($r['pegawai_pin'], 'jab'), $emp($r['pegawai_pin'], 'dep'), $emp($r['pegawai_pin'], 'kan'),
                       (int)$r['gender'] === 2 ? 'Perempuan' : 'Laki-laki', $r['tempat_lahir'], $r['tgl_lahir'] ? date('d-m-Y', strtotime($r['tgl_lahir'])) : '',
                       $r['tgl_mulai_kerja'] ? date('d-m-Y', strtotime($r['tgl_mulai_kerja'])) : '', $tenure, $statusName[$r['pegawai_status']] ?? '', $r['pegawai_telp']];
        }
        break;

    case 'tahunan':
        $months = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
        $headers = array_merge(['PIN', 'Nama', ''], $months, ['Total']);
        $agg = [];
        foreach ($daily() as $r) {
            $mon = (int)substr($r['date'], 5, 2) - 1;
            foreach (['Hadir' => $r['status'] === 'ok' || $r['status'] === 'incomplete', 'Terlambat' => $r['late'] > 0,
                      'Tidak hadir' => $r['status'] === 'absent', 'Izin / cuti' => (bool)$r['leave']] as $kind => $hit) {
                if (!isset($agg[$r['pin']][$kind])) $agg[$r['pin']][$kind] = array_fill(0, 12, 0);
                if ($hit) $agg[$r['pin']][$kind][$mon]++;
            }
        }
        foreach ($agg as $pin => $kinds) {
            foreach ($kinds as $kind => $vals) {
                $data[] = array_merge([$pin, $emp($pin, 'pegawai_nama'), $kind], array_map(function ($v) { return $v ?: ''; }, $vals), [array_sum($vals)]);
            }
        }
        break;
}

// office and warehouse staff under their own title: on screen, on paper and in the CSV
$look = [];   // for checking by hand, under every report that depends on working days
if (in_array($tab, ['kartu', 'kartushift', 'harian', 'luar', 'lembur', 'rekap', 'kpigudang'], true)) foreach (holiday_work($from, $to) as $d => $w) {
    $look[] = [fmt_date($d), $w['name'], $w['in'] . ' dari ' . $w['staff'], implode(', ', array_map(function ($pin) use ($emp) { return $emp($pin, 'pegawai_nama') ?: $pin; }, $w['missing'])),
               ['hari' => [$d, $w], 'text' => holiday_work_text($w)]];
}
if ($look) $side = array_merge([['Hari libur yang sebagian besar karyawan masuk: mohon dicek' . ($cek && in_array($tab, ['kartu', 'kartushift'], true) ? ' (warna ungu)' : ''), ['Tanggal', 'Hari libur', 'Masuk', 'Tidak masuk', 'Dihitung sebagai'], $look]], $side ?: []);

$sections = [];
if (in_array($tab, ['rekap', 'kartu', 'kartushift'], true)) {
    require_once __DIR__ . '/gudang.php';
    list($data, $sections) = report_sections($data, ['Kantor', 'Gudang', 'PIN tidak terdaftar'], function ($pin) use ($info) {
        return !isset($info[$pin]) ? 'PIN tidak terdaftar' : (stripos($info[$pin]['dep'] . ' ' . $info[$pin]['kan'], 'gudang') !== false ? 'Gudang' : 'Kantor');
    });
}
/** Attributes of a cell whose time can be typed in place. */
$editAttr = function ($cell) { return is_array($cell) && isset($cell['edit']) ? ' data-edit="' . h($cell['edit']) . '" tabindex="0" title="Klik lalu ketik jam, mis. 0815"' : ''; };
/** ‹ › links to the previous / next period in Kartu Shift; $url makes the address from ['from' => .., 'to' => ..]. */
$periodLink = function ($dir, $url) use ($tab, $from, $to) {
    if ($tab !== 'kartushift') return '';
    list($f, $t) = shift_period($from, $to, $dir);
    $label = ($dir < 0 ? 'Periode sebelumnya' : 'Periode berikutnya') . ': ' . fmt_date($f) . ' s/d ' . fmt_date($t);
    return '<a class="btn small" href="' . h($url(['from' => $f, 'to' => $t])) . '" title="' . h($label) . '" aria-label="' . h($label) . '">' . ($dir < 0 ? '‹' : '›') . '</a>';
};
$cellScript = $tab === 'kartushift' ? '<script defer src="assets/cells.js?v=' . (int)@filemtime(__DIR__ . '/../assets/cells.js') . '" data-csrf="' . h(csrf_token()) . '"></script>' : '';
/** Title row above data row $i; the first row of a page ($first) repeats the title of the part it continues. */
$sectionRow = function ($i, $first) use ($sections, $tab, $headers) {
    $title = null;
    foreach ($sections as $at => $t) if ($at === $i || $first && $at < $i) $title = $t;
    $span = $tab === 'kartushift' ? 7 : 3;   // the frozen columns, so the title stays in view
    return $title === null ? '' : '<tr class="sec"><td colspan="' . $span . '">' . h($title) . '</td><td colspan="' . (count($headers) - $span) . '"></td></tr>';
};

$plain = function ($cell) { return is_array($cell) ? (isset($cell['status']) ? $cell['status'] : (isset($cell['text']) ? $cell['text'] : '')) : $cell; };
if (get('csv') === '1') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="laporan_' . $tab . '_' . $from . '_' . $to . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // so Excel opens it as UTF-8
    csv_row($out, $csvHeaders ?: $headers);
    foreach ($data as $i => $row) {
        if (isset($sections[$i])) {
            if ($i) fwrite($out, "\n");
            csv_row($out, [$sections[$i]]);
        }
        csv_row($out, array_map($plain, $row));
    }
    exit;
}

