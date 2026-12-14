<?php
/**
 * Master Budget Insert
 * Create new master budget dengan initial top-up
 */

// Start session jika belum

require_once __DIR__ . '/../dist/config/config.php';
require_once __DIR__ . '/../dist/config/auth_helper.php';
require_once __DIR__ . '/MasterBudgetService.php';

// Initialize auth helper
$auth = new AuthHelper($conn);

// Cek login
if (!$auth->isLoggedIn()) {
    header('Location: ../login.php');
    exit();
}

// Cek permission
$auth->requirePermission('master_budget', 'create');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: dashboard.php');
    exit();
}

// Get POST data
$tanggal = mysqli_real_escape_string($conn, trim($_POST['tanggal'] ?? date('Y-m-d')));
$isi_nominal = trim($_POST['isi_nominal'] ?? '1');
$amount = ($isi_nominal === '0') ? 0 : floatval($_POST['amount'] ?? 0);
$has_carryover = isset($_POST['has_carryover']) ? 1 : 0;
$carryover_amount = $has_carryover ? floatval($_POST['carryover_amount'] ?? 0) : 0;
$description = mysqli_real_escape_string($conn, trim($_POST['description'] ?? ''));
$created_by = $_SESSION['nama_user'] ?? $_SESSION['username'];

// Kategori: Kas Kecil / Kas Besar / Kas Besar BCA
$allowed_kategori = ['Kas Kecil', 'Kas Besar', 'Kas Besar BCA'];
$kategori = in_array($_POST['kategori'] ?? '', $allowed_kategori)
            ? $_POST['kategori'] : null;
$periode_bulan = isset($_POST['periode_bulan']) ? max(0, min(12, (int)$_POST['periode_bulan'])) : 0;
$periode_tahun = isset($_POST['periode_tahun']) ? (int)$_POST['periode_tahun'] : 0;

// Calculate total amount (new + carryover)
$total_amount = $amount + $carryover_amount;

// Validasi: dana awal >= 0 (boleh 0 jika baru menyiapkan Master Budget lalu dana menyusul via Top-Up)
if ($amount < 0) {
    header('Location: dashboard.php?error=' . urlencode('Jumlah dana tidak valid'));
    exit();
}

if (empty($kategori)) {
    header('Location: dashboard.php?error=' . urlencode('Kategori anggaran harus dipilih'));
    exit();
}

if ($has_carryover && $carryover_amount < 0) {
    header('Location: dashboard.php?error=' . urlencode('Jumlah sisa budget tidak valid'));
    exit();
}

if (empty($description)) {
    header('Location: dashboard.php?error=' . urlencode('Deskripsi tidak boleh kosong'));
    exit();
}

// Validate date format
$date_obj = DateTime::createFromFormat('Y-m-d', $tanggal);
if (!$date_obj || $date_obj->format('Y-m-d') !== $tanggal) {
    header('Location: dashboard.php?error=' . urlencode('Format tanggal tidak valid'));
    exit();
}

// Initialize service
$budgetService = new MasterBudgetService($conn);

// Create master budget with total amount (new + carryover)
$result = $budgetService->topupMasterBudget(
    null, // Master ID akan auto-generate
    $total_amount, // Use total amount including carryover
    $description,
    $created_by,
    'INIT-' . date('YmdHis'),
    $tanggal
);

// Jika berhasil, update kolom kategori & periode (cek kolom defensif)
if ($result['success'] && !empty($result['master_id'])) {
    $new_master_id = $result['master_id'];
    foreach ([
        'periode_bulan' => "ALTER TABLE master_budget ADD COLUMN periode_bulan TINYINT(2) NULL AFTER kategori",
        'periode_tahun' => "ALTER TABLE master_budget ADD COLUMN periode_tahun SMALLINT(4) NULL AFTER periode_bulan",
    ] as $pcol => $psql) {
        $pchk = @mysqli_query($conn, "SHOW COLUMNS FROM master_budget LIKE '$pcol'");
        if ($pchk && mysqli_num_rows($pchk) === 0) @mysqli_query($conn, $psql);
    }

    $chk_col = mysqli_query($conn,
        "SELECT 1 FROM information_schema.columns
         WHERE table_schema=DATABASE() AND table_name='master_budget' AND column_name='kategori'");
    if ($chk_col && mysqli_num_rows($chk_col) > 0 && $kategori) {
        $stmt_kat = mysqli_prepare($conn,
            "UPDATE master_budget SET kategori=? WHERE master_id=?");
        mysqli_stmt_bind_param($stmt_kat, 'ss', $kategori, $new_master_id);
        mysqli_stmt_execute($stmt_kat);
        mysqli_stmt_close($stmt_kat);
    }
    if ($periode_bulan > 0 && $periode_tahun > 0) {
        $stmt_per = mysqli_prepare($conn, "UPDATE master_budget SET periode_bulan=?, periode_tahun=? WHERE master_id=?");
        mysqli_stmt_bind_param($stmt_per, 'iis', $periode_bulan, $periode_tahun, $new_master_id);
        mysqli_stmt_execute($stmt_per);
        mysqli_stmt_close($stmt_per);
    }
}

if ($result['success']) {
    // Add note about carryover if applicable
    $successMsg = $result['message'];
    if ($has_carryover && $carryover_amount > 0) {
        $successMsg .= ' (Dana Baru: Rp ' . number_format($amount, 0, ',', '.') . 
                      ' + Sisa Bulan Lalu: Rp ' . number_format($carryover_amount, 0, ',', '.') . ')';
    }
    // Jika Master Budget dibuat dengan meng-copy total pengajuan bulanan periode berjalan -> sinkronkan agar clop
    $copied_ids_raw = trim($_POST['copied_budget_ids'] ?? '');
    $copied_ids = array_values(array_unique(array_filter(array_map('intval', explode(',', $copied_ids_raw)), fn($id) => $id > 0)));
    $new_master_id = $result['master_id'] ?? null;

    if (!empty($copied_ids) && $new_master_id) {
        $in_copied = implode(',', $copied_ids);
        $q_sum = mysqli_query($conn, "
            SELECT id_budget, COALESCE(NULLIF(approved_allocation, 0), total_allocation) AS pagu
            FROM ppx_monthly_budget
            WHERE id_budget IN ($in_copied)
              AND status IN ('Finance (Realisasi)', 'Active', 'Pending')
        ");
        $matched_items = [];
        $sum_copied = 0.0;
        if ($q_sum) {
            while ($mr = mysqli_fetch_assoc($q_sum)) {
                $matched_items[] = ['id_budget' => (int)$mr['id_budget'], 'pagu' => (float)$mr['pagu']];
                $sum_copied += (float)$mr['pagu'];
            }
        }

        if (!empty($matched_items)) {
            $deducted = min($total_amount, $sum_copied);
            $new_bal  = max(0.0, $total_amount - $deducted);
            $stmt_m = mysqli_prepare($conn, "UPDATE master_budget SET amount_out = ?, balance = ?, updated_at = NOW() WHERE master_id = ?");
            mysqli_stmt_bind_param($stmt_m, 'dds', $deducted, $new_bal, $new_master_id);
            mysqli_stmt_execute($stmt_m);
            mysqli_stmt_close($stmt_m);

            $log_ref  = 'COPY-' . date('YmdHis');
            $log_note = 'Sinkronisasi clop total pengajuan bulanan (' . count($matched_items) . ' cabang)';
            $stmt_l   = mysqli_prepare($conn, "INSERT INTO master_budget_log (master_id, reference_type, reference_id, amount, type, balance_before, balance_after, note, created_by) VALUES (?, 'MONTHLY_PERIOD_SYNC', ?, ?, 'OUT', ?, ?, ?, ?)");
            mysqli_stmt_bind_param($stmt_l, 'ssdddss', $new_master_id, $log_ref, $deducted, $total_amount, $new_bal, $log_note, $created_by);
            mysqli_stmt_execute($stmt_l);
            mysqli_stmt_close($stmt_l);

            $now_ts = date('Y-m-d H:i:s');
            $uid_int = (int)($_SESSION['id_user'] ?? 0);
            $stmt_u = mysqli_prepare($conn, "UPDATE ppx_monthly_budget SET master_id = ?, master_allocation = ?, master_allocated = 1, total_remaining = ? - total_used, status = CASE WHEN status IN ('Pending', 'Finance (Realisasi)') THEN 'Active' ELSE status END, committed_at = ?, committed_by = ? WHERE id_budget = ?");
            foreach ($matched_items as $mi) {
                $stmt_u->bind_param('sddsii', $new_master_id, $mi['pagu'], $mi['pagu'], $now_ts, $uid_int, $mi['id_budget']);
                mysqli_stmt_execute($stmt_u);
            }
            mysqli_stmt_close($stmt_u);

            $successMsg .= ' | Clop dengan ' . count($matched_items) . ' pengajuan bulanan cabang (Total: Rp ' . number_format($sum_copied, 0, ',', '.') . ')';
        }
    }

    header('Location: dashboard.php?success=' . urlencode($successMsg));
} else {
    header('Location: dashboard.php?error=' . urlencode($result['message']));
}
exit;
