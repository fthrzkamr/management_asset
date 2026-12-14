<?php
require_once __DIR__ . '/../dist/config/config.php';
require_once __DIR__ . '/../dist/config/auth_helper.php';
require_once __DIR__ . '/../dist/config/acc_helper.php';
require_once __DIR__ . '/scope_helper.php';

header('Content-Type: application/json; charset=utf-8');

$auth = new AuthHelper($conn);
if (!$auth->isLoggedIn() || !$auth->hasPermission('acc_cash_opname', 'read')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Akses ditolak.']);
    exit();
}

init_acc_fase3_db($conn);

$id_upload = (int)($_GET['id_upload'] ?? 0);
$tanggal   = trim($_GET['tanggal'] ?? '');
if ($id_upload <= 0) {
    echo json_encode(['success' => false, 'message' => 'ID upload mutasi tidak valid.']);
    exit();
}

$q_up = mysqli_query($conn, "
    SELECT mu.*, u.nama_user AS nama_uploader, coa.kode_akun, coa.nama_akun, coa.id_cabang_ppx AS coa_id_cabang_ppx
    FROM acc_mutasi_upload mu
    LEFT JOIN user_dfm u ON mu.created_by = u.id_user
    LEFT JOIN acc_coa coa ON mu.id_coa = coa.id_coa
    WHERE mu.id_upload = $id_upload
    LIMIT 1
");
if (!$q_up || mysqli_num_rows($q_up) === 0) {
    echo json_encode(['success' => false, 'message' => 'Data mutasi tidak ditemukan.']);
    exit();
}
$up = mysqli_fetch_assoc($q_up);

// Scoping cabang jika tidak punya akses global
if (!cash_opname_has_global_access($auth)) {
    $user_cab = cash_opname_get_user_cabang_ppx($conn, (int)$_SESSION['id_user']);
    if ($user_cab !== null) {
        $cid = (int)$user_cab['id_cabang_ppx'];
        $cname = (string)$user_cab['nama_cabang'];
        $eff_cab = (int)($up['id_cabang_ppx'] ?: ($up['coa_id_cabang_ppx'] ?? 0));
        $haystack = trim(($up['nama_akun'] ?? '') . ' ' . ($up['nama_kas_cabang'] ?? '') . ' ' . ($up['peruntukan'] ?? ''));
        $match = ($eff_cab === $cid) || ($cname !== '' && stripos($haystack, $cname) !== false);
        if (!$match) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Anda tidak memiliki akses ke mutasi cabang lain.']);
            exit();
        }
    }
}

$posisi_id_detail = 0;
if ($tanggal !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
    $tgl_esc = mysqli_real_escape_string($conn, $tanggal);
    $qp = mysqli_query($conn, "
        SELECT id_detail
        FROM acc_mutasi_upload_detail
        WHERE id_upload = $id_upload AND tanggal IS NOT NULL AND tanggal <= '$tgl_esc'
        ORDER BY tanggal DESC, no_urut DESC, id_detail DESC
        LIMIT 1
    ");
    if ($qp && $rp = mysqli_fetch_assoc($qp)) {
        $posisi_id_detail = (int)$rp['id_detail'];
    }
}

$details = [];
$q_det = mysqli_query($conn, "
    SELECT id_detail, no_urut, tanggal, tanggal_raw, uang_masuk, uang_keluar, saldo_bank, keterangan, bulan
    FROM acc_mutasi_upload_detail
    WHERE id_upload = $id_upload
    ORDER BY id_detail ASC
");
if ($q_det) {
    while ($dt = mysqli_fetch_assoc($q_det)) {
        $tgl_disp = !empty($dt['tanggal']) ? date('d M y', strtotime($dt['tanggal'])) : ($dt['tanggal_raw'] ?: '-');
        $details[] = [
            'id_detail'   => (int)$dt['id_detail'],
            'no_urut'     => (int)$dt['no_urut'],
            'tanggal'     => $dt['tanggal'] ?: '',
            'tgl_disp'    => $tgl_disp,
            'uang_masuk'  => (float)$dt['uang_masuk'],
            'uang_keluar' => (float)$dt['uang_keluar'],
            'saldo_bank'  => (float)$dt['saldo_bank'],
            'keterangan'  => (string)($dt['keterangan'] ?: '-'),
            'bulan'       => (string)($dt['bulan'] ?: '-'),
        ];
    }
}

$akun_lbl = !empty($up['nama_akun']) ? ($up['kode_akun'] . ' - ' . $up['nama_akun']) : ($up['nama_kas_cabang'] ?: '-');

echo json_encode([
    'success' => true,
    'posisi_id_detail' => $posisi_id_detail,
    'header' => [
        'id_upload'     => (int)$up['id_upload'],
        'no_upload'     => (string)$up['no_upload'],
        'judul_mutasi'  => (string)($up['judul_mutasi'] ?: 'RINCIAN MUTASI REKENING'),
        'akun_lbl'      => $akun_lbl,
        'periode_awal'  => date('d M Y', strtotime($up['periode_awal'])),
        'periode_akhir' => date('d M Y', strtotime($up['periode_akhir'])),
        'nama_bank'     => (string)($up['nama_bank'] ?: '—'),
        'cabang_bank'   => (string)($up['cabang_bank'] ?: '—'),
        'nomor_rekening'=> (string)($up['nomor_rekening'] ?: '—'),
        'atas_nama'     => (string)($up['atas_nama'] ?: '—'),
        'peruntukan'    => (string)($up['peruntukan'] ?: $akun_lbl),
        'nama_uploader' => (string)($up['nama_uploader'] ?: '-'),
        'created_at'    => !empty($up['created_at']) ? date('d/m/Y H:i', strtotime($up['created_at'])) : '-',
        'total_rows'    => (int)$up['total_rows'],
        'total_masuk'   => (float)$up['total_masuk'],
        'total_keluar'  => (float)$up['total_keluar'],
        'saldo_akhir'   => (float)$up['saldo_akhir'],
    ],
    'details' => $details,
]);
