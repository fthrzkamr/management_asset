<?php
require_once __DIR__ . '/../dist/config/config.php';
require_once __DIR__ . '/../dist/config/auth_helper.php';
require_once __DIR__ . '/../dist/config/ppx_helper.php';
require_once __DIR__ . '/../dist/config/acc_helper.php';

init_ppx_fase2_db($conn);
init_acc_fase3_db($conn);

$auth = new AuthHelper($conn);
if (!$auth->isLoggedIn()) {
    header("Location: ../login.php");
    exit();
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['id_budget'])) {
    header("Location: dashboard.php");
    exit();
}

$user_id        = (int)$_SESSION['id_user'];
$is_admin       = $auth->isSuperAdmin();
$id_budget      = (int)$_POST['id_budget'];
$id_real_detail = !empty($_POST['id_real_detail']) ? (int)$_POST['id_real_detail'] : 0;
$action         = trim($_POST['action'] ?? 'submit'); // 'draft', 'submit', 'delete', 'request_delete', 'upload_nota_susulan'

if ($action === 'delete' || $action === 'request_delete') {
    if (!$auth->hasPermission('realisasi_ppx', 'delete') && !$auth->hasPermission('realisasi_ppx', 'create')) {
        $auth->requirePermission('realisasi_ppx', 'delete');
    }
} elseif ($id_real_detail > 0 || $action === 'upload_nota_susulan') {
    if (!$auth->hasPermission('realisasi_ppx', 'update') && !$auth->hasPermission('realisasi_ppx', 'create')) {
        $auth->requirePermission('realisasi_ppx', 'update');
    }
} else {
    $auth->requirePermission('realisasi_ppx', 'create');
}

$redirect = "detail.php?id_budget=$id_budget";

// Pastikan budget ada dan dapat diakses user
$mb_q = mysqli_query($conn, "SELECT id_budget, created_by, period_month, period_year, status, total_allocation, approved_allocation, master_id, master_allocation, master_allocated FROM ppx_monthly_budget WHERE id_budget = $id_budget LIMIT 1");
if (!$mb_q || mysqli_num_rows($mb_q) === 0) {
    $_SESSION['error'] = 'Anggaran bulanan tidak ditemukan.';
    header("Location: dashboard.php");
    exit();
}
$budget = mysqli_fetch_assoc($mb_q);
if (!$is_admin && (int)$budget['created_by'] !== $user_id) {
    $_SESSION['error'] = 'Akses ditolak. Anda bukan pembuat anggaran ini.';
    header("Location: dashboard.php");
    exit();
}

// ─────────────────────────────────────────────────────────────────────────────
// 1. Handler Hapus Draft (Hard delete hanya untuk status Draft)
// ─────────────────────────────────────────────────────────────────────────────
if ($action === 'delete') {
    if ($id_real_detail > 0) {
        $chk_draft = mysqli_query($conn, "SELECT id_real_detail, status, bukti_files FROM ppx_realisasi_detail2 WHERE id_real_detail = $id_real_detail AND id_budget = $id_budget LIMIT 1");
        if ($chk_draft && $d = mysqli_fetch_assoc($chk_draft)) {
            if ($d['status'] === 'Draft' || $is_admin) {
                if (!empty($d['bukti_files'])) {
                    foreach (explode(',', $d['bukti_files']) as $bf) {
                        $bf = trim($bf);
                        $fpath = __DIR__ . '/../uploads/realisasi/' . $bf;
                        if ($bf && file_exists($fpath)) {
                            @unlink($fpath);
                        }
                    }
                }
                mysqli_query($conn, "DELETE FROM ppx_realisasi_detail2 WHERE id_real_detail = $id_real_detail");
                $_SESSION['success'] = 'Draft transaksi berhasil dihapus.';
            } else {
                $_SESSION['error'] = 'Hanya draft yang dapat langsung dihapus.';
            }
        }
    }
    header("Location: $redirect");
    exit();
}

// ─────────────────────────────────────────────────────────────────────────────
// 2. Handler Permohonan Hapus Transaksi Disetujui (Fase 2 Item 8)
// ─────────────────────────────────────────────────────────────────────────────
if ($action === 'request_delete') {
    $del_reason = trim($_POST['delete_reason'] ?? '');
    if (empty($del_reason)) {
        $_SESSION['error'] = 'Alasan pengajuan pembatalan/hapus transaksi wajib diisi.';
        header("Location: $redirect");
        exit();
    }
    if ($id_real_detail <= 0) {
        $_SESSION['error'] = 'ID transaksi tidak valid.';
        header("Location: $redirect");
        exit();
    }

    $chk = mysqli_query($conn, "SELECT id_real_detail, no_realisasi, status, delete_status FROM ppx_realisasi_detail2 WHERE id_real_detail = $id_real_detail AND id_budget = $id_budget LIMIT 1");
    if (!$chk || mysqli_num_rows($chk) === 0) {
        $_SESSION['error'] = 'Transaksi tidak ditemukan.';
        header("Location: $redirect");
        exit();
    }
    $d_tr = mysqli_fetch_assoc($chk);

    if ($d_tr['delete_status'] === 'Requested') {
        $_SESSION['error'] = 'Transaksi ini sudah dalam proses permohonan hapus ke Asmen Finance.';
        header("Location: $redirect");
        exit();
    }

    $dr_safe = mysqli_real_escape_string($conn, $del_reason);
    $up_dr = mysqli_query($conn, "UPDATE ppx_realisasi_detail2 SET
                                    delete_status = 'Requested',
                                    delete_reason = '$dr_safe',
                                    delete_requested_by = $user_id,
                                    delete_requested_at = NOW(),
                                    updated_at = NOW()
                                 WHERE id_real_detail = $id_real_detail");
    if ($up_dr) {
        $nom_txt = $d_tr['no_realisasi'] ?: ('ID #' . $id_real_detail);
        $_SESSION['success'] = "Permohonan pembatalan transaksi $nom_txt berhasil diajukan ke Asmen Finance.";
    } else {
        $_SESSION['error'] = "Gagal mengajukan pembatalan: " . mysqli_error($conn);
    }
    header("Location: $redirect");
    exit();
}

// ─────────────────────────────────────────────────────────────────────────────
// 3. Handler Upload Nota Susulan (Fase 2 Item 9)
// ─────────────────────────────────────────────────────────────────────────────
if ($action === 'upload_nota_susulan') {
    if ($id_real_detail <= 0) {
        $_SESSION['error'] = 'ID transaksi tidak valid.';
        header("Location: $redirect");
        exit();
    }

    $uploadDir   = __DIR__ . '/../uploads/realisasi/';
    if (!is_dir($uploadDir)) mkdir($uploadDir, 0777, true);
    $allowed_ext = ['jpg', 'jpeg', 'png', 'pdf'];
    $max_size    = 5 * 1024 * 1024;
    $uploaded_ns = [];

    if (!empty($_FILES['nota_susulan']['name'][0])) {
        $fc = count($_FILES['nota_susulan']['name']);
        for ($f = 0; $f < $fc; $f++) {
            if ($_FILES['nota_susulan']['error'][$f] !== UPLOAD_ERR_OK) continue;
            $orig = basename($_FILES['nota_susulan']['name'][$f]);
            $ext  = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
            if (!in_array($ext, $allowed_ext)) {
                $_SESSION['error'] = "Format file tidak didukung: $orig (gunakan JPG, PNG, atau PDF).";
                header("Location: $redirect");
                exit();
            }
            if ($_FILES['nota_susulan']['size'][$f] > $max_size) {
                $_SESSION['error'] = "File terlalu besar: $orig (maksimal 5MB).";
                header("Location: $redirect");
                exit();
            }
            $fname = "susulan_" . time() . "_{$f}." . $ext;
            if (move_uploaded_file($_FILES['nota_susulan']['tmp_name'][$f], $uploadDir . $fname)) {
                $uploaded_ns[] = $fname;
            }
        }
    }

    if (empty($uploaded_ns)) {
        $_SESSION['error'] = 'Pilih minimal 1 file nota/kwitansi susulan untuk diunggah.';
        header("Location: $redirect");
        exit();
    }

    $chk = mysqli_query($conn, "SELECT id_real_detail, no_realisasi, bukti_files, nota_susulan_files, catatan FROM ppx_realisasi_detail2 WHERE id_real_detail = $id_real_detail AND id_budget = $id_budget LIMIT 1");
    if ($chk && $r_tr = mysqli_fetch_assoc($chk)) {
        $existing_ns = $r_tr['nota_susulan_files'] ? explode(',', $r_tr['nota_susulan_files']) : [];
        $merged_ns   = array_values(array_filter(array_merge($existing_ns, $uploaded_ns)));
        $ns_safe     = mysqli_real_escape_string($conn, implode(',', $merged_ns));
        
        // Juga tambahkan ke bukti_files agar selalu tampil di histori bukti
        $existing_bf = $r_tr['bukti_files'] ? explode(',', $r_tr['bukti_files']) : [];
        $merged_bf   = array_values(array_filter(array_merge($existing_bf, $uploaded_ns)));
        $bf_safe     = mysqli_real_escape_string($conn, implode(',', $merged_bf));

        mysqli_query($conn, "UPDATE ppx_realisasi_detail2 SET 
                                nota_susulan_files = '$ns_safe',
                                bukti_files = '$bf_safe',
                                updated_at = NOW()
                             WHERE id_real_detail = $id_real_detail");
        $_SESSION['success'] = "Nota susulan untuk {$r_tr['no_realisasi']} berhasil diunggah.";
    } else {
        $_SESSION['error'] = 'Transaksi tidak ditemukan.';
    }
    header("Location: $redirect");
    exit();
}

// Input transaksi baru/edit boleh setelah anggaran di-approve Asmen / Manager ('Finance (Realisasi)' atau 'Active')
$is_budget_approved = in_array($budget['status'], ['Active', 'Finance (Realisasi)'], true);
if (!$is_budget_approved) {
    $_SESSION['error'] = "Belum bisa input transaksi. Status anggaran masih \"{$budget['status']}\", transaksi baru bisa diinput setelah disetujui oleh Asmen / Manager.";
    header("Location: $redirect");
    exit();
}

// Cegah dobel-potong saldo: kalau transaksi BARU (bukan edit) dan budget ini sudah pernah
// direalisasikan lewat sistem Upload Bukti Transfer (z_approval_budget_finance), tolak.
if ($id_real_detail <= 0 && in_array($action, ['submit', 'draft'])) {
    $chk_transfer = mysqli_query($conn, "SELECT COUNT(*) as c FROM ppx_budget_realisasi WHERE id_budget = $id_budget");
    $row_transfer = $chk_transfer ? mysqli_fetch_assoc($chk_transfer) : ['c' => 0];
    if ((int)$row_transfer['c'] > 0) {
        $_SESSION['error'] = 'Budget ini sudah direalisasikan lewat sistem Upload Bukti Transfer (Approval Budget Finance). Tidak bisa input transaksi BKK/BKM lagi di sini supaya saldo tidak terpotong dua kali.';
        header("Location: $redirect");
        exit();
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// 4. Parameter Form Transaksi BKK / BKM Baru & Edit
// ─────────────────────────────────────────────────────────────────────────────
$jenis_transaksi = in_array(strtoupper(trim($_POST['jenis_transaksi'] ?? 'BKK')), ['BKK', 'BKM']) ? strtoupper(trim($_POST['jenis_transaksi'] ?? 'BKK')) : 'BKK';
$dibayar_kepada  = trim($_POST['dibayar_kepada'] ?? '');
$keperluan       = trim($_POST['keperluan'] ?? '');
$tanggal_real    = !empty($_POST['tanggal_realisasi']) ? trim($_POST['tanggal_realisasi']) : date('Y-m-d');

// Upload file bukti (nota / kwitansi)
$uploadDir   = __DIR__ . '/../uploads/realisasi/';
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0777, true);
}
$allowed_ext = ['jpg', 'jpeg', 'png', 'pdf'];
$max_size    = 5 * 1024 * 1024; // 5MB per file

$new_files = [];
if (!empty($_FILES['bukti']['name'][0])) {
    $fcount = count($_FILES['bukti']['name']);
    if ($fcount > 10) {
        $_SESSION['error'] = 'Maksimal 10 file nota lampiran sekaligus.';
        header("Location: $redirect");
        exit();
    }

    for ($f = 0; $f < $fcount; $f++) {
        if ($_FILES['bukti']['error'][$f] !== UPLOAD_ERR_OK) continue;
        $orig = basename($_FILES['bukti']['name'][$f]);
        $ext  = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
        if (!in_array($ext, $allowed_ext)) {
            $_SESSION['error'] = "Format file tidak didukung: $orig (gunakan JPG, PNG, atau PDF).";
            header("Location: $redirect");
            exit();
        }
        if ($_FILES['bukti']['size'][$f] > $max_size) {
            $_SESSION['error'] = "File terlalu besar: $orig (maksimal 5MB per file).";
            header("Location: $redirect");
            exit();
        }
        $fname = strtolower($jenis_transaksi) . '_' . time() . "_{$f}." . $ext;
        if (move_uploaded_file($_FILES['bukti']['tmp_name'][$f], $uploadDir . $fname)) {
            $new_files[] = $fname;
        }
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// 5. Cek Threshold Approval & Aturan BKM Anggaran Kas Besar
// ─────────────────────────────────────────────────────────────────────────────
$items_detail_ids  = $_POST['item_detail_id'] ?? [];
$items_nb_cats     = $_POST['non_budget_category_id'] ?? [];
$items_nb_ppx_refs = $_POST['no_ppx_ref_bkk'] ?? [];
$items_bkm_kat     = $_POST['bkm_kategori'] ?? [];
$items_keterangan = $_POST['item_keterangan'] ?? [];
$items_jumlah     = $_POST['item_jumlah'] ?? [];

$allowed_bkm_kategories = ['Anggaran Kas Besar', 'Anggaran Kas Kecil GA', 'Non Budget'];
$first_bkm_kat_raw = trim((string)($items_bkm_kat[0] ?? ''));
if ($jenis_transaksi === 'BKM' && $first_bkm_kat_raw === '' && in_array($dibayar_kepada, $allowed_bkm_kategories, true)) {
    $first_bkm_kat_raw = $dibayar_kepada;
    $items_bkm_kat[0]  = $dibayar_kepada;
}
$is_bkm_kategori   = ($jenis_transaksi === 'BKM' && in_array($first_bkm_kat_raw, $allowed_bkm_kategories, true));

if ($jenis_transaksi === 'BKM' && empty($first_bkm_kat_raw) && empty((int)($items_detail_ids[0] ?? 0))) {
    $_SESSION['error'] = 'Silakan pilih Diterima Dari / Kategori BKM (Anggaran Kas Besar / Anggaran Kas Kecil GA / Non Budget).';
    header("Location: $redirect");
    exit();
}

// Bukti wajib untuk transaksi BKM baru (atau edit bila belum ada bukti lama)
if ($jenis_transaksi === 'BKM' && empty($new_files)) {
    $has_old_bukti = false;
    if ($id_real_detail > 0) {
        $q_ob = mysqli_query($conn, "SELECT bukti_files FROM ppx_realisasi_detail2 WHERE id_real_detail = $id_real_detail AND id_budget = $id_budget LIMIT 1");
        if ($q_ob && $rob = mysqli_fetch_assoc($q_ob)) {
            $has_old_bukti = !empty(trim((string)($rob['bukti_files'] ?? '')));
        }
    }
    if (!$has_old_bukti) {
        $_SESSION['error'] = 'Bukti nota / kwitansi wajib diunggah untuk transaksi BKM!';
        header("Location: $redirect");
        exit();
    }
}

// BKM kategori 'Non Budget' wajib memilih Pengajuan PPX yang sudah disetujui
$no_ppx_ref = trim((string)($_POST['no_ppx_ref'] ?? ''));
if ($is_bkm_kategori && $first_bkm_kat_raw === 'Non Budget') {
    if ($no_ppx_ref === '') {
        $_SESSION['error'] = 'Untuk BKM kategori Non Budget, Anda wajib memilih Nomor Pengajuan PPX yang sudah disetujui terlebih dahulu!';
        header("Location: $redirect");
        exit();
    }
    $allowed_ppx = get_approved_ppx_for_bkm_non_budget($conn, (int)$budget['created_by'], $id_real_detail, $is_admin);
    $valid_ppx = false;
    foreach ($allowed_ppx as $ap) {
        if ($ap['no_ppx'] === $no_ppx_ref) {
            $valid_ppx = true;
            break;
        }
    }
    if (!$valid_ppx) {
        $_SESSION['error'] = "Nomor Pengajuan PPX ($no_ppx_ref) tidak valid, belum disetujui (Uang Muka / Selesai), atau sudah pernah dipakai BKM Non Budget.";
        header("Location: $redirect");
        exit();
    }
} else {
    $no_ppx_ref = '';
}

$items_check = [];
$total_input_nominal = 0;
$planned_input_nominal = 0;
$has_planned_bkk_item = false;
$has_non_budget_bkk_item = false;
foreach ($items_detail_ids as $idx => $det_raw) {
    $det_str = trim((string)$det_raw);
    $raw_amt = str_replace('.', '', $items_jumlah[$idx] ?? '0');
    $amt_val = max(0, (float)$raw_amt);
    if ($amt_val <= 0) continue;

    $is_nb = ($jenis_transaksi === 'BKK' && $det_str === 'NON_BUDGET');
    if ($is_nb) {
        $nb_cat = (int)($items_nb_cats[$idx] ?? 0);
        if ($nb_cat <= 0) {
            $_SESSION['error'] = 'Silakan pilih Kategori Biaya untuk pengeluaran Di Luar Anggaran (Non-Budget).';
            header("Location: $redirect");
            exit();
        }
        $has_non_budget_bkk_item = true;
        $items_check[] = [
            'id_detail'     => 0,
            'is_non_budget' => true,
            'id_category_nb'=> $nb_cat,
            'nominal'       => $amt_val,
        ];
    } else {
        $det_int = (int)$det_str;
        if ($jenis_transaksi === 'BKK' && $det_int > 0) {
            $has_planned_bkk_item = true;
            $planned_input_nominal += $amt_val;
        }
        $items_check[] = [
            'id_detail'     => $det_int,
            'is_non_budget' => false,
            'nominal'       => $amt_val,
        ];
    }
    $total_input_nominal += $amt_val;
}

// Kunci realisasi BKK sampai ada BKM masuk:
// - BKM 'Anggaran Kas Besar' membuka semua BKK (termasuk item rencana anggaran & Non-Budget)
// - BKM 'Non Budget' / 'Anggaran Kas Kecil GA' membuka BKK Non-Budget
if ($jenis_transaksi === 'BKK' && in_array($action, ['submit', 'draft'], true)) {
    $q_bkm_unlock = mysqli_query($conn, "
        SELECT
            COALESCE(SUM(CASE WHEN bkm_kategori IN ('Anggaran Kas Besar', 'Anggaran Besar') THEN (CASE WHEN uang_kembali > 0 THEN uang_kembali ELSE nominal_realisasi END) ELSE 0 END), 0) AS bkm_besar,
            COALESCE(SUM(CASE WHEN bkm_kategori IN ('Anggaran Kas Besar', 'Anggaran Besar', 'Anggaran Kas Kecil GA', 'Anggaran GA', 'Non Budget') THEN (CASE WHEN uang_kembali > 0 THEN uang_kembali ELSE nominal_realisasi END) ELSE 0 END), 0) AS bkm_any
        FROM ppx_realisasi_detail2
        WHERE id_budget = $id_budget
          AND jenis_transaksi = 'BKM'
          AND status = 'Disetujui'
          AND COALESCE(delete_status, 'None') <> 'Approved'
    ");
    $r_bkm_u = $q_bkm_unlock ? mysqli_fetch_assoc($q_bkm_unlock) : ['bkm_besar' => 0, 'bkm_any' => 0];
    $bkm_besar_val = (float)($r_bkm_u['bkm_besar'] ?? 0);
    $bkm_any_val   = (float)($r_bkm_u['bkm_any'] ?? 0);

    if ($bkm_any_val <= 0) {
        $_SESSION['error'] = 'Belum bisa melakukan realisasi (BKK). Silakan input BKM penerimaan kas beserta nominal & buktinya terlebih dahulu.';
        header("Location: $redirect");
        exit();
    }
    if ($has_planned_bkk_item && $bkm_besar_val <= 0) {
        $_SESSION['error'] = 'Realisasi item anggaran rencana membutuhkan BKM Anggaran Kas Besar terlebih dahulu (atau gunakan pilihan Di Luar Anggaran / Non-Budget).';
        header("Location: $redirect");
        exit();
    }
}

$is_auto_approved = false;
$catatan_auto_approval = null;
$threshold_reasons = [];

if ($action === 'draft') {
    $status_baru = 'Draft';
} elseif ($is_bkm_kategori && $first_bkm_kat_raw === 'Anggaran Kas Besar') {
    // BKM Penerimaan Anggaran Kas Besar langsung disetujui agar realisasi BKK dapat langsung berjalan
    $status_baru = 'Disetujui';
    $is_auto_approved = true;
    $catatan_auto_approval = 'Disetujui Otomatis (BKM Penerimaan Anggaran Kas Besar)';
} else {
    // Validasi batas dana cair bertahap dari Master Budget sebelum submit BKK
    $pagu_target = isset($budget['approved_allocation']) && $budget['approved_allocation'] !== null
        ? (float)$budget['approved_allocation']
        : (float)$budget['total_allocation'];
    $dana_cair_master = (float)($budget['master_allocation'] ?? 0);
    $is_bertahap = !empty($budget['master_id']) && $dana_cair_master > 0
        && ((int)($budget['master_allocated'] ?? 0) === 0 || $dana_cair_master < ($pagu_target - 0.01));

    if ($is_bertahap && $jenis_transaksi === 'BKK' && $planned_input_nominal > 0) {
        $excl_sql = $id_real_detail > 0 ? " AND id_real_detail != " . (int)$id_real_detail : "";
        $q_cap = mysqli_query($conn, "
            SELECT
                COALESCE(SUM(CASE WHEN jenis_transaksi = 'BKK' AND id_detail_budget > 0 AND status = 'Disetujui' THEN nominal_realisasi ELSE 0 END), 0) AS bkk_app,
                COALESCE(SUM(CASE WHEN jenis_transaksi = 'BKM' AND (bkm_kategori IS NULL OR bkm_kategori = '') AND status = 'Disetujui' THEN (CASE WHEN uang_kembali > 0 THEN uang_kembali ELSE nominal_realisasi END) ELSE 0 END), 0) AS bkm_app,
                COALESCE(SUM(CASE WHEN jenis_transaksi = 'BKK' AND id_detail_budget > 0 AND status = 'Menunggu Approval' THEN nominal_realisasi ELSE 0 END), 0) AS bkk_pend
            FROM ppx_realisasi_detail2
            WHERE id_budget = $id_budget
              AND COALESCE(delete_status, 'None') <> 'Approved'
              $excl_sql
        ");
        $r_cap = $q_cap ? mysqli_fetch_assoc($q_cap) : ['bkk_app' => 0, 'bkm_app' => 0, 'bkk_pend' => 0];
        $net_committed  = max(0, (float)$r_cap['bkk_app'] - (float)$r_cap['bkm_app']) + (float)$r_cap['bkk_pend'];
        $sisa_dana_cair = max(0, $dana_cair_master - $net_committed);

        if ($planned_input_nominal > ($sisa_dana_cair + 0.01)) {
            $_SESSION['error'] = "Nominal BKK item anggaran rencana (Rp " . number_format($planned_input_nominal, 0, ',', '.') . ") melebihi sisa dana Master yang sudah cair saat ini (Rp " . number_format($sisa_dana_cair, 0, ',', '.') . " dari total cair Rp " . number_format($dana_cair_master, 0, ',', '.') . "). Silakan sesuaikan nominal atau tunggu penyaluran tahap berikutnya.";
            header("Location: $redirect");
            exit();
        }
    }

    // Aksi submit transaksi
    $threshold = check_realisasi_threshold($conn, $id_budget, $items_check, $jenis_transaksi);
    if (!$threshold['needs_approval']) {
        // <= 5jt dan tidak over budget: Auto-approved!
        $status_baru = 'Disetujui';
        $is_auto_approved = true;
        $catatan_auto_approval = 'Disetujui Otomatis (<= Rp 5.000.000 & dalam pagu anggaran)';
    } else {
        $status_baru = 'Menunggu Approval';
        $threshold_reasons = $threshold['reasons'];
    }
}

mysqli_begin_transaction($conn);
try {
    // Header realisasi bulanan
    $chk_h = mysqli_query($conn, "SELECT id_realisasi FROM ppx_realisasi_monthly WHERE id_budget = $id_budget AND user_id = {$budget['created_by']} LIMIT 1");
    if ($chk_h && mysqli_num_rows($chk_h) > 0) {
        $id_realisasi = (int)mysqli_fetch_assoc($chk_h)['id_realisasi'];
    } else {
        $no_h = 'M-REAL-' . date('Ym') . '-' . str_pad($id_budget, 4, '0', STR_PAD_LEFT);
        $bln = (int)$budget['period_month'];
        $thn = (int)$budget['period_year'];
        mysqli_query($conn, "INSERT INTO ppx_realisasi_monthly (no_realisasi, id_budget, bulan, tahun, user_id, status, created_at, updated_at) 
                             VALUES ('$no_h', $id_budget, $bln, $thn, {$budget['created_by']}, 'Draft', NOW(), NOW())");
        $id_realisasi = mysqli_insert_id($conn);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // A. Single Edit (edit 1 record yang sudah ada)
    // ─────────────────────────────────────────────────────────────────────────
    if ($id_real_detail > 0) {
        $chk_ex = mysqli_query($conn, "SELECT * FROM ppx_realisasi_detail2 WHERE id_real_detail = $id_real_detail AND id_budget = $id_budget LIMIT 1");
        if (!$chk_ex || mysqli_num_rows($chk_ex) === 0) {
            throw new Exception("Data transaksi tidak ditemukan.");
        }
        $existing = mysqli_fetch_assoc($chk_ex);
        if (!in_array($existing['status'], ['Draft', 'Ditolak']) && !$is_admin) {
            throw new Exception("Transaksi ini sedang diproses atau sudah disetujui, tidak dapat diedit langsung.");
        }

        $no_transaksi = $existing['no_realisasi'] ?: ('ID #' . $id_real_detail);
        $raw_det_edit = trim((string)($items_detail_ids[0] ?? ''));
        $nb_cat_edit  = 0;
        if ($is_bkm_kategori) {
            $id_detail_item = 0;
        } elseif ($raw_det_edit === 'NON_BUDGET') {
            $id_detail_item = 0;
            $nb_cat_edit = (int)($items_nb_cats[0] ?? $existing['id_category_non_budget'] ?? 0);
            if ($nb_cat_edit <= 0) {
                throw new Exception("Silakan pilih Kategori Biaya Non-Budget.");
            }
        } else {
            $id_detail_item = !empty($items_detail_ids[0]) ? (int)$items_detail_ids[0] : (int)$existing['id_detail_budget'];
            if ($id_detail_item === 0) {
                $nb_cat_edit = (int)($items_nb_cats[0] ?? $existing['id_category_non_budget'] ?? 0);
            }
        }
        $nb_cat_sql  = $nb_cat_edit > 0 ? $nb_cat_edit : "NULL";
        $bkm_kat_val = $is_bkm_kategori ? ("'" . mysqli_real_escape_string($conn, $first_bkm_kat_raw) . "'") : "NULL";
        $bkk_nb_ref_edit = (!$is_bkm_kategori && $id_detail_item === 0) ? trim((string)($items_nb_ppx_refs[0] ?? '')) : '';
        $final_ppx_ref   = $no_ppx_ref !== '' ? $no_ppx_ref : $bkk_nb_ref_edit;
        $no_ppx_sql  = ($final_ppx_ref !== '') ? ("'" . mysqli_real_escape_string($conn, $final_ppx_ref) . "'") : "NULL";
        $raw_amt        = str_replace('.', '', $items_jumlah[0] ?? '0');
        $amt_val        = max(0, (float)$raw_amt);
        if ($amt_val <= 0) {
            throw new Exception("Nominal transaksi harus lebih dari 0.");
        }

        $nom_val = ($jenis_transaksi === 'BKK') ? $amt_val : 0;
        $uk_val  = ($jenis_transaksi === 'BKM') ? $amt_val : 0;

        $old_bukti = $existing['bukti_files'] ?? '';
        $merged_files = array_values(array_filter(array_merge(
            $old_bukti ? explode(',', $old_bukti) : [],
            $new_files
        )));
        $bukti_safe   = mysqli_real_escape_string($conn, implode(',', $merged_files));
        $ket_input    = trim($items_keterangan[0] ?? '');
        $catatan_safe = mysqli_real_escape_string($conn, $ket_input !== '' ? $ket_input : ($keperluan ?: $existing['catatan']));
        $tgl_safe     = mysqli_real_escape_string($conn, $tanggal_real);
        $st_safe      = mysqli_real_escape_string($conn, $status_baru);
        $dk_safe      = mysqli_real_escape_string($conn, $dibayar_kepada ?: $existing['dibayar_kepada']);
        $kp_safe      = mysqli_real_escape_string($conn, $keperluan ?: $existing['keperluan']);

        $cat_app_sql = $is_auto_approved ? "'" . mysqli_real_escape_string($conn, $catatan_auto_approval) . "'" : "NULL";
        $app_by_sql  = "NULL";
        $app_at_sql  = $is_auto_approved ? "NOW()" : "NULL";

        $sql_up = "UPDATE ppx_realisasi_detail2 SET
                    id_realisasi            = $id_realisasi,
                    id_detail_budget        = $id_detail_item,
                    id_category_non_budget  = $nb_cat_sql,
                    jenis_transaksi         = '$jenis_transaksi',
                    bkm_kategori            = $bkm_kat_val,
                    no_ppx_ref              = $no_ppx_sql,
                    tanggal_realisasi = '$tgl_safe',
                    dibayar_kepada    = '$dk_safe',
                    keperluan         = '$kp_safe',
                    nominal_realisasi = $nom_val,
                    uang_kembali      = $uk_val,
                    catatan           = '$catatan_safe',
                    bukti_files       = '$bukti_safe',
                    status            = '$st_safe',
                    catatan_approval  = $cat_app_sql,
                    approved_by       = $app_by_sql,
                    approved_at       = $app_at_sql,
                    updated_at        = NOW()
                   WHERE id_real_detail = $id_real_detail";
        if (!mysqli_query($conn, $sql_up)) {
            throw new Exception("Gagal update transaksi: " . mysqli_error($conn));
        }

        if ($is_auto_approved && $amt_val > 0) {
            if ($jenis_transaksi === 'BKM') {
                acc_post_bkm_journal($conn, $id_real_detail);
            } else {
                acc_post_bkk_journal($conn, $id_real_detail);
            }
            recalc_budget_remaining($conn, $id_budget);
        }

    } else {
        // ─────────────────────────────────────────────────────────────────────
        // B. Create Baru (Form BKK / BKM) — Format Nomor Baru per Cabang
        // ─────────────────────────────────────────────────────────────────────
        if (empty($items_detail_ids)) {
            throw new Exception("Rincian akun/item biaya harus diisi minimal 1 baris.");
        }

        // Bukti nota opsional saat create/submit; nota dapat menyusul lewat unggah Nota Susulan
        $merged_files = $new_files;
        $bukti_safe = mysqli_real_escape_string($conn, implode(',', $merged_files));
        
        // Nomor Transaksi Format Baru: BKK/JKT-21-01/2027/01/0002
        $no_transaksi = mysqli_real_escape_string($conn, generate_no_transaksi_ppx($conn, $jenis_transaksi, $id_budget, $tanggal_real));
        
        $tgl_safe   = mysqli_real_escape_string($conn, $tanggal_real);
        $st_safe    = mysqli_real_escape_string($conn, $status_baru);
        $dk_safe    = mysqli_real_escape_string($conn, $dibayar_kepada);
        $kp_safe    = mysqli_real_escape_string($conn, $keperluan);

        $cat_app_sql = $is_auto_approved ? "'" . mysqli_real_escape_string($conn, $catatan_auto_approval) . "'" : "NULL";
        $app_at_sql  = $is_auto_approved ? "NOW()" : "NULL";

        $inserted_count = 0;
        $row_count = max(count($items_detail_ids), count($items_bkm_kat), count($items_jumlah));
        for ($idx = 0; $idx < $row_count; $idx++) {
            $det_raw = trim((string)($items_detail_ids[$idx] ?? ''));
            $det_id = (int)$det_raw;
            $row_kat_raw = trim((string)($items_bkm_kat[$idx] ?? ''));
            $is_row_bkm_kat = ($jenis_transaksi === 'BKM' && in_array($row_kat_raw, $allowed_bkm_kategories, true));
            $is_row_nb_bkk  = ($jenis_transaksi === 'BKK' && $det_raw === 'NON_BUDGET');
            $nb_cat_sql     = "NULL";

            if ($is_row_bkm_kat) {
                $det_id = 0;
            } elseif ($is_row_nb_bkk) {
                $det_id = 0;
                $nb_cat_id = (int)($items_nb_cats[$idx] ?? 0);
                if ($nb_cat_id <= 0) continue;
                $nb_cat_sql = $nb_cat_id;
            } elseif ($det_id <= 0) {
                continue;
            }

            $raw_amt = str_replace('.', '', $items_jumlah[$idx] ?? '0');
            $amt_val = max(0, (float)$raw_amt);
            if ($amt_val <= 0) continue;

            $line_ket = mysqli_real_escape_string($conn, trim($items_keterangan[$idx] ?? ''));
            if (empty($line_ket) && !empty($kp_safe)) {
                $line_ket = $kp_safe;
            }

            // Jika BKK: masuk ke nominal_realisasi (pengeluaran)
            // Jika BKM: masuk ke uang_kembali (penerimaan)
            $nom_val = ($jenis_transaksi === 'BKK') ? $amt_val : 0;
            $uk_val  = ($jenis_transaksi === 'BKM') ? $amt_val : 0;
            $bkm_kat_sql = $is_row_bkm_kat ? ("'" . mysqli_real_escape_string($conn, $row_kat_raw) . "'") : "NULL";
            $row_bkk_ppx = $is_row_nb_bkk ? trim((string)($items_nb_ppx_refs[$idx] ?? '')) : '';
            $row_ppx_ref = ($is_row_bkm_kat && $row_kat_raw === 'Non Budget') ? $no_ppx_ref : $row_bkk_ppx;
            $no_ppx_sql  = ($row_ppx_ref !== '')
                ? ("'" . mysqli_real_escape_string($conn, $row_ppx_ref) . "'")
                : "NULL";

            $sql_ins = "INSERT INTO ppx_realisasi_detail2 
                        (id_realisasi, id_budget, no_realisasi, jenis_transaksi, bkm_kategori, no_ppx_ref, dibayar_kepada, keperluan,
                         id_detail_budget, id_category_non_budget, tanggal_realisasi, nominal_realisasi, uang_kembali, catatan, bukti_files,
                         status, catatan_approval, approved_by, approved_at,
                         created_by, created_at, updated_at)
                        VALUES 
                        ($id_realisasi, $id_budget, '$no_transaksi', '$jenis_transaksi', $bkm_kat_sql, $no_ppx_sql, '$dk_safe', '$kp_safe',
                         $det_id, $nb_cat_sql, '$tgl_safe', $nom_val, $uk_val, '$line_ket', '$bukti_safe',
                         '$st_safe', $cat_app_sql, NULL, $app_at_sql,
                         $user_id, NOW(), NOW())";
            if (!mysqli_query($conn, $sql_ins)) {
                throw new Exception("Gagal menyimpan rincian transaksi: " . mysqli_error($conn));
            }
            $inserted_id = mysqli_insert_id($conn);
            $inserted_count++;

            // Auto-Journaling Fase 3 jika transaksi auto-approved
            if ($is_auto_approved && $inserted_id > 0) {
                if ($jenis_transaksi === 'BKM') {
                    acc_post_bkm_journal($conn, $inserted_id);
                } else {
                    acc_post_bkk_journal($conn, $inserted_id);
                }
                recalc_budget_remaining($conn, $id_budget);
            }
        }

        if ($inserted_count === 0) {
            throw new Exception("Nominal transaksi harus lebih dari 0.");
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // C. Sinkronisasi Header Realisasi Bulanan
    // ─────────────────────────────────────────────────────────────────────────
    $q_sum = mysqli_query($conn, "SELECT 
        SUM(CASE WHEN status = 'Disetujui' AND COALESCE(delete_status, 'None') <> 'Approved' AND jenis_transaksi = 'BKK' THEN nominal_realisasi ELSE 0 END) as total_approved,
        COUNT(CASE WHEN status = 'Menunggu Approval' AND COALESCE(delete_status, 'None') <> 'Approved' THEN 1 END) as pending_cnt,
        COUNT(CASE WHEN status = 'Ditolak' AND COALESCE(delete_status, 'None') <> 'Approved' THEN 1 END) as rejected_cnt
    FROM ppx_realisasi_detail2 WHERE id_budget = $id_budget");
    $sum_data    = mysqli_fetch_assoc($q_sum);
    $tot_app     = (float)($sum_data['total_approved'] ?? 0);
    $pending_cnt = (int)($sum_data['pending_cnt'] ?? 0);
    $rej_cnt     = (int)($sum_data['rejected_cnt'] ?? 0);

    $hdr_status = 'Draft';
    if ($pending_cnt > 0) {
        $hdr_status = 'Menunggu Approval';
    } elseif ($tot_app > 0) {
        $hdr_status = 'Disetujui';
    } elseif ($rej_cnt > 0) {
        $hdr_status = 'Ditolak';
    }

    mysqli_query($conn, "UPDATE ppx_realisasi_monthly SET
                            total_nominal_realisasi = $tot_app,
                            status = '$hdr_status',
                            updated_at = NOW()
                         WHERE id_realisasi = $id_realisasi");

    // Aktifkan status anggaran jika masih 'Finance (Realisasi)' saat BKM Anggaran Kas Besar disetujui
    if ($is_bkm_kategori && $first_bkm_kat_raw === 'Anggaran Kas Besar' && $status_baru === 'Disetujui' && $budget['status'] === 'Finance (Realisasi)') {
        mysqli_query($conn, "UPDATE ppx_monthly_budget SET status = 'Active' WHERE id_budget = $id_budget AND status = 'Finance (Realisasi)'");
    }

    mysqli_commit($conn);

    if ($action === 'submit') {
        if ($is_bkm_kategori && $first_bkm_kat_raw === 'Anggaran Kas Besar') {
            $_SESSION['success'] = "BKM Anggaran Kas Besar ($no_transaksi) sebesar Rp " . number_format($total_input_nominal, 0, ',', '.') . " berhasil disimpan. Realisasi (BKK) sekarang sudah aktif dan dapat digunakan!";
        } elseif ($is_auto_approved) {
            $_SESSION['success'] = "Transaksi $jenis_transaksi ($no_transaksi) berhasil disimpan dan DISETUJUI OTOMATIS (nominal <= Rp 5.000.000 & dalam alokasi pagu anggaran).";
        } else {
            $reason_txt = !empty($threshold_reasons) ? ' (' . implode('; ', $threshold_reasons) . ')' : '';
            $_SESSION['success'] = "Transaksi $jenis_transaksi ($no_transaksi) berhasil dikirim dan MENUNGGU APPROVAL ASMEN FINANCE$reason_txt.";
        }
    } else {
        $_SESSION['success'] = "Draft transaksi $jenis_transaksi berhasil disimpan.";
    }

} catch (Exception $e) {
    mysqli_rollback($conn);
    $_SESSION['error'] = 'Error: ' . $e->getMessage();
}

header("Location: $redirect");
exit();
