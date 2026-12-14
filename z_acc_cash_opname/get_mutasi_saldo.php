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
$tanggal   = trim($_GET['tanggal'] ?? date('Y-m-d'));

$res = cash_opname_resolve_mutasi_saldo($conn, $id_upload, $tanggal);
if (!$res) {
    echo json_encode(['success' => false, 'message' => 'Data mutasi tidak ditemukan.']);
    exit();
}

// Cek scoping cabang jika tidak punya akses global
if (!cash_opname_has_global_access($auth)) {
    $user_cab = cash_opname_get_user_cabang_ppx($conn, (int)$_SESSION['id_user']);
    if ($user_cab !== null) {
        $cid = (int)$user_cab['id_cabang_ppx'];
        $cname = $user_cab['nama_cabang'];
        $match = ($res['id_cabang_ppx'] === $cid)
            || ($cname !== '' && (stripos($res['nama_akun'], $cname) !== false || stripos($res['peruntukan'] ?? '', $cname) !== false));
        if (!$match) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Mutasi ini bukan milik cabang Anda.']);
            exit();
        }
    }
}

echo json_encode(['success' => true, 'data' => $res]);
