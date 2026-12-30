<?php
// Pay items outside the monthly salary: sales bonuses (per period, from target achievement), kasbon (employee loans
// repaid by payroll deduction) and THR (Tunjangan Hari Raya, Permenaker 6/2016) with its own slip.

function ensure_payextra_tables()
{
    db()->exec("CREATE TABLE IF NOT EXISTS web_bonus_tier (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        min_pct DECIMAL(6,2) NOT NULL,
        rate DECIMAL(6,3) NOT NULL DEFAULT 0,
        fixed BIGINT NOT NULL DEFAULT 0
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
    if (!q('SELECT COUNT(*) FROM web_bonus_tier')->fetchColumn()) {
        foreach ([[80, 1, 0], [100, 2, 0], [120, 3, 0]] as $t) q('INSERT INTO web_bonus_tier (min_pct, rate, fixed) VALUES (?, ?, ?)', $t);
    }
    // one row per employee per payroll period (named by its last day)
    db()->exec("CREATE TABLE IF NOT EXISTS web_bonus (
        period_to DATE NOT NULL,
        pegawai_id INT NOT NULL,
        target BIGINT NOT NULL DEFAULT 0,
        sales BIGINT NOT NULL DEFAULT 0,
        sales_bonus BIGINT NOT NULL DEFAULT 0,
        other_bonus BIGINT NOT NULL DEFAULT 0,
        note VARCHAR(200) NOT NULL DEFAULT '',
        sales_source VARCHAR(60) NOT NULL DEFAULT '',
        updated_by VARCHAR(50) NOT NULL DEFAULT '',
        PRIMARY KEY (period_to, pegawai_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
    if (!q("SHOW COLUMNS FROM web_bonus LIKE 'sales_source'")->fetch()) db()->exec("ALTER TABLE web_bonus ADD sales_source VARCHAR(60) NOT NULL DEFAULT ''");
    // manual overtime pay for the period (NULL = calculated from the scans)
    if (!q("SHOW COLUMNS FROM web_bonus LIKE 'ot_manual'")->fetch()) db()->exec('ALTER TABLE web_bonus ADD ot_manual BIGINT NULL');
    // gudang delivery incentive: trips driven as driver, and trips done alone (without the usual helpers)
    if (!q("SHOW COLUMNS FROM web_bonus LIKE 'trip_driver'")->fetch()) db()->exec('ALTER TABLE web_bonus ADD trip_driver INT NOT NULL DEFAULT 0, ADD trip_alone INT NOT NULL DEFAULT 0');
    // office <-> warehouse trips per period and destination, for the fuel (bensin) reimbursement
    db()->exec("CREATE TABLE IF NOT EXISTS web_fuel (
        period_to DATE NOT NULL, pegawai_id INT NOT NULL, dest VARCHAR(20) NOT NULL, trips INT NOT NULL DEFAULT 0,
        PRIMARY KEY (period_to, pegawai_id, dest)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
    // salesman code in WAU ERP (mastersalesman) per employee, for taking actual sales from the ERP
    db()->exec("CREATE TABLE IF NOT EXISTS web_sales_code (
        pegawai_id INT NOT NULL PRIMARY KEY,
        code VARCHAR(10) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
    // driver code in WAU ERP's main system (masterkaryawan, e.g. K04) per employee, for taking the days driven from the trips there
    db()->exec("CREATE TABLE IF NOT EXISTS web_driver_code (
        pegawai_id INT NOT NULL PRIMARY KEY,
        code VARCHAR(10) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
    db()->exec("CREATE TABLE IF NOT EXISTS web_loan (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        pegawai_id INT NOT NULL,
        tgl DATE NOT NULL,
        jumlah BIGINT NOT NULL,
        cicilan BIGINT NOT NULL,
        keterangan VARCHAR(255) NOT NULL DEFAULT '',
        status VARCHAR(10) NOT NULL DEFAULT 'pending',
        created_at DATETIME NOT NULL,
        decided_by VARCHAR(50) NOT NULL DEFAULT '',
        KEY emp (pegawai_id, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
    // repayments: by payroll (period_to set) or paid in cash (period_to NULL)
    db()->exec("CREATE TABLE IF NOT EXISTS web_loan_pay (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        loan_id INT UNSIGNED NOT NULL,
        period_to DATE NULL,
        tgl DATE NOT NULL,
        jumlah BIGINT NOT NULL,
        note VARCHAR(100) NOT NULL DEFAULT '',
        KEY loan (loan_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
    db()->exec("CREATE TABLE IF NOT EXISTS web_thr (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL,
        holiday DATE NOT NULL,
        pay_date DATE NOT NULL,
        published TINYINT NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL,
        created_by VARCHAR(50) NOT NULL DEFAULT ''
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
    db()->exec("CREATE TABLE IF NOT EXISTS web_thr_slip (
        thr_id INT UNSIGNED NOT NULL,
        pegawai_id INT NOT NULL,
        months INT NOT NULL,
        upah BIGINT NOT NULL,
        rule_amount BIGINT NOT NULL,
        amount BIGINT NOT NULL,
        base_bruto BIGINT NOT NULL,
        pph21 BIGINT NOT NULL,
        netto BIGINT NOT NULL,
        note VARCHAR(255) NOT NULL DEFAULT '',
        PRIMARY KEY (thr_id, pegawai_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
}

// ---------- sales bonus ----------

function bonus_tiers()
{
    return q('SELECT * FROM web_bonus_tier ORDER BY min_pct')->fetchAll();
}

/** Bonus for one period: the highest tier reached gives rate % of sales plus a fixed amount. Returns [bonus, achievement %]. */
function sales_bonus($target, $sales, $tiers)
{
    if ($target <= 0 || $sales <= 0) return [0, 0];
    $pct = $sales / $target * 100;
    $hit = null;
    foreach ($tiers as $t) if ($pct >= (float)$t['min_pct']) $hit = $t;
    return [$hit ? (int)round($sales * (float)$hit['rate'] / 100 + (int)$hit['fixed']) : 0, round($pct, 1)];
}

/** Bonus rows of one period: pegawai_id => row. */
function bonuses_for_period($to)
{
    $out = [];
    foreach (q('SELECT * FROM web_bonus WHERE period_to = ?', [$to]) as $r) $out[$r['pegawai_id']] = $r;
    return $out;
}

// ---------- kasbon ----------

const LOAN_PENDING = 'pending';
const LOAN_ACTIVE = 'active';
const LOAN_PAID = 'paid';
const LOAN_REJECTED = 'rejected';

function loan_badge($status)
{
    $m = [LOAN_PENDING => ['warn', 'Menunggu'], LOAN_ACTIVE => ['ok', 'Berjalan'], LOAN_PAID => ['grey', 'Lunas'], LOAN_REJECTED => ['bad', 'Ditolak']];
    $b = isset($m[$status]) ? $m[$status] : ['grey', $status];
    return '<span class="pill ' . $b[0] . '">' . $b[1] . '</span>';
}

/** Amount repaid on a loan, leaving out the payroll deduction of period $exceptPeriod (so a period can be recalculated). */
function loan_repaid($loanId, $exceptPeriod = null)
{
    return (int)q('SELECT COALESCE(SUM(jumlah), 0) FROM web_loan_pay WHERE loan_id = ? AND (period_to IS NULL OR period_to <> ?)', [$loanId, (string)$exceptPeriod])->fetchColumn();
}

/** Next installment: the agreed installment, or what is left when that is less. */
function loan_installment($jumlah, $cicilan, $repaid)
{
    return (int)max(0, min($cicilan, $jumlah - $repaid));
}

/** Installments to deduct in the period ending $to: pegawai_id => [[loan_id, amount, left after], ...]. Loans start with the first period ending on or after the loan date. */
function loan_deductions($to)
{
    $out = [];
    foreach (q("SELECT * FROM web_loan WHERE status IN ('active', 'paid') AND tgl <= ?", [$to]) as $l) {
        $repaid = loan_repaid($l['id'], $to);
        $amount = loan_installment($l['jumlah'], $l['cicilan'], $repaid);
        // a loan paid off before this period stays paid; one paid by this very period is recalculated
        if ($amount > 0) $out[$l['pegawai_id']][] = [(int)$l['id'], $amount, $l['jumlah'] - $repaid - $amount];
    }
    return $out;
}

/** Store the payroll deductions of a saved period and set each loan's status from what has been repaid. */
function record_loan_deductions($to, $rows)
{
    q('DELETE p FROM web_loan_pay p WHERE p.period_to = ?', [$to]);
    foreach ($rows as $r) {
        foreach ($r['loans'] as $l) q('INSERT INTO web_loan_pay (loan_id, period_to, tgl, jumlah, note) VALUES (?, ?, ?, ?, ?)', [$l[0], $to, $to, $l[1], 'Potong gaji']);
    }
    refresh_loan_status();
}

function refresh_loan_status()
{
    q("UPDATE web_loan l SET status = IF((SELECT COALESCE(SUM(jumlah), 0) FROM web_loan_pay p WHERE p.loan_id = l.id) >= l.jumlah, 'paid', 'active')
       WHERE status IN ('active', 'paid')");
}

// ---------- THR ----------

/**
 * First day of Idul Fitri per year: the government's date (SKB 3 Menteri on libur nasional, 'skb') where one has been
 * issued, otherwise the astronomical estimate ('est'). [year => [date, hijri year, source]]. Add next year's SKB date
 * here when it is published (usually September).
 */
function lebaran_official()
{
    return [2025 => ['2025-03-31', 1446, 'skb'], 2026 => ['2026-03-21', 1447, 'skb'], 2027 => ['2027-03-10', 1448, 'skb'],
            2028 => ['2028-02-27', 1449, 'est'], 2029 => ['2029-02-15', 1450, 'est'], 2030 => ['2030-02-05', 1451, 'est']];
}

/**
 * Idul Fitri of $year: the company's own holiday calendar (Fingerspot `libur`, an entry named Idul Fitri / Lebaran that
 * is not cuti bersama) wins over lebaran_official(). Returns [date, hijri year or null, source label] or null.
 */
function lebaran_date($year)
{
    $own = q("SELECT MIN(libur_tgl) FROM libur WHERE libur_tgl BETWEEN ? AND ? AND (libur_keterangan LIKE '%fitri%' OR libur_keterangan LIKE '%lebaran%')
              AND libur_keterangan NOT LIKE '%cuti%' AND (libur_status IS NULL OR libur_status <> 2)", ["$year-01-01", "$year-12-31"])->fetchColumn();
    $off = lebaran_official();
    $hijri = isset($off[$year]) ? $off[$year][1] : null;
    if ($own) return [$own, $hijri, 'kalender libur perusahaan'];
    if (!isset($off[$year])) return null;
    return [$off[$year][0], $hijri, $off[$year][2] === 'skb' ? 'SKB 3 Menteri' : 'perkiraan (SKB belum terbit)'];
}

/** THR pay date: H-7 (the latest allowed), moved back to a working day when it is a Sunday or in $holidays (Y-m-d list). */
function thr_pay_date($holiday, $holidays = [])
{
    $d = date('Y-m-d', strtotime($holiday . ' -7 days'));
    while (date('w', strtotime($d)) === '0' || in_array($d, $holidays, true)) $d = date('Y-m-d', strtotime($d . ' -1 day'));
    return $d;
}

/** The next Idul Fitri from $today and the ones after it: [[year, date, hijri, source, pay date], ...]. */
function lebaran_choices($today, $count = 3)
{
    $out = [];
    for ($y = (int)substr($today, 0, 4); $y <= (int)substr($today, 0, 4) + 5 && count($out) < $count; $y++) {
        $l = lebaran_date($y);
        if (!$l || $l[0] < $today) continue;
        $hol = q('SELECT libur_tgl FROM libur WHERE libur_tgl BETWEEN ? AND ?', [date('Y-m-d', strtotime($l[0] . ' -30 days')), $l[0]])->fetchAll(PDO::FETCH_COLUMN);
        $out[] = [$y, $l[0], $l[1], $l[2], thr_pay_date($l[0], $hol)];
    }
    return $out;
}

/** Full months of service from $start to $on (the holiday). */
function service_months($start, $on)
{
    if (!$start || $start > $on) return 0;
    $d = (new DateTime($start))->diff(new DateTime($on));
    return $d->y * 12 + $d->m;
}

/** THR by Permenaker 6/2016: 12+ months of service = one month's wage; 1-11 months = months / 12 of it; below 1 month none. */
function thr_amount($upah, $months)
{
    if ($months < 1) return 0;
    return $months >= 12 ? (int)$upah : (int)round($months / 12 * $upah);
}

/** PPh 21 by TER on a month's gross. */
function ter_tax($ptkp, $bruto)
{
    return (int)floor($bruto * ter_rate(ter_category($ptkp), $bruto) / 100);
}

/** THR already taxed for an employee: [gross, tax] in the tax month of $periodTo, and in its year up to that month. */
function thr_taxed($pegawaiId, $periodTo)
{
    $month = substr($periodTo, 0, 7);
    $r = ['month' => [0, 0], 'year' => [0, 0]];
    foreach (q('SELECT s.amount, s.pph21, t.pay_date FROM web_thr_slip s JOIN web_thr t ON t.id = s.thr_id
                WHERE s.pegawai_id = ? AND t.pay_date BETWEEN ? AND ?', [$pegawaiId, substr($periodTo, 0, 4) . '-01-01', date('Y-m-t', strtotime($periodTo))]) as $s) {
        $r['year'][0] += $s['amount']; $r['year'][1] += $s['pph21'];
        if (substr($s['pay_date'], 0, 7) === $month) { $r['month'][0] += $s['amount']; $r['month'][1] += $s['pph21']; }
    }
    return $r;
}

/**
 * Calculate THR for every active employee with pay data. PPh 21 on THR is the extra TER tax it causes in the month
 * it is paid: TER(salary + THR) − TER(salary), with the salary gross of that month's saved payslip (or the latest
 * one as an estimate). The month's payroll later taxes salary + THR together and subtracts this.
 */
function calculate_thr($holiday, $payDate, $overrides = [])
{
    $pays = pay_data_as_of($holiday);
    $comps = components_as_of($holiday);
    $defs = pay_components(false);
    $status = current_employment();
    $dm = payroll_settings()['daily_month_days'];
    $out = [];
    foreach (q('SELECT pegawai_id, pegawai_pin, pegawai_nama, tgl_mulai_kerja, tgl_masuk_pertama FROM pegawai WHERE pegawai_status = 1 ORDER BY pegawai_nama') as $e) {
        $id = $e['pegawai_id'];
        $lepas = isset($status[$id]) && $status[$id]['status'] === 'harian';
        $daily = !empty($pays[$id]) && paid_per_day($pays[$id], $lepas);
        if (empty($pays[$id]) || ($daily ? $pays[$id]['upah_harian'] : $pays[$id]['gaji_pokok'] + $pays[$id]['tunjangan']) <= 0) continue;
        $p = $pays[$id];
        $start = $e['tgl_mulai_kerja'] ?: $e['tgl_masuk_pertama'];
        $months = service_months($start, $holiday);
        // THR wage = basic pay + fixed allowances (incl. fixed components) in force at the holiday
        $upah = (int)($p['gaji_pokok'] + $p['tunjangan']);
        if ($daily) {   // average monthly daily-wage earnings of the last 12 saved payslips
            $monthly = [];
            foreach (q('SELECT detail FROM web_payslip WHERE pegawai_id = ? AND period_to <= ? ORDER BY period_to', [$id, $holiday]) as $sl) {
                $sum = 0; foreach (json_decode($sl['detail'], true)['earnings'] as $k => $v) if (strpos($k, 'Upah harian') === 0) $sum += $v;
                $monthly[] = $sum;
            }
            $upah = thr_daily_wage($monthly, $p['upah_harian'] * $dm) + ($lepas ? 0 : (int)$p['tunjangan']);
        }
        foreach (isset($comps[$id]) ? $comps[$id] : [] as $cid => $amt) if (isset($defs[$cid]) && $defs[$cid]['kind'] === 'earning' && $defs[$cid]['fixed'] && $defs[$cid]['per'] === 'month') $upah += $amt;
        $rule = thr_amount($upah, $months);
        $amount = isset($overrides[$id]) ? max(0, (int)$overrides[$id]) : $rule;
        $base = q('SELECT bruto, period_to FROM web_payslip WHERE pegawai_id = ? AND period_to <= ? ORDER BY period_to DESC LIMIT 1', [$id, date('Y-m-t', strtotime($payDate))])->fetch();
        // no payslip saved yet: the month's gross from the pay data (wage + the BPJS the company pays that counts as income)
        $b = bpjs(['gaji_pokok' => $upah, 'tunjangan' => 0] + $p, payroll_settings());
        $baseBruto = $base ? (int)$base['bruto'] : $upah + $b['jkk'] + $b['jkm'] + $b['kes_co'];
        // daily workers: THR added to the month's pay, daily TER over the days of a month
        $tax = !$amount ? 0 : ($lepas ? max(0, pph21_daily($baseBruto + $amount, $dm)[0] - pph21_daily($baseBruto, $dm)[0])
                                       : max(0, ter_tax($p['ptkp'], $baseBruto + $amount) - ter_tax($p['ptkp'], $baseBruto)));
        $note = !$start ? 'Tanggal mulai kerja kosong' : ($months < 1 ? 'Masa kerja < 1 bulan' : '');
        if ($daily) $note = ($note ? "$note; " : '') . 'Upah harian: upah rata-rata ' . ($base ? '12 bulan terakhir' : 'perkiraan upah harian × ' . $dm);
        if ($amount) $note = ($note ? "$note; " : '') . 'PPh: TER ' . ($lepas ? 'harian' : ter_category($p['ptkp'])) . ' atas gaji ' . ($base ? (substr($base['period_to'], 0, 7) === substr($payDate, 0, 7) ? 'bulan ini ' : 'terakhir (perkiraan) ') : 'dari data gaji (perkiraan, belum ada slip) ') . rupiah($baseBruto) . ' + THR';
        $out[$id] = ['pegawai_id' => $id, 'pin' => $e['pegawai_pin'], 'name' => $e['pegawai_nama'], 'start' => $start, 'months' => $months, 'upah' => $upah,
                     'rule_amount' => $rule, 'amount' => $amount, 'base_bruto' => $baseBruto, 'pph21' => $tax, 'netto' => $amount, 'note' => $note];
    }
    return $out;
}

function save_thr($thrId, $rows)
{
    q('DELETE FROM web_thr_slip WHERE thr_id = ?', [$thrId]);
    foreach ($rows as $r) {
        q('INSERT INTO web_thr_slip (thr_id, pegawai_id, months, upah, rule_amount, amount, base_bruto, pph21, netto, note) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$thrId, $r['pegawai_id'], $r['months'], $r['upah'], $r['rule_amount'], $r['amount'], $r['base_bruto'], $r['pph21'], $r['netto'], mb_substr($r['note'], 0, 255)]);
    }
}

// ---------- bukti potong (BPA1 / formulir 1721-A1) ----------

/**
 * Annual PPh 21 withholding slip of a permanent employee (BPA1, PER-2/PJ/2024), from the saved payslips and THR
 * slips of $year. Returns null when there is nothing for that year. Lines follow the form's numbering.
 */
function bpa1($pegawaiId, $year)
{
    $slips = q('SELECT * FROM web_payslip WHERE pegawai_id = ? AND period_to BETWEEN ? AND ? ORDER BY period_to', [$pegawaiId, "$year-01-01", "$year-12-31"])->fetchAll();
    $thrs = q('SELECT s.*, t.pay_date FROM web_thr_slip s JOIN web_thr t ON t.id = s.thr_id WHERE s.pegawai_id = ? AND t.pay_date BETWEEN ? AND ?', [$pegawaiId, "$year-01-01", "$year-12-31"])->fetchAll();
    if (!$slips && !$thrs) return null;
    $l = array_fill(1, 20, 0);
    $months = [];
    $ptkp = 'TK/0';
    $npwp = '';
    // BPA1 is for permanent staff: daily workers' payslips (reported monthly as BP21) are left out
    $slips = array_values(array_filter($slips, function ($s) { $d = json_decode($s['detail'], true); return !isset($d['pay_type']) || $d['pay_type'] !== 'daily'; }));
    if (!$slips && !$thrs) return null;
    foreach ($slips as $s) {
        $d = json_decode($s['detail'], true);
        $months[] = (int)substr($s['period_to'], 5, 2);
        $ptkp = $d['ptkp'];
        $npwp = $d['npwp'];
        foreach ($d['earnings'] as $k => $v) {
            if (strpos($k, 'Reimbursement') === 0 || strpos($k, 'Pengembalian') === 0) continue;   // not income
            if (strpos($k, 'Gaji pokok') === 0 || strpos($k, 'Upah harian') === 0) $l[1] += $v;
            elseif (strpos($k, 'Bonus') === 0) $l[7] += $v;
            else $l[3] += $v;                                                // allowances, meal money, overtime
        }
        foreach ($d['deductions'] as $k => $v) if (strpos($k, 'Potongan tidak hadir') === 0 || strpos($k, 'Potongan terlambat') === 0) $l[1] -= $v;   // absence / late deductions lower the salary
        foreach (['BPJS JKK', 'BPJS JKM', 'BPJS Kesehatan (4%)'] as $k) $l[5] += isset($d['company'][$k]) ? $d['company'][$k] : 0;
        $l[10] += isset($d['iuran_pensiun']) ? $d['iuran_pensiun'] : 0;
        $l[20] += $s['pph21'] - (isset($d['pph21_refund']) ? $d['pph21_refund'] : 0);   // a December refund lowers what was withheld
    }
    foreach ($thrs as $t) {
        $months[] = (int)substr($t['pay_date'], 5, 2);
        $l[7] += $t['amount'];
        $l[20] += $t['pph21'];
    }
    if (!$slips && ($p = q('SELECT ptkp, npwp FROM web_pay_emp WHERE pegawai_id = ?', [$pegawaiId])->fetch())) { $ptkp = $p['ptkp']; $npwp = $p['npwp']; }
    $l[8] = $l[1] + $l[2] + $l[3] + $l[4] + $l[5] + $l[6] + $l[7];
    $l[9] = (int)min(round($l[8] * 0.05), 6000000);   // biaya jabatan 5%, at most 500,000 a month = 6 jt a year
    $l[11] = $l[9] + $l[10];
    $l[12] = $l[8] - $l[11];
    $l[14] = $l[12] + $l[13];
    $l[15] = ptkp_amount($ptkp);
    $l[16] = (int)max(0, floor(($l[14] - $l[15]) / 1000) * 1000);
    $l[17] = (int)pasal17($l[16]);
    $l[19] = $l[17] - $l[18];
    $final = in_array(12, $months, true);
    return ['lines' => $l, 'from' => min($months), 'to' => max($months), 'ptkp' => $ptkp, 'npwp' => $npwp, 'final' => $final,
            // with December saved, the tax due and the tax withheld should match; a difference is shown on the form
            'diff' => $l[19] - $l[20]];
}

// ---------- exports: bank transfer, BPJS, accounting journal ----------

/** Journal account codes (Pengaturan gaji, stored as text in web_pay_setting acc_*). */
function journal_accounts()
{
    $def = ['acc_salary' => ['Beban gaji & tunjangan', '6101'], 'acc_bpjs_exp' => ['Beban BPJS perusahaan', '6102'], 'acc_reimb' => ['Beban reimbursement', '6103'], 'acc_pph_exp' => ['Beban PPh 21', '6104'],
            'acc_pph' => ['Utang PPh 21', '2103'], 'acc_bpjs' => ['Utang BPJS', '2104'], 'acc_loan' => ['Piutang karyawan (kasbon)', '1105'],
            'acc_other' => ['Utang potongan lain', '2109'], 'acc_payable' => ['Utang gaji / bank', '2101']];
    $saved = q("SELECT k, v FROM web_pay_setting WHERE k LIKE 'acc\\_%'")->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($def as $k => $v) if (isset($saved[$k]) && $saved[$k] !== '') $def[$k][1] = $saved[$k];
    return $def;
}

/**
 * Journal of one saved payroll period from its payslips: [[account key, debit, credit], ...], balanced.
 * Debit salary expense (earnings less absence deductions, without reimbursements and tax refunds), company BPJS,
 * reimbursements, PPh 21 paid by the company and refunded PPh 21; credit PPh 21, BPJS (employee + company), kasbon repaid, other deductions, net pay.
 */
function payroll_journal($slips)
{
    $t = array_fill_keys(['salary', 'reimb', 'refund', 'co', 'pph', 'pph_co', 'pph_back', 'bpjs_emp', 'loan', 'other', 'net', 'absence'], 0);
    foreach ($slips as $d) {
        foreach ($d['earnings'] as $k => $v) {
            if (strpos($k, 'Reimbursement') === 0) $t['reimb'] += $v;
            elseif (strpos($k, 'Pengembalian') === 0) $t['refund'] += $v;
            else $t['salary'] += $v;
        }
        foreach ($d['deductions'] as $k => $v) {
            if (strpos($k, 'Potongan tidak hadir') === 0 || strpos($k, 'Potongan terlambat') === 0) $t['absence'] += $v;
            elseif ($k === 'PPh 21') $t['pph'] += $v;
            elseif (strpos($k, 'BPJS') === 0) $t['bpjs_emp'] += $v;
            elseif (strpos($k, 'Cicilan kasbon') === 0) $t['loan'] += $v;
            else $t['other'] += $v;
        }
        $pph = isset($d['company']['PPh 21']) ? $d['company']['PPh 21'] : 0;   // below 0 in December: overpaid during the year, back to the company
        if ($pph > 0) { $t['pph_co'] += $pph; $t['pph'] += $pph; } else { $t['pph_back'] -= $pph; $t['refund'] -= $pph; }
        $t['co'] += array_sum($d['company']) - $pph;
        $t['net'] += $d['netto'];
    }
    return array_values(array_filter([
        ['acc_salary', $t['salary'] - $t['absence'], 0], ['acc_bpjs_exp', $t['co'], 0], ['acc_reimb', $t['reimb'], 0], ['acc_pph_exp', $t['pph_co'], 0], ['acc_pph_exp', 0, $t['pph_back']], ['acc_pph', $t['refund'], 0],
        ['acc_pph', 0, $t['pph']], ['acc_bpjs', 0, $t['bpjs_emp'] + $t['co']], ['acc_loan', 0, $t['loan']], ['acc_other', 0, $t['other']], ['acc_payable', 0, $t['net']],
    ], function ($l) { return $l[1] || $l[2]; }));
}

/** BPJS per employee from a payslip: [program => [company, employee]] and the wage reported. */
function bpjs_lines($d)
{
    $c = $d['company'];
    $e = $d['deductions'];
    $g = function ($a, $k) { return isset($a[$k]) ? (int)$a[$k] : 0; };
    return ['kes' => [$g($c, 'BPJS Kesehatan (4%)'), $g($e, 'BPJS Kesehatan (1%)')], 'jht' => [$g($c, 'BPJS JHT (3,7%)'), $g($e, 'BPJS JHT (2%)')],
            'jp' => [$g($c, 'BPJS JP (2%)'), $g($e, 'BPJS JP (1%)')], 'jkk' => [$g($c, 'BPJS JKK'), 0], 'jkm' => [$g($c, 'BPJS JKM'), 0]];
}

// ---------- bensin kantor <-> gudang ----------

/** Routes from the office: name => km one way (config 'fuel_routes'). */
function fuel_routes()
{
    global $CONFIG;
    return !empty($CONFIG['fuel_routes']) ? $CONFIG['fuel_routes'] : ['Gudang Margo' => 15, 'Gudang Krikilan' => 26, 'KG' => 10, 'Kantor Pos' => 4];
}

/** Km the Indonesian way: 646.8 -> 646,8 and 630 -> 630. */
function km_text($km)
{
    return str_replace('.', ',', (string)round($km, 1));
}

/** Round trips per route -> [km driven, rupiah]: there and back, km x rate. */
function fuel_amount($trips, $routes, $perKm)
{
    $km = 0;
    foreach ($trips as $dest => $n) if (isset($routes[$dest])) $km += 2 * (int)$n * $routes[$dest];
    return [$km, (int)round($km * $perKm)];
}
