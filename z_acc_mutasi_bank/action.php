<?php
require_once __DIR__ . '/../dist/config/config.php';
require_once __DIR__ . '/../dist/config/auth_helper.php';
require_once __DIR__ . '/../dist/config/acc_helper.php';
require_once __DIR__ . '/excel_parser.php';

$auth = new AuthHelper($conn);
if (!$auth->isLoggedIn()) {
    header("Location: ../login.php");
    exit();
}
$auth->requirePermission('acc_mutasi_bank', 'read');

init_acc_fase3_db($conn);

$action   = $_POST['action'] ?? $_GET['action'] ?? '';
$user_id  = (int)$_SESSION['id_user'];
$is_admin = $auth->isSuperAdmin();

// ── UPLOAD MUTASI REKENING (EXCEL / CSV) ───────────────────────────────────
if ($action === 'upload_mutasi') {
    if (!$auth->hasPermission('acc_mutasi_bank', 'create')) {
        $_SESSION['error'] = 'Anda tidak memiliki hak akses untuk mengunggah mutasi rekening.';
        header("Location: index.php");
        exit();
    }

    $id_coa        = (int)($_POST['id_coa'] ?? 0);
    $id_budget     = (int)($_POST['id_budget'] ?? 0);
    $periode_awal  = trim($_POST['periode_awal'] ?? '');
    $periode_akhir = trim($_POST['periode_akhir'] ?? '');

    if ($id_coa <= 0) {
        $_SESSION['error'] = 'Pilihan Akun Kas / Bank (COA) wajib dipilih.';
        header("Location: index.php");
        exit();
    }
    if ($periode_awal === '' || $periode_akhir === '') {
        $_SESSION['error'] = 'Rentang waktu (tanggal awal dan akhir) wajib diisi.';
        header("Location: index.php");
        exit();
    }
    if ($periode_awal > $periode_akhir) {
        $_SESSION['error'] = 'Rentang waktu tidak valid (tanggal awal melebihi tanggal akhir).';
        header("Location: index.php");
        exit();
    }

    // Ambil akun kas / bank dari Master COA (acc_coa)
    $q_coa = mysqli_query($conn, "SELECT id_coa, kode_akun, nama_akun, id_cabang_ppx FROM acc_coa WHERE id_coa = $id_coa AND status = 'Aktif' AND is_header = 0 LIMIT 1");
    if (!$q_coa || mysqli_num_rows($q_coa) === 0) {
        $_SESSION['error'] = 'Akun Kas / Bank (COA) tidak ditemukan atau tidak aktif.';
        header("Location: index.php");
        exit();
    }
    $coa_row = mysqli_fetch_assoc($q_coa);
    $id_cabang_ppx = (int)($coa_row['id_cabang_ppx'] ?? 0);
    if ($id_cabang_ppx <= 0) {
        $q_pmc = mysqli_query($conn, "SELECT id_cabang_ppx, nama_cabang FROM ppx_master_cabang WHERE status = 'Aktif'");
        if ($q_pmc) {
            while ($pmc = mysqli_fetch_assoc($q_pmc)) {
                if (stripos($coa_row['nama_akun'], $pmc['nama_cabang']) !== false) {
                    $id_cabang_ppx = (int)$pmc['id_cabang_ppx'];
                    break;
                }
            }
        }
    }
    $kode_coa_clean = strtoupper(preg_replace('/[^A-Za-z0-9\-]/', '', $coa_row['kode_akun'] ?: 'COA'));
    $kode_cab = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $coa_row['kode_akun'] ?: 'COA'));
    $nama_kas_cabang = $coa_row['kode_akun'] . ' - ' . $coa_row['nama_akun'];

    if (!isset($_FILES['mutasi_file']) || $_FILES['mutasi_file']['error'] === UPLOAD_ERR_NO_FILE) {
        $_SESSION['error'] = 'File mutasi rekening (.xlsx / .csv) wajib diunggah.';
        header("Location: index.php");
        exit();
    }
    if ($_FILES['mutasi_file']['error'] !== UPLOAD_ERR_OK) {
        $_SESSION['error'] = 'Gagal mengunggah file (kode error: ' . (int)$_FILES['mutasi_file']['error'] . ').';
        header("Location: index.php");
        exit();
    }

    $orig_name = basename($_FILES['mutasi_file']['name']);
    $ext = strtolower(pathinfo($orig_name, PATHINFO_EXTENSION));
    if (!in_array($ext, ['xlsx', 'csv', 'xls', 'pdf'], true)) {
        $_SESSION['error'] = "Format file '$orig_name' tidak didukung. Gunakan file Excel (.xls / .xlsx), CSV (.csv), atau PDF bank.";
        header("Location: index.php");
        exit();
    }
    if ($_FILES['mutasi_file']['size'] > 10 * 1024 * 1024) {
        $_SESSION['error'] = "Ukuran file '$orig_name' melebihi batas maksimal 10MB.";
        header("Location: index.php");
        exit();
    }

    $upload_dir = __DIR__ . '/../uploads/mutasi_bank/';
    if (!is_dir($upload_dir) && !@mkdir($upload_dir, 0777, true)) {
        $_SESSION['error'] = 'Folder penyimpanan file mutasi gagal dibuat.';
        header("Location: index.php");
        exit();
    }
    $stored_name = 'MUT_' . $kode_cab . '_' . date('Ymd_His') . '_' . uniqid() . '.' . $ext;
    $dest_path   = $upload_dir . $stored_name;

    if (!move_uploaded_file($_FILES['mutasi_file']['tmp_name'], $dest_path)) {
        $_SESSION['error'] = 'Gagal memindahkan file ke folder server.';
        header("Location: index.php");
        exit();
    }

    try {
        $parsed  = mutasi_parse_file($dest_path, $ext, $periode_awal, $periode_akhir);
        $meta    = $parsed['meta'];
        $details = $parsed['details'];

        if ($id_cabang_ppx <= 0) {
            $search_haystack = trim(($meta['peruntukan'] ?? '') . ' ' . ($meta['cabang_bank'] ?? '') . ' ' . ($meta['judul_mutasi'] ?? ''));
            if ($search_haystack !== '') {
                $q_pmc2 = mysqli_query($conn, "SELECT id_cabang_ppx, nama_cabang FROM ppx_master_cabang WHERE status = 'Aktif'");
                if ($q_pmc2) {
                    while ($pmc2 = mysqli_fetch_assoc($q_pmc2)) {
                        if (stripos($search_haystack, $pmc2['nama_cabang']) !== false) {
                            $id_cabang_ppx = (int)$pmc2['id_cabang_ppx'];
                            break;
                        }
                    }
                }
            }
        }

        $total_masuk  = 0.0;
        $total_keluar = 0.0;
        $saldo_akhir  = 0.0;
        foreach ($details as $dt) {
            $total_masuk  += (float)$dt['uang_masuk'];
            $total_keluar += (float)$dt['uang_keluar'];
            $saldo_akhir   = (float)$dt['saldo_bank'];
        }
        $total_rows = count($details);

        // Jika sumber anggaran bulanan belum dipilih manual, otomatis cocokkan berdasarkan cabang & periode mutasi
        if ($id_budget <= 0 && $id_cabang_ppx > 0) {
            $b_yr = (int)date('Y', strtotime($periode_awal));
            $b_mo = (int)date('n', strtotime($periode_awal));
            $qb_auto = mysqli_query($conn, "
                SELECT mb.id_budget
                FROM ppx_monthly_budget mb
                JOIN user_dfm u ON mb.created_by = u.id_user
                LEFT JOIN master_cabang mc ON u.id_cabang = mc.id_cabang
                JOIN ppx_master_cabang pmc ON (pmc.id_cabang_asset = u.id_cabang OR pmc.nama_cabang = mc.nama_cabang)
                WHERE pmc.id_cabang_ppx = $id_cabang_ppx
                  AND mb.period_year = $b_yr
                  AND mb.period_month = $b_mo
                  AND mb.status NOT IN ('Draft', 'Rejected')
                ORDER BY (mb.status = 'Active') DESC, mb.id_budget DESC
                LIMIT 1
            ");
            if ($qb_auto && $rb_auto = mysqli_fetch_assoc($qb_auto)) {
                $id_budget = (int)$rb_auto['id_budget'];
            }
        }
        $id_budget_param = $id_budget > 0 ? $id_budget : null;

        // Generate no_upload unik: MUT/1101-11-01/2026/12/0001
        $ym_y = date('Y', strtotime($periode_awal));
        $ym_m = date('m', strtotime($periode_awal));
        $prefix = "MUT/{$kode_coa_clean}/{$ym_y}/{$ym_m}/";
        $q_last = mysqli_query($conn, "SELECT no_upload FROM acc_mutasi_upload WHERE no_upload LIKE '" . mysqli_real_escape_string($conn, $prefix) . "%' ORDER BY id_upload DESC LIMIT 1");
        $seq = 1;
        if ($q_last && $rl = mysqli_fetch_assoc($q_last)) {
            $parts = explode('/', $rl['no_upload']);
            $last_seq = end($parts);
            if (is_numeric($last_seq)) $seq = (int)$last_seq + 1;
        }
        $no_upload = $prefix . str_pad($seq, 4, '0', STR_PAD_LEFT);

        mysqli_begin_transaction($conn);

        $stmt_h = mysqli_prepare($conn, "
            INSERT INTO acc_mutasi_upload
                (no_upload, id_coa, id_budget, id_cabang_ppx, nama_kas_cabang, periode_awal, periode_akhir,
                 judul_mutasi, nomor_rekening, nama_bank, cabang_bank, atas_nama, peruntukan,
                 file_name, original_file_name, total_rows, total_masuk, total_keluar, saldo_akhir, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        mysqli_stmt_bind_param(
            $stmt_h,
            'siiisssssssssssidddi',
            $no_upload,
            $id_coa,
            $id_budget_param,
            $id_cabang_ppx,
            $nama_kas_cabang,
            $periode_awal,
            $periode_akhir,
            $meta['judul_mutasi'],
            $meta['nomor_rekening'],
            $meta['nama_bank'],
            $meta['cabang_bank'],
            $meta['atas_nama'],
            $meta['peruntukan'],
            $stored_name,
            $orig_name,
            $total_rows,
            $total_masuk,
            $total_keluar,
            $saldo_akhir,
            $user_id
        );
        if (!mysqli_stmt_execute($stmt_h)) {
            throw new Exception('Gagal menyimpan header upload mutasi: ' . mysqli_error($conn));
        }
        $id_upload = mysqli_insert_id($conn);
        mysqli_stmt_close($stmt_h);

        $stmt_d = mysqli_prepare($conn, "
            INSERT INTO acc_mutasi_upload_detail
                (id_upload, no_urut, tanggal_raw, tanggal, uang_masuk, uang_keluar, saldo_bank, keterangan, bulan)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        foreach ($details as $dt) {
            $no_urut = (int)$dt['no_urut'];
            $tgl_raw = (string)$dt['tanggal_raw'];
            $tgl_sql = $dt['tanggal'];
            $u_masuk = (float)$dt['uang_masuk'];
            $u_kel   = (float)$dt['uang_keluar'];
            $saldo   = (float)$dt['saldo_bank'];
            $ket     = (string)$dt['keterangan'];
            $bln     = (string)$dt['bulan'];
            mysqli_stmt_bind_param($stmt_d, 'iissdddss', $id_upload, $no_urut, $tgl_raw, $tgl_sql, $u_masuk, $u_kel, $saldo, $ket, $bln);
            if (!mysqli_stmt_execute($stmt_d)) {
                throw new Exception('Gagal menyimpan detail mutasi: ' . mysqli_error($conn));
            }
        }
        mysqli_stmt_close($stmt_d);

        mysqli_commit($conn);
        $_SESSION['success'] = "Mutasi rekening ($no_upload) berhasil diupload: $total_rows baris transaksi berhasil dimuat.";
        header("Location: detail.php?id=" . $id_upload);
        exit();
    } catch (Exception $e) {
        if (mysqli_ping($conn)) {
            @mysqli_rollback($conn);
        }
        if (file_exists($dest_path)) {
            @unlink($dest_path);
        }
        $_SESSION['error'] = 'Gagal memproses file mutasi: ' . $e->getMessage();
        header("Location: index.php");
        exit();
    }
}

// ── DELETE UPLOAD MUTASI REKENING ──────────────────────────────────────────
if ($action === 'delete_upload') {
    if (!$is_admin && !$auth->hasPermission('acc_mutasi_bank', 'delete')) {
        $_SESSION['error'] = 'Anda tidak memiliki hak akses untuk menghapus data upload mutasi.';
        header("Location: index.php");
        exit();
    }

    $id_upload = (int)($_POST['id_upload'] ?? $_GET['id'] ?? 0);
    $q_up = mysqli_query($conn, "SELECT * FROM acc_mutasi_upload WHERE id_upload = $id_upload LIMIT 1");
    if (!$q_up || mysqli_num_rows($q_up) === 0) {
        $_SESSION['error'] = 'Data upload mutasi tidak ditemukan.';
        header("Location: index.php");
        exit();
    }
    $up = mysqli_fetch_assoc($q_up);

    // Cegah hapus upload mutasi jika sudah terhubung dengan laporan Cash Opname
    $q_used = mysqli_query($conn, "SELECT no_opname FROM acc_cash_opname WHERE id_mutasi_upload = $id_upload LIMIT 1");
    if ($q_used && $used_co = mysqli_fetch_assoc($q_used)) {
        $_SESSION['error'] = "Upload mutasi {$up['no_upload']} tidak dapat dihapus karena sudah terhubung ke Cash Opname {$used_co['no_opname']}.";
        header("Location: index.php");
        exit();
    }

    mysqli_begin_transaction($conn);
    try {
        mysqli_query($conn, "DELETE FROM acc_mutasi_upload_detail WHERE id_upload = $id_upload");
        mysqli_query($conn, "DELETE FROM acc_mutasi_upload WHERE id_upload = $id_upload");
        mysqli_commit($conn);

        if (!empty($up['file_name'])) {
            $fpath = __DIR__ . '/../uploads/mutasi_bank/' . basename($up['file_name']);
            if (file_exists($fpath)) {
                @unlink($fpath);
            }
        }
        $_SESSION['success'] = "Upload mutasi {$up['no_upload']} berhasil dihapus.";
    } catch (Exception $e) {
        mysqli_rollback($conn);
        $_SESSION['error'] = 'Gagal menghapus upload mutasi: ' . $e->getMessage();
    }

    header("Location: index.php");
    exit();
}

header("Location: index.php");
exit();
