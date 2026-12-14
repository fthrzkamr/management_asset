<?php
require_once __DIR__ . '/../dist/config/config.php';
require_once __DIR__ . '/../dist/config/auth_helper.php';
require_once __DIR__ . '/../dist/config/acc_helper.php';

$auth = new AuthHelper($conn);
if (!$auth->isLoggedIn()) {
    header("Location: ../login.php");
    exit();
}
$auth->requirePermission('acc_mutasi_bank', 'read');

init_acc_fase3_db($conn);

$id_upload = (int)($_GET['id'] ?? 0);
if ($id_upload <= 0) {
    header("Location: index.php");
    exit();
}

function mutasi_det_fmt_money($val): string {
    $v = (float)$val;
    return (abs($v - round($v)) > 0.001) ? number_format($v, 2, ',', '.') : number_format($v, 0, ',', '.');
}

$q_up = mysqli_query($conn, "
    SELECT mu.*, u.nama_user AS nama_uploader, coa.kode_akun AS coa_kode, coa.nama_akun AS coa_nama
    FROM acc_mutasi_upload mu
    LEFT JOIN user_dfm u ON mu.created_by = u.id_user
    LEFT JOIN acc_coa coa ON mu.id_coa = coa.id_coa
    WHERE mu.id_upload = $id_upload
    LIMIT 1
");
if (!$q_up || mysqli_num_rows($q_up) === 0) {
    $_SESSION['error'] = 'Data mutasi rekening tidak ditemukan.';
    header("Location: index.php");
    exit();
}
$upload = mysqli_fetch_assoc($q_up);

$details = [];
$q_det = mysqli_query($conn, "
    SELECT *
    FROM acc_mutasi_upload_detail
    WHERE id_upload = $id_upload
    ORDER BY id_detail ASC
");
if ($q_det) {
    while ($d = mysqli_fetch_assoc($q_det)) {
        $details[] = $d;
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Detail Mutasi Rekening – <?= htmlspecialchars($upload['no_upload']) ?></title>
    <link rel="icon" href="../assets/img/dua.png" type="image/png">
    <?php
    $layout_dir = realpath(__DIR__ . '/../layouts');
    if ($layout_dir && file_exists($layout_dir . '/header_css.php')) include $layout_dir . '/header_css.php';
    ?>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/plugins/datatables/datatables.min.css">
    <style>
        .meta-box {
            background: #fff; border: 1px solid #e2e8f0; border-radius: 10px;
            padding: 18px 22px; margin-bottom: 18px;
        }
        .meta-tbl td { padding: 4px 10px 4px 0; font-size: 13.5px; }
        .meta-lbl { font-weight: 700; color: #334155; width: 165px; }
        .stat-card { border-radius: 10px; border: 1px solid #e2e8f0; background: #fff; padding: 14px 18px; }
        .stat-lbl  { font-size: 11.5px; font-weight: 700; text-transform: uppercase; color: #64748b; }
        .stat-val  { font-size: 18px; font-weight: 800; margin-top: 4px; }
        .tbl-detail th {
            font-size: 12.5px; font-weight: 700; text-transform: uppercase;
            border: 1px solid #cbd5e1 !important; vertical-align: middle !important; white-space: nowrap;
        }
        .tbl-detail td { font-size: 13px; border: 1px solid #e2e8f0 !important; vertical-align: middle !important; }
        .th-blue   { background: #0070c0 !important; color: #fff !important; }
        .th-green  { background: #00e600 !important; color: #0f172a !important; }
        .th-orange { background: #ff7f27 !important; color: #0f172a !important; }

        /* Rapikan kontrol DataTables (Show entries, Search, Info, Pagination) */
        #mutasiDetailTable_wrapper .dataTables_length label,
        #mutasiDetailTable_wrapper .dataTables_filter label {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            margin-bottom: 0;
            font-size: 13px;
            font-weight: 600;
            color: #475569;
        }
        #mutasiDetailTable_wrapper .dataTables_length select {
            min-width: 72px;
            border-radius: 6px;
            border: 1px solid #cbd5e1;
            padding: 4px 10px;
            height: 34px;
            font-size: 13px;
            background-color: #fff;
        }
        #mutasiDetailTable_wrapper .dataTables_filter input {
            min-width: 240px;
            border-radius: 6px;
            border: 1px solid #cbd5e1;
            padding: 5px 12px;
            height: 34px;
            font-size: 13px;
            margin-left: 0 !important;
        }
        #mutasiDetailTable_wrapper .dataTables_filter input:focus,
        #mutasiDetailTable_wrapper .dataTables_length select:focus {
            border-color: #18aefa;
            box-shadow: 0 0 0 2px rgba(24, 174, 250, 0.15);
            outline: none;
        }
        #mutasiDetailTable_wrapper .dataTables_info {
            font-size: 13px;
            color: #64748b;
            padding-top: 0 !important;
        }
        #mutasiDetailTable_wrapper .dataTables_paginate .pagination {
            margin: 0 !important;
            gap: 4px;
        }
        #mutasiDetailTable_wrapper .dataTables_paginate .page-item .page-link {
            border-radius: 6px !important;
            border: 1px solid #e2e8f0;
            color: #334155;
            font-size: 13px;
            font-weight: 600;
            padding: 5px 11px;
        }
        #mutasiDetailTable_wrapper .dataTables_paginate .page-item.active .page-link {
            background-color: #18aefa;
            border-color: #18aefa;
            color: #fff;
        }
        #mutasiDetailTable_wrapper .dataTables_paginate .page-item.disabled .page-link {
            color: #94a3b8;
            background-color: #f8fafc;
        }
        @media (max-width: 767px) {
            #mutasiDetailTable_wrapper .dataTables_filter {
                text-align: left !important;
                margin-top: 10px;
            }
            #mutasiDetailTable_wrapper .dataTables_filter input {
                min-width: 180px;
            }
            #mutasiDetailTable_wrapper .dataTables_paginate {
                margin-top: 10px !important;
            }
            #mutasiDetailTable_wrapper .dataTables_paginate .pagination {
                justify-content: center !important;
            }
        }
    </style>
</head>
<body>
<div class="main-wrapper">
    <?php if ($layout_dir && file_exists($layout_dir . '/navbar.php')) include $layout_dir . '/navbar.php'; ?>

    <div class="page-wrapper">
        <div class="content container-fluid">
            <!-- Header -->
            <div class="page-header mb-3">
                <div class="row align-items-center">
                    <div class="col">
                        <h3 class="page-title text-dark font-weight-bold mb-1">
                            <i class="fas fa-file-invoice-dollar text-primary mr-2"></i>
                            <?= htmlspecialchars($upload['judul_mutasi'] ?: 'DETAIL MUTASI REKENING') ?>
                        </h3>
                        <ul class="breadcrumb bg-transparent p-0 mb-0">
                            <li class="breadcrumb-item"><a href="../index.php">Dashboard</a></li>
                            <li class="breadcrumb-item"><a href="index.php">Mutasi Rekening</a></li>
                            <li class="breadcrumb-item active"><?= htmlspecialchars($upload['no_upload']) ?></li>
                        </ul>
                    </div>
                    <div class="col-auto d-flex" style="gap: 8px;">
                        <?php if (!empty($upload['file_name'])): ?>
                        <a href="../uploads/mutasi_bank/<?= urlencode($upload['file_name']) ?>" target="_blank" class="btn btn-outline-success font-weight-bold">
                            <i class="fas fa-download mr-1"></i> Unduh File
                        </a>
                        <?php endif; ?>
                        <a href="index.php" class="btn btn-secondary">
                            <i class="fas fa-arrow-left mr-1"></i> Kembali
                        </a>
                    </div>
                </div>
            </div>

            <!-- Flash Alert -->
            <?php if (isset($_SESSION['success'])): ?>
                <div class="alert alert-success alert-dismissible fade show">
                    <i class="fas fa-check-circle mr-1"></i> <?= htmlspecialchars($_SESSION['success']) ?>
                    <button type="button" class="close" data-dismiss="alert">&times;</button>
                </div>
                <?php unset($_SESSION['success']); ?>
            <?php endif; ?>

            <!-- Info Rekening & Upload (persis field template Excel) -->
            <div class="meta-box">
                <div class="row">
                    <div class="col-md-7">
                        <table class="meta-tbl">
                            <tr>
                                <td class="meta-lbl">Nomor Rekening</td>
                                <td class="font-weight-bold text-primary font-monospace"><?= htmlspecialchars($upload['nomor_rekening'] ?: '—') ?></td>
                            </tr>
                            <tr>
                                <td class="meta-lbl">Bank</td>
                                <td class="font-weight-bold text-dark"><?= htmlspecialchars($upload['nama_bank'] ?: '—') ?></td>
                            </tr>
                            <tr>
                                <td class="meta-lbl">Cabang</td>
                                <td><?= htmlspecialchars($upload['cabang_bank'] ?: '—') ?></td>
                            </tr>
                            <tr>
                                <td class="meta-lbl">Atas nama</td>
                                <td class="font-weight-bold"><?= htmlspecialchars($upload['atas_nama'] ?: '—') ?></td>
                            </tr>
                            <tr>
                                <td class="meta-lbl">Peruntukan</td>
                                <td><?= htmlspecialchars($upload['peruntukan'] ?: $upload['nama_kas_cabang']) ?></td>
                            </tr>
                        </table>
                    </div>
                    <div class="col-md-5 border-left">
                        <table class="meta-tbl">
                            <tr>
                                <td class="meta-lbl">Akun Kas / Bank</td>
                                <td class="font-weight-bold text-dark"><?= htmlspecialchars(!empty($upload['coa_nama']) ? ($upload['coa_kode'] . ' - ' . $upload['coa_nama']) : $upload['nama_kas_cabang']) ?></td>
                            </tr>
                            <tr>
                                <td class="meta-lbl">Rentang Waktu</td>
                                <td class="font-weight-bold"><?= date('d M Y', strtotime($upload['periode_awal'])) ?> s/d <?= date('d M Y', strtotime($upload['periode_akhir'])) ?></td>
                            </tr>
                            <tr>
                                <td class="meta-lbl">Nama File</td>
                                <td><i class="fas fa-file-excel text-success mr-1"></i> <?= htmlspecialchars($upload['original_file_name']) ?></td>
                            </tr>
                            <tr>
                                <td class="meta-lbl">Diupload Oleh</td>
                                <td><?= htmlspecialchars($upload['nama_uploader'] ?: '-') ?> (<?= date('d/m/Y H:i', strtotime($upload['created_at'])) ?>)</td>
                            </tr>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Ringkasan Nominal -->
            <div class="row mb-3">
                <div class="col-md-3 col-sm-6 mb-2">
                    <div class="stat-card">
                        <div class="stat-lbl">Jumlah Baris Detail</div>
                        <div class="stat-val text-dark"><?= number_format((int)$upload['total_rows'], 0, ',', '.') ?></div>
                    </div>
                </div>
                <div class="col-md-3 col-sm-6 mb-2">
                    <div class="stat-card">
                        <div class="stat-lbl">Total Uang Masuk</div>
                        <div class="stat-val text-success">Rp <?= mutasi_det_fmt_money($upload['total_masuk']) ?></div>
                    </div>
                </div>
                <div class="col-md-3 col-sm-6 mb-2">
                    <div class="stat-card">
                        <div class="stat-lbl">Total Uang Keluar</div>
                        <div class="stat-val text-danger">Rp <?= mutasi_det_fmt_money($upload['total_keluar']) ?></div>
                    </div>
                </div>
                <div class="col-md-3 col-sm-6 mb-2">
                    <div class="stat-card">
                        <div class="stat-lbl">Saldo Bank Akhir</div>
                        <div class="stat-val text-primary">Rp <?= mutasi_det_fmt_money($upload['saldo_akhir']) ?></div>
                    </div>
                </div>
            </div>

            <!-- Tabel Detail Mutasi sesuai field screenshot -->
            <div class="card border-0 shadow-sm" style="border-radius:10px;">
                <div class="card-body p-3">
                    <table id="mutasiDetailTable" class="table table-sm table-hover tbl-detail mb-0" style="width:100%;">
                        <thead>
                            <tr>
                                <th class="text-center th-blue" style="width:6%;">NO</th>
                                <th class="text-center th-green" style="width:11%;">TANGGAL</th>
                                <th class="text-right th-green" style="width:14%;">UANG MASUK</th>
                                <th class="text-right th-green" style="width:14%;">UANG KELUAR</th>
                                <th class="text-right th-orange" style="width:15%;">SALDO BANK</th>
                                <th class="th-green" style="width:29%;">KETERANGAN</th>
                                <th class="text-center th-orange" style="width:11%;">BULAN</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($details as $dt):
                                $masuk  = (float)$dt['uang_masuk'];
                                $keluar = (float)$dt['uang_keluar'];
                                $saldo  = (float)$dt['saldo_bank'];
                                $tgl_disp = !empty($dt['tanggal']) ? date('d M y', strtotime($dt['tanggal'])) : ($dt['tanggal_raw'] ?: '-');
                            ?>
                            <tr>
                                <td class="text-center font-weight-bold"><?= (int)$dt['no_urut'] ?></td>
                                <td class="text-center" style="white-space:nowrap;"><?= htmlspecialchars($tgl_disp) ?></td>
                                <td class="text-right font-weight-bold <?= $masuk > 0 ? 'text-success' : 'text-muted' ?>" style="white-space:nowrap;">
                                    <?= $masuk > 0 ? mutasi_det_fmt_money($masuk) : '0' ?>
                                </td>
                                <td class="text-right font-weight-bold <?= $keluar > 0 ? 'text-danger' : 'text-muted' ?>" style="white-space:nowrap;">
                                    <?= $keluar > 0 ? mutasi_det_fmt_money($keluar) : '0' ?>
                                </td>
                                <td class="text-right font-weight-bold text-dark" style="white-space:nowrap;">
                                    <?= mutasi_det_fmt_money($saldo) ?>
                                </td>
                                <td><?= htmlspecialchars($dt['keterangan'] ?: '-') ?></td>
                                <td class="text-center"><?= htmlspecialchars($dt['bulan'] ?: '-') ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

        </div>
    </div>
</div>

<?php
if ($layout_dir && file_exists($layout_dir . '/footer.php')) include $layout_dir . '/footer.php';
?>
<script src="../assets/plugins/datatables/datatables.min.js"></script>
<script>
$(document).ready(function() {
    if ($.fn.DataTable) {
        $('#mutasiDetailTable').DataTable({
            pageLength: 25,
            lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, "Semua"]],
            ordering: false,
            pagingType: 'simple_numbers',
            dom: "<'row align-items-center mb-3'<'col-sm-12 col-md-6'l><'col-sm-12 col-md-6'f>><'table-responsive'tr><'row align-items-center mt-3'<'col-sm-12 col-md-5'i><'col-sm-12 col-md-7'p>>",
            language: {
                lengthMenu: "Tampilkan _MENU_ baris",
                zeroRecords: "Data tidak ditemukan",
                info: "Menampilkan _START_ - _END_ dari _TOTAL_ baris",
                infoEmpty: "Tidak ada data",
                infoFiltered: "(disaring dari _MAX_ total baris)",
                search: "Cari:",
                searchPlaceholder: "Ketik keterangan, tanggal, atau nominal...",
                paginate: { first: "Awal", last: "Akhir", next: "Berikutnya &raquo;", previous: "&laquo; Sebelumnya" }
            }
        });
    }
});
</script>
</body>
</html>
