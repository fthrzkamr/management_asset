<?php
/**
 * Master Budget Dashboard
 * Halaman utama untuk mengelola master budget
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

// Cek permission: hanya yang punya permission master_budget:read
$auth->requirePermission('master_budget', 'read');

// Initialize service
$budgetService = new MasterBudgetService($conn);

// Get all master budgets
$masterBudgets = $budgetService->getAllMasterBudgets();

$bulan_names_mb = [
    1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
    5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
    9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'
];

function formatMasterPeriodLabel(array $budget, array $bulanNames): string {
    $m = (int)($budget['periode_bulan'] ?? 0);
    $y = (int)($budget['periode_tahun'] ?? 0);
    return ($m >= 1 && $m <= 12 && $y > 0) ? ($bulanNames[$m] . ' ' . $y) : '';
}

function formatMasterOptionLabel(array $budget, array $bulanNames, string $balancePrefix = 'Saldo Tersedia'): string {
    $label  = $budget['master_id'];
    $period = formatMasterPeriodLabel($budget, $bulanNames);
    if ($period !== '') {
        $label .= ' · ' . $period;
    }
    if (!empty($budget['kategori'])) {
        $label .= ' [' . $budget['kategori'] . ']';
    }
    $label .= ' — ' . $balancePrefix . ': Rp ' . number_format((float)$budget['balance'], 0, ',', '.');
    return $label;
}

// Get last month's remaining budget
$last_budget_query = "SELECT 
    mb.master_id,
    mb.balance,
    mb.description,
    mb.created_at
FROM master_budget mb
ORDER BY mb.created_at DESC
LIMIT 1";

$last_budget_result = mysqli_query($conn, $last_budget_query);
$last_budget = mysqli_fetch_assoc($last_budget_result);
$last_remaining = $last_budget ? floatval($last_budget['balance']) : 0;

// Handle success/error messages
$success_message = isset($_GET['success']) ? $_GET['success'] : '';
$error_message = isset($_GET['error']) ? $_GET['error'] : '';
?>

<!DOCTYPE html>
<html lang="id">
<?php include_once('../layouts/navbar.php'); ?>

<div class="page-wrapper">
    <div class="content container-fluid">
    

        <!-- Page Header -->
        <div class="page-header">
            <div class="row align-items-center">
                <div class="col">
                    <h3 class="page-title">Master Anggaran</h3>
                    <ul class="breadcrumb">
                        <li class="breadcrumb-item"><a href="../index.php">Dashboard</a></li>
                        <li class="breadcrumb-item active">Master Anggaran</li>
                    </ul>
                </div>
                <div class="col-auto float-right ml-auto">
                    <div class="d-flex flex-wrap align-items-center" style="gap: 8px;">
                        <?php if ($auth->hasPermission('master_budget', 'create')): ?>
                        <button class="btn btn-primary" data-toggle="modal" data-target="#addMasterModal">
                            <i class="fas fa-plus"></i> <span class="d-none d-md-inline">Tambah Master Budget</span>
                        </button>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
        
        <!-- Alert Messages -->
        <?php if ($success_message): ?>
        <div class="alert alert-success alert-dismissible fade show">
            <button type="button" class="close" data-dismiss="alert">&times;</button>
            <i class="fas fa-check-circle"></i> <?= htmlspecialchars($success_message) ?>
        </div>
        <?php endif; ?>
        
        <?php if ($error_message): ?>
        <div class="alert alert-danger alert-dismissible fade show">
            <button type="button" class="close" data-dismiss="alert">&times;</button>
            <i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($error_message) ?>
        </div>
        <?php endif; ?>

        <!-- Summary Statistics -->
        <div class="row">
            <?php
            $total_in = 0;
            $total_out = 0;
            $total_balance = 0;
            foreach ($masterBudgets as $budget) {
                $total_in += $budget['amount_in'];
                $total_out += $budget['amount_out'];
                $total_balance += $budget['balance'];
            }
            $usage_percentage = $total_in > 0 ? ($total_out / $total_in * 100) : 0;
            ?>
            
            <div class="col-xl-3 col-sm-6 col-12">
                <div class="card">
                    <div class="card-body">
                        <div class="dash-widget-header">
                            <span class="dash-widget-icon text-primary border-primary">
                                <i class="fas fa-arrow-down"></i>
                            </span>
                            <div class="dash-count">
                                <h3>Rp <?= number_format($total_in, 0, ',', '.') ?></h3>
                            </div>
                        </div>
                        <div class="dash-widget-info">
                            <h6 class="text-muted">Total Pemasukan</h6>
                            <div class="progress progress-sm">
                                <div class="progress-bar bg-primary" style="width: 100%"></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            
            <div class="col-xl-3 col-sm-6 col-12">
                <div class="card">
                    <div class="card-body">
                        <div class="dash-widget-header">
                            <span class="dash-widget-icon text-danger border-danger">
                                <i class="fas fa-arrow-up"></i>
                            </span>
                            <div class="dash-count">
                                <h3>Rp <?= number_format($total_out, 0, ',', '.') ?></h3>
                            </div>
                        </div>
                        <div class="dash-widget-info">
                            <h6 class="text-muted">Total Pengeluaran</h6>
                            <div class="progress progress-sm">
                                <div class="progress-bar bg-danger" style="width: <?= $usage_percentage ?>%"></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            
            <div class="col-xl-3 col-sm-6 col-12">
                <div class="card">
                    <div class="card-body">
                        <div class="dash-widget-header">
                            <span class="dash-widget-icon text-success border-success">
                                <i class="fas fa-wallet"></i>
                            </span>
                            <div class="dash-count">
                                <h3>Rp <?= number_format($total_balance, 0, ',', '.') ?></h3>
                            </div>
                        </div>
                        <div class="dash-widget-info">
                            <h6 class="text-muted">Saldo Tersedia</h6>
                            <div class="progress progress-sm">
                                <div class="progress-bar bg-success" style="width: <?= 100 - $usage_percentage ?>%"></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            
            <div class="col-xl-3 col-sm-6 col-12">
                <div class="card">
                    <div class="card-body">
                        <div class="dash-widget-header">
                            <span class="dash-widget-icon text-info border-info">
                                <i class="fas fa-chart-pie"></i>
                            </span>
                            <div class="dash-count">
                                <h3><?= number_format($usage_percentage, 2) ?>%</h3>
                            </div>
                        </div>
                        <div class="dash-widget-info">
                            <h6 class="text-muted">Persentase Terpakai</h6>
                            <div class="progress progress-sm">
                                <div class="progress-bar bg-info" style="width: <?= $usage_percentage ?>%"></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        
        <!-- Master Budget Table -->
        <div class="row">
            <div class="col-sm-12">
                <div class="card">
                    <div class="card-header">
                        <h4 class="card-title">Daftar Master Budget</h4>
                    </div>
                    <div class="card-body">
                <div class="table-responsive">
                    <table id="masterBudgetTable" class="table table-bordered table-hover table-sm">
                        <thead class="thead-light">
                            <tr>
                                <th style="width: 40px;">No</th>
                                <th style="min-width: 150px;">Master ID</th>
                                <th style="min-width: 100px;">Tanggal</th>
                                <th style="min-width: 120px;">Kategori</th>
                                <th style="min-width: 130px;" class="text-right">Pemasukan</th>
                                <th style="min-width: 130px;" class="text-right">Pengeluaran</th>
                                <th style="min-width: 130px;" class="text-right">Saldo</th>
                                <th style="min-width: 100px;" class="text-center">% Terpakai</th>
                                <th style="min-width: 200px;">Deskripsi</th>
                                <th style="min-width: 130px;" class="text-center">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php $no = 1; foreach ($masterBudgets as $budget): ?>
                            <tr>
                                <td><?= $no++ ?></td>
                                <td>
                                    <strong><?= htmlspecialchars($budget['master_id']) ?></strong>
                                    <?php $mb_period_lbl = formatMasterPeriodLabel($budget, $bulan_names_mb); if ($mb_period_lbl !== ''): ?>
                                        <div class="small text-primary font-weight-bold"><i class="far fa-calendar-alt mr-1"></i><?= htmlspecialchars($mb_period_lbl) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><?= date('d/m/Y', strtotime($budget['tanggal'])) ?></td>
                                <td>
                                    <?php
                                    $kat = $budget['kategori'] ?? null;
                                    $kat_colors = [
                                        'Kas Kecil'        => 'badge-secondary',
                                        'Kas Besar'        => 'badge-primary',
                                        'Kas Besar BCA'=> 'badge-info',
                                    ];
                                    $kat_class = $kat_colors[$kat] ?? 'badge-light text-dark border';
                                    ?>
                                    <span class="badge <?= $kat_class ?>" style="font-size:0.8rem;">
                                        <?= htmlspecialchars($kat ?: '—') ?>
                                    </span>
                                </td>
                                <td class="text-right">Rp <?= number_format($budget['amount_in'], 0, ',', '.') ?></td>
                                <td class="text-right">Rp <?= number_format($budget['amount_out'], 0, ',', '.') ?></td>
                                <td class="text-right">
                                    <?php
                                    $balance_class = 'balance-positive';
                                    $percentage = $budget['usage_percentage'] ?? 0;
                                    if ($percentage > 80) $balance_class = 'balance-danger';
                                    elseif ($percentage > 60) $balance_class = 'balance-warning';
                                    ?>
                                    <span class="<?= $balance_class ?>">
                                        Rp <?= number_format($budget['balance'], 0, ',', '.') ?>
                                    </span>
                                </td>
                                <td class="text-center">
                                    <?php
                                    $bar_class = 'bg-success';
                                    if ($percentage > 80) $bar_class = 'bg-danger';
                                    elseif ($percentage > 60) $bar_class = 'bg-warning';
                                    ?>
                                    <div class="progress" style="height: 20px;">
                                        <div class="progress-bar <?= $bar_class ?>" role="progressbar" 
                                             style="width: <?= $percentage ?>%">
                                            <?= number_format($percentage, 1) ?>%
                                        </div>
                                    </div>
                                </td>
                                <td><?= htmlspecialchars($budget['description']) ?></td>
                                <td class="text-center">
                                    <div class="d-inline-flex align-items-center justify-content-center" style="gap: 5px;">
                                        <a href="detail.php?id=<?= urlencode($budget['master_id']) ?>" 
                                           class="btn btn-sm btn-info" title="Detail">
                                            <i class="fas fa-eye"></i>
                                        </a>
                                        <?php if ($auth->hasPermission('master_budget', 'delete')): ?>
                                            <?php if ($budget['amount_out'] > 0): ?>
                                                <button class="btn btn-sm btn-secondary" disabled title="Tidak dapat dihapus, dana sudah digunakan">
                                                    <i class="fas fa-trash"></i>
                                                </button>
                                            <?php else: ?>
                                                <button type="button" class="btn btn-sm btn-danger btn-delete-master" 
                                                        data-master-id="<?= htmlspecialchars($budget['master_id']) ?>" 
                                                        data-description="<?= htmlspecialchars($budget['description']) ?>"
                                                        title="Hapus">
                                                    <i class="fas fa-trash"></i>
                                                </button>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                </div>
            </div>
        </div>
        
    </div>
    <?php include '../layouts/footer.php'; ?>
</div>

    
    <!-- Modal: Add Master Budget -->
    <div class="modal fade" id="addMasterModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
            <div class="modal-content">
                <form action="master_insert.php" method="POST">
                    <div class="modal-header bg-info text-white">
                        <h5 class="modal-title"><i class="fas fa-plus"></i> Input Master Budget</h5>
                        <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
                    </div>
                    <div class="modal-body" style="overflow-x: hidden;">
                        <input type="hidden" name="isi_nominal" value="1">
                        <input type="hidden" name="copied_budget_ids" id="copied_budget_ids" value="">
                        <!-- Row 1: Periode Bulan, Tahun, Tanggal -->
                        <div class="form-row mb-2">
                            <div class="col-md-5 mb-2">
                                <label class="font-weight-bold small mb-1">Periode Bulan <span class="text-danger">*</span></label>
                                <select name="periode_bulan" id="mb_periode_bulan" class="form-control form-control-sm font-weight-bold" onchange="onMasterPeriodChange()">
                                    <?php
                                    $cur_m = (int)date('n');
                                    foreach ($bulan_names_mb as $b_num => $b_str): ?>
                                        <option value="<?= $b_num ?>" <?= $b_num === $cur_m ? 'selected' : '' ?>><?= $b_str ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-3 mb-2">
                                <label class="font-weight-bold small mb-1">Tahun <span class="text-danger">*</span></label>
                                <input type="number" name="periode_tahun" id="mb_periode_tahun" class="form-control form-control-sm font-weight-bold" value="<?= (int)date('Y') ?>" required onchange="onMasterPeriodChange()">
                            </div>
                            <div class="col-md-4 mb-2">
                                <label class="font-weight-bold small mb-1">Tanggal Master <span class="text-danger">*</span></label>
                                <input type="date" name="tanggal" class="form-control form-control-sm" required value="<?= date('Y-m-d') ?>">
                            </div>
                        </div>

                        <!-- Panel Copy Total Pengajuan Bulanan Cabang -->
                        <div class="card border-primary mb-3" id="copySubmissionsCard">
                            <div class="card-header bg-primary text-white py-2 d-flex justify-content-between align-items-center flex-wrap" style="gap:6px;">
                                <strong class="small font-weight-bold mb-0">
                                    <i class="fas fa-copy mr-1"></i> Pengajuan Bulanan Cabang (Approved Asmen / Manager)
                                </strong>
                                <span class="badge badge-light text-dark" id="sub_count_badge">Memuat...</span>
                            </div>
                            <div class="card-body p-2">
                                <div id="sub_preview_list" class="small text-muted mb-2" style="max-height: 170px; overflow-y: auto;">
                                    Memuat pengajuan bulanan untuk periode ini...
                                </div>
                                <div id="sub_pending_note" class="small text-warning font-weight-bold mb-2" style="display:none;"></div>
                                <div class="d-flex justify-content-between align-items-center flex-wrap pt-2 border-top" style="gap:8px;">
                                    <div>
                                        <span class="small text-muted">Total Siap Copy:</span>
                                        <strong class="text-primary ml-1" id="sub_copy_total_lbl">Rp 0</strong>
                                    </div>
                                    <button type="button" class="btn btn-sm btn-primary font-weight-bold" id="btnCopyPeriodTotal" onclick="copyPeriodTotalToMaster()" disabled>
                                        <i class="fas fa-copy mr-1"></i> Copy Total Pengajuan
                                    </button>
                                </div>
                            </div>
                        </div>

                        <!-- Row 2: Dana Pusat & Kategori Anggaran -->
                        <div class="form-row mb-2">
                            <div class="col-md-6 mb-2" id="group_dana_awal">
                                <label class="font-weight-bold small mb-1">Total Anggaran Master <span class="text-danger">*</span></label>
                                <div class="input-group input-group-sm">
                                    <div class="input-group-prepend">
                                        <span class="input-group-text font-weight-bold">Rp</span>
                                    </div>
                                    <input type="text" id="amount_display" class="form-control form-control-sm font-weight-bold" placeholder="0" autocomplete="off">
                                    <input type="hidden" name="amount" id="amount_value" value="0">
                                </div>
                                <small class="text-muted" id="amount_copy_hint" style="font-size:11px;">Klik <strong>Copy Total Pengajuan</strong> agar clop dengan total anggaran bulan terpilih.</small>
                            </div>
                            <div class="col-md-6 mb-2">
                                <label class="font-weight-bold small mb-1">Kategori Anggaran <span class="text-danger">*</span></label>
                                <select name="kategori" id="mb_kategori_select" class="form-control form-control-sm font-weight-bold" required onchange="autoFillMasterDesc()">
                                    <option value="">— Pilih Kategori —</option>
                                    <option value="Kas Kecil">Kas Kecil</option>
                                    <option value="Kas Besar">Kas Besar</option>
                                    <option value="Kas Besar BCA">Kas Besar BCA</option>
                                </select>
                                <small class="text-muted" style="font-size:11px;">Jenis anggaran yang dibuat</small>
                            </div>
                        </div>
                        
                        <!-- Row 3: Sisa Bulan Lalu (opsional) -->
                        <div class="form-group mb-2 p-2 border rounded">
                            <div class="d-flex justify-content-between align-items-center flex-wrap">
                                <span class="small font-weight-bold text-secondary">Pindahkan Sisa Tutup Buku Periode Lalu (Opsional)</span>
                                <div class="custom-control custom-switch">
                                    <input type="checkbox" class="custom-control-input" id="has_carryover" name="has_carryover" value="1" onchange="toggleCarryover()">
                                    <label class="custom-control-label small" for="has_carryover">Gunakan Sisa</label>
                                </div>
                            </div>
                            <div class="input-group input-group-sm mt-1" id="carryover_field" style="display: none;">
                                <div class="input-group-prepend">
                                    <span class="input-group-text font-weight-bold">Rp</span>
                                </div>
                                <input type="text" id="carryover_display" class="form-control form-control-sm" placeholder="0" autocomplete="off">
                                <input type="hidden" name="carryover_amount" id="carryover_value" value="0">
                            </div>
                            <small id="carryover_hint" class="text-muted d-block mt-1" style="font-size:11px;">
                                <?php if ($last_remaining > 0): ?>
                                    Tersedia saldo Rp <?= number_format($last_remaining, 0, ',', '.') ?> di Master sebelumnya (aktifkan hanya jika memindahkan sisa tutup buku bulan lalu).
                                <?php else: ?>
                                    Tidak ada sisa saldo dari periode sebelumnya.
                                <?php endif; ?>
                            </small>
                        </div>

                        <div id="total_info" class="alert alert-info py-2 px-3 mb-2 small" style="display: none;">
                            <strong>Total Anggaran Master:</strong> <span id="total_amount" class="font-weight-bold text-primary">Rp 0</span>
                            <span class="ml-2 text-muted">(Dana Baru: <span id="info_new">Rp 0</span> + Carry-Over: <span id="info_carryover">Rp 0</span>)</span>
                        </div>

                        <!-- Row 4: Deskripsi -->
                        <div class="form-group mb-0">
                            <label class="font-weight-bold small mb-1">Deskripsi Master Budget <span class="text-danger">*</span></label>
                            <textarea name="description" id="mb_description" class="form-control form-control-sm" rows="2" required placeholder="Contoh: Master Kas Besar Periode Desember 2026"></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-save"></i> Simpan
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Modal: Konfirmasi Hapus -->
    <div class="modal fade" id="deleteModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header bg-danger text-white">
                    <h5 class="modal-title"><i class="fas fa-exclamation-triangle"></i> Konfirmasi Hapus</h5>
                    <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
                </div>
                <div class="modal-body">
                    <div class="alert alert-warning">
                        <i class="fas fa-exclamation-circle"></i> <strong>Perhatian!</strong> Tindakan ini tidak dapat dibatalkan.
                    </div>
                    <p><strong>Apakah Anda yakin ingin menghapus Master Budget ini?</strong></p>
                    <table class="table table-sm table-bordered">
                        <tr>
                            <td width="30%"><strong>Master ID</strong></td>
                            <td><span id="delete_master_id"></span></td>
                        </tr>
                        <tr>
                            <td><strong>Deskripsi</strong></td>
                            <td><span id="delete_description"></span></td>
                        </tr>
                    </table>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">
                        <i class="fas fa-times"></i> Batal
                    </button>
                    <button type="button" class="btn btn-danger" id="confirmDeleteBtn" onclick="confirmDelete()">
                        <i class="fas fa-trash"></i> Ya, Hapus
                    </button>
                </div>
            </div>
        </div>
    </div>
    
    <!-- Modal: Error Validasi -->
    <div class="modal fade" id="errorModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header bg-danger text-white">
                    <h5 class="modal-title"><i class="fas fa-times-circle"></i> Validasi Gagal</h5>
                    <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
                </div>
                <div class="modal-body">
                    <div id="error_content"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">
                        <i class="fas fa-times"></i> Tutup
                    </button>
                </div>
            </div>
        </div>
    </div>
    
<link rel="stylesheet" href="https://cdn.datatables.net/responsive/2.3.0/css/responsive.bootstrap4.min.css">

<style>
    /* Responsive styling untuk action buttons */
    .btn-group {
        white-space: nowrap;
    }
    
    /* Responsive cards untuk mobile */
    @media (max-width: 768px) {
        .dash-count h3 {
            font-size: 1.1rem;
        }
        .dash-widget-info h6 {
            font-size: 0.8rem;
        }
        .col-xl-3.col-sm-6.col-12 {
            margin-bottom: 15px;
        }
        .page-header .btn-group .btn {
            padding: 0.5rem 0.75rem;
        }
        .page-header .btn-group .btn i {
            margin: 0;
        }
    }
    
    @media (max-width: 576px) {
        .dash-widget-header {
            flex-direction: column;
            text-align: center;
        }
        .dash-count h3 {
            font-size: 1rem;
            margin-top: 0.5rem;
        }
        .card-body {
            padding: 1rem;
        }
    }
    
    /* Table responsive improvements */
    #masterBudgetTable {
        font-size: 0.875rem;
        width: 100% !important;
    }
    
    #masterBudgetTable td {
        vertical-align: middle;
        white-space: normal;
        word-wrap: break-word;
    }
    
    #masterBudgetTable thead th {
        white-space: nowrap;
        font-size: 0.85rem;
        padding: 0.5rem;
    }
    
    #masterBudgetTable tbody td {
        padding: 0.5rem;
    }
    
    /* Progress bar dalam table */
    #masterBudgetTable .progress {
        margin: 0;
        min-width: 80px;
    }
    
    /* Button group spacing */
    .btn-group .btn {
        padding: 0.25rem 0.5rem;
        font-size: 0.875rem;
    }
    
    .btn-group .btn i {
        font-size: 0.875rem;
    }
    
    /* Balance colors */
    .balance-positive {
        color: #28a745;
        font-weight: 600;
    }
    
    .balance-warning {
        color: #ffc107;
        font-weight: 600;
    }
    
    .balance-danger {
        color: #dc3545;
        font-weight: 600;
    }
    
    /* Responsive modal */
    @media (max-width: 576px) {
        .modal-dialog {
            margin: 0.5rem;
        }
    }

    /* Make scrollable modal bodies fit viewport and allow scrolling */
    .modal-dialog.modal-dialog-scrollable .modal-body {
        max-height: calc(100vh - 200px);
        overflow-y: auto;
        -webkit-overflow-scrolling: touch;
    }
    
    /* DataTables responsive adjustments */
    table.dataTable.dtr-inline.collapsed > tbody > tr > td.dtr-control:before,
    table.dataTable.dtr-inline.collapsed > tbody > tr > th.dtr-control:before {
        background-color: #007bff;
    }
    
    /* DataTables Wrapper Layout */
    .dataTables_wrapper .row:first-child {
        margin-bottom: 15px;
    }
    
    .dataTables_wrapper .row:last-child {
        margin-top: 15px;
    }
    
    /* Pagination di kanan */
    .dataTables_wrapper .dataTables_paginate {
        float: right;
        text-align: right;
    }
    
    /* Info di kiri */
    .dataTables_wrapper .dataTables_info {
        float: left;
        padding-top: 8px;
    }
    
    /* Clear float */
    .dataTables_wrapper::after {
        content: "";
        display: table;
        clear: both;
    }
</style>

<!-- DataTables Scripts -->
<script src="https://cdn.datatables.net/1.11.5/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.11.5/js/dataTables.bootstrap4.min.js"></script>
<script src="https://cdn.datatables.net/responsive/2.3.0/js/dataTables.responsive.min.js"></script>

<script>
var deleteMasterId = '';

$(document).ready(function() {
    // Initialize DataTable
    $('#masterBudgetTable').DataTable({
        "pageLength": 10,
        "lengthMenu": [[5, 10, 25, 50, -1], [5, 10, 25, 50, "Semua"]],
        "responsive": true,
        "autoWidth": false,
        "language": {
            "lengthMenu": "Tampilkan _MENU_ data per halaman",
            "zeroRecords": "Data tidak ditemukan",
            "info": "Menampilkan halaman _PAGE_ dari _PAGES_",
            "infoEmpty": "Tidak ada data tersedia",
            "infoFiltered": "(difilter dari _MAX_ total data)",
            "search": "Cari:",
            "paginate": {
                "first": "Pertama",
                "last": "Terakhir",
                "next": "&raquo;",
                "previous": "&laquo;"
            }
        },
        "order": [[3, 'desc']], // Sort by tanggal descending (geser karena kolom Kategori ditambah)
        "columnDefs": [
            { "orderable": false, "targets": 9 }, // Disable sorting on Aksi column
            { "className": "text-center", "targets": [0, 7, 9] },
            { "className": "text-right", "targets": [4, 5, 6] }
        ]
    });
    
    // Handle delete button with event delegation (works with DataTables)
    $(document).on('click', '.btn-delete-master', function(e) {
        e.preventDefault();
        e.stopPropagation();
        
        var masterId = $(this).data('master-id');
        var description = $(this).data('description');
        
        if (!masterId) {
            showAlert('Error: Master ID tidak ditemukan!', 'error');
            return;
        }
        
        // Set data ke modal
        deleteMasterId = masterId;
        $('#delete_master_id').text(masterId);
        $('#delete_description').text(description);
        
        // Show modal
        $('#deleteModal').modal('show');
    });
    
    // Handle confirm delete button (jQuery handler)
    $('#confirmDeleteBtn').off('click').on('click', function(e) {
        e.preventDefault();
        e.stopPropagation();
        
        if (!deleteMasterId) {
            showAlert('Error: Master ID tidak valid!', 'error');
            return;
        }
        
        // Show loading state
        $(this).prop('disabled', true).html('<i class="fas fa-spinner fa-spin"></i> Menghapus...');
        
        // Redirect to delete
        var deleteUrl = 'master_delete.php?id=' + encodeURIComponent(deleteMasterId);
        
        setTimeout(function() {
            window.location.href = deleteUrl;
        }, 100);
    });
    
    // Reset when modal closed
    $('#deleteModal').on('hidden.bs.modal', function() {
        deleteMasterId = '';
        $('#confirmDeleteBtn').prop('disabled', false).html('<i class="fas fa-trash"></i> Ya, Hapus');
    });
    
    // Fallback: Direct click handler untuk button delete
    setTimeout(function() {
        $('.btn-delete-master').off('click').on('click', function(e) {
            e.preventDefault();
            
            var masterId = $(this).data('master-id');
            var description = $(this).data('description');
            
            if (!masterId) {
                showAlert('Error: Master ID tidak ditemukan!', 'error');
                return;
            }
            
            deleteMasterId = masterId;
            $('#delete_master_id').text(masterId);
            $('#delete_description').text(description);
            $('#deleteModal').modal('show');
        });
    }, 500);
});

// --- Helper Format & Parse Rupiah ---
function formatRupiah(angka) {
    var clean = String(angka === null || angka === undefined ? '' : angka).replace(/[^\d]/g, '');
    if (clean === '') return '';
    return clean.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
}

function parseRupiah(str) {
    var clean = String(str === null || str === undefined ? '' : str).replace(/[^\d]/g, '');
    return clean === '' ? 0 : parseInt(clean, 10);
}

// --- Copy Total Pengajuan Bulanan (Approved Asmen / Manager) ---
var lastCarryoverDetected = { amount: <?= $last_remaining > 0 ? $last_remaining : 0 ?>, formatted: '<?= $last_remaining > 0 ? number_format($last_remaining, 0, ',', '.') : '0' ?>' };
var currentPeriodSubmissions = { total: 0, ids: [], count: 0 };

function escMbHtml(s) {
    return String(s || '').replace(/[&<>"']/g, function(m) {
        return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[m];
    });
}

function loadPeriodSubmissions() {
    var bln = parseInt($('#mb_periode_bulan').val(), 10) || 1;
    var thn = parseInt($('#mb_periode_tahun').val(), 10) || <?= (int)date('Y') ?>;

    $('#sub_count_badge').text('Memuat...');
    $('#sub_preview_list').html('<div class="text-muted py-1"><i class="fas fa-spinner fa-spin mr-1"></i> Memuat pengajuan periode ini...</div>');
    $('#btnCopyPeriodTotal').prop('disabled', true);
    $('#sub_pending_note').hide().html('');

    $.ajax({
        url: 'get_period_submissions.php',
        type: 'GET',
        dataType: 'json',
        data: { bulan: bln, tahun: thn },
        success: function(res) {
            if (!res || !res.success) {
                $('#sub_count_badge').text('0 Cabang');
                $('#sub_preview_list').html('<span class="text-danger">Gagal memuat pengajuan bulanan.</span>');
                return;
            }

            var items = res.items || [];
            var useTotal = res.total_unlinked > 0 ? res.total_unlinked : res.total_all;
            var useIds   = (res.unlinked_ids && res.unlinked_ids.length > 0) ? res.unlinked_ids : (res.all_ids || []);

            currentPeriodSubmissions = { total: useTotal, ids: useIds, count: items.length };
            $('#sub_count_badge').text(items.length + ' Pengajuan');
            $('#sub_copy_total_lbl').text('Rp ' + formatRupiah(String(Math.round(useTotal))));

            if (res.pending_count > 0) {
                $('#sub_pending_note').html('<i class="fas fa-clock mr-1"></i> Catatan: masih ada ' + res.pending_count + ' pengajuan periode ini yang menunggu approval Asmen / Manager.').show();
            }

            if (items.length === 0) {
                $('#sub_preview_list').html('<div class="text-muted py-1"><i class="fas fa-info-circle mr-1"></i> Belum ada pengajuan bulanan yang di-approve Asmen / Manager untuk periode ini.</div>');
                $('#btnCopyPeriodTotal').prop('disabled', true);
                return;
            }

            var html = '<table class="table table-sm table-bordered mb-0" style="font-size:11.5px;"><thead class="thead-light"><tr><th>Cabang</th><th>Anggaran / PIC</th><th class="text-right">Nominal</th><th class="text-center">Status</th></tr></thead><tbody>';
            items.forEach(function(it) {
                var badge = it.has_master
                    ? '<span class="badge badge-secondary" title="Sudah terhubung ke ' + escMbHtml(it.master_id) + '">Synced</span>'
                    : '<span class="badge badge-success">' + escMbHtml(it.status) + '</span>';
                html += '<tr>' +
                    '<td><strong>' + escMbHtml(it.cabang) + '</strong></td>' +
                    '<td>' + escMbHtml(it.budget_name) + '<div class="text-muted" style="font-size:10.5px;">PIC: ' + escMbHtml(it.pic) + '</div></td>' +
                    '<td class="text-right font-weight-bold text-dark" style="white-space:nowrap;">Rp ' + formatRupiah(String(Math.round(it.nominal))) + '</td>' +
                    '<td class="text-center">' + badge + '</td>' +
                    '</tr>';
            });
            html += '</tbody></table>';
            $('#sub_preview_list').html(html);
            $('#btnCopyPeriodTotal').prop('disabled', useTotal <= 0);
        },
        error: function() {
            $('#sub_count_badge').text('Error');
            $('#sub_preview_list').html('<span class="text-danger">Gagal memuat pengajuan bulanan.</span>');
        }
    });
}

function copyPeriodTotalToMaster() {
    var tot = Math.round(currentPeriodSubmissions.total || 0);
    if (tot <= 0) return;

    $('#amount_value').val(tot);
    $('#amount_display').val(formatRupiah(String(tot)));
    $('#copied_budget_ids').val((currentPeriodSubmissions.ids || []).join(','));
    $('#amount_copy_hint').html('<span class="text-success font-weight-bold"><i class="fas fa-check-circle mr-1"></i> Tersalin Rp ' + formatRupiah(String(tot)) + ' (Clop dengan ' + (currentPeriodSubmissions.ids || []).length + ' pengajuan bulanan).</span>');
    updateTotalAmount();
}

function onMasterPeriodChange() {
    autoFillMasterDesc();
    $('#copied_budget_ids').val('');
    $('#amount_copy_hint').html('Klik <strong>Copy Total Pengajuan</strong> agar clop dengan total anggaran bulan terpilih.');
    loadPeriodSubmissions();
}

function autoFillMasterDesc() {
    var bln = $('#mb_periode_bulan option:selected').text();
    var thn = $('#mb_periode_tahun').val();
    var kat = $('#mb_kategori_select').val() || 'Anggaran';
    var $desc = $('#mb_description');
    if (!$desc.data('customized')) {
        $desc.val('Master ' + kat + ' Periode ' + bln + ' ' + thn);
    }
}

$(document).on('input', '#mb_description', function() {
    $(this).data('customized', true);
});

function toggleCarryover() {
    const checkbox = document.getElementById('has_carryover');
    const field = document.getElementById('carryover_field');
    if (checkbox.checked) {
        field.style.display = 'flex';
        if ((parseInt($('#carryover_value').val()) || 0) === 0 && lastCarryoverDetected.amount > 0) {
            $('#carryover_display').val(lastCarryoverDetected.formatted);
            $('#carryover_value').val(lastCarryoverDetected.amount);
        }
    } else {
        field.style.display = 'none';
        document.getElementById('carryover_display').value = '';
        document.getElementById('carryover_value').value = '0';
    }
    updateTotalAmount();
}

// Update total amount calculation
function updateTotalAmount() {
    const newAmount = parseRupiah($('#amount_display').val() || '0');
    const carryoverAmount = $('#has_carryover').is(':checked') ? parseRupiah($('#carryover_display').val() || '0') : 0;
    const total = newAmount + carryoverAmount;
    
    $('#total_amount').text('Rp ' + formatRupiah(total.toString()));
    $('#info_new').text('Rp ' + formatRupiah(newAmount.toString()));
    $('#info_carryover').text('Rp ' + formatRupiah(carryoverAmount.toString()));
    
    if (total > 0 || $('#has_carryover').is(':checked')) {
        $('#total_info').show();
    } else {
        $('#total_info').hide();
    }
}

function lockSubmitBtn($form, label) {
    var submitBtn = $form.find('button[type="submit"]');
    submitBtn.prop('disabled', true);
    var originalText = submitBtn.html();
    submitBtn.html('<i class="fas fa-spinner fa-spin"></i> ' + label);
    setTimeout(function() {
        submitBtn.prop('disabled', false).html(originalText);
    }, 8000);
}

// Initialize Rupiah format inputs & modal handlers
$(document).ready(function() {
    $('#amount_display').on('keyup', function() {
        var value = $(this).val();
        $(this).val(formatRupiah(value));
        $('#amount_value').val(parseRupiah(value));
        if (parseRupiah(value) !== Math.round(currentPeriodSubmissions.total || 0)) {
            $('#copied_budget_ids').val('');
        }
        updateTotalAmount();
    });
    
    $('#carryover_display').on('keyup', function() {
        var value = $(this).val();
        $(this).val(formatRupiah(value));
        $('#carryover_value').val(parseRupiah(value));
        updateTotalAmount();
    });
    
    // Load saldo periode lalu & daftar pengajuan bulanan saat modal dibuka
    $('#addMasterModal').on('shown.bs.modal', function() {
        loadPeriodSubmissions();
        $.ajax({
            url: 'get_last_remaining.php',
            type: 'GET',
            dataType: 'json',
            success: function(response) {
                if (response.success && response.remaining > 0) {
                    lastCarryoverDetected = { amount: response.remaining, formatted: response.remaining_formatted };
                    $('#carryover_hint').html('<i class="fas fa-info-circle text-info"></i> Tersedia saldo <strong>Rp ' + response.remaining_formatted + '</strong> di Master sebelumnya (aktifkan hanya jika memindahkan sisa tutup buku bulan lalu).');
                } else {
                    lastCarryoverDetected = { amount: 0, formatted: '0' };
                    $('#carryover_hint').text('Tidak ada sisa saldo dari periode sebelumnya.');
                }
            }
        });
    });

    // Submit - Add Master Budget
    $('#addMasterModal form').on('submit', function(e) {
        lockSubmitBtn($(this), 'Menyimpan...');
        return true;
    });
    
    // Reset forms on modal close
    $('#addMasterModal').on('hidden.bs.modal', function() {
        $('#amount_display').val('');
        $('#amount_value').val('0');
        $('#copied_budget_ids').val('');
        $('#amount_copy_hint').html('Klik <strong>Copy Total Pengajuan</strong> agar clop dengan total anggaran bulan terpilih.');
        $('#has_carryover').prop('checked', false);
        $('#carryover_field').hide();
        $('#carryover_display').val('');
        $('#carryover_value').val('0');
        $('#total_info').hide();
    });
});

function openDeleteModal(masterId, description) {
    if (!masterId) {
        showAlert('Error: Master ID tidak valid!', 'error');
        return;
    }
    
    deleteMasterId = masterId;
    $('#delete_master_id').text(masterId);
    $('#delete_description').text(description);
    
    $('#deleteModal').modal('show');
}

function confirmDelete() {
    if (!deleteMasterId || deleteMasterId === '' || deleteMasterId === 'undefined') {
        showAlert('Error: Master ID tidak valid! Nilai: "' + deleteMasterId + '"', 'error');
        return false;
    }
    
    // Show loading state
    var btn = document.getElementById('confirmDeleteBtn');
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Menghapus...';
    }
    
    // Redirect to delete
    var deleteUrl = 'master_delete.php?id=' + encodeURIComponent(deleteMasterId);
    
    setTimeout(function() {
        window.location.href = deleteUrl;
    }, 500);
    
    return false;
}
</script>

