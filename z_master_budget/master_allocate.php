<?php
/**
 * Master Budget Allocate
 * Menyalurkan dana dari Master Budget yang sudah ada ke pengajuan bulanan cabang (penuh / bertahap)
 */
require_once __DIR__ . '/../dist/config/config.php';
require_once __DIR__ . '/../dist/config/auth_helper.php';
require_once __DIR__ . '/MasterBudgetService.php';

$auth = new AuthHelper($conn);
if (!$auth->isLoggedIn()) {
    header('Location: ../login.php');
    exit();
}
$auth->requirePermission('master_budget', 'create');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: dashboard.php');
    exit();
}

$master_id  = trim($_POST['master_id'] ?? '');
$budget_ids = isset($_POST['alloc_budget_id']) && is_array($_POST['alloc_budget_id']) ? $_POST['alloc_budget_id'] : [];
$amounts    = isset($_POST['alloc_amount']) && is_array($_POST['alloc_amount']) ? $_POST['alloc_amount'] : [];
$created_by = $_SESSION['nama_user'] ?? $_SESSION['username'];

if (empty($master_id)) {
    header('Location: dashboard.php?error=' . urlencode('Pilih Master Budget sumber dana terlebih dahulu.'));
    exit();
}
if (empty($budget_ids)) {
    header('Location: dashboard.php?error=' . urlencode('Centang minimal satu anggaran bulanan cabang yang akan dialokasikan.'));
    exit();
}

$budgetService = new MasterBudgetService($conn);
$res = $budgetService->allocateToMonthlyBudgets(
    $master_id,
    $budget_ids,
    $amounts,
    intval($_SESSION['id_user']),
    $created_by,
    'Alokasi langsung dari saldo master'
);

if ($res['success']) {
    header('Location: dashboard.php?success=' . urlencode($res['message']));
} else {
    header('Location: dashboard.php?error=' . urlencode($res['message']));
}
exit();
