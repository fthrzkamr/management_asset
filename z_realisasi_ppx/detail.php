<?php
require_once __DIR__ . '/../dist/config/config.php';
require_once __DIR__ . '/../dist/config/auth_helper.php';
require_once __DIR__ . '/../dist/config/ppx_helper.php';

init_ppx_fase2_db($conn);

$auth = new AuthHelper($conn);
if (!$auth->isLoggedIn()) {
    header("Location: ../login.php");
    exit();
}

$user_id   = (int)$_SESSION['id_user'];
$is_admin  = $auth->isSuperAdmin();
$id_budget = isset($_GET['id_budget']) ? (int)$_GET['id_budget'] : 0;

// Finance (approval budget / approval realisasi) boleh MELIHAT detail realisasi anggaran siapapun
// untuk keperluan monitoring, tapi tombol Input Transaksi tetap dikunci hanya untuk pemilik anggaran (lihat $isOwner di bawah)
$canViewAnyBudget = $is_admin
    || $auth->hasPermission('approval_budget_finance', 'approve')
    || $auth->hasPermission('approval_realisasi_asmen', 'approve');

// Boleh buka halaman ini kalau punya akses realisasi_ppx:read (pemilik anggaran) ATAU
// termasuk Finance yang berhak memantau (lihat $canViewAnyBudget di atas)
if (!$auth->hasPermission('realisasi_ppx', 'read') && !$canViewAnyBudget) {
    $_SESSION['error'] = 'Anda tidak memiliki izin untuk mengakses fitur ini.';
    header("Location: ../index.php");
    exit();
}

if (!$id_budget) {
    header("Location: dashboard.php");
    exit();
}

$bulan_names = [
    '', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
    'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'
];

// ── Ambil data Monthly Budget ────────────────────────────────────────────
$filter_owner = $canViewAnyBudget ? "" : "AND mb.created_by = $user_id";
$mb_q = mysqli_query($conn, "
    SELECT mb.*, u.nama_user AS nama_pembuat, d.nama_divisi, mc.nama_cabang
    FROM ppx_monthly_budget mb
    LEFT JOIN user_dfm u ON mb.created_by = u.id_user
    LEFT JOIN divisi d   ON u.divisi = d.id_divisi
    LEFT JOIN master_cabang mc ON u.id_cabang = mc.id_cabang
    WHERE mb.id_budget = $id_budget $filter_owner
    LIMIT 1");

if (!$mb_q || mysqli_num_rows($mb_q) === 0) {
    $_SESSION['error'] = 'Anggaran bulanan tidak ditemukan atau akses ditolak.';
    header("Location: dashboard.php");
    exit();
}
$budget = mysqli_fetch_assoc($mb_q);

// Input transaksi/realisasi baru hanya boleh oleh PEMILIK anggaran (pembuatnya) atau admin,
// setelah anggaran di-approve Asmen / Manager ('Finance (Realisasi)' atau 'Active').
// Pengaju wajib input BKM kategori 'Anggaran Besar' terlebih dahulu sebelum dapat input realisasi BKK.
$isOwner = $is_admin || ((int)$budget['created_by'] === $user_id);
$isBudgetApproved = in_array($budget['status'], ['Active', 'Finance (Realisasi)'], true);
$canInputKas = $isOwner && $isBudgetApproved;

// ── Data grafik tren pengeluaran harian (tanggal 1 s/d akhir bulan anggaran) ──
$chart_days_in_month = (int)date('t', strtotime($budget['period_year'] . '-' . $budget['period_month'] . '-01'));
$chart_daily = array_fill(1, $chart_days_in_month, 0.0);
$q_daily = mysqli_query($conn, "
    SELECT DAY(tanggal_realisasi) AS tgl,
           SUM(CASE WHEN jenis_transaksi = 'BKK' THEN nominal_realisasi ELSE 0 END) -
           SUM(CASE WHEN jenis_transaksi = 'BKM' AND (bkm_kategori IS NULL OR bkm_kategori = '') THEN uang_kembali ELSE 0 END) AS net_amount
    FROM ppx_realisasi_detail2
    WHERE id_budget = $id_budget AND status = 'Disetujui' AND (delete_status IS NULL OR delete_status != 'Approved')
    GROUP BY DAY(tanggal_realisasi)
");
if ($q_daily) {
    while ($rd = mysqli_fetch_assoc($q_daily)) {
        $d = (int)$rd['tgl'];
        if ($d >= 1 && $d <= $chart_days_in_month) {
            $chart_daily[$d] = (float)$rd['net_amount'];
        }
    }
}

// ── Ambil item detail dari anggaran ini ──────────────────────────────────
$items_q = mysqli_query($conn, "
    SELECT
        d.id AS id_detail, d.rincian, d.qty, d.satuan, d.jumlah_hari, d.jumlah_minggu,
        d.harga_satuan, d.total,
        c.category_name, c.category_code
    FROM ppx_monthly_budget_item_detail d
    LEFT JOIN ppx_budget_category c ON d.id_category = c.id_category
    WHERE d.id_budget = $id_budget
    ORDER BY c.category_name, d.id ASC");

$items = [];
if ($items_q) while ($r = mysqli_fetch_assoc($items_q)) $items[] = $r;

// Kelompokkan per kategori
$per_kategori = [];
foreach ($items as $it) {
    $cat = $it['category_name'] ?: 'Tanpa Kategori';
    $per_kategori[$cat][] = $it;
}

// Pastikan kolom transaksi kas (BKK/BKM) tersedia di tabel ppx_realisasi_detail2 (auto-migrate untuk server)
$chk_col = mysqli_query($conn, "SHOW COLUMNS FROM ppx_realisasi_detail2 LIKE 'jenis_transaksi'");
if ($chk_col && mysqli_num_rows($chk_col) === 0) {
    @mysqli_query($conn, "ALTER TABLE ppx_realisasi_detail2
        ADD COLUMN jenis_transaksi ENUM('BKK','BKM') NOT NULL DEFAULT 'BKK' AFTER no_realisasi,
        ADD COLUMN dibayar_kepada VARCHAR(255) DEFAULT NULL AFTER tanggal_realisasi,
        ADD COLUMN keperluan VARCHAR(255) DEFAULT NULL AFTER dibayar_kepada");
}

// Daftar kategori biaya aktif untuk opsi BKK Di Luar Anggaran (Non-Budget)
$nb_categories = [];
$nb_cat_q = mysqli_query($conn, "SELECT id_category, category_code, category_name FROM ppx_budget_category WHERE is_active = 1 ORDER BY category_name ASC");
if ($nb_cat_q) {
    while ($nbc = mysqli_fetch_assoc($nb_cat_q)) {
        $nb_categories[] = $nbc;
    }
}

// Daftar Pengajuan PPX yang sudah disetujui untuk syarat wajib BKM Non Budget
$approved_ppx_non_budget = get_approved_ppx_for_bkm_non_budget($conn, (int)$budget['created_by'], 0, $is_admin);

// ── Ambil SEMUA riwayat realisasi untuk anggaran ini ────────────────────
$real_by_detail = []; // [id_detail_budget => [ list of realizations ]]
$bkm_kategori_reals = []; // BKM kategori pencairan / penerimaan (id_detail_budget = 0 / bkm_kategori terisi)
$non_budget_bkk_reals = []; // BKK Di Luar Anggaran (id_detail_budget = 0)
$bkm_anggaran_besar_total = 0.0;
$bkm_non_budget_total = 0.0;
$bkm_non_budget_refs = [];
$bkm_any_total = 0.0;

$all_real_q = mysqli_query($conn, "
    SELECT rd.*, u.nama_user as approver_name, mbd.rincian as nama_item,
           COALESCE(bc.category_name, bc_nb.category_name) AS category_name,
           bc_nb.category_name AS nb_category_name,
           bc_nb.category_code AS nb_category_code
    FROM ppx_realisasi_detail2 rd
    LEFT JOIN user_dfm u ON rd.approved_by = u.id_user
    LEFT JOIN ppx_monthly_budget_item_detail mbd ON rd.id_detail_budget = mbd.id
    LEFT JOIN ppx_budget_category bc ON mbd.id_category = bc.id_category
    LEFT JOIN ppx_budget_category bc_nb ON rd.id_category_non_budget = bc_nb.id_category
    WHERE rd.id_budget = $id_budget
    ORDER BY rd.tanggal_realisasi DESC, rd.id_real_detail DESC
");
if ($all_real_q) {
    while ($rl = mysqli_fetch_assoc($all_real_q)) {
        if (($rl['jenis_transaksi'] ?? 'BKK') === 'BKM' && !empty($rl['bkm_kategori'])) {
            $bkm_kategori_reals[] = $rl;
            if ($rl['status'] === 'Disetujui' && ($rl['delete_status'] ?? 'None') !== 'Approved') {
                $amt_bkm_kat = (float)($rl['uang_kembali'] ?: $rl['nominal_realisasi']);
                $bkm_any_total += $amt_bkm_kat;
                if (in_array($rl['bkm_kategori'], ['Anggaran Kas Besar', 'Anggaran Besar'], true)) {
                    $bkm_anggaran_besar_total += $amt_bkm_kat;
                } elseif ($rl['bkm_kategori'] === 'Non Budget') {
                    $bkm_non_budget_total += $amt_bkm_kat;
                    if (!empty($rl['no_ppx_ref'])) {
                        $bkm_non_budget_refs[] = [
                            'no_ppx'  => (string)$rl['no_ppx_ref'],
                            'nominal' => $amt_bkm_kat,
                            'ket'     => (string)($rl['keperluan'] ?: $rl['catatan'] ?: ''),
                        ];
                    }
                }
            }
        } elseif (($rl['jenis_transaksi'] ?? 'BKK') === 'BKK' && (int)$rl['id_detail_budget'] === 0) {
            $non_budget_bkk_reals[] = $rl;
        } else {
            $real_by_detail[$rl['id_detail_budget']][] = $rl;
        }
    }
}

$hasBkmAnggaranBesar = ($bkm_anggaran_besar_total > 0);
$hasBkmKasMasuk      = ($bkm_any_total > 0);
$canInputBkk         = $canInputKas && $hasBkmKasMasuk;
$canInputRealisasi   = $canInputBkk;

// Hitung total ringkasan anggaran
// Jika sudah ada alokasi dari Master Budget (penuh atau bertahap), gunakan dana cair (master_allocation)
// sebagai acuan dana yang tersedia untuk direalisasikan saat ini.
$total_alokasi_asli   = (float)$budget['total_allocation'];
$total_pagu_pengajuan = isset($budget['approved_allocation']) && $budget['approved_allocation'] !== null
    ? (float)$budget['approved_allocation']
    : $total_alokasi_asli;
$dana_cair_master     = (float)($budget['master_allocation'] ?? 0);
$has_master_alloc     = !empty($budget['master_id']) && $dana_cair_master > 0;
$is_bertahap          = $has_master_alloc && ((int)($budget['master_allocated'] ?? 0) === 0 || $dana_cair_master < ($total_pagu_pengajuan - 0.01));
$sisa_menunggu_master = $is_bertahap ? max(0, $total_pagu_pengajuan - $dana_cair_master) : 0;
$total_alokasi_budget = $has_master_alloc ? $dana_cair_master : $total_pagu_pengajuan;
$total_approved_budget     = 0;
$total_pending_budget      = 0;
$total_pending_bkk_budget  = 0;
$total_kembali_budget      = 0;
$items_realized_count      = 0;

foreach ($items as $it) {
    $item_reals = $real_by_detail[$it['id_detail']] ?? [];
    $item_bkk = 0;
    $item_bkm = 0;
    foreach ($item_reals as $r) {
        if ($r['status'] === 'Disetujui' && ($r['delete_status'] ?? 'None') !== 'Approved') {
            if ($r['jenis_transaksi'] === 'BKM') {
                $bkm_amt = (float)($r['uang_kembali'] ?: $r['nominal_realisasi']);
                $total_kembali_budget += $bkm_amt;
                $item_bkm += $bkm_amt;
            } else {
                $total_approved_budget += (float)$r['nominal_realisasi'];
                $item_bkk += (float)$r['nominal_realisasi'];
            }
        } elseif ($r['status'] === 'Menunggu Approval' && ($r['delete_status'] ?? 'None') !== 'Approved') {
            $total_pending_budget += (float)$r['nominal_realisasi'];
            if (($r['jenis_transaksi'] ?? 'BKK') === 'BKK') {
                $total_pending_bkk_budget += (float)$r['nominal_realisasi'];
            }
        }
    }
    $it_net_spent = max(0, $item_bkk - $item_bkm);
    if ($it_net_spent > 0) {
        $items_realized_count++;
    }
    if ((float)$it['total'] > 0 && $it_net_spent > (float)$it['total']) {
        $items_over_budget_count = ($items_over_budget_count ?? 0) + 1;
    }
}

// Ringkasan BKK Di Luar Anggaran (Non-Budget) dipisah dari pagu anggaran bulanan rencana
// agar tidak memicu Over Budget palsu pada pagu bulanan bila dibiayai BKM Non Budget
$non_budget_approved_total = 0.0;
$non_budget_pending_total  = 0.0;
foreach ($non_budget_bkk_reals as $nbr) {
    if (($nbr['delete_status'] ?? 'None') === 'Approved') continue;
    $nb_nom = (float)$nbr['nominal_realisasi'];
    if ($nbr['status'] === 'Disetujui') {
        $non_budget_approved_total += $nb_nom;
    } elseif ($nbr['status'] === 'Menunggu Approval') {
        $total_pending_budget     += $nb_nom;
        $non_budget_pending_total += $nb_nom;
    }
}

function render_realisasi_tx_row(array $rl, int $r_no, int $id_budget, bool $isOwner, bool $show_nb_cat = false): void {
    $st = $rl['status'];
    $del_st = $rl['delete_status'] ?? 'None';
    $st_badge = 'rb-wait';
    $st_lbl = $st;
    if ($del_st === 'Approved') {
        $st_badge = 'rb-rej';
        $st_lbl = '<i class="fas fa-ban mr-1"></i> Dibatalkan';
    } elseif ($del_st === 'Requested') {
        $st_badge = 'rb-wait';
        $st_lbl = '<i class="fas fa-hourglass-half mr-1"></i> Pengajuan Hapus';
    } elseif ($st === 'Disetujui') {
        $st_badge = 'rb-ok';
        $st_lbl = '<i class="fas fa-check-circle mr-1"></i> Disetujui';
    } elseif ($st === 'Ditolak') {
        $st_badge = 'rb-rej';
        $st_lbl = '<i class="fas fa-times-circle mr-1"></i> Ditolak';
    } elseif ($st === 'Draft') {
        $st_badge = 'rb-draft';
        $st_lbl = '<i class="fas fa-pencil mr-1"></i> Draft';
    } else {
        $st_lbl = '<i class="fas fa-clock mr-1"></i> Menunggu Asmen';
    }
    $can_edit = in_array($st, ['Draft', 'Ditolak']) && $del_st !== 'Approved';
    $is_bkm   = ($rl['jenis_transaksi'] === 'BKM');
    $nom_disp = $is_bkm ? (float)$rl['uang_kembali'] : (float)$rl['nominal_realisasi'];
    $clean_catatan = trim((string)preg_replace('/\s*\[Nota susulan diunggah [^\]]+\]/', '', (string)($rl['catatan'] ?? '')));
    $ns_list = !empty($rl['nota_susulan_files'])
        ? array_values(array_unique(array_filter(array_map('trim', explode(',', $rl['nota_susulan_files'])))))
        : [];
    $bf_raw = !empty($rl['bukti_files'])
        ? array_values(array_unique(array_filter(array_map('trim', explode(',', $rl['bukti_files'])))))
        : [];
    $bf_list = array_values(array_diff($bf_raw, $ns_list));
    ?>
    <tr style="<?= $del_st === 'Approved' ? 'opacity:0.6; background:#f8fafc;' : '' ?>">
        <td><?= $r_no ?></td>
        <td>
            <span class="badge badge-<?= $is_bkm ? 'success' : ($show_nb_cat ? 'warning text-dark' : 'primary') ?> px-2 py-1 font-weight-bold" style="font-size:10.5px;">
                <?= $rl['jenis_transaksi'] ?><?= $show_nb_cat ? ' NB' : '' ?>
            </span>
        </td>
        <td>
            <span class="font-weight-bold text-dark font-monospace" style="font-size:12px;"><?= htmlspecialchars($rl['no_realisasi'] ?: '-') ?></span>
            <?php if ($show_nb_cat): ?>
                <div class="mt-1"><span class="badge badge-light border text-dark"><?= htmlspecialchars($rl['nb_category_name'] ?: ($rl['category_name'] ?: 'Non-Budget')) ?></span></div>
                <?php if (!empty($rl['no_ppx_ref'])): ?>
                    <div class="mt-1"><span class="badge badge-light border text-primary font-monospace" style="font-size:10px;">Ref PPX: <?= htmlspecialchars($rl['no_ppx_ref']) ?></span></div>
                <?php endif; ?>
            <?php endif; ?>
        </td>
        <td><?= $rl['tanggal_realisasi'] ? date('d/m/Y', strtotime($rl['tanggal_realisasi'])) : '-' ?></td>
        <td>
            <strong><?= htmlspecialchars($rl['dibayar_kepada'] ?: ($rl['keperluan'] ?: '—')) ?></strong>
            <?php if ($clean_catatan !== '' && $clean_catatan !== $rl['dibayar_kepada']): ?>
            <div class="text-muted small"><?= htmlspecialchars($clean_catatan) ?></div>
            <?php endif; ?>
            <?php if ($rl['catatan_approval'] && strpos($rl['catatan_approval'], 'Disetujui Otomatis') !== 0): ?>
            <div class="text-danger small mt-1 font-italic">
                <i class="fas fa-comment mr-1"></i> Catatan Asmen: <?= htmlspecialchars($rl['catatan_approval']) ?>
            </div>
            <?php endif; ?>
            <?php if ($del_st === 'Requested'): ?>
            <div class="text-warning small mt-1">
                <i class="fas fa-exclamation-triangle mr-1"></i> <strong>Alasan Hapus:</strong> <?= htmlspecialchars($rl['delete_reason'] ?? '-') ?>
            </div>
            <?php endif; ?>
        </td>
        <td class="text-right font-weight-bold <?= $is_bkm ? 'text-info' : 'text-success' ?>" style="white-space:nowrap;">
            <?php if ($del_st === 'Approved'): ?>
                <del class="text-muted">Rp <?= number_format($nom_disp, 0, ',', '.') ?></del>
            <?php else: ?>
                <?= $is_bkm ? '+ ' : '' ?>Rp <?= number_format($nom_disp, 0, ',', '.') ?>
            <?php endif; ?>
        </td>
        <td>
            <?php if (!empty($bf_list) || !empty($ns_list)): ?>
                <div class="bukti-stack">
                    <?php foreach ($bf_list as $idx_bf => $bf):
                        $ext = strtolower(pathinfo($bf, PATHINFO_EXTENSION));
                        $ic = in_array($ext, ['jpg','jpeg','png']) ? 'fa-image' : 'fa-file-pdf';
                        $ext_lbl = strtoupper($ext ?: 'FILE');
                    ?>
                    <a href="../uploads/realisasi/<?= htmlspecialchars($bf) ?>" target="_blank" class="bukti-link" title="<?= htmlspecialchars($bf) ?>">
                        <i class="fas <?= $ic ?>"></i> Nota <?= $idx_bf + 1 ?> &middot; <?= htmlspecialchars($ext_lbl) ?>
                    </a>
                    <?php endforeach; ?>
                    <?php foreach ($ns_list as $idx_ns => $nsf):
                        $ext_ns = strtolower(pathinfo($nsf, PATHINFO_EXTENSION));
                        $ext_ns_lbl = strtoupper($ext_ns ?: 'FILE');
                    ?>
                    <a href="../uploads/realisasi/<?= htmlspecialchars($nsf) ?>" target="_blank" class="bukti-link bukti-susulan" title="Nota Susulan: <?= htmlspecialchars($nsf) ?>">
                        <i class="fas fa-paperclip"></i> Susulan <?= $idx_ns + 1 ?> &middot; <?= htmlspecialchars($ext_ns_lbl) ?>
                    </a>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <span class="text-muted small">—</span>
            <?php endif; ?>
        </td>
        <td>
            <span class="real-badge <?= $st_badge ?>"><?= $st_lbl ?></span>
            <?php if ($rl['approved_by'] && $st === 'Disetujui'): ?>
            <div class="text-muted" style="font-size:10px;">Oleh: <?= htmlspecialchars($rl['approver_name'] ?? 'Asmen') ?></div>
            <?php endif; ?>
        </td>
        <td class="text-center" style="white-space:nowrap;">
            <div class="aksi-btns">
                <a href="cetak_bkk.php?id=<?= $rl['id_real_detail'] ?>" class="btn btn-outline-secondary btn-sm aksi-btn" title="Cetak Bukti Transaksi">
                    <i class="fas fa-print fa-xs"></i>
                </a>
                <?php if ($isOwner && $rl['jenis_transaksi'] === 'BKK' && $del_st !== 'Approved'): ?>
                <button type="button" class="btn btn-outline-primary btn-sm aksi-btn" title="Unggah Nota Susulan"
                        onclick="openNotaSusulan(<?= $rl['id_real_detail'] ?>, '<?= htmlspecialchars($rl['no_realisasi'] ?: '') ?>')">
                    <i class="fas fa-paperclip fa-xs"></i>
                </button>
                <?php endif; ?>
                <?php if ($isOwner && $can_edit): ?>
                <button type="button" class="btn btn-outline-info btn-sm aksi-btn" title="Edit Transaksi"
                        onclick="editKasTransaction(<?= htmlspecialchars(json_encode($rl)) ?>)">
                    <i class="fas fa-edit fa-xs"></i>
                </button>
                <?php endif; ?>
                <?php if ($isOwner && $st === 'Draft'): ?>
                <form action="save_realisasi.php" method="POST" style="display:inline;" data-confirm="Hapus draft transaksi ini?" data-confirm-type="delete">
                    <input type="hidden" name="id_budget" value="<?= $id_budget ?>">
                    <input type="hidden" name="id_real_detail" value="<?= $rl['id_real_detail'] ?>">
                    <input type="hidden" name="action" value="delete">
                    <button type="submit" class="btn btn-outline-danger btn-sm aksi-btn" title="Hapus Draft">
                        <i class="fas fa-trash fa-xs"></i>
                    </button>
                </form>
                <?php endif; ?>
                <?php if ($isOwner && $st === 'Disetujui' && $del_st === 'None'): ?>
                <button type="button" class="btn btn-outline-danger btn-sm aksi-btn" title="Ajukan Hapus / Pembatalan Transaksi"
                        onclick="openRequestDelete(<?= $rl['id_real_detail'] ?>, '<?= htmlspecialchars($rl['no_realisasi'] ?: '') ?>')">
                    <i class="fas fa-trash-alt fa-xs"></i>
                </button>
                <?php endif; ?>
            </div>
        </td>
    </tr>
    <?php
}

$net_approved_budget = max(0, $total_approved_budget - $total_kembali_budget);
$total_sisa_budget = $total_alokasi_budget - $net_approved_budget;
$budget_progress_pct = $total_alokasi_budget > 0 ? round(($net_approved_budget / $total_alokasi_budget) * 100, 1) : 0;
$total_over_budget = $total_alokasi_budget > 0 && $net_approved_budget > $total_alokasi_budget;
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Realisasi Kas (BKK/BKM) – <?= htmlspecialchars($budget['budget_name']) ?></title>
    <link rel="icon" href="../assets/img/dua.png" type="image/png">
    <link rel="stylesheet" href="../assets/plugins/select2/css/select2.min.css">
    <?php
    $layout_dir = realpath(__DIR__ . '/../layouts');
    if ($layout_dir && file_exists($layout_dir . '/header_css.php')) include $layout_dir . '/header_css.php';
    ?>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        .category-block { border: 1px solid #e2e8f0; border-radius: 10px; margin-bottom: 20px; overflow: hidden; background: #fff; }
        .category-head  { background: #f8fafc; padding: 12px 18px; font-weight: 700; font-size: 14px;
                          border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center; }
        
        /* ── 4 Summary Cards Bersih & Kontras Tinggi ── */
        .sc-card {
            background: #ffffff !important;
            border: 1px solid #e2e8f0 !important;
            border-left: 4px solid #cbd5e1 !important;
            border-radius: 10px;
            padding: 14px 16px;
            box-shadow: 0 1px 4px rgba(0,0,0,0.04);
            height: 100%;
            transition: transform .2s, box-shadow .2s;
        }
        .sc-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(0,0,0,0.08);
        }
        .sc-card.card-alokasi   { border-left-color: #2563eb !important; background: #f8faff !important; }
        .sc-card.card-realisasi { border-left-color: #059669 !important; background: #f6fdf9 !important; }
        .sc-card.card-menunggu  { border-left-color: #d97706 !important; background: #fffdf5 !important; }
        .sc-card.card-sisa      { border-left-color: #0284c7 !important; background: #f6fbfe !important; }
        .sc-card.card-overbudget {
            border-left-color: #dc2626 !important;
            background: #fef2f2 !important;
        }
        .sc-card.card-overbudget .sc-value {
            color: #dc2626 !important;
        }
        .sc-card.card-overbudget .sc-label {
            color: #b91c1c !important;
        }

        .sc-label {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: #64748b !important;
            margin-bottom: 4px;
        }
        .sc-value {
            font-size: 19px;
            font-weight: 800;
            line-height: 1.25;
            margin-bottom: 4px;
        }
        .card-alokasi   .sc-value { color: #1e3a8a !important; }
        .card-realisasi .sc-value { color: #047857 !important; }
        .card-menunggu  .sc-value { color: #b45309 !important; }
        .card-sisa      .sc-value { color: #0369a1 !important; }

        .sc-sub {
            font-size: 11.5px;
            color: #64748b;
        }
        .sc-icon {
            opacity: 0.8;
            padding-left: 8px;
        }

        .info-box       { background: #ffffff; border: 1px solid #e2e8f0; border-radius: 10px; padding: 18px 20px; margin-bottom: 22px; }

        .item-card      { border: 1px solid #e2e8f0; border-radius: 10px; margin-bottom: 16px; background: #fff; transition: box-shadow .2s; }
        .item-card:hover{ box-shadow: 0 3px 10px rgba(0,0,0,.04); }
        .item-head      { background: #ffffff; padding: 14px 18px; border-bottom: 1px solid #f1f5f9; display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; }
        .item-nama      { font-weight: 700; font-size: 14.5px; color: #1e293b; }
        .item-meta      { font-size: 12px; color: #64748b; }
        
        .real-badge     { border-radius: 20px; padding: 3px 9px; font-size: 11px; font-weight: 600; display: inline-flex; align-items: center; gap: 4px; white-space: nowrap; }
        .rb-draft       { background: #ede9fe; color: #6d28d9; }
        .rb-wait        { background: #fef3c7; color: #b45309; }
        .rb-ok          { background: #dcfce7; color: #15803d; }
        .rb-rej         { background: #fee2e2; color: #b91c1c; }

        .real-table     { width: 100%; font-size: 12px; margin-top: 6px; border-collapse: separate; border-spacing: 0; }
        .real-table th  { background: #f8fafc; color: #64748b; font-weight: 600; padding: 8px 8px; border-bottom: 1px solid #e2e8f0; font-size: 11px; white-space: nowrap; }
        .real-table td  { padding: 10px 8px; border-bottom: 1px solid #f1f5f9; vertical-align: middle; }
        .real-table tr:last-child td { border-bottom: none; }

        .bukti-stack    { display: flex; flex-direction: column; gap: 4px; align-items: flex-start; }
        .bukti-link     { display: inline-flex; align-items: center; gap: 5px; background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 6px; padding: 3px 8px; font-size: 11px; font-weight: 600; color: #0369a1; text-decoration: none; white-space: nowrap; transition: background .15s; }
        .bukti-link:hover { background: #dbeafe; color: #0c4a6e; text-decoration: none; }
        .bukti-link.bukti-susulan { background: #fffbeb; border-color: #fde68a; color: #b45309; }
        .bukti-link.bukti-susulan:hover { background: #fef3c7; color: #92400e; }
        .aksi-btns      { display: inline-flex; align-items: center; justify-content: center; gap: 4px; flex-wrap: nowrap; }
        .aksi-btn       { width: 28px; height: 28px; display: inline-flex; align-items: center; justify-content: center; border-radius: 6px; padding: 0; }
        .prev-item      { background: #e0f2fe; border-radius: 5px; padding: 4px 10px; font-size: 11.5px; color: #0369a1; display: inline-block; margin: 3px; }

        /* ── Modal BKK/BKM Styling (Persis sesuai gambar) ── */
        .modal-kas-title { font-weight: 700; font-size: 18px; color: #0f172a; }
        .modal-kas-sub   { font-size: 12px; color: #64748b; font-weight: 600; }
        
        .kas-tab-group   { display: flex; gap: 12px; margin-bottom: 18px; }
        .kas-tab-btn     { flex: 1; padding: 12px 16px; border-radius: 8px; font-weight: 700; font-size: 13.5px;
                           border: 2px solid #cbd5e1; background: #fff; color: #334155; text-align: center; cursor: pointer; transition: all .2s; }
        .kas-tab-btn.active-bkk { background: #1e3a8a; border-color: #1e3a8a; color: #fff; box-shadow: 0 2px 6px rgba(30,58,138,0.25); }
        .kas-tab-btn.active-bkm { background: #047857; border-color: #047857; color: #fff; box-shadow: 0 2px 6px rgba(4,120,87,0.25); }

        .drop-zone {
            border: 2px dashed #94a3b8; border-radius: 8px; padding: 22px 16px; text-align: center;
            background: #f8fafc; cursor: pointer; transition: background .2s, border-color .2s;
        }
        .drop-zone:hover { background: #f1f5f9; border-color: #3b82f6; }
        
        .rincian-table th { background: #1e3a8a; color: #fff; padding: 9px 12px; font-size: 12px; font-weight: 600; border: none; }
        .rincian-table td { padding: 8px 10px; vertical-align: middle; background: #fff; }
        .rincian-table.table-bkm th { background: #047857; }

        /* ── Select2 Custom Styling for Table Cell ── */
        .select2-container { width: 100% !important; min-width: 0 !important; }
        .select2-container--default .select2-selection--single {
            height: 31px;
            border: 1px solid #cbd5e1;
            border-radius: 5px;
            background-color: #fff;
            display: flex;
            align-items: center;
        }
        .select2-container--default .select2-selection--single .select2-selection__rendered {
            color: #1e293b;
            font-size: 12px;
            line-height: 29px;
            padding-left: 8px;
            padding-right: 24px;
            width: 100%;
        }
        .select2-container--default .select2-selection--single .select2-selection__arrow {
            height: 29px;
            right: 6px;
        }
        .select2-container--default .select2-selection--single .select2-selection__clear {
            margin-right: 18px;
            color: #94a3b8;
            font-size: 13px;
        }
        .select2-dropdown {
            border: 1px solid #cbd5e1;
            border-radius: 7px;
            box-shadow: 0 10px 25px rgba(0,0,0,0.15);
            font-size: 12px;
            z-index: 1065 !important; /* higher than modal (1050) */
        }
        .select2-container--default .select2-search--dropdown {
            padding: 6px 8px;
        }
        .select2-container--default .select2-search--dropdown .select2-search__field {
            border: 1px solid #cbd5e1;
            border-radius: 5px;
            padding: 5px 8px;
            font-size: 12px;
            outline: none;
        }
        .select2-container--default .select2-search--dropdown .select2-search__field:focus {
            border-color: #3b82f6;
            box-shadow: 0 0 0 2px rgba(59,130,246,0.15);
        }
        .select2-container--default .select2-results__option--highlighted[aria-selected] {
            background-color: #1e3a8a;
            color: #fff;
        }
        .select2-container--default .select2-results__group {
            font-size: 11px;
            font-weight: 700;
            color: #64748b;
            background: #f8fafc;
            padding: 4px 8px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        /* Pastikan modal konfirmasi & alert universal tampil di atas modal input kas */
        #confirmModal, #alertModal {
            z-index: 1080 !important;
        }
    </style>
</head>
<body style="background: #f4f6f9;">
<div class="main-wrapper">
    <?php if ($layout_dir && file_exists($layout_dir . '/navbar.php')) include $layout_dir . '/navbar.php'; ?>
    <div class="page-wrapper">
        <div class="content container-fluid">

            <!-- Page Header -->
            <div class="page-header">
                <div class="row align-items-center">
                    <div class="col">
                        <h3 class="page-title mb-1">
                            <i class="fa-solid fa-receipt text-primary mr-1"></i> Transaksi Kas & Realisasi Anggaran
                        </h3>
                        <ul class="breadcrumb mb-0">
                            <li class="breadcrumb-item"><a href="../index.php">Dashboard</a></li>
                            <li class="breadcrumb-item"><a href="dashboard.php">Realisasi Bulanan</a></li>
                            <li class="breadcrumb-item active"><?= htmlspecialchars($budget['budget_name']) ?></li>
                        </ul>
                    </div>
                    <div class="col-auto d-flex" style="gap:8px;">
                        <?php if ($canInputBkk): ?>
                            <button type="button" class="btn btn-primary font-weight-bold" onclick="openKasModal('BKK', 0)">
                                <i class="fas fa-plus-circle mr-1"></i> Input Transaksi Kas (BKK / BKM)
                            </button>
                        <?php elseif ($canInputKas): ?>
                            <button type="button" class="btn btn-success font-weight-bold" onclick="openKasModal('BKM', 0)">
                                <i class="fas fa-arrow-turn-down mr-1"></i> Input BKM (Anggaran Kas Besar)
                            </button>
                        <?php elseif ($isOwner): ?>
                            <button type="button" class="btn btn-secondary font-weight-bold" disabled
                                    title="Belum bisa input transaksi - status budget masih '<?= htmlspecialchars($budget['status']) ?>', menunggu approval Asmen / Manager.">
                                <i class="fas fa-lock mr-1"></i> Input Transaksi Kas (BKK / BKM)
                            </button>
                        <?php endif; ?>
                        <a href="dashboard.php" class="btn btn-outline-secondary">
                            <i class="fas fa-arrow-left"></i> Kembali
                        </a>
                    </div>
                </div>
            </div>

            <!-- Flash Alert -->
            <?php foreach (['success', 'error'] as $t): if (isset($_SESSION[$t])): ?>
            <div class="alert alert-<?= $t === 'success' ? 'success' : 'danger' ?> alert-dismissible fade show">
                <i class="fas fa-<?= $t === 'success' ? 'check' : 'exclamation' ?>-circle mr-1"></i>
                <?= htmlspecialchars($_SESSION[$t]) ?>
                <button class="close" data-dismiss="alert"><span>&times;</span></button>
            </div>
            <?php unset($_SESSION[$t]); endif; endforeach; ?>

            <?php if (!$canInputBkk): ?>
            <div class="alert alert-warning d-flex align-items-center justify-content-between flex-wrap" style="gap:10px;">
                <div class="d-flex align-items-center">
                    <i class="fas fa-lock mr-2 fa-lg"></i>
                    <div>
                        <?php if (!$isOwner): ?>
                            <strong>Mode lihat saja.</strong> Input transaksi hanya bisa dilakukan oleh pembuat anggaran ini (<?= htmlspecialchars($budget['nama_pembuat'] ?? '-') ?>).
                        <?php elseif (!$isBudgetApproved): ?>
                            <strong>Input transaksi belum bisa dilakukan.</strong> Status anggaran ini masih
                            <strong>"<?= htmlspecialchars($budget['status']) ?>"</strong> — BKM &amp; realisasi baru bisa diinput setelah disetujui oleh Asmen / Manager.
                        <?php else: ?>
                            <strong>Langkah Awal Realisasi — Input BKM Terlebih Dahulu:</strong>
                            Silakan masukkan <strong>BKM (Bukti Kas Masuk)</strong> terlebih dahulu (pilih <strong>Anggaran Kas Besar</strong> untuk anggaran berjalan, atau <strong>Non Budget / Kas Kecil GA</strong> untuk dana di luar rencana) beserta nominal dan buktinya agar realisasi BKK dapat digunakan.
                        <?php endif; ?>
                    </div>
                </div>
                <?php if ($canInputKas): ?>
                    <button type="button" class="btn btn-sm btn-success font-weight-bold" onclick="openKasModal('BKM', 0)">
                        <i class="fas fa-plus-circle mr-1"></i> Input BKM Sekarang
                    </button>
                <?php endif; ?>
            </div>
            <?php elseif (!$hasBkmAnggaranBesar && $canInputKas): ?>
            <div class="alert alert-info d-flex align-items-center justify-content-between flex-wrap" style="gap:10px;">
                <div>
                    <i class="fas fa-info-circle mr-2"></i>
                    <strong>BKM Non-Budget / Kas Kecil GA aktif:</strong> Anda sudah bisa input <strong>BKK Di Luar Anggaran (Non-Budget)</strong>. Untuk merealisasikan item rencana anggaran, input juga BKM <strong>Anggaran Kas Besar</strong>.
                </div>
                <button type="button" class="btn btn-sm btn-outline-primary font-weight-bold" onclick="openKasModal('BKK', 'NON_BUDGET')">
                    <i class="fas fa-plus mr-1"></i> Input BKK Non-Budget
                </button>
            </div>
            <?php endif; ?>

            <?php if ($total_over_budget): ?>
            <div class="alert alert-danger d-flex align-items-center" style="border-left:4px solid #dc2626; background:#fef2f2; color:#991b1b;">
                <i class="fas fa-triangle-exclamation mr-2 fa-lg"></i>
                <div>
                    <strong>Peringatan: Anggaran ini sudah Over Budget!</strong> Realisasi bersih
                    <strong>Rp <?= number_format($net_approved_budget, 0, ',', '.') ?> (<?= $budget_progress_pct ?>%)</strong>
                    melebihi total alokasi <strong>Rp <?= number_format($total_alokasi_budget, 0, ',', '.') ?></strong>
                    (kelebihan <strong>Rp <?= number_format(abs($total_sisa_budget), 0, ',', '.') ?></strong>).
                </div>
            </div>
            <?php elseif (($items_over_budget_count ?? 0) > 0): ?>
            <div class="alert alert-warning d-flex align-items-center" style="border-left:4px solid #f59e0b; background:#fffbeb; color:#92400e;">
                <i class="fas fa-exclamation-triangle mr-2 fa-lg"></i>
                <div>
                    <strong>Perhatian:</strong> Terdapat <strong><?= $items_over_budget_count ?> item rincian</strong> yang realisasinya melebihi alokasi masing-masing item, meskipun total realisasi keseluruhan masih dalam batas anggaran.
                </div>
            </div>
            <?php endif; ?>

            <!-- Info Anggaran Header -->
            <div class="info-box">
                <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap" style="gap:10px;">
                    <div>
                        <h5 class="mb-1 font-weight-bold text-dark">
                            <?= htmlspecialchars($budget['budget_name']) ?>
                        </h5>
                        <span class="text-muted small">
                            <i class="far fa-calendar-alt mr-1"></i> Periode <?= $bulan_names[$budget['period_month']] ?> <?= $budget['period_year'] ?>
                            &nbsp;·&nbsp; Cabang: <strong><?= htmlspecialchars($budget['nama_cabang'] ?? '-') ?></strong>
                            &nbsp;·&nbsp; Pembuat: <strong><?= htmlspecialchars($budget['nama_pembuat'] ?? '-') ?></strong>
                        </span>
                    </div>
                    <div class="d-flex flex-wrap align-items-center" style="gap:6px;">
                        <span class="badge p-2 px-3 font-weight-bold" style="font-size:12px; <?= $budget['status'] === 'Active' ? 'background:#dcfce7; color:#15803d; border:1px solid #86efac;' : 'background:#fef3c7; color:#b45309; border:1px solid #fde68a;' ?>">
                            <i class="fas fa-<?= $budget['status'] === 'Active' ? 'check-circle' : 'clock' ?> mr-1"></i> Status Budget: <?= htmlspecialchars($budget['status']) ?>
                        </span>
                        <?php if ($is_bertahap): ?>
                        <span class="badge p-2 px-3 font-weight-bold" style="font-size:12px; background:#fef3c7; color:#92400e; border:1px solid #fcd34d;">
                            <i class="fas fa-layer-group mr-1"></i> Penyaluran Bertahap
                        </span>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if ($is_bertahap): ?>
                <div class="alert mb-0 mt-3 py-2 px-3 d-flex flex-wrap align-items-center justify-content-between" style="background:#fffbeb; border:1px solid #fde68a; border-left:4px solid #f59e0b; border-radius:8px; font-size:12.5px; color:#78350f; gap:8px;">
                    <div>
                        <i class="fas fa-layer-group mr-1 text-warning"></i>
                        <strong>Alokasi Dana Bertahap:</strong> Master Anggaran baru menyalurkan
                        <strong>Rp <?= number_format($dana_cair_master, 0, ',', '.') ?></strong>
                        dari total pagu pengajuan <strong>Rp <?= number_format($total_pagu_pengajuan, 0, ',', '.') ?></strong>.
                        Sisa <strong>Rp <?= number_format($sisa_menunggu_master, 0, ',', '.') ?></strong> menunggu penyaluran tahap berikutnya.
                    </div>
                    <span class="badge badge-warning text-dark px-2 py-1" style="font-size:11px;">Maks. BKK aktif: Rp <?= number_format($dana_cair_master, 0, ',', '.') ?></span>
                </div>
                <?php endif; ?>

                <!-- 4 Summary Cards Bersih & Kontras Tinggi -->
                <div class="row mt-3">
                    <div class="col-6 col-md-3 mb-2">
                        <div class="sc-card card-alokasi">
                            <div class="d-flex justify-content-between align-items-start">
                                <div>
                                    <div class="sc-label"><?= $is_bertahap ? 'Dana Cair (Bertahap)' : 'Total Alokasi Anggaran' ?></div>
                                    <div class="sc-value">Rp <?= number_format($total_alokasi_budget, 0, ',', '.') ?></div>
                                    <?php if ($is_bertahap): ?>
                                        <div class="sc-sub font-weight-bold" style="color:#b45309;"><i class="fa-solid fa-coins mr-1"></i>Dari Pagu Rp <?= number_format($total_pagu_pengajuan, 0, ',', '.') ?></div>
                                    <?php elseif ($budget['review_decision'] === 'Dikoreksi'): ?>
                                        <div class="sc-sub" style="color:#b45309;"><i class="fa-solid fa-pen mr-1"></i>Dikoreksi Finance dari pengajuan Rp <?= number_format($total_alokasi_asli, 0, ',', '.') ?></div>
                                    <?php endif; ?>
                                    <div class="sc-sub"><i class="fa-solid fa-layer-group mr-1"></i><?= count($items) ?> Item Rincian</div>
                                    <?php if ($bkm_anggaran_besar_total > 0): ?>
                                        <div class="sc-sub font-weight-bold text-success"><i class="fa-solid fa-arrow-turn-down mr-1"></i>BKM Anggaran Kas Besar: Rp <?= number_format($bkm_anggaran_besar_total, 0, ',', '.') ?></div>
                                    <?php endif; ?>
                                </div>
                                <div class="sc-icon" style="color:#2563eb;">
                                    <i class="fa-solid fa-wallet fa-xl"></i>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3 mb-2">
                        <div class="sc-card card-realisasi <?= $total_over_budget ? 'card-overbudget' : '' ?>" style="<?= $total_over_budget ? 'border-left-color:#dc2626 !important; background:#fef2f2 !important;' : '' ?>">
                            <div class="d-flex justify-content-between align-items-start">
                                <div>
                                    <div class="sc-label" style="<?= $total_over_budget ? 'color:#b91c1c !important;' : '' ?>">Realisasi Bersih</div>
                                    <div class="sc-value" style="<?= $total_over_budget ? 'color:#dc2626 !important;' : '' ?>">Rp <?= number_format($net_approved_budget, 0, ',', '.') ?></div>
                                    <div class="sc-sub font-weight-bold" style="color:<?= $total_over_budget ? '#dc2626' : '#059669' ?>;">
                                        <i class="fa-solid fa-chart-pie mr-1"></i><?= $budget_progress_pct ?>% (<?= $items_realized_count ?> item)
                                        <?php if ($total_over_budget): ?>
                                            <span class="badge badge-danger ml-1"><i class="fas fa-triangle-exclamation mr-1"></i>Over Budget</span>
                                        <?php endif; ?>
                                        <?php if ($total_kembali_budget > 0): ?>
                                            <span class="d-block text-muted font-weight-normal" style="font-size:10.5px;">(BKK: <?= number_format($total_approved_budget, 0, ',', '.') ?> &minus; BKM: <?= number_format($total_kembali_budget, 0, ',', '.') ?>)</span>
                                        <?php endif; ?>
                                        <?php if ($non_budget_approved_total > 0 || $bkm_non_budget_total > 0): ?>
                                            <span class="d-block text-warning font-weight-bold" style="font-size:10.5px;">+ Non-Budget BKK: Rp <?= number_format($non_budget_approved_total, 0, ',', '.') ?></span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <div class="sc-icon" style="color:<?= $total_over_budget ? '#dc2626' : '#059669' ?>;">
                                    <i class="fa-solid <?= $total_over_budget ? 'fa-triangle-exclamation' : 'fa-receipt' ?> fa-xl"></i>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3 mb-2">
                        <div class="sc-card card-menunggu">
                            <div class="d-flex justify-content-between align-items-start">
                                <div>
                                    <div class="sc-label">Menunggu Asmen</div>
                                    <div class="sc-value">Rp <?= number_format($total_pending_budget, 0, ',', '.') ?></div>
                                    <div class="sc-sub" style="color:#b45309;"><i class="fa-solid fa-clock mr-1"></i>Verifikasi nota & kas</div>
                                </div>
                                <div class="sc-icon" style="color:#d97706;">
                                    <i class="fa-solid fa-hourglass-half fa-xl"></i>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3 mb-2">
                        <div class="sc-card card-sisa <?= $total_over_budget ? 'card-overbudget' : '' ?>" style="<?= $total_over_budget ? 'border-left-color:#dc2626 !important; background:#fef2f2 !important;' : '' ?>">
                            <div class="d-flex justify-content-between align-items-start">
                                <div>
                                    <div class="sc-label" style="<?= $total_over_budget ? 'color:#b91c1c !important;' : '' ?>"><?= $total_over_budget ? 'Kelebihan Budget' : 'Sisa Alokasi' ?></div>
                                    <div class="sc-value" style="<?= $total_over_budget ? 'color:#dc2626 !important;' : '' ?>">
                                        <?= $total_over_budget ? '&minus; ' : '' ?>Rp <?= number_format(abs($total_sisa_budget), 0, ',', '.') ?>
                                    </div>
                                    <?php if ($total_over_budget): ?>
                                        <div class="sc-sub font-weight-bold" style="color:#dc2626;"><i class="fa-solid fa-triangle-exclamation mr-1"></i>Melebihi alokasi anggaran</div>
                                    <?php else: ?>
                                        <div class="sc-sub" style="color:#0284c7;"><i class="fa-solid fa-circle-check mr-1"></i>Tersedia realisasi</div>
                                    <?php endif; ?>
                                </div>
                                <div class="sc-icon" style="color:<?= $total_over_budget ? '#dc2626' : '#0284c7' ?>;">
                                    <i class="fa-solid <?= $total_over_budget ? 'fa-triangle-exclamation' : 'fa-piggy-bank' ?> fa-xl"></i>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Grafik Tren Pengeluaran Harian -->
            <div class="card mb-4">
                <div class="card-body">
                    <h6 class="mb-3 font-weight-bold">
                        <i class="fas fa-chart-column text-primary mr-1"></i> Tren Pengeluaran Harian — <?= $bulan_names[(int)$budget['period_month']] ?> <?= $budget['period_year'] ?>
                    </h6>
                    <canvas id="chartHarian" height="80"></canvas>
                </div>
            </div>

            <!-- Histori Kas Masuk (BKM Kategori) -->
            <?php if (!empty($bkm_kategori_reals)): ?>
            <div class="card mb-4 border-success" style="border-left: 4px solid #047857;">
                <div class="card-header bg-white py-2 d-flex justify-content-between align-items-center flex-wrap" style="gap:8px;">
                    <h6 class="mb-0 font-weight-bold text-success">
                        <i class="fas fa-arrow-turn-down mr-1"></i> Riwayat Kas Masuk (BKM) Anggaran
                    </h6>
                    <?php if ($canInputKas): ?>
                    <button type="button" class="btn btn-xs btn-outline-success py-1 px-2" style="font-size:12px;" onclick="openKasModal('BKM', 0)">
                        <i class="fas fa-plus mr-1"></i> Input BKM
                    </button>
                    <?php endif; ?>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="real-table mb-0">
                            <thead>
                                <tr>
                                    <th style="width:4%;">No</th>
                                    <th style="width:16%;">No. Transaksi</th>
                                    <th style="width:14%;">Kategori</th>
                                    <th style="width:10%;">Tanggal</th>
                                    <th style="width:22%;">Diterima Dari / Keperluan</th>
                                    <th style="width:13%;" class="text-right">Jumlah (Rp)</th>
                                    <th style="width:11%;">Status</th>
                                    <th style="width:10%;" class="text-center">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php $bkm_no = 1; foreach ($bkm_kategori_reals as $rl):
                                    $st = $rl['status'];
                                    $del_st = $rl['delete_status'] ?? 'None';
                                    $nom_disp = (float)($rl['uang_kembali'] ?: $rl['nominal_realisasi']);
                                    $can_edit_bkm = in_array($st, ['Draft', 'Ditolak'], true) && $del_st !== 'Approved';
                                ?>
                                <tr>
                                    <td><?= $bkm_no++ ?></td>
                                    <td><span class="font-weight-bold text-dark font-monospace" style="font-size:12px;"><?= htmlspecialchars($rl['no_realisasi'] ?: '-') ?></span></td>
                                    <td>
                                        <span class="badge badge-success px-2 py-1"><?= htmlspecialchars($rl['bkm_kategori']) ?></span>
                                        <?php if (!empty($rl['no_ppx_ref'])): ?>
                                            <div class="mt-1"><span class="badge badge-light border text-primary font-monospace" style="font-size:10.5px;">Ref PPX: <?= htmlspecialchars($rl['no_ppx_ref']) ?></span></div>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= $rl['tanggal_realisasi'] ? date('d/m/Y', strtotime($rl['tanggal_realisasi'])) : '-' ?></td>
                                    <td>
                                        <strong><?= htmlspecialchars($rl['dibayar_kepada'] ?: ($rl['keperluan'] ?: '—')) ?></strong>
                                        <?php if (!empty($rl['keperluan']) && $rl['keperluan'] !== $rl['dibayar_kepada']): ?>
                                            <div class="text-muted small"><?= htmlspecialchars($rl['keperluan']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-right font-weight-bold text-success">+ Rp <?= number_format($nom_disp, 0, ',', '.') ?></td>
                                    <td>
                                        <?php if ($del_st === 'Approved'): ?>
                                            <span class="real-badge rb-rej">Dibatalkan</span>
                                        <?php elseif ($st === 'Disetujui'): ?>
                                            <span class="real-badge rb-ok"><i class="fas fa-check-circle mr-1"></i> Disetujui</span>
                                        <?php elseif ($st === 'Draft'): ?>
                                            <span class="real-badge rb-draft"><i class="fas fa-pencil mr-1"></i> Draft</span>
                                        <?php elseif ($st === 'Ditolak'): ?>
                                            <span class="real-badge rb-rej"><i class="fas fa-times-circle mr-1"></i> Ditolak</span>
                                        <?php else: ?>
                                            <span class="real-badge rb-wait"><i class="fas fa-clock mr-1"></i> Menunggu Asmen</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <div class="d-flex justify-content-center" style="gap:4px;">
                                            <a href="cetak_bkk.php?id=<?= $rl['id_real_detail'] ?>&from=detail" target="_blank" class="btn btn-outline-secondary btn-sm aksi-btn" title="Cetak BKM">
                                                <i class="fas fa-print fa-xs"></i>
                                            </a>
                                            <?php if ($isOwner && $can_edit_bkm): ?>
                                            <button type="button" class="btn btn-outline-info btn-sm aksi-btn" title="Edit BKM" onclick="editKasTransaction(<?= htmlspecialchars(json_encode($rl)) ?>)">
                                                <i class="fas fa-edit fa-xs"></i>
                                            </button>
                                            <?php endif; ?>
                                            <?php if ($isOwner && $st === 'Draft'): ?>
                                            <form action="save_realisasi.php" method="POST" style="display:inline;" data-confirm="Hapus draft BKM ini?" data-confirm-type="delete">
                                                <input type="hidden" name="id_budget" value="<?= $id_budget ?>">
                                                <input type="hidden" name="id_real_detail" value="<?= $rl['id_real_detail'] ?>">
                                                <input type="hidden" name="action" value="delete">
                                                <button type="submit" class="btn btn-outline-danger btn-sm aksi-btn" title="Hapus Draft">
                                                    <i class="fas fa-trash fa-xs"></i>
                                                </button>
                                            </form>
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
            <?php endif; ?>

            <!-- Rincian Item Anggaran -->
            <h5 class="mb-3 font-weight-bold">
                <i class="fas fa-list-check text-primary mr-1"></i> Rincian Item Anggaran & Histori Realisasi
            </h5>

            <?php if (empty($items)): ?>
                <div class="card"><div class="card-body text-center py-5 text-muted">
                    <i class="fas fa-inbox fa-3x mb-3"></i>
                    <p>Tidak ada rincian item dalam anggaran ini.</p>
                </div></div>
            <?php else: ?>
                <?php foreach ($per_kategori as $cat_name => $cat_items): ?>
                <div class="category-block">
                    <div class="category-head" style="background:#f1f5f9; border-bottom:1px solid #cbd5e1;">
                        <span style="color:#1e293b; font-weight:700;"><i class="fas fa-tags mr-2" style="color:#2563eb;"></i><?= htmlspecialchars($cat_name) ?></span>
                        <span class="badge px-3 py-1 font-weight-bold" style="font-size:12px; background:#1e3a8a !important; color:#ffffff !important; border-radius:6px;">
                            Alokasi: Rp <?= number_format(array_sum(array_column($cat_items, 'total')), 0, ',', '.') ?>
                        </span>
                    </div>

                    <div class="p-3">
                    <?php foreach ($cat_items as $it): 
                        $it_id = (int)$it['id_detail'];
                        $item_reals = $real_by_detail[$it_id] ?? [];
                        
                        $it_alokasi  = (float)$it['total'];
                        $it_bkk      = 0;
                        $it_bkm      = 0;
                        $it_pending  = 0;
                        foreach ($item_reals as $r) {
                            if ($r['status'] === 'Disetujui' && ($r['delete_status'] ?? 'None') !== 'Approved') {
                                if ($r['jenis_transaksi'] === 'BKM') {
                                    $it_bkm += (float)($r['uang_kembali'] ?: $r['nominal_realisasi']);
                                } else {
                                    $it_bkk += (float)$r['nominal_realisasi'];
                                }
                            } elseif ($r['status'] === 'Menunggu Approval' && $r['jenis_transaksi'] === 'BKK' && ($r['delete_status'] ?? 'None') !== 'Approved') {
                                $it_pending += (float)$r['nominal_realisasi'];
                            }
                        }
                        $it_approved = max(0, $it_bkk - $it_bkm);
                        $it_sisa     = $it_alokasi - $it_approved;
                        $it_over     = $it_alokasi > 0 && $it_approved > $it_alokasi;
                        
                        $meta_parts = [];
                        if ($it['qty'])          $meta_parts[] = $it['qty'] . ' ' . $it['satuan'];
                        if ($it['jumlah_hari'])  $meta_parts[] = $it['jumlah_hari'] . ' hari';
                        if ($it['jumlah_minggu'])$meta_parts[] = $it['jumlah_minggu'] . ' minggu';
                        if ($it['harga_satuan']) $meta_parts[] = 'Rp ' . number_format($it['harga_satuan'], 0, ',', '.') . ' / satuan';
                    ?>
                    <div class="item-card <?= $it_over ? 'border-danger' : '' ?>" style="<?= $it_over ? 'border-left: 4px solid #dc2626 !important;' : '' ?>">
                        <!-- Head item -->
                        <div class="item-head">
                            <div style="flex:1;">
                                <div class="item-nama"><?= htmlspecialchars($it['rincian']) ?></div>
                                <div class="item-meta mt-1"><?= implode(' &nbsp;·&nbsp; ', $meta_parts) ?></div>
                                <div class="mt-2 d-flex flex-wrap align-items-center" style="gap:14px; font-size:12.5px;">
                                    <span>Alokasi: <strong style="color:#1e3a8a;">Rp <?= number_format($it_alokasi, 0, ',', '.') ?></strong></span>
                                    <span>Terealisasi: <strong style="color:<?= $it_over ? '#dc2626' : '#047857' ?>;">Rp <?= number_format($it_approved, 0, ',', '.') ?></strong></span>
                                    <?php if ($it_pending > 0): ?>
                                    <span>Menunggu: <strong style="color:#b45309;">Rp <?= number_format($it_pending, 0, ',', '.') ?></strong></span>
                                    <?php endif; ?>
                                    <span><?= $it_over ? 'Kelebihan' : 'Sisa' ?>: <strong style="color:<?= $it_over ? '#dc2626' : ($it_sisa > 0 ? '#0284c7' : '#64748b') ?>;">Rp <?= number_format(abs($it_sisa), 0, ',', '.') ?></strong></span>
                                    <?php if ($it_over): ?>
                                        <span class="badge badge-danger"><i class="fas fa-triangle-exclamation mr-1"></i>Over Budget</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="text-right" style="min-width:140px;">
                                <div>
                                    <?php if ($it_over): ?>
                                        <span class="real-badge" style="background:#fee2e2; color:#dc2626;"><i class="fas fa-triangle-exclamation"></i> Melebihi Alokasi</span>
                                    <?php elseif ($it_approved >= $it_alokasi && $it_alokasi > 0): ?>
                                        <span class="real-badge rb-ok"><i class="fas fa-check-double"></i> Selesai Direalisasikan</span>
                                    <?php elseif ($it_pending > 0): ?>
                                        <span class="real-badge rb-wait"><i class="fas fa-clock"></i> Ada Menunggu Approval</span>
                                    <?php elseif ($it_approved > 0): ?>
                                        <span class="real-badge rb-ok" style="background:#e0f2fe; color:#0369a1;"><i class="fas fa-pie-chart"></i> Sebagian Terealisasi</span>
                                    <?php else: ?>
                                        <span class="real-badge rb-draft" style="background:#f1f5f9; color:#64748b;"><i class="fas fa-minus-circle"></i> Belum Realisasi</span>
                                    <?php endif; ?>
                                </div>
                                <div class="mt-2">
                                    <?php if ($canInputBkk && $hasBkmAnggaranBesar): ?>
                                        <button type="button" class="btn btn-sm btn-outline-primary"
                                                onclick="openKasModal('BKK', <?= $it_id ?>)">
                                            <i class="fas fa-plus mr-1"></i> Input Transaksi
                                        </button>
                                    <?php elseif ($isOwner): ?>
                                        <button type="button" class="btn btn-sm btn-outline-secondary" disabled
                                                title="<?= !$isBudgetApproved ? "Status budget masih '{$budget['status']}', menunggu approval Asmen / Manager" : 'Input BKM Anggaran Kas Besar terlebih dahulu untuk mengaktifkan realisasi BKK item rencana anggaran' ?>">
                                            <i class="fas fa-lock mr-1"></i> Input Transaksi
                                        </button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <!-- Daftar Riwayat Realisasi untuk Item ini -->
                        <div class="p-3 pt-2">
                            <?php if (empty($item_reals)): ?>
                                <div class="text-muted small py-1 font-italic" style="font-size:12px;">
                                    <i class="fas fa-info-circle mr-1"></i> Belum ada transaksi kas untuk item ini.
                                </div>
                            <?php else: ?>
                                <div class="table-responsive">
                                    <table class="real-table">
                                        <thead>
                                            <tr>
                                                <th style="width:3%;">No</th>
                                                <th style="width:6%;">Jenis</th>
                                                <th style="width:14%;">No. Transaksi</th>
                                                <th style="width:9%;">Tanggal</th>
                                                <th style="width:20%;">Dibayar Kepada / Vendor</th>
                                                <th style="width:12%;" class="text-right">Jumlah (Rp)</th>
                                                <th style="width:14%;">Bukti Nota</th>
                                                <th style="width:12%;">Status</th>
                                                <th style="width:10%;" class="text-center">Aksi</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php $r_no = 1; foreach ($item_reals as $rl) {
                                                render_realisasi_tx_row($rl, $r_no++, $id_budget, $isOwner, false);
                                            } ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div> <!-- /item-card -->
                    <?php endforeach; ?>
                    </div> <!-- /category body -->
                </div> <!-- /category-block -->
                <?php endforeach; ?>
            <?php endif; ?>

            <!-- Realisasi BKK Di Luar Anggaran (Non-Budget) -->
            <?php if (!empty($non_budget_bkk_reals) || $canInputBkk): ?>
            <div class="category-block" style="border-color:#fde68a;">
                <div class="category-head" style="background:#fffbeb; border-bottom:1px solid #fde68a;">
                    <span style="color:#92400e; font-weight:700;">
                        <i class="fas fa-bolt mr-2 text-warning"></i>Realisasi Di Luar Anggaran (Non-Budget BKK)
                    </span>
                    <div class="d-flex align-items-center flex-wrap" style="gap:8px;">
                        <?php if ($bkm_non_budget_total > 0): ?>
                        <span class="badge badge-success px-3 py-1 font-weight-bold" style="font-size:12px;">
                            Dana Masuk BKM Non Budget: Rp <?= number_format($bkm_non_budget_total, 0, ',', '.') ?>
                        </span>
                        <?php endif; ?>
                        <?php if ($non_budget_approved_total > 0): ?>
                        <span class="badge badge-warning text-dark px-3 py-1 font-weight-bold" style="font-size:12px;">
                            Disetujui: Rp <?= number_format($non_budget_approved_total, 0, ',', '.') ?>
                        </span>
                        <?php endif; ?>
                        <?php if ($canInputBkk): ?>
                        <button type="button" class="btn btn-sm btn-outline-warning text-dark font-weight-bold" onclick="openKasModal('BKK', 'NON_BUDGET')">
                            <i class="fas fa-plus mr-1"></i> Input BKK Non-Budget
                        </button>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="p-3">
                    <?php if (empty($non_budget_bkk_reals)): ?>
                        <div class="text-muted small py-1 font-italic">
                            <i class="fas fa-info-circle mr-1"></i> Belum ada pengeluaran di luar rencana anggaran (Non-Budget) pada bulan ini.
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="real-table">
                                <thead>
                                    <tr>
                                        <th style="width:3%;">No</th>
                                        <th style="width:6%;">Jenis</th>
                                        <th style="width:16%;">No. Transaksi &amp; Kategori</th>
                                        <th style="width:9%;">Tanggal</th>
                                        <th style="width:20%;">Dibayar Kepada / Vendor</th>
                                        <th style="width:12%;" class="text-right">Jumlah (Rp)</th>
                                        <th style="width:12%;">Bukti Nota</th>
                                        <th style="width:12%;">Status</th>
                                        <th style="width:10%;" class="text-center">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php $nb_no = 1; foreach ($non_budget_bkk_reals as $rl) {
                                        render_realisasi_tx_row($rl, $nb_no++, $id_budget, $isOwner, true);
                                    } ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>

        </div>
    </div>
</div>

<!-- ============================================================== -->
<!-- MODAL INPUT TRANSAKSI KAS (BKK / BKM) — PERSIS SEPERTI GAMBAR -->
<!-- ============================================================== -->
<div class="modal fade" id="modalInputKas" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered" role="document" style="max-width: 860px;">
        <div class="modal-content" style="border-radius: 12px; overflow: hidden; border: none; box-shadow: 0 10px 30px rgba(0,0,0,0.15);">
            
            <!-- Modal Header -->
            <div class="modal-header px-4 py-3" style="background:#fff; border-bottom: 1px solid #e2e8f0;">
                <div>
                    <h5 class="modal-title modal-kas-title" id="modalKasTitle">Input Transaksi Kas</h5>
                </div>
                <div class="text-right">
                    <div class="modal-kas-sub">
                        PT DUA FARMA MAHAKARSA — Cabang <?= htmlspecialchars($budget['nama_cabang'] ?? 'Jakarta') ?>
                    </div>
                    <small class="text-muted">Tahun anggaran <?= $budget['period_year'] ?></small>
                </div>
                <button type="button" class="close ml-2" data-dismiss="modal" aria-label="Close" style="outline:none;">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>

            <!-- Modal Form -->
            <form action="save_realisasi.php" method="POST" enctype="multipart/form-data" id="formTransaksiKas">
                <input type="hidden" name="id_budget" value="<?= $id_budget ?>">
                <input type="hidden" name="id_real_detail" id="kasIdRealDetail" value="0">
                <input type="hidden" name="jenis_transaksi" id="kasJenisTransaksi" value="BKK">
                <input type="hidden" name="action" id="kasSubmitAction" value="submit">
                <input type="hidden" id="kasOldNominal" value="0">
                <input type="hidden" id="kasOldStatus" value="">
                <input type="hidden" id="kasOldItemId" value="0">

                <div class="modal-body px-4 py-3" style="background: #ffffff;">

                    <!-- 2 Big Tabs BKK / BKM -->
                    <div class="kas-tab-group">
                        <button type="button" class="kas-tab-btn active-bkk" id="btnTabBKK" onclick="switchKasTab('BKK')">
                            BKK — Bukti Kas Keluar (Pengeluaran)
                        </button>
                        <button type="button" class="kas-tab-btn" id="btnTabBKM" onclick="switchKasTab('BKM')">
                            BKM — Bukti Kas Masuk (Penerimaan)
                        </button>
                    </div>

                    <!-- Row 1: Tanggal, Dibayar Kepada / Diterima Dari, Keperluan -->
                    <div class="row mb-3">
                        <div class="col-md-3">
                            <label class="small font-weight-bold text-dark mb-1">Tanggal</label>
                            <input type="date" name="tanggal_realisasi" id="kasTanggal" class="form-control" value="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="col-md-4">
                            <label class="small font-weight-bold text-dark mb-1" id="lblDibayar">Dibayar Kepada</label>
                            <input type="text" name="dibayar_kepada" id="kasDibayar" class="form-control" placeholder="Nama toko / vendor / karyawan" required>
                            <select name="dibayar_kepada" id="kasDibayarSelect" class="form-control font-weight-bold" style="display:none;" disabled onchange="syncBkmCategoryFromSource()">
                                <option value="">-- Pilih Kategori --</option>
                                <option value="Anggaran Kas Besar">Anggaran Kas Besar</option>
                                <option value="Anggaran Kas Kecil GA">Anggaran Kas Kecil GA</option>
                                <option value="Non Budget">Non Budget</option>
                            </select>
                        </div>
                        <div class="col-md-5">
                            <label class="small font-weight-bold text-dark mb-1">Keperluan</label>
                            <input type="text" name="keperluan" id="kasKeperluan" class="form-control" placeholder="Contoh: Pembelian ATK kantor" required>
                        </div>
                    </div>

                    <!-- Section 1: Upload Nota / Kwitansi -->
                    <div class="mb-4">
                        <label class="font-weight-bold text-dark mb-2" style="font-size: 13.5px;">
                            1. Upload Nota / Kwitansi <span id="kasBuktiBadge" class="badge badge-light border text-muted font-weight-normal ml-1" style="font-size:11px;">Opsional</span>
                        </label>
                        <div class="drop-zone" onclick="document.getElementById('kasFileInput').click()">
                            <i class="fas fa-file-invoice text-primary fa-2x mb-2 d-block"></i>
                            <p class="mb-1 text-muted" id="kasBuktiHint" style="font-size: 13px;">
                                Klik atau tarik file ke sini (foto JPG/PNG atau PDF, boleh lebih dari satu) — boleh dikosongkan dan menyusul lewat tombol <strong>Nota Susulan</strong>
                            </p>
                            <input type="file" id="kasFileInput" name="bukti[]" accept=".jpg,.jpeg,.png,.pdf" multiple style="display:none;" onchange="handleKasFiles(this)">
                            <div id="kasFilePreview" class="d-flex flex-wrap justify-content-center mt-2"></div>
                        </div>
                    </div>

                    <!-- Section 2: Rincian Biaya / Akun -->
                    <div class="mb-2">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <label class="font-weight-bold text-dark mb-0" id="lblSection2" style="font-size: 13.5px;">
                                2. Rincian Biaya / Akun yang Dibiayai
                            </label>
                            <button type="button" class="btn btn-sm btn-outline-primary" id="btnAddKasRow" onclick="addKasRow()">
                                <i class="fas fa-plus mr-1"></i> Tambah Baris
                            </button>
                        </div>

                        <div class="table-responsive border rounded" style="overflow-x: auto;">
                            <table class="table table-sm mb-0 rincian-table" id="tableKasRincian">
                                <thead>
                                    <tr>
                                        <th width="45%" id="thAkun">Akun Biaya yang Dikeluarkan (Memotong Anggaran)</th>
                                        <th width="32%">Keterangan</th>
                                        <th width="18%" class="text-right">Jumlah (Rp)</th>
                                        <th width="5%" class="text-center"></th>
                                    </tr>
                                </thead>
                                <tbody id="tbodyKasRincian">
                                    <!-- Dynamic Rows will be inserted here -->
                                </tbody>
                                <tfoot>
                                    <tr class="bg-light font-weight-bold">
                                        <td colspan="2" class="text-right" id="lblTotalTrans">Total Transaksi:</td>
                                        <td class="text-right text-success" id="kasTotalDisplay" style="font-size: 14px;">Rp 0</td>
                                        <td></td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </div>

                </div>

                <!-- Modal Footer -->
                <div class="modal-footer d-flex justify-content-between align-items-center px-4 py-3" style="background:#f8fafc; border-top: 1px solid #e2e8f0;">
                    <div class="small text-muted font-weight-bold" id="footerAkunKas">
                        Akun kas: 1101-21-01 Kas Operasional <?= htmlspecialchars($budget['nama_cabang'] ?? 'Jakarta') ?>
                    </div>
                    <div class="d-flex" style="gap: 8px;">
                        <button type="button" class="btn btn-light border px-3" data-dismiss="modal">Tutup</button>
                        <button type="submit" data-kas-action="draft" onclick="document.getElementById('kasSubmitAction').value='draft'" class="btn btn-outline-primary px-3">
                            <i class="fas fa-save mr-1"></i> Simpan Draft
                        </button>
                        <button type="submit" data-kas-action="submit" onclick="document.getElementById('kasSubmitAction').value='submit'" class="btn btn-primary px-4 font-weight-bold" id="btnSimpanKas" style="background:#1e3a8a; border-color:#1e3a8a;">
                            Simpan Transaksi
                        </button>
                    </div>
                </div>

            </form>
        </div>
    </div>
</div>

<!-- Modal: Pengajuan Pembatalan / Hapus Transaksi (Fase 2 Item 8) -->
<div class="modal fade" id="modalRequestDelete" tabindex="-1">
    <div class="modal-dialog">
        <form action="save_realisasi.php" method="POST" class="modal-content" style="border-radius:10px; overflow:hidden;">
            <input type="hidden" name="action" value="request_delete">
            <input type="hidden" name="id_budget" value="<?= $id_budget ?>">
            <input type="hidden" name="id_real_detail" id="req_del_id">
            <div class="modal-header bg-danger text-white">
                <h5 class="modal-title font-weight-bold"><i class="fas fa-trash-alt mr-1"></i> Permohonan Pembatalan / Hapus Transaksi</h5>
                <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
            </div>
            <div class="modal-body">
                <div class="alert alert-warning small mb-3">
                    <i class="fas fa-exclamation-triangle mr-1"></i> Transaksi yang sudah disetujui tidak langsung terhapus dari sistem. Permohonan pembatalan akan dikirimkan ke <strong>Asmen Finance</strong> beserta alasan pembatalan. Jika disetujui Asmen, saldo anggaran akan dikembalikan dan histori transaksi tetap tercatat secara rapi.
                </div>
                <div class="form-group">
                    <label class="font-weight-bold small">Nomor Transaksi</label>
                    <input type="text" id="req_del_no" class="form-control font-weight-bold" readonly>
                </div>
                <div class="form-group">
                    <label class="font-weight-bold small">Alasan Pembatalan / Hapus <span class="text-danger">*</span></label>
                    <textarea name="delete_reason" class="form-control" rows="3" required placeholder="Jelaskan alasan mengapa transaksi ini perlu dibatalkan..."></textarea>
                </div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-light" data-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-danger font-weight-bold"><i class="fas fa-paper-plane mr-1"></i> Kirim Permohonan ke Asmen</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Upload Nota Susulan (Fase 2 Item 9) -->
<div class="modal fade" id="modalNotaSusulan" tabindex="-1">
    <div class="modal-dialog">
        <form action="save_realisasi.php" method="POST" enctype="multipart/form-data" class="modal-content" style="border-radius:10px; overflow:hidden;">
            <input type="hidden" name="action" value="upload_nota_susulan">
            <input type="hidden" name="id_budget" value="<?= $id_budget ?>">
            <input type="hidden" name="id_real_detail" id="ns_id">
            <div class="modal-header bg-primary text-white" style="background: linear-gradient(135deg, #18aefa 0%, #0d8abc 100%) !important; color: #fff !important;">
                <h5 class="modal-title font-weight-bold"><i class="fas fa-paperclip mr-1"></i> Unggah Nota Susulan</h5>
                <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
            </div>
            <div class="modal-body">
                <div class="alert alert-info small mb-3">
                    <i class="fas fa-info-circle mr-1"></i> Lampirkan file nota/kwitansi resmi susulan pada transaksi ini. File akan otomatis ditambahkan ke daftar bukti tanpa mengubah nominal transaksi.
                </div>
                <div class="form-group">
                    <label class="font-weight-bold small">Nomor Transaksi BKK</label>
                    <input type="text" id="ns_no" class="form-control font-weight-bold" readonly>
                </div>
                <div class="form-group">
                    <label class="font-weight-bold small">Pilih File Nota Susulan (JPG, PNG, PDF) <span class="text-danger">*</span></label>
                    <input type="file" name="nota_susulan[]" class="form-control-file border p-2 rounded" multiple required accept=".jpg,.jpeg,.png,.pdf">
                    <small class="text-muted">Bisa memilih lebih dari satu file (maks 5MB per file).</small>
                </div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-light" data-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-primary font-weight-bold"><i class="fas fa-upload mr-1"></i> Unggah Nota Susulan</button>
            </div>
        </form>
    </div>
</div>

<?php
if ($layout_dir && file_exists($layout_dir . '/footer.php'))    include $layout_dir . '/footer.php';
if ($layout_dir && file_exists($layout_dir . '/footer_js.php')) include $layout_dir . '/footer_js.php';
?>

<!-- Options items untuk dropdown rincian akun -->
<script>
const budgetItems = <?= json_encode(array_map(function($it) use ($real_by_detail) {
    $it_id = (int)$it['id_detail'];
    $item_reals = $real_by_detail[$it_id] ?? [];
    $it_bkk = 0;
    $it_bkm = 0;
    $it_pending = 0;
    foreach ($item_reals as $r) {
        if ($r['status'] === 'Disetujui' && ($r['delete_status'] ?? 'None') !== 'Approved') {
            if (($r['jenis_transaksi'] ?? 'BKK') === 'BKM') {
                $it_bkm += (float)($r['uang_kembali'] ?: $r['nominal_realisasi']);
            } else {
                $it_bkk += (float)$r['nominal_realisasi'];
            }
        } elseif ($r['status'] === 'Menunggu Approval' && ($r['jenis_transaksi'] ?? 'BKK') === 'BKK' && ($r['delete_status'] ?? 'None') !== 'Approved') {
            $it_pending += (float)$r['nominal_realisasi'];
        }
    }
    $it_app = max(0, $it_bkk - $it_bkm);
    $sisa = max(0, (float)$it['total'] - $it_app);
    return [
        'id' => $it['id_detail'],
        'rincian' => $it['rincian'],
        'kategori' => $it['category_name'],
        'kode' => $it['category_code'],
        'total' => (float)$it['total'],
        'terpakai' => $it_app,
        'pending' => $it_pending,
        'sisa' => $sisa
    ];
}, $items)) ?>;

const NON_BUDGET_CATEGORIES = <?= json_encode(array_map(function($c) {
    return [
        'id'   => (int)$c['id_category'],
        'code' => (string)($c['category_code'] ?? ''),
        'name' => (string)$c['category_name'],
    ];
}, $nb_categories), JSON_UNESCAPED_UNICODE) ?>;

const APPROVED_PPX_NON_BUDGET = <?= json_encode($approved_ppx_non_budget, JSON_UNESCAPED_UNICODE) ?>;
const BKM_NON_BUDGET_REFS = <?= json_encode($bkm_non_budget_refs, JSON_UNESCAPED_UNICODE) ?>;

let currentJenis = 'BKK';
let kasHasExistingBukti = false;
const CAN_INPUT_BKK = <?= $canInputBkk ? 'true' : 'false' ?>;
const HAS_BKM_ANGGARAN_BESAR = <?= $hasBkmAnggaranBesar ? 'true' : 'false' ?>;
const TOTAL_PAGU_BUDGET_NOW = <?= json_encode((float)$total_alokasi_budget) ?>;
const BKM_BESAR_NOW = <?= json_encode((float)$bkm_anggaran_besar_total) ?>;

function switchKasTab(jenis, preserveRows) {
    if (jenis === 'BKK' && !CAN_INPUT_BKK) {
        if (!preserveRows) {
            showAlert('Silakan masukkan BKM penerimaan kas (Anggaran Kas Besar / Kas Kecil GA / Non Budget) beserta bukti terlebih dahulu sebelum melakukan realisasi (BKK).', 'warning');
        }
        jenis = 'BKM';
    }

    const prevJenis = currentJenis;
    currentJenis = jenis;
    document.getElementById('kasJenisTransaksi').value = jenis;
    const btnBKK = document.getElementById('btnTabBKK');
    const btnBKM = document.getElementById('btnTabBKM');
    const tbl = document.getElementById('tableKasRincian');
    const lblDibayar = document.getElementById('lblDibayar');
    const inpDibayar = document.getElementById('kasDibayar');
    const selDibayar = document.getElementById('kasDibayarSelect');
    const btnSimpan = document.getElementById('btnSimpanKas');
    const lblSec2 = document.getElementById('lblSection2');
    const thAkun = document.getElementById('thAkun');
    const lblTot = document.getElementById('lblTotalTrans');
    const btnAddRow = document.getElementById('btnAddKasRow');
    const buktiBadge = document.getElementById('kasBuktiBadge');
    const buktiHint = document.getElementById('kasBuktiHint');

    if (!CAN_INPUT_BKK && btnBKK) {
        btnBKK.title = 'Input BKM Anggaran Kas Besar terlebih dahulu untuk mengaktifkan realisasi BKK';
        btnBKK.innerHTML = '<i class="fas fa-lock mr-1"></i> BKK — Bukti Kas Keluar (Terkunci)';
    } else if (btnBKK) {
        btnBKK.title = '';
        btnBKK.innerHTML = 'BKK — Bukti Kas Keluar (Pengeluaran)';
    }

    if (jenis === 'BKK') {
        btnBKK.className = 'kas-tab-btn active-bkk';
        btnBKM.className = 'kas-tab-btn';
        tbl.classList.remove('table-bkm');
        lblDibayar.textContent = 'Dibayar Kepada';
        if (inpDibayar) {
            inpDibayar.style.display = 'block';
            inpDibayar.disabled = false;
            inpDibayar.required = true;
            inpDibayar.placeholder = 'Nama toko / vendor / karyawan';
        }
        if (selDibayar) {
            selDibayar.style.display = 'none';
            selDibayar.disabled = true;
            selDibayar.required = false;
        }
        document.getElementById('kasKeperluan').placeholder = 'Contoh: Pembelian ATK kantor';
        btnSimpan.style.background = '#1e3a8a';
        btnSimpan.style.borderColor = '#1e3a8a';
        if (btnAddRow) btnAddRow.style.display = 'inline-block';
        if (buktiBadge) {
            buktiBadge.className = 'badge badge-light border text-muted font-weight-normal ml-1';
            buktiBadge.textContent = 'Opsional';
        }
        if (buktiHint) {
            buktiHint.innerHTML = 'Klik atau tarik file ke sini (foto JPG/PNG atau PDF, boleh lebih dari satu) — boleh dikosongkan dan menyusul lewat tombol <strong>Nota Susulan</strong>';
        }
        if (lblSec2) lblSec2.textContent = '2. Rincian Biaya / Akun yang Dibiayai';
        if (thAkun) thAkun.textContent = 'Akun Biaya yang Dikeluarkan (Memotong Anggaran)';
        if (lblTot) lblTot.textContent = 'Total Pengeluaran (BKK):';
    } else {
        btnBKM.className = 'kas-tab-btn active-bkm';
        btnBKK.className = 'kas-tab-btn';
        tbl.classList.add('table-bkm');
        lblDibayar.textContent = 'Diterima Dari';
        if (inpDibayar) {
            inpDibayar.style.display = 'none';
            inpDibayar.disabled = true;
            inpDibayar.required = false;
        }
        if (selDibayar) {
            selDibayar.style.display = 'block';
            selDibayar.disabled = false;
            selDibayar.required = true;
        }
        document.getElementById('kasKeperluan').placeholder = 'Contoh: Penerimaan dana anggaran berjalan';
        btnSimpan.style.background = '#047857';
        btnSimpan.style.borderColor = '#047857';
        if (btnAddRow) btnAddRow.style.display = 'none';
        if (buktiBadge) {
            buktiBadge.className = 'badge badge-danger font-weight-bold ml-1';
            buktiBadge.textContent = 'Wajib';
        }
        if (buktiHint) {
            buktiHint.innerHTML = 'Klik atau tarik file bukti transfer / kwitansi ke sini (JPG/PNG/PDF, <strong>wajib diunggah</strong>)';
        }
        if (lblSec2) lblSec2.textContent = '2. Kategori';
        if (thAkun) thAkun.textContent = 'Kategori';
        if (lblTot) lblTot.textContent = 'Total Kas Masuk (BKM):';
    }

    if (!preserveRows && prevJenis !== jenis) {
        $('#tbodyKasRincian .select-akun').each(function() {
            if ($(this).data('select2')) {
                $(this).select2('destroy');
            }
        });
        document.getElementById('tbodyKasRincian').innerHTML = '';
        addKasRow('');
    }
}

function openKasModal(jenis, presetItemId) {
    document.getElementById('formTransaksiKas').reset();
    document.getElementById('kasIdRealDetail').value = '0';
    document.getElementById('kasSubmitAction').value = 'submit';
    document.getElementById('kasOldNominal').value = '0';
    document.getElementById('kasOldStatus').value = '';
    document.getElementById('kasOldItemId').value = '0';
    document.getElementById('kasFilePreview').innerHTML = '';
    kasHasExistingBukti = false;

    // Destroy instance Select2 lama jika ada
    $('#tbodyKasRincian .select-akun').each(function() {
        if ($(this).data('select2')) {
            $(this).select2('destroy');
        }
    });
    document.getElementById('tbodyKasRincian').innerHTML = '';
    document.getElementById('kasTanggal').value = '<?= date('Y-m-d') ?>';
    const inpKepReset = document.getElementById('kasKeperluan');
    if (inpKepReset) inpKepReset.removeAttribute('data-autofill-ppx');

    const targetJenis = (!CAN_INPUT_BKK && (!jenis || jenis === 'BKK')) ? 'BKM' : (jenis || 'BKK');
    switchKasTab(targetJenis, true);

    if (targetJenis === 'BKM') {
        const defaultKat = !CAN_INPUT_BKK ? 'Anggaran Kas Besar' : '';
        const selDib = document.getElementById('kasDibayarSelect');
        if (selDib) selDib.value = defaultKat;
        addKasRow(defaultKat);
    } else {
        addKasRow(presetItemId || 0);
    }

    $('#modalInputKas').modal('show');
}

function syncBkmCategoryFromSource(presetPpxRef) {
    const selDib = document.getElementById('kasDibayarSelect');
    const kat = selDib ? selDib.value : '';
    const hiddenKat = document.getElementById('bkmKategoriHidden');
    const badgeKat = document.getElementById('bkmKategoriAutoLabel');
    if (hiddenKat) hiddenKat.value = kat;
    if (badgeKat) {
        badgeKat.innerHTML = kat
            ? `<span class="badge badge-success px-2 py-1" style="font-size:12px;">${escHtmlKas(kat)}</span>`
            : `<span class="text-muted small font-italic">Mengikuti pilihan "Diterima Dari"</span>`;
    }
    const ppxWrap = document.getElementById('bkmNonBudgetPpxWrap');
    const selPpx  = document.getElementById('selectBkmNoPpx');
    if (ppxWrap) {
        if (kat === 'Non Budget') {
            ppxWrap.style.display = 'block';
            if (selPpx) {
                if (presetPpxRef && !Array.from(selPpx.options).some(o => o.value === presetPpxRef)) {
                    const extraOpt = document.createElement('option');
                    extraOpt.value = presetPpxRef;
                    extraOpt.textContent = presetPpxRef + ' (Pengajuan PPX Terkait)';
                    selPpx.appendChild(extraOpt);
                }
                if (presetPpxRef) selPpx.value = presetPpxRef;
                selPpx.required = true;
            }
        } else {
            ppxWrap.style.display = 'none';
            if (selPpx) {
                selPpx.required = false;
                selPpx.value = '';
            }
        }
    }
}

function onBkmPpxRefChange() {
    const selPpx = document.getElementById('selectBkmNoPpx');
    if (!selPpx || !selPpx.value) return;
    const ppx = APPROVED_PPX_NON_BUDGET.find(p => p.no_ppx === selPpx.value);
    if (!ppx) return;

    const inpKep = document.getElementById('kasKeperluan');
    if (inpKep && (!inpKep.value || inpKep.getAttribute('data-autofill-ppx') === '1')) {
        inpKep.value = '[' + ppx.no_ppx + '] ' + ppx.tujuan;
        inpKep.setAttribute('data-autofill-ppx', '1');
    }
    const inpJml = document.querySelector('#tbodyKasRincian .rupiah-kas');
    if (inpJml && (!inpJml.value || inpJml.value === '0' || inpJml.getAttribute('data-autofill-ppx') === '1')) {
        if (ppx.nominal > 0) {
            inpJml.value = formatRupiah(Math.round(ppx.nominal));
            inpJml.setAttribute('data-autofill-ppx', '1');
            calcKasTotal();
        }
    }
}

function addKasRow(selectedId, keteranganVal, jumlahVal, selectedNbCatId, selectedPpxRef) {
    const tbody = document.getElementById('tbodyKasRincian');
    const tr = document.createElement('tr');
    const ketText = keteranganVal || '';
    const jmlText = jumlahVal ? formatRupiah(jumlahVal) : '';

    if (currentJenis === 'BKM') {
        const selDib = document.getElementById('kasDibayarSelect');
        const activeKat = selectedId || (selDib ? selDib.value : '') || '';
        if (selDib && activeKat && selDib.value !== activeKat) {
            selDib.value = activeKat;
        }

        let ppxBoxHtml = '<div id="bkmNonBudgetPpxWrap" class="mt-2 p-2 rounded border" style="display:none; background:#fffbeb; border-color:#fde68a !important;">';
        ppxBoxHtml += '<label class="small font-weight-bold text-dark mb-1 d-block"><i class="fas fa-file-signature mr-1 text-warning"></i> No. Pengajuan PPX yang Disetujui <span class="text-danger">*</span></label>';
        if (APPROVED_PPX_NON_BUDGET.length > 0 || selectedPpxRef) {
            ppxBoxHtml += '<select name="no_ppx_ref" id="selectBkmNoPpx" class="form-control form-control-sm font-weight-bold" onchange="onBkmPpxRefChange()">';
            ppxBoxHtml += '<option value="">-- Pilih Pengajuan PPX (Uang Muka / Selesai) --</option>';
            APPROVED_PPX_NON_BUDGET.forEach(p => {
                const psel = (selectedPpxRef && p.no_ppx === selectedPpxRef) ? 'selected' : '';
                ppxBoxHtml += `<option value="${escHtmlKas(p.no_ppx)}" ${psel}>[${escHtmlKas(p.no_ppx)}] ${escHtmlKas(p.tujuan)} — Rp ${formatRupiah(Math.round(p.nominal))} (${escHtmlKas(p.tanggal)}, ${escHtmlKas(p.status)})</option>`;
            });
            ppxBoxHtml += '</select>';
            ppxBoxHtml += '<small class="text-muted d-block mt-1">BKM Non Budget wajib mengacu pada Pengajuan PPX yang sudah disetujui.</small>';
        } else {
            ppxBoxHtml += '<div class="small text-danger font-weight-bold mb-1"><i class="fas fa-exclamation-triangle mr-1"></i> Belum ada Pengajuan PPX Non-Budget yang disetujui (Uang Muka / Selesai).</div>';
            ppxBoxHtml += '<a href="../z_pengajuan_ppx/add.php" target="_blank" class="btn btn-xs btn-warning text-dark font-weight-bold py-1 px-2" style="font-size:11px;"><i class="fas fa-plus mr-1"></i> Buat Pengajuan PPX Dulu</a>';
        }
        ppxBoxHtml += '</div>';

        tr.innerHTML = `
            <td style="min-width: 260px;">
                <input type="hidden" name="bkm_kategori[]" id="bkmKategoriHidden" value="${escHtmlKas(activeKat)}">
                <input type="hidden" name="item_detail_id[]" value="0">
                <input type="hidden" name="non_budget_category_id[]" value="0">
                <div id="bkmKategoriAutoLabel" class="py-1"></div>
                ${ppxBoxHtml}
            </td>
            <td><input type="text" name="item_keterangan[]" class="form-control form-control-sm" placeholder="Keterangan (opsional)" value="${ketText}"></td>
            <td><input type="text" name="item_jumlah[]" class="form-control form-control-sm rupiah-kas text-right font-weight-bold" placeholder="0" value="${jmlText}" oninput="calcKasTotal()" required></td>
            <td class="text-center text-muted small">—</td>
        `;
        tbody.appendChild(tr);
        syncBkmCategoryFromSource(selectedPpxRef || '');
        calcKasTotal();
        return;
    }

    const effSelectedId = selectedId ? String(selectedId) : (!HAS_BKM_ANGGARAN_BESAR ? 'NON_BUDGET' : '');

    let selectHtml = '<select name="item_detail_id[]" class="form-control form-control-sm select-akun" required style="width:100%;">';
    selectHtml += '<option value="">-- Ketik kode / nama untuk mencari --</option>';
    selectHtml += `<option value="NON_BUDGET" ${effSelectedId === 'NON_BUDGET' ? 'selected' : ''}>[+] Di Luar Anggaran / Non-Budget</option>`;

    // Group by category
    const categories = {};
    budgetItems.forEach(it => {
        const cat = it.kategori || 'Umum';
        if (!categories[cat]) categories[cat] = [];
        categories[cat].push(it);
    });

    for (const [catName, catItems] of Object.entries(categories)) {
        selectHtml += `<optgroup label="${escHtmlKas(catName)}">`;
        catItems.forEach(it => {
            const sel = (effSelectedId && String(it.id) === effSelectedId) ? 'selected' : '';
            const dis = (!HAS_BKM_ANGGARAN_BESAR) ? 'disabled' : '';
            const prefix = it.kode ? `[${it.kode}] ` : '';
            selectHtml += `<option value="${it.id}" ${sel} ${dis}>${escHtmlKas(prefix + it.rincian)} (Sisa: Rp ${formatRupiah(it.sisa)})</option>`;
        });
        selectHtml += `</optgroup>`;
    }
    selectHtml += '</select><input type="hidden" name="bkm_kategori[]" value="">';

    let nbCatHtml = '<div class="non-budget-cat-wrap mt-2" style="display:none;">';
    nbCatHtml += '<select name="non_budget_category_id[]" class="form-control form-control-sm select-nb-cat">';
    nbCatHtml += '<option value="">-- Pilih Kategori Biaya Non-Budget --</option>';
    NON_BUDGET_CATEGORIES.forEach(nc => {
        const nsel = (selectedNbCatId && String(nc.id) === String(selectedNbCatId)) ? 'selected' : '';
        nbCatHtml += `<option value="${nc.id}" ${nsel}>${escHtmlKas(nc.name)}</option>`;
    });
    nbCatHtml += '</select>';
    if (BKM_NON_BUDGET_REFS.length > 0) {
        nbCatHtml += '<select name="no_ppx_ref_bkk[]" class="form-control form-control-sm mt-1 select-nb-ppx">';
        nbCatHtml += '<option value="">-- Referensi BKM / PPX Non-Budget (opsional) --</option>';
        BKM_NON_BUDGET_REFS.forEach((br, brIdx) => {
            const bsel = (selectedPpxRef && br.no_ppx === selectedPpxRef) || (!selectedPpxRef && BKM_NON_BUDGET_REFS.length === 1 && brIdx === 0) ? 'selected' : '';
            nbCatHtml += `<option value="${escHtmlKas(br.no_ppx)}" ${bsel}>[${escHtmlKas(br.no_ppx)}] BKM Rp ${formatRupiah(Math.round(br.nominal))}</option>`;
        });
        nbCatHtml += '</select>';
    } else {
        nbCatHtml += '<input type="hidden" name="no_ppx_ref_bkk[]" value="">';
    }
    nbCatHtml += '</div>';

    tr.innerHTML = `
        <td style="min-width: 260px;">
            ${selectHtml}
            ${nbCatHtml}
            <div class="akun-info-box small mt-1" style="display:none;"></div>
        </td>
        <td><input type="text" name="item_keterangan[]" class="form-control form-control-sm" placeholder="Keterangan (opsional)" value="${ketText}"></td>
        <td><input type="text" name="item_jumlah[]" class="form-control form-control-sm rupiah-kas text-right font-weight-bold" placeholder="0" value="${jmlText}" oninput="calcKasTotal()" required></td>
        <td class="text-center">
            <button type="button" class="btn btn-sm btn-link text-danger p-0" onclick="removeKasRow(this)" title="Hapus Baris">
                <i class="fas fa-times fa-lg"></i>
            </button>
        </td>
    `;

    tbody.appendChild(tr);

    // Inisialisasi Select2 pencarian pada elemen select yang baru dibuat
    const $sel = $(tr).find('.select-akun');
    if ($.fn.select2) {
        $sel.select2({
            dropdownParent: $('#modalInputKas'),
            width: '100%',
            placeholder: 'mis. Non-Budget / 5313 / BBM / Listrik',
            allowClear: true
        });
    }

    // Notifikasi Budget / Realisasi / Sisa setelah akun dipilih
    $sel.on('change', function() {
        updateAkunInfo($(this));
    });
    if (effSelectedId) {
        updateAkunInfo($sel);
    }

    calcKasTotal();
}

function updateAkunInfo($sel) {
    const $td = $sel.closest('td');
    const $box = $td.find('.akun-info-box');
    const $nbWrap = $td.find('.non-budget-cat-wrap');
    const $nbSel = $td.find('.select-nb-cat');
    const id = $sel.val();

    if (id === 'NON_BUDGET') {
        $nbWrap.show();
        $nbSel.prop('required', true);
        $box.css({
            background: '#fffbeb',
            border: '1px solid #fde68a',
            borderRadius: '6px',
            padding: '5px 8px',
            color: '#92400e'
        }).html(
            '<i class="fas fa-bolt mr-1 text-warning"></i> <strong>Di Luar Anggaran (Non-Budget):</strong> Pilih kategori biaya di atas. Transaksi ini akan masuk approval <strong>Asmen Finance</strong>.'
        ).show();
        return;
    }

    $nbWrap.hide();
    $nbSel.prop('required', false).val('');
    $td.find('.select-nb-ppx').val('');

    const it = budgetItems.find(b => b.id == id);
    if (!it) {
        $box.hide().html('');
        return;
    }
    const terpakaiPlusPending = it.terpakai + (it.pending || 0);
    const over = it.total > 0 && terpakaiPlusPending > it.total;
    const colorSisa = over ? '#dc2626' : '#0284c7';
    const sisaEfektif = it.total - terpakaiPlusPending;
    $box.css({
        background: over ? '#fef2f2' : '#f8fafc',
        border: '1px solid ' + (over ? '#fecaca' : '#e2e8f0'),
        borderRadius: '6px',
        padding: '4px 8px'
    }).html(
        `<span class="text-muted">Budget:</span> <strong>Rp ${formatRupiah(it.total)}</strong>` +
        ` &nbsp;|&nbsp; <span class="text-muted">Realisasi:</span> <strong>Rp ${formatRupiah(it.terpakai)}</strong>` +
        ((it.pending || 0) > 0 ? ` &nbsp;|&nbsp; <span class="text-muted">Menunggu:</span> <strong style="color:#b45309">Rp ${formatRupiah(it.pending)}</strong>` : '') +
        ` &nbsp;|&nbsp; <span class="text-muted">${over ? 'Kelebihan' : 'Sisa'}:</span> <strong style="color:${colorSisa}">Rp ${formatRupiah(Math.abs(sisaEfektif))}</strong>` +
        (over ? ' <span class="badge badge-danger ml-1">Over Budget</span>' : '')
    ).show();
}

function removeKasRow(btn) {
    const tbody = document.getElementById('tbodyKasRincian');
    if (tbody.children.length <= 1) {
        showAlert('Minimal harus ada 1 baris rincian akun biaya!', 'warning');
        return;
    }
    const tr = btn.closest('tr');
    const $sel = $(tr).find('.select-akun');
    if ($sel.length && $sel.data('select2')) {
        $sel.select2('destroy');
    }
    tr.remove();
    calcKasTotal();
}

function calcKasTotal() {
    let total = 0;
    document.querySelectorAll('.rupiah-kas').forEach(inp => {
        let val = inp.value.replace(/[^0-9]/g, '');
        inp.value = val ? formatRupiah(parseInt(val)) : '';
        total += parseInt(val || 0);
    });
    document.getElementById('kasTotalDisplay').textContent = 'Rp ' + formatRupiah(total);
    return total;
}

// Peringatan Over Budget sebelum simpan (per item & total anggaran) ----------
const NET_APPROVED_BUDGET_NOW     = <?= json_encode((float)$net_approved_budget) ?>;
const TOTAL_PENDING_BKK_NOW       = <?= json_encode((float)$total_pending_bkk_budget) ?>;
const TOTAL_ALOKASI_BUDGET_NOW    = <?= json_encode((float)$total_alokasi_budget) ?>;

function escHtmlKas(str) {
    return String(str || '').replace(/[&<>"']/g, function(m) {
        return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[m];
    });
}

// Pastikan backdrop confirmModal / alertModal tetap berada di bawah modal (1080) & di atas #modalInputKas (1050)
$(document).on('show.bs.modal', '#confirmModal, #alertModal', function() {
    setTimeout(function() {
        var $bds = $('.modal-backdrop');
        if ($bds.length > 1) {
            $bds.last().css('z-index', 1075);
        }
    }, 0);
});
$(document).on('hidden.bs.modal', '#confirmModal, #alertModal', function() {
    if ($('.modal.show').length > 0) {
        $('body').addClass('modal-open');
    }
});

$('#formTransaksiKas').on('submit', function(e) {
    const $form = $(this);
    if ($form.attr('data-confirmed') === '1') {
        $form.removeAttr('data-confirmed');
        return true;
    }

    // Sinkronkan tombol yang men-trigger submit (termasuk via Enter)
    const submitter = e.originalEvent && e.originalEvent.submitter ? e.originalEvent.submitter : null;
    if (submitter && submitter.getAttribute('data-kas-action')) {
        document.getElementById('kasSubmitAction').value = submitter.getAttribute('data-kas-action');
    }

    const jenis = document.getElementById('kasJenisTransaksi').value;
    if (jenis === 'BKM') {
        const selDib = document.getElementById('kasDibayarSelect');
        const katVal = selDib ? selDib.value : '';
        if (!katVal) {
            e.preventDefault();
            showAlert('Silakan pilih Diterima Dari / Kategori terlebih dahulu!', 'warning');
            return false;
        }
        const hiddenKat = document.getElementById('bkmKategoriHidden');
        if (hiddenKat) hiddenKat.value = katVal;

        if (katVal === 'Non Budget') {
            const selPpx = document.getElementById('selectBkmNoPpx');
            if (!selPpx || !selPpx.value) {
                e.preventDefault();
                showAlert('Untuk BKM Non Budget, wajib memilih Nomor Pengajuan PPX yang sudah disetujui terlebih dahulu!', 'warning');
                return false;
            }
        }

        const fileInput = document.getElementById('kasFileInput');
        if ((!fileInput || !fileInput.files || fileInput.files.length === 0) && !kasHasExistingBukti) {
            e.preventDefault();
            showAlert('Bukti nota / kwitansi wajib diunggah untuk transaksi BKM!', 'warning');
            return false;
        }
        return true;
    }

    const totalTransaksi = calcKasTotal();
    const oldNominal = parseInt(document.getElementById('kasOldNominal').value, 10) || 0;
    const oldStatus  = document.getElementById('kasOldStatus').value || '';
    const oldItemId  = document.getElementById('kasOldItemId').value || '0';
    const deductOld  = (oldStatus === 'Disetujui' || oldStatus === 'Menunggu Approval') ? oldNominal : 0;

    // Hitung akumulasi input per item rincian & cek baris Non-Budget
    const inputByItem = {};
    let hasNonBudgetRow = false;
    let nonBudgetMissingCat = false;
    let nonBudgetTotalNom = 0;
    document.querySelectorAll('#tbodyKasRincian tr').forEach(tr => {
        const sel = tr.querySelector('.select-akun');
        const nbSel = tr.querySelector('.select-nb-cat');
        const inp = tr.querySelector('.rupiah-kas');
        if (!sel || !inp) return;
        const detId = String(sel.value || '');
        const rawAmt = parseInt((inp.value || '').replace(/[^0-9]/g, ''), 10) || 0;
        if (detId === 'NON_BUDGET') {
            hasNonBudgetRow = true;
            if (!nbSel || !nbSel.value) nonBudgetMissingCat = true;
            nonBudgetTotalNom += rawAmt;
        } else if (detId && rawAmt > 0) {
            inputByItem[detId] = (inputByItem[detId] || 0) + rawAmt;
        }
    });

    if (nonBudgetMissingCat) {
        e.preventDefault();
        showAlert('Silakan pilih Kategori Biaya Non-Budget untuk pengeluaran di luar anggaran!', 'warning');
        return false;
    }

    const overItems = [];
    for (const [detId, addNom] of Object.entries(inputByItem)) {
        const it = budgetItems.find(b => String(b.id) === detId);
        if (!it || it.total <= 0) continue;
        let usedBase = (it.terpakai || 0) + (it.pending || 0);
        if (deductOld > 0 && detId === String(oldItemId)) {
            usedBase = Math.max(0, usedBase - deductOld);
        }
        const proyeksiItem = usedBase + addNom;
        if (proyeksiItem > it.total) {
            overItems.push({
                rincian: it.rincian,
                alokasi: it.total,
                sudahDanPending: usedBase,
                inputBaru: addNom,
                proyeksi: proyeksiItem,
                kelebihan: proyeksiItem - it.total
            });
        }
    }

    const totalUsedBase = Math.max(0, (NET_APPROVED_BUDGET_NOW + TOTAL_PENDING_BKK_NOW) - deductOld);
    const proyeksiTotal = totalUsedBase + totalTransaksi;
    const isTotalOver   = (TOTAL_ALOKASI_BUDGET_NOW > 0 && proyeksiTotal > TOTAL_ALOKASI_BUDGET_NOW);

    if (hasNonBudgetRow || overItems.length > 0 || isTotalOver) {
        e.preventDefault();
        const details = [];
        if (hasNonBudgetRow) {
            details.push(
                '&bull; <strong>Pengeluaran Di Luar Anggaran (Non-Budget)</strong>: Nominal <strong>Rp ' + formatRupiah(nonBudgetTotalNom) + '</strong> ' +
                '<span class="badge badge-warning text-dark ml-1">Perlu Approval Asmen</span>'
            );
        }
        overItems.forEach(ov => {
            details.push(
                '&bull; <strong>' + escHtmlKas(ov.rincian) + '</strong>: Alokasi Rp ' + formatRupiah(ov.alokasi) +
                ', proyeksi terpakai menjadi <strong>Rp ' + formatRupiah(ov.proyeksi) + '</strong> ' +
                '<span class="text-danger font-weight-bold">(lebih Rp ' + formatRupiah(ov.kelebihan) + ')</span>'
            );
        });
        if (isTotalOver) {
            const lebihTot = proyeksiTotal - TOTAL_ALOKASI_BUDGET_NOW;
            details.push(
                '&bull; <strong>Total Anggaran Bulanan</strong>: Alokasi Rp ' + formatRupiah(TOTAL_ALOKASI_BUDGET_NOW) +
                ', proyeksi total menjadi <strong>Rp ' + formatRupiah(proyeksiTotal) + '</strong> ' +
                '<span class="text-danger font-weight-bold">(lebih Rp ' + formatRupiah(lebihTot) + ')</span>'
            );
        }

        const warnTitle = (overItems.length > 0 || isTotalOver) ? 'Peringatan Over Budget' : 'Konfirmasi Non-Budget';
        const msgHtml =
            '<div class="mb-2">Konfirmasi sebelum menyimpan transaksi kas keluar:</div>' +
            '<div class="small p-2 rounded mb-2" style="background:#fef2f2; border:1px solid #fecaca;">' + details.join('<br>') + '</div>' +
            '<div class="small text-muted mb-2">Transaksi di luar anggaran / over budget akan memerlukan persetujuan Asmen Finance.</div>' +
            '<strong>Tetap lanjutkan simpan transaksi?</strong>';

        showConfirm(
            warnTitle,
            msgHtml,
            function() {
                $form.attr('data-confirmed', '1');
                HTMLFormElement.prototype.submit.call($form.get(0));
            },
            null,
            'confirm'
        );
        return false;
    }

    return true;
});

function handleKasFiles(input) {
    const prev = document.getElementById('kasFilePreview');
    prev.innerHTML = '';
    if (!input.files || input.files.length === 0) return;

    if (input.files.length > 10) {
        showAlert('Maksimal 10 file!', 'warning');
        input.value = '';
        return;
    }

    Array.from(input.files).forEach(file => {
        const ext = file.name.split('.').pop().toLowerCase();
        const ic = ['jpg','jpeg','png'].includes(ext) ? 'fa-image' : 'fa-file-pdf';
        const span = document.createElement('span');
        span.className = 'prev-item';
        span.innerHTML = `<i class="fas ${ic}"></i> ${file.name} (${(file.size/1024).toFixed(1)} KB)`;
        prev.appendChild(span);
    });
}

function editKasTransaction(data) {
    document.getElementById('formTransaksiKas').reset();
    document.getElementById('kasIdRealDetail').value = data.id_real_detail;
    document.getElementById('kasTanggal').value = data.tanggal_realisasi || '<?= date('Y-m-d') ?>';
    document.getElementById('kasDibayar').value = data.dibayar_kepada || '';
    document.getElementById('kasKeperluan').value = data.keperluan || data.catatan || '';
    
    $('#tbodyKasRincian .select-akun').each(function() {
        if ($(this).data('select2')) {
            $(this).select2('destroy');
        }
    });
    document.getElementById('tbodyKasRincian').innerHTML = '';

    const isBkm = (data.jenis_transaksi === 'BKM');
    switchKasTab(isBkm ? 'BKM' : 'BKK', true);

    let katVal = data.bkm_kategori || data.dibayar_kepada || '';
    if (katVal === 'Anggaran Besar') katVal = 'Anggaran Kas Besar';
    if (katVal === 'Anggaran GA') katVal = 'Anggaran Kas Kecil GA';
    if (isBkm) {
        const selDib = document.getElementById('kasDibayarSelect');
        if (selDib) selDib.value = katVal;
    }

    const nom = isBkm ? parseInt(data.uang_kembali || 0) : parseInt(data.nominal_realisasi || 0);
    const editDetId = isBkm
        ? katVal
        : ((parseInt(data.id_detail_budget, 10) === 0) ? 'NON_BUDGET' : data.id_detail_budget);
    addKasRow(editDetId, data.catatan, nom, data.id_category_non_budget || '', data.no_ppx_ref || '');
    // Hanya BKK yang memotong anggaran, jadi hanya nominal BKK lama yang perlu dikeluarkan dari proyeksi saat dihitung ulang
    document.getElementById('kasSubmitAction').value = 'submit';
    document.getElementById('kasOldNominal').value = isBkm ? '0' : nom;
    document.getElementById('kasOldStatus').value = isBkm ? '' : (data.status || '');
    document.getElementById('kasOldItemId').value = isBkm ? '0' : (data.id_detail_budget || '0');
    kasHasExistingBukti = !!(data.bukti_files && String(data.bukti_files).trim() !== '');

    // Bukti lama
    const prev = document.getElementById('kasFilePreview');
    prev.innerHTML = '';
    if (data.bukti_files) {
        data.bukti_files.split(',').forEach(bf => {
            bf = bf.trim(); if (!bf) return;
            const a = document.createElement('a');
            a.href = '../uploads/realisasi/' + bf;
            a.target = '_blank';
            a.className = 'bukti-link mr-1';
            a.innerHTML = `<i class="fas fa-paperclip"></i> ${bf}`;
            prev.appendChild(a);
        });
    }

    $('#modalInputKas').modal('show');
}

function formatRupiah(num) {
    return (num || 0).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ".");
}

function openRequestDelete(id, no) {
    $('#req_del_id').val(id);
    $('#req_del_no').val(no || ('ID #' + id));
    $('#modalRequestDelete').modal('show');
}

function openNotaSusulan(id, no) {
    $('#ns_id').val(id);
    $('#ns_no').val(no || ('ID #' + id));
    $('#modalNotaSusulan').modal('show');
}

// Auto-focus kotak pencarian saat Select2 dibuka
$(document).on('select2:open', () => {
    setTimeout(() => {
        const searchField = document.querySelector('.select2-container--open .select2-search__field');
        if (searchField) {
            searchField.focus();
        }
    }, 50);
});
</script>
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
(function() {
    const dailyData = <?= json_encode(array_values($chart_daily)) ?>;
    const dailyLabels = <?= json_encode(range(1, $chart_days_in_month)) ?>;
    const ctx = document.getElementById('chartHarian');
    if (ctx && window.Chart) {
        new Chart(ctx, {
            type: 'bar',
            data: {
                labels: dailyLabels,
                datasets: [{
                    label: 'Pengeluaran Bersih (BKK - BKM)',
                    data: dailyData,
                    backgroundColor: dailyData.map(v => v < 0 ? '#10b981' : '#2563eb'),
                    borderRadius: 3
                }]
            },
            options: {
                responsive: true,
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        callbacks: {
                            label: (ctxItem) => 'Rp ' + new Intl.NumberFormat('id-ID').format(ctxItem.raw)
                        }
                    }
                },
                scales: {
                    x: { title: { display: true, text: 'Tanggal' } },
                    y: {
                        beginAtZero: true,
                        ticks: {
                            callback: (val) => 'Rp ' + new Intl.NumberFormat('id-ID', { notation: 'compact' }).format(val)
                        }
                    }
                }
            }
        });
    }
})();
</script>
</body>
</html>
