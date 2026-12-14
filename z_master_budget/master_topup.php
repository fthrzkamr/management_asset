<?php
/**
 * Master Budget Top-Up
 * Menambah dana ke master budget yang sudah ada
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
$master_id = mysqli_real_escape_string($conn, trim($_POST['master_id'] ?? ''));
$amount = floatval($_POST['amount'] ?? 0);
$note = mysqli_real_escape_string($conn, trim($_POST['note'] ?? ''));
$created_by = $_SESSION['nama_user'] ?? $_SESSION['username'];

// Validasi
if (empty($master_id)) {
    header('Location: dashboard.php?error=' . urlencode('Master ID tidak boleh kosong'));
    exit();
}

if ($amount <= 0) {
    header('Location: dashboard.php?error=' . urlencode('Jumlah top-up harus lebih besar dari 0'));
    exit();
}

// Initialize service
$budgetService = new MasterBudgetService($conn);

// Top-up master budget
$description = !empty($note) ? $note : 'Top-up dana';
$result = $budgetService->topupMasterBudget(
    $master_id,
    $amount,
    $description,
    $created_by,
    'TOPUP-' . date('YmdHis')
);

if ($result['success']) {
    $successMsg = $result['message'];

    // Jika user juga mencentang anggaran bulanan cabang untuk disalurkan saat top-up ini
    $topup_commit_ids = isset($_POST['topup_commit_budget_id']) && is_array($_POST['topup_commit_budget_id']) ? $_POST['topup_commit_budget_id'] : [];
    if (!empty($topup_commit_ids) && !empty($master_id)) {
        $allocRes = $budgetService->allocateToMonthlyBudgets(
            $master_id,
            $topup_commit_ids,
            $_POST['topup_commit_amount'] ?? [],
            intval($_SESSION['id_user']),
            $created_by,
            'Alokasi saat top-up master'
        );
        $successMsg .= $allocRes['success']
            ? ' | ' . $allocRes['message']
            : ' | Peringatan alokasi: ' . $allocRes['message'];
    }

    header('Location: dashboard.php?success=' . urlencode($successMsg));
} else {
    header('Location: dashboard.php?error=' . urlencode($result['message']));
}
exit();
