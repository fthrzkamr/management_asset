<?php
include_once(__DIR__ . '/../dist/config/config.php');
include_once(__DIR__ . '/../dist/config/auth_helper.php');
require_once __DIR__ . '/../dist/config/ApprovalHelper.php';
require_once __DIR__ . '/../dist/config/budget_approval_edit_helper.php';

$auth = new AuthHelper($conn);
$helper = new ApprovalHelper($conn);

if (!$auth->isLoggedIn()) {
    header("Location: ../login.php");
    exit();
}

$can_approve = $auth->hasPermission('approval_budget_manager', 'approve');
$can_read    = $auth->hasPermission('approval_budget_manager', 'read');
if (!$can_approve && !$can_read) {
    header("Location: ../index.php");
    exit();
}

$id_budget = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id_budget <= 0) {
    header("Location: dashboard.php");
    exit();
}

$query = "SELECT mb.*, u.nama_user as creator_name, u.id_cabang as creator_id_cabang, u.divisi as creator_id_divisi,
                 mc.nama_cabang as creator_cabang_name, a.nama_user as approver_name
          FROM ppx_monthly_budget mb
          LEFT JOIN user_dfm u ON mb.created_by = u.id_user
          LEFT JOIN master_cabang mc ON u.id_cabang = mc.id_cabang
          LEFT JOIN user_dfm a ON mb.approved_by = a.id_user
          WHERE mb.id_budget = ?
          LIMIT 1";
$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, 'i', $id_budget);
mysqli_stmt_execute($stmt);
$budget = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
mysqli_stmt_close($stmt);

if (!$budget) {
    header("Location: dashboard.php");
    exit();
}

$user_id = (int)$_SESSION['id_user'];

// Handle POST: save_items, approve, reject (hanya jika status = Manager Finance & punya izin approve)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$can_approve) {
        $_SESSION['error'] = 'Anda tidak memiliki hak akses untuk memproses approval ini.';
        header("Location: detail.php?id=" . $id_budget);
        exit();
    }
    if ($budget['status'] !== 'Manager Finance') {
        $_SESSION['error'] = 'Budget ini sudah tidak dalam status menunggu approval Manager Finance.';
        header("Location: detail.php?id=" . $id_budget);
        exit();
    }

    $action = $_POST['action'] ?? '';
    $approval_notes = trim($_POST['approval_notes'] ?? '');

    if ($action === 'save_items') {
        mysqli_begin_transaction($conn);
        try {
            $res = budget_approval_save_items($conn, $id_budget, $_POST['items'] ?? [], $user_id, 'Manager Finance');
            mysqli_commit($conn);
            $_SESSION['success'] = $res['changed']
                ? 'Perubahan rincian anggaran berhasil disimpan. Total baru: Rp ' . number_format($res['new_total'], 0, ',', '.')
                : 'Rincian anggaran disimpan (tidak ada perubahan nominal).';
        } catch (Exception $e) {
            mysqli_rollback($conn);
            $_SESSION['error'] = 'Gagal menyimpan perubahan: ' . $e->getMessage();
        }
        header("Location: detail.php?id=" . $id_budget);
        exit();
    }

    if ($action === 'approve') {
        mysqli_begin_transaction($conn);
        try {
            $latest_notes = trim((string)($budget['notes'] ?? ''));
            if (isset($_POST['items']) && is_array($_POST['items'])) {
                $saveRes = budget_approval_save_items($conn, $id_budget, $_POST['items'], $user_id, 'Manager Finance');
                $latest_notes = $saveRes['notes'];
            }
            if ($approval_notes !== '') {
                $latest_notes = ($latest_notes !== '' ? $latest_notes . "\n\n" : '') . "Approved by Manager: " . $approval_notes;
            }
            $next_status = $helper->getNextStatusFrom('Manager Finance', $budget['creator_id_cabang'], $budget['creator_id_divisi']);

            $stmt_up = mysqli_prepare($conn, "
                UPDATE ppx_monthly_budget
                SET status = ?, approved_by = ?, approved_at = NOW(), notes = ?
                WHERE id_budget = ? AND status = 'Manager Finance'
            ");
            mysqli_stmt_bind_param($stmt_up, 'sisi', $next_status, $user_id, $latest_notes, $id_budget);
            if (!mysqli_stmt_execute($stmt_up) || mysqli_stmt_affected_rows($stmt_up) === 0) {
                throw new Exception('Gagal menyetujui anggaran.');
            }
            mysqli_stmt_close($stmt_up);
            mysqli_commit($conn);

            $_SESSION['success'] = 'Budget berhasil disetujui!';
            header("Location: dashboard.php");
            exit();
        } catch (Exception $e) {
            mysqli_rollback($conn);
            $_SESSION['error'] = $e->getMessage();
            header("Location: detail.php?id=" . $id_budget);
            exit();
        }
    }

    if ($action === 'reject') {
        if ($approval_notes === '') {
            $_SESSION['error'] = 'Alasan penolakan harus diisi!';
            header("Location: detail.php?id=" . $id_budget);
            exit();
        }
        $note_revisi = trim((string)($budget['notes'] ?? ''));
        $note_revisi .= ($note_revisi !== '' ? "\n\n" : '') . "⚠ Dikembalikan untuk Revisi oleh Manager: " . $approval_notes;

        $stmt_up = mysqli_prepare($conn, "
            UPDATE ppx_monthly_budget
            SET status = 'Revisi', approved_by = ?, approved_at = NOW(), notes = ?
            WHERE id_budget = ? AND status = 'Manager Finance'
        ");
        mysqli_stmt_bind_param($stmt_up, 'isi', $user_id, $note_revisi, $id_budget);
        if (mysqli_stmt_execute($stmt_up) && mysqli_stmt_affected_rows($stmt_up) > 0) {
            $_SESSION['success'] = 'Anggaran dikembalikan ke pengaju untuk direvisi.';
            header("Location: dashboard.php");
            exit();
        }
        $_SESSION['error'] = 'Gagal memproses penolakan: ' . mysqli_error($conn);
        header("Location: detail.php?id=" . $id_budget);
        exit();
    }
}

$items_data = budget_approval_get_items($conn, $id_budget);
$categories = budget_approval_get_active_categories($conn);
$can_process_approval = ($budget['status'] === 'Manager Finance' && $can_approve);
$can_edit_items = $can_process_approval;
$stage_label = 'Manager Finance';
$reject_mode_label = 'Tolak & Kembalikan (Revisi)';

$success_message = $_SESSION['success'] ?? '';
$error_message   = $_SESSION['error'] ?? '';
unset($_SESSION['success'], $_SESSION['error']);

$month_names = ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
                'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Detail Anggaran Bulanan - Manager Finance</title>
    <link rel="icon" href="../assets/img/dua.png" type="image/png">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/plugins/bootstrap/css/bootstrap.min.css">
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/style.css">
</head>
<body>
<div class="main-wrapper">
<?php include_once('../layouts/navbar.php'); ?>

<div class="page-wrapper">
    <div class="content container-fluid">
        <!-- Page Header -->
        <div class="page-header">
            <div class="row align-items-center">
                <div class="col">
                    <h3 class="page-title">Detail Anggaran Bulanan <small class="text-muted">(Manager Finance)</small></h3>
                    <ul class="breadcrumb">
                        <li class="breadcrumb-item"><a href="dashboard.php">Approval Anggaran</a></li>
                        <li class="breadcrumb-item active">Detail</li>
                    </ul>
                </div>
                <div class="col-auto">
                    <a href="dashboard.php" class="btn btn-secondary">
                        <i class="fas fa-arrow-left mr-1"></i> Kembali
                    </a>
                </div>
            </div>
        </div>

        <?php if ($success_message): ?>
            <div class="alert alert-success alert-dismissible fade show">
                <i class="fas fa-check-circle mr-1"></i> <?= htmlspecialchars($success_message) ?>
                <button type="button" class="close" data-dismiss="alert">&times;</button>
            </div>
        <?php endif; ?>
        <?php if ($error_message): ?>
            <div class="alert alert-danger alert-dismissible fade show">
                <i class="fas fa-exclamation-triangle mr-1"></i> <?= htmlspecialchars($error_message) ?>
                <button type="button" class="close" data-dismiss="alert">&times;</button>
            </div>
        <?php endif; ?>

        <!-- Budget Info Card -->
        <div class="row">
            <div class="col-md-12">
                <div class="card mb-4">
                    <div class="card-header bg-info text-white d-flex justify-content-between align-items-center">
                        <h4 class="card-title mb-0 text-white">Informasi Budget</h4>
                        <span class="badge badge-light text-dark px-3 py-1"><?= htmlspecialchars($budget['status']) ?></span>
                    </div>
                    <div class="card-body">
                        <div class="row">
                            <div class="col-md-6">
                                <table class="table table-borderless table-sm mb-0">
                                    <tr>
                                        <th width="40%">Periode</th>
                                        <td><strong><?= $month_names[$budget['period_month']] ?> <?= $budget['period_year'] ?></strong></td>
                                    </tr>
                                    <tr>
                                        <th>Nama Budget</th>
                                        <td><?= htmlspecialchars($budget['budget_name']) ?></td>
                                    </tr>
                                    <tr>
                                        <th>Tipe / Sumber</th>
                                        <td><?= htmlspecialchars($budget['tipe_anggaran'] ?: ($budget['master_id'] ?: '-')) ?></td>
                                    </tr>
                                    <tr>
                                        <th>Dibuat Oleh</th>
                                        <td><?= htmlspecialchars($budget['creator_name'] ?: '-') ?> (<?= htmlspecialchars($budget['creator_cabang_name'] ?: '-') ?>)</td>
                                    </tr>
                                    <tr>
                                        <th>Tanggal Dibuat</th>
                                        <td><?= date('d/m/Y H:i', strtotime($budget['created_at'])) ?></td>
                                    </tr>
                                </table>
                            </div>
                            <div class="col-md-6">
                                <table class="table table-borderless table-sm mb-0">
                                    <tr>
                                        <th width="40%">Total Alokasi</th>
                                        <td><strong class="text-primary">Rp <?= number_format((float)$budget['total_allocation'], 0, ',', '.') ?></strong></td>
                                    </tr>
                                    <tr>
                                        <th>Total Sisa</th>
                                        <td><strong class="text-success">Rp <?= number_format((float)$budget['total_remaining'], 0, ',', '.') ?></strong></td>
                                    </tr>
                                    <tr>
                                        <th>Status</th>
                                        <td>
                                            <?php
                                            $badge_class = 'secondary';
                                            $status_text = $budget['status'];
                                            switch ($budget['status']) {
                                                case 'Manager Finance':
                                                    $badge_class = 'warning';
                                                    $status_text = 'Menunggu Manager Finance';
                                                    break;
                                                case 'Active':
                                                case 'Approved':
                                                    $badge_class = 'success';
                                                    $status_text = 'Disetujui';
                                                    break;
                                                case 'Rejected':
                                                case 'Closed':
                                                    $badge_class = 'danger';
                                                    $status_text = 'Ditolak / Ditutup';
                                                    break;
                                            }
                                            ?>
                                            <span class="badge badge-<?= $badge_class ?>"><?= htmlspecialchars($status_text) ?></span>
                                        </td>
                                    </tr>
                                    <?php if ($budget['approved_by']): ?>
                                        <tr>
                                            <th>Diproses Oleh</th>
                                            <td><?= htmlspecialchars($budget['approver_name'] ?: '-') ?></td>
                                        </tr>
                                        <tr>
                                            <th>Tanggal Proses</th>
                                            <td><?= date('d/m/Y H:i', strtotime($budget['approved_at'])) ?></td>
                                        </tr>
                                    <?php endif; ?>
                                    <tr>
                                        <th>Catatan</th>
                                        <td><?= nl2br(htmlspecialchars($budget['notes'] ?: '-')) ?></td>
                                    </tr>
                                    <?php if (!empty($budget['file_excel'])): ?>
                                    <tr>
                                        <th>File Excel</th>
                                        <td>
                                            <a href="../uploads/ppx_excel/<?= htmlspecialchars($budget['file_excel']) ?>" class="btn btn-sm btn-outline-success" target="_blank" download>
                                                <i class="fas fa-file-excel mr-1"></i> Download Lampiran
                                            </a>
                                        </td>
                                    </tr>
                                    <?php endif; ?>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <?php include __DIR__ . '/../dist/config/budget_approval_items_editor_partial.php'; ?>
    </div>

    <?php include_once('../layouts/footer.php'); ?>
    <?php if ($can_edit_items || $can_process_approval): ?>
    <?php include __DIR__ . '/../dist/config/budget_approval_items_editor_scripts.php'; ?>
    <?php endif; ?>
</body>
</html>
