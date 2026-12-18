<?php
require_once __DIR__ . '/../dist/config/config.php';
require_once __DIR__ . '/../dist/config/auth_helper.php';
require_once __DIR__ . '/../dist/config/acc_helper.php';
require_once __DIR__ . '/../dist/config/ppx_helper.php';
require_once __DIR__ . '/scope_helper.php';

$auth = new AuthHelper($conn);
if (!$auth->isLoggedIn()) {
    header("Location: ../login.php");
    exit();
}
$auth->requirePermission('acc_cash_opname', 'read');

init_acc_fase3_db($conn);
init_ppx_fase2_db($conn);

$action     = $_POST['action'] ?? $_GET['action'] ?? '';
$user_id    = (int)$_SESSION['id_user'];
$has_global = cash_opname_has_global_access($auth);
$user_cab   = cash_opname_get_user_cabang_ppx($conn, $user_id);

function co_parse_num($val): float {
    $s = trim((string)$val);
    if ($s === '') return 0.0;
    $s = preg_replace('/[^0-9,.\-]/', '', $s);
    if (strpos($s, ',') !== false) {
        $s = str_replace('.', '', $s);
        $s = str_replace(',', '.', $s);
    } else {
        $s = str_replace('.', '', $s);
    }
    return (float)$s;
}

// ── SAVE CASH OPNAME ───────────────────────────────────────────────────────
if ($action === 'save_opname') {
    $id_opname = (int)($_POST['id_opname'] ?? 0);
    if ($id_opname > 0) {
        if (!$auth->hasPermission('acc_cash_opname', 'update') && !$auth->hasPermission('acc_cash_opname', 'create')) {
            $auth->requirePermission('acc_cash_opname', 'update');
        }
    } else {
        $auth->requirePermission('acc_cash_opname', 'create');
    }

    $id_cabang_ppx      = (int)($_POST['id_cabang_ppx'] ?? 0);
    $id_coa_kas         = (int)($_POST['id_coa_kas'] ?? 0);
    $id_mutasi_upload   = (int)($_POST['id_mutasi_upload'] ?? 0);
    $id_budget          = (int)($_POST['id_budget'] ?? 0);
    $tanggal_opname     = trim($_POST['tanggal_opname'] ?? date('Y-m-d'));
    $periode_minggu     = trim($_POST['periode_minggu'] ?? '');
    $petugas_opname     = trim($_POST['petugas_opname'] ?? '');
    $saksi_opname       = trim($_POST['saksi_opname'] ?? '');
    $keterangan_selisih = trim($_POST['keterangan_selisih'] ?? '');

    // Hanya user yang punya izin approve yang boleh langsung mensahkan (Disetujui) saat simpan
    $want_submit = (($_POST['submit_action'] ?? 'draft') === 'submit');
    $sub_status  = ($want_submit && $auth->hasPermission('acc_cash_opname', 'approve')) ? 'Disetujui' : 'Draft';

    // Validasi scope cabang jika user bukan global
    if (!$has_global && $user_cab !== null) {
        if ($id_cabang_ppx !== (int)$user_cab['id_cabang_ppx']) {
            $_SESSION['error'] = 'Anda hanya dapat mengajukan Cash Opname untuk cabang Anda sendiri (' . $user_cab['nama_cabang'] . ').';
            header("Location: create.php");
            exit();
        }
    }

    $saldo_buku = co_parse_num($_POST['saldo_buku'] ?? '0');

    // Jika memilih referensi upload mutasi, sinkronkan saldo buku & COA langsung dari DB server
    if ($id_mutasi_upload > 0) {
        $mut_info = cash_opname_resolve_mutasi_saldo($conn, $id_mutasi_upload, $tanggal_opname);
        if (!$mut_info) {
            $_SESSION['error'] = 'Referensi upload mutasi tidak ditemukan.';
            header("Location: create.php");
            exit();
        }
        if (!$has_global && $user_cab !== null) {
            $cid = (int)$user_cab['id_cabang_ppx'];
            $cname = $user_cab['nama_cabang'];
            $match = ($mut_info['id_cabang_ppx'] === $cid)
                || ($cname !== '' && (stripos($mut_info['nama_akun'], $cname) !== false || stripos($mut_info['peruntukan'] ?? '', $cname) !== false));
            if (!$match) {
                $_SESSION['error'] = 'Upload mutasi tersebut bukan milik cabang Anda.';
                header("Location: create.php");
                exit();
            }
        }
        $saldo_buku = round((float)$mut_info['saldo'], 2);
        if ($id_coa_kas <= 0 && !empty($mut_info['id_coa'])) {
            $id_coa_kas = (int)$mut_info['id_coa'];
        }
        if ($id_budget <= 0 && !empty($mut_info['id_budget'])) {
            $id_budget = (int)$mut_info['id_budget'];
        }

        // Cegah 1 file mutasi dipakai oleh lebih dari 1 Cash Opname agar data tidak saling menimpa
        $existing_op = cash_opname_find_existing_for_upload($conn, $id_mutasi_upload, $id_opname);
        if ($existing_op !== null) {
            $_SESSION['error'] = 'Mutasi ' . htmlspecialchars($mut_info['no_upload']) . ' sudah pernah di-Cash Opname (' . htmlspecialchars($existing_op['no_opname']) . '). Pilih file mutasi lain yang belum di-opname.';
            header("Location: create.php");
            exit();
        }
    }

    $pecahan = [
        'kertas_100k' => (int)($_POST['k_100k'] ?? 0),
        'kertas_50k'  => (int)($_POST['k_50k'] ?? 0),
        'kertas_20k'  => (int)($_POST['k_20k'] ?? 0),
        'kertas_10k'  => (int)($_POST['k_10k'] ?? 0),
        'kertas_5k'   => (int)($_POST['k_5k'] ?? 0),
        'kertas_2k'   => (int)($_POST['k_2k'] ?? 0),
        'kertas_1k'   => (int)($_POST['k_1k'] ?? 0),
        'koin_1000'   => (int)($_POST['c_1000'] ?? 0),
        'koin_500'    => (int)($_POST['c_500'] ?? 0),
        'koin_200'    => (int)($_POST['c_200'] ?? 0),
        'koin_100'    => (int)($_POST['c_100'] ?? 0),
    ];

    // Akun Bank (1102*) memakai saldo riil rekening koran, selain itu memakai pecahan fisik brankas
    $is_bank_account = false;
    if ($id_coa_kas > 0) {
        $q_coa_chk = mysqli_query($conn, "SELECT kode_akun FROM acc_coa WHERE id_coa = $id_coa_kas LIMIT 1");
        if ($q_coa_chk && $rcoa = mysqli_fetch_assoc($q_coa_chk)) {
            $is_bank_account = (strpos($rcoa['kode_akun'], '1102') === 0);
        }
    }

    if ($is_bank_account) {
        $saldo_fisik = co_parse_num($_POST['saldo_fisik_bank'] ?? '0');
    } else {
        $saldo_fisik = ($pecahan['kertas_100k'] * 100000)
                     + ($pecahan['kertas_50k']  * 50000)
                     + ($pecahan['kertas_20k']  * 20000)
                     + ($pecahan['kertas_10k']  * 10000)
                     + ($pecahan['kertas_5k']   * 5000)
                     + ($pecahan['kertas_2k']   * 2000)
                     + ($pecahan['kertas_1k']   * 1000)
                     + ($pecahan['koin_1000']   * 1000)
                     + ($pecahan['koin_500']    * 500)
                     + ($pecahan['koin_200']    * 200)
                     + ($pecahan['koin_100']    * 100);
    }

    $selisih = $saldo_fisik - $saldo_buku;
    $pecahan_json = json_encode($pecahan);

    $q_cab = mysqli_query($conn, "SELECT kode_cabang FROM ppx_master_cabang WHERE id_cabang_ppx = $id_cabang_ppx LIMIT 1");
    $kode_cab = 'JKT';
    if ($q_cab && $rc = mysqli_fetch_assoc($q_cab)) {
        $kode_cab = $rc['kode_cabang'];
    }

    $uploaded_foto = null;
    if (!empty($_FILES['bukti_foto']['name'])) {
        $upload_dir = __DIR__ . '/../uploads/cash_opname/';
        if (!is_dir($upload_dir)) mkdir($upload_dir, 0777, true);

        $ext = strtolower(pathinfo($_FILES['bukti_foto']['name'], PATHINFO_EXTENSION));
        if (in_array($ext, ['jpg', 'jpeg', 'png', 'pdf'], true)) {
            $filename = 'CO_' . date('Ymd_His') . '_' . uniqid() . '.' . $ext;
            if (move_uploaded_file($_FILES['bukti_foto']['tmp_name'], $upload_dir . $filename)) {
                $uploaded_foto = $filename;
            }
        }
    }

    $ket_esc     = mysqli_real_escape_string($conn, $keterangan_selisih);
    $petugas_esc = mysqli_real_escape_string($conn, $petugas_opname);
    $saksi_esc   = mysqli_real_escape_string($conn, $saksi_opname);
    $periode_esc = mysqli_real_escape_string($conn, $periode_minggu);
    $tgl_esc     = mysqli_real_escape_string($conn, $tanggal_opname);
    $coa_sql     = $id_coa_kas > 0 ? $id_coa_kas : "NULL";
    $mut_sql     = $id_mutasi_upload > 0 ? $id_mutasi_upload : "NULL";
    $budget_sql  = $id_budget > 0 ? $id_budget : "NULL";

    if ($id_opname > 0) {
        $foto_clause = $uploaded_foto ? ", bukti_foto = '" . mysqli_real_escape_string($conn, $uploaded_foto) . "'" : "";
        $sql = "UPDATE acc_cash_opname SET
                    id_cabang_ppx = $id_cabang_ppx,
                    id_coa_kas = $coa_sql,
                    id_mutasi_upload = $mut_sql,
                    id_budget = $budget_sql,
                    tanggal_opname = '$tgl_esc',
                    periode_minggu = '$periode_esc',
                    saldo_buku = $saldo_buku,
                    saldo_fisik = $saldo_fisik,
                    selisih = $selisih,
                    keterangan_selisih = '$ket_esc',
                    rincian_pecahan_json = '" . mysqli_real_escape_string($conn, $pecahan_json) . "',
                    petugas_opname = '$petugas_esc',
                    saksi_opname = '$saksi_esc',
                    status = '$sub_status'
                    $foto_clause
                WHERE id_opname = $id_opname";
        if (mysqli_query($conn, $sql)) {
            $_SESSION['success'] = "Cash Opname berhasil diperbarui.";
            $saved_id = $id_opname;
        } else {
            $_SESSION['error'] = "Gagal memperbarui Cash Opname: " . mysqli_error($conn);
            header("Location: index.php");
            exit();
        }
    } else {
        $no_opname = acc_generate_no_opname($conn, $kode_cab);
        $foto_sql = $uploaded_foto ? "'" . mysqli_real_escape_string($conn, $uploaded_foto) . "'" : "NULL";
        $app_by_sql = ($sub_status === 'Disetujui') ? $user_id : "NULL";
        $app_at_sql = ($sub_status === 'Disetujui') ? "NOW()" : "NULL";

        $sql = "INSERT INTO acc_cash_opname 
            (no_opname, id_cabang_ppx, id_coa_kas, id_mutasi_upload, id_budget, tanggal_opname, periode_minggu, saldo_buku, saldo_fisik, selisih, keterangan_selisih, rincian_pecahan_json, petugas_opname, saksi_opname, bukti_foto, status, approved_by, approved_at, created_by)
            VALUES ('$no_opname', $id_cabang_ppx, $coa_sql, $mut_sql, $budget_sql, '$tgl_esc', '$periode_esc', $saldo_buku, $saldo_fisik, $selisih, '$ket_esc', '" . mysqli_real_escape_string($conn, $pecahan_json) . "', '$petugas_esc', '$saksi_esc', $foto_sql, '$sub_status', $app_by_sql, $app_at_sql, $user_id)";
        
        if (mysqli_query($conn, $sql)) {
            $saved_id = mysqli_insert_id($conn);
            $_SESSION['success'] = "Cash Opname ($no_opname) berhasil dibuat.";
        } else {
            $_SESSION['error'] = "Gagal menyimpan Cash Opname: " . mysqli_error($conn);
            header("Location: index.php");
            exit();
        }
    }

    if ($sub_status === 'Disetujui' && abs($selisih) >= 0.01) {
        acc_post_opname_adjustment_journal($conn, $saved_id);
    }

    header("Location: detail.php?id=" . $saved_id);
    exit();
}

// ── APPROVE CASH OPNAME ────────────────────────────────────────────────────
if ($action === 'approve_opname') {
    $auth->requirePermission('acc_cash_opname', 'approve');
    $id_opname = (int)($_POST['id_opname'] ?? $_GET['id'] ?? 0);
    $q = mysqli_query($conn, "SELECT * FROM acc_cash_opname WHERE id_opname = $id_opname LIMIT 1");
    if ($q && $r = mysqli_fetch_assoc($q)) {
        mysqli_query($conn, "UPDATE acc_cash_opname SET 
            status = 'Disetujui', 
            approved_by = $user_id, 
            approved_at = NOW() 
            WHERE id_opname = $id_opname");
        
        if (abs((float)$r['selisih']) >= 0.01 && empty($r['id_jurnal_penyesuaian'])) {
            acc_post_opname_adjustment_journal($conn, $id_opname);
        }

        $_SESSION['success'] = "Berita Acara Cash Opname {$r['no_opname']} telah disetujui.";
    }
    header("Location: detail.php?id=" . $id_opname);
    exit();
}

// ── DELETE CASH OPNAME ─────────────────────────────────────────────────────
if ($action === 'delete_opname') {
    if (!$auth->isSuperAdmin() && !$auth->hasPermission('acc_cash_opname', 'delete')) {
        $_SESSION['error'] = 'Anda tidak memiliki hak akses untuk menghapus Cash Opname.';
        header("Location: index.php");
        exit();
    }
    $id_opname = (int)($_POST['id_opname'] ?? $_GET['id'] ?? 0);
    $q = mysqli_query($conn, "SELECT * FROM acc_cash_opname WHERE id_opname = $id_opname LIMIT 1");
    if ($q && $r = mysqli_fetch_assoc($q)) {
        if (!empty($r['id_jurnal_penyesuaian'])) {
            mysqli_query($conn, "DELETE FROM acc_jurnal_detail WHERE id_jurnal = " . (int)$r['id_jurnal_penyesuaian']);
            mysqli_query($conn, "DELETE FROM acc_jurnal_header WHERE id_jurnal = " . (int)$r['id_jurnal_penyesuaian']);
        }
        mysqli_query($conn, "DELETE FROM acc_cash_opname WHERE id_opname = $id_opname");
        $_SESSION['success'] = "Cash Opname {$r['no_opname']} berhasil dihapus.";
    }
    header("Location: index.php");
    exit();
}

header("Location: index.php");
exit();
