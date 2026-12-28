<?php
// Shared by the Portal Pegawai (employee self-service) and the HR Overview page.
//
// Time off requests use the izin table the program already has. Fingerspot only knows izin_status
// 1 (diizinkan) and 0 (tidak diizinkan), so a request waiting for HR is izin_status 0 with
// ket_status 'Menunggu'; rejected ones get ket_status 'Ditolak'.

const REQ_PENDING = 'Menunggu';
const REQ_REJECTED = 'Ditolak';

function current_emp()
{
    return isset($_SESSION['emp']) ? $_SESSION['emp'] : null;
}

/** 'approved' | 'pending' | 'rejected' for an izin row. */
function request_state($row)
{
    if ((int)$row['izin_status'] === 1) return 'approved';
    return $row['ket_status'] === REQ_PENDING ? 'pending' : 'rejected';
}

function request_badge($row)
{
    $s = request_state($row);
    $map = ['approved' => ['b-ok', 'Disetujui'], 'pending' => ['b-pending', 'Menunggu'], 'rejected' => ['b-absent', 'Ditolak']];
    return '<span class="badge ' . $map[$s][0] . '">' . $map[$s][1] . '</span>';
}

/** Leave types an employee may request (not the forgotten-scan types). */
function request_types()
{
    return array_filter(leave_types(), function ($k) { return !is_scan_type($k); }, ARRAY_FILTER_USE_KEY);
}

/** [quota or null, taken, pending] of Cuti pribadi (type 90) for this calendar year. */
function leave_balance($pegawaiId)
{
    $y = date('Y');
    $quota = q('SELECT jatah_c_jml FROM jatah_cuti WHERE pegawai_id = ? AND jatah_c_mulai <= ? AND jatah_c_akhir >= ?', [$pegawaiId, "$y-12-31", "$y-01-01"])->fetchColumn();
    $taken = (int)q('SELECT COUNT(*) FROM izin WHERE pegawai_id = ? AND izin_jenis_id = 90 AND izin_status = 1 AND izin_tgl BETWEEN ? AND ?', [$pegawaiId, "$y-01-01", "$y-12-31"])->fetchColumn();
    $pending = (int)q('SELECT COUNT(*) FROM izin WHERE pegawai_id = ? AND izin_jenis_id = 90 AND izin_status = 0 AND ket_status = ? AND izin_tgl BETWEEN ? AND ?', [$pegawaiId, REQ_PENDING, "$y-01-01", "$y-12-31"])->fetchColumn();
    return [$quota === false ? null : (int)$quota, $taken, $pending];
}

/** Current payroll period: the 21st of last month to the 20th of this month (moves on after the 20th). */
function current_period()
{
    $from = (int)date('j') > 20 ? date('Y-m-21') : date('Y-m-21', strtotime('first day of last month'));
    return [$from, date('Y-m-20', strtotime($from . ' +1 month'))];
}

/** The period just before (-1) or after (1) this one: whole months (21st to 20th, 1st to month end) move by months, any other range by its number of days. */
function shift_period($from, $to, $dir)
{
    $end = strtotime($to . ' +1 day');
    $months = ((int)date('Y', $end) - (int)substr($from, 0, 4)) * 12 + (int)date('n', $end) - (int)substr($from, 5, 2);
    if ($months > 0 && date('d', $end) === substr($from, 8) && date('j', $end) <= 28) {
        $f = date('Y-m-d', strtotime($from . ' ' . $dir * $months . ' months'));
        return [$f, date('Y-m-d', strtotime("$f +$months months -1 day"))];
    }
    $days = $dir * (int)round(($end - strtotime($from)) / 86400);
    return [date('Y-m-d', strtotime("$from $days days")), date('Y-m-d', strtotime("$to $days days"))];
}

/** Approve or reject a pending request (one izin row, keyed like leave_key_from_post()). */
function decide_request($key, $approve)
{
    $row = find_leave($key);
    if (!$row || request_state($row) !== 'pending') return;
    if ($approve) {
        q('UPDATE izin SET izin_status = 1, ket_status = NULL, izin_urutan = ? WHERE pegawai_id = ? AND izin_tgl = ? AND izin_jenis_id = ? AND izin_status = ? AND izin_urutan = ?',
            array_merge([next_izin_seq($key[0], $key[1], $key[2])], $key));
    } else {
        q('UPDATE izin SET ket_status = ? WHERE pegawai_id = ? AND izin_tgl = ? AND izin_jenis_id = ? AND izin_status = ? AND izin_urutan = ?',
            array_merge([REQ_REJECTED], $key));
    }
    audit($approve ? 'request_approve' : 'request_reject', $row['pegawai_nama'] . ' ' . $row['izin_tgl'] . ' type ' . $row['izin_jenis_id']);
}

/** Stylesheets of the portal and the careers page: the HR side's, plus the few things only they have. */
function portal_styles()
{
    $out = '';
    foreach (['hris', 'kit', 'portal'] as $css) $out .= '<link rel="stylesheet" href="assets/' . $css . '.css?v=' . (int)@filemtime(__DIR__ . "/../assets/$css.css") . '">' . "\n";
    return $out . theme_script() . '<link rel="icon" type="image/png" href="assets/logo.png">';
}

/** No scan yet today: the day is not over, so not an absence (unless on leave). */
function still_waiting($r, $today)
{
    return $r['date'] === $today && $r['status'] === 'absent' && !$r['leave'];
}

/** status_badge() for the portal, where today is still running. */
function day_badge($r, $today)
{
    if (still_waiting($r, $today)) return '<span class="badge b-incomplete">Belum absen</span>';
    if ($r['date'] === $today && $r['status'] === 'incomplete' && $r['first']) return '<span class="badge b-ok">Sudah masuk</span>';
    return status_badge($r['status']);
}

function month_short($date)
{
    return ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'][(int)date('n', strtotime($date)) - 1];
}

/**
 * Akses Portal: which WAU ERP user names change. $posted and $current are [pegawai_id => user name]; '' or no row = not linked.
 * Returns [[pegawai_id => new name], the name given to two people or null]. MySQL and WAU ERP both ignore case.
 */
function erp_links_plan($posted, $current)
{
    $changed = [];
    foreach ($posted as $id => $login) if ($login !== (isset($current[$id]) ? $current[$id] : '')) $changed[$id] = $login;
    $seen = [];
    foreach (array_replace($current, $posted) as $login) {
        if ($login === '') continue;
        $k = mb_strtolower($login);
        if (isset($seen[$k])) return [[], $login];
        $seen[$k] = true;
    }
    return [$changed, null];
}

function initials($name)
{
    $p = preg_split('/\s+/', trim($name));
    return strtoupper(substr($p[0], 0, 1) . (isset($p[1]) ? substr($p[1], 0, 1) : substr($p[0], 1, 1)));
}
