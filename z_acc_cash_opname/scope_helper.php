<?php
/**
 * Helper scoping & integrasi Mutasi Upload untuk modul Cash Opname Mingguan.
 * Sepenuhnya dikendalikan permission Administrator (tanpa hardcode user/role).
 */

function cash_opname_has_global_access(AuthHelper $auth): bool {
    return $auth->isSuperAdmin()
        || $auth->hasPermission('acc_cash_opname', 'approve')
        || $auth->hasPermission('acc_mutasi_bank', 'read');
}

function cash_opname_get_user_cabang_ppx($conn, int $user_id): ?array {
    if ($user_id <= 0) return null;
    $sql = "
        SELECT pmc.id_cabang_ppx, pmc.kode_cabang, pmc.nama_cabang
        FROM user_dfm u
        LEFT JOIN master_cabang mc ON u.id_cabang = mc.id_cabang
        JOIN ppx_master_cabang pmc ON (pmc.id_cabang_asset = u.id_cabang OR pmc.nama_cabang = mc.nama_cabang)
        WHERE u.id_user = $user_id AND pmc.status = 'Aktif'
        LIMIT 1
    ";
    $q = mysqli_query($conn, $sql);
    if ($q && $row = mysqli_fetch_assoc($q)) {
        return $row;
    }
    return null;
}

function cash_opname_resolve_cabang_id(array $cabang_list, int $explicit_id, string $haystack = ''): int {
    if ($explicit_id > 0) return $explicit_id;
    if ($haystack !== '') {
        foreach ($cabang_list as $cb) {
            $nama = trim((string)($cb['nama_cabang'] ?? ''));
            if ($nama !== '' && stripos($haystack, $nama) !== false) {
                return (int)$cb['id_cabang_ppx'];
            }
        }
    }
    return 0;
}

function cash_opname_get_mutasi_uploads($conn, ?array $limit_cabang = null): array {
    $where = ["1=1"];
    if ($limit_cabang !== null) {
        $cid = (int)$limit_cabang['id_cabang_ppx'];
        $cname = mysqli_real_escape_string($conn, $limit_cabang['nama_cabang']);
        $where[] = "(mu.id_cabang_ppx = $cid OR coa.id_cabang_ppx = $cid OR coa.nama_akun LIKE '%$cname%' OR mu.nama_kas_cabang LIKE '%$cname%' OR mu.peruntukan LIKE '%$cname%')";
    }
    $where_sql = implode(' AND ', $where);
    $q = mysqli_query($conn, "
        SELECT mu.id_upload, mu.no_upload, mu.id_coa, mu.id_budget, mu.id_cabang_ppx, mu.nama_kas_cabang,
               mu.periode_awal, mu.periode_akhir, mu.nomor_rekening, mu.nama_bank, mu.cabang_bank,
               mu.atas_nama, mu.peruntukan, mu.total_rows, mu.total_masuk, mu.total_keluar,
               mu.saldo_akhir, mu.created_at,
               coa.kode_akun, coa.nama_akun, coa.id_cabang_ppx AS coa_id_cabang_ppx,
               mb.budget_name, mb.period_month AS budget_period_month, mb.period_year AS budget_period_year,
               mb.tipe_anggaran AS budget_tipe, mb.total_allocation AS budget_total_allocation, mb.status AS budget_status,
               co.id_opname AS linked_id_opname, co.no_opname AS linked_no_opname,
               co.status AS linked_opname_status, co.tanggal_opname AS linked_tanggal_opname
        FROM acc_mutasi_upload mu
        LEFT JOIN acc_coa coa ON mu.id_coa = coa.id_coa
        LEFT JOIN ppx_monthly_budget mb ON mu.id_budget = mb.id_budget
        LEFT JOIN (
            SELECT id_mutasi_upload, MAX(id_opname) AS latest_opname_id
            FROM acc_cash_opname
            WHERE id_mutasi_upload IS NOT NULL AND id_mutasi_upload > 0
            GROUP BY id_mutasi_upload
        ) col ON col.id_mutasi_upload = mu.id_upload
        LEFT JOIN acc_cash_opname co ON co.id_opname = col.latest_opname_id
        WHERE $where_sql
        ORDER BY (co.id_opname IS NOT NULL) ASC,
                 CASE WHEN co.id_opname IS NULL THEN mu.periode_awal END ASC,
                 mu.periode_akhir DESC, mu.created_at DESC, mu.id_upload DESC
    ");
    $list = [];
    if ($q) {
        while ($r = mysqli_fetch_assoc($q)) {
            $list[] = $r;
        }
    }
    return $list;
}

function cash_opname_find_existing_for_upload($conn, int $id_mutasi_upload, int $exclude_id_opname = 0): ?array {
    if ($id_mutasi_upload <= 0) return null;
    $sql = "SELECT id_opname, no_opname, status, tanggal_opname
            FROM acc_cash_opname
            WHERE id_mutasi_upload = $id_mutasi_upload";
    if ($exclude_id_opname > 0) {
        $sql .= " AND id_opname != $exclude_id_opname";
    }
    $sql .= " ORDER BY id_opname DESC LIMIT 1";
    $q = mysqli_query($conn, $sql);
    if ($q && $row = mysqli_fetch_assoc($q)) {
        return $row;
    }
    return null;
}

function cash_opname_get_branch_budgets($conn, ?array $limit_cabang = null): array {
    $where = ["mb.status NOT IN ('Rejected')"];
    if ($limit_cabang !== null) {
        $cid = (int)$limit_cabang['id_cabang_ppx'];
        $where[] = "pmc.id_cabang_ppx = $cid";
    }
    $where_sql = implode(' AND ', $where);
    $q = mysqli_query($conn, "
        SELECT mb.id_budget, mb.budget_name, mb.period_month, mb.period_year, mb.tipe_anggaran,
               mb.total_allocation, mb.status,
               COALESCE(pmc.id_cabang_ppx, 0) AS eff_cab,
               COALESCE(pmc.nama_cabang, mc.nama_cabang, '') AS nama_cabang,
               u.nama_user AS pembuat
        FROM ppx_monthly_budget mb
        JOIN user_dfm u ON mb.created_by = u.id_user
        LEFT JOIN master_cabang mc ON u.id_cabang = mc.id_cabang
        LEFT JOIN ppx_master_cabang pmc ON (pmc.id_cabang_asset = u.id_cabang OR pmc.nama_cabang = mc.nama_cabang)
        WHERE $where_sql
        ORDER BY (mb.status = 'Active') DESC, mb.period_year DESC, mb.period_month DESC, mb.id_budget DESC
    ");
    $list = [];
    if ($q) {
        while ($r = mysqli_fetch_assoc($q)) {
            $list[] = $r;
        }
    }
    return $list;
}

function cash_opname_resolve_mutasi_saldo($conn, int $id_upload, string $tanggal_opname = ''): ?array {
    if ($id_upload <= 0) return null;
    $q = mysqli_query($conn, "
        SELECT mu.*, coa.kode_akun, coa.nama_akun, coa.id_cabang_ppx AS coa_id_cabang_ppx,
               mb.budget_name, mb.period_month AS budget_period_month, mb.period_year AS budget_period_year,
               mb.tipe_anggaran AS budget_tipe, mb.total_allocation AS budget_total_allocation
        FROM acc_mutasi_upload mu
        LEFT JOIN acc_coa coa ON mu.id_coa = coa.id_coa
        LEFT JOIN ppx_monthly_budget mb ON mu.id_budget = mb.id_budget
        WHERE mu.id_upload = $id_upload
        LIMIT 1
    ");
    if (!$q || mysqli_num_rows($q) === 0) return null;
    $up = mysqli_fetch_assoc($q);

    $resolved_cab = (int)($up['id_cabang_ppx'] ?: ($up['coa_id_cabang_ppx'] ?? 0));
    if ($resolved_cab <= 0) {
        $q_pmc = mysqli_query($conn, "SELECT id_cabang_ppx, nama_cabang FROM ppx_master_cabang WHERE status = 'Aktif'");
        if ($q_pmc) {
            $haystack = trim(($up['nama_akun'] ?? '') . ' ' . ($up['nama_kas_cabang'] ?? '') . ' ' . ($up['peruntukan'] ?? ''));
            while ($pmc = mysqli_fetch_assoc($q_pmc)) {
                if (stripos($haystack, $pmc['nama_cabang']) !== false) {
                    $resolved_cab = (int)$pmc['id_cabang_ppx'];
                    break;
                }
            }
        }
    }

    $saldo_efektif = (float)$up['saldo_akhir'];
    $keterangan_saldo = 'Saldo akhir mutasi (' . date('d/m/Y', strtotime($up['periode_awal'])) . ' - ' . date('d/m/Y', strtotime($up['periode_akhir'])) . ')';
    $tanggal_posisi = $up['periode_akhir'];

    if ($tanggal_opname !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal_opname)) {
        $tgl_esc = mysqli_real_escape_string($conn, $tanggal_opname);
        $qd = mysqli_query($conn, "
            SELECT tanggal, saldo_bank, no_urut
            FROM acc_mutasi_upload_detail
            WHERE id_upload = $id_upload AND tanggal IS NOT NULL AND tanggal <= '$tgl_esc'
            ORDER BY tanggal DESC, no_urut DESC, id_detail DESC
            LIMIT 1
        ");
        if ($qd && $det = mysqli_fetch_assoc($qd)) {
            $saldo_efektif = (float)$det['saldo_bank'];
            $tanggal_posisi = $det['tanggal'];
            $keterangan_saldo = 'Saldo mutasi s/d tanggal ' . date('d/m/Y', strtotime($det['tanggal'])) . ' (Baris #' . (int)$det['no_urut'] . ')';
        } elseif ($tanggal_opname < $up['periode_awal']) {
            $keterangan_saldo = 'Tanggal opname sebelum periode mutasi — menggunakan saldo akhir mutasi (' . date('d/m/Y', strtotime($up['periode_akhir'])) . ')';
        }
    }

    $resolved_budget_id = !empty($up['id_budget']) ? (int)$up['id_budget'] : 0;
    $resolved_budget_name = $up['budget_name'] ?? '';
    $resolved_budget_alloc = (float)($up['budget_total_allocation'] ?? 0);
    $resolved_budget_month = (int)($up['budget_period_month'] ?? 0);
    $resolved_budget_year = (int)($up['budget_period_year'] ?? 0);
    if ($resolved_budget_id <= 0 && $resolved_cab > 0) {
        $m_yr = (int)date('Y', strtotime($up['periode_awal']));
        $m_mo = (int)date('n', strtotime($up['periode_awal']));
        $qb = mysqli_query($conn, "
            SELECT mb.id_budget, mb.budget_name, mb.period_month, mb.period_year, mb.total_allocation
            FROM ppx_monthly_budget mb
            JOIN user_dfm u ON mb.created_by = u.id_user
            LEFT JOIN master_cabang mc ON u.id_cabang = mc.id_cabang
            JOIN ppx_master_cabang pmc ON (pmc.id_cabang_asset = u.id_cabang OR pmc.nama_cabang = mc.nama_cabang)
            WHERE pmc.id_cabang_ppx = $resolved_cab
              AND mb.period_year = $m_yr
              AND mb.period_month = $m_mo
              AND mb.status NOT IN ('Draft', 'Rejected')
            ORDER BY (mb.status = 'Active') DESC, mb.id_budget DESC
            LIMIT 1
        ");
        if ($qb && $rb = mysqli_fetch_assoc($qb)) {
            $resolved_budget_id = (int)$rb['id_budget'];
            $resolved_budget_name = $rb['budget_name'];
            $resolved_budget_alloc = (float)$rb['total_allocation'];
            $resolved_budget_month = (int)$rb['period_month'];
            $resolved_budget_year = (int)$rb['period_year'];
        }
    }

    return [
        'id_upload'        => (int)$up['id_upload'],
        'no_upload'        => $up['no_upload'],
        'id_coa'           => $up['id_coa'] ? (int)$up['id_coa'] : null,
        'id_budget'        => $resolved_budget_id > 0 ? $resolved_budget_id : null,
        'budget_name'      => $resolved_budget_name,
        'budget_period_month' => $resolved_budget_month,
        'budget_period_year'  => $resolved_budget_year,
        'budget_total_allocation' => $resolved_budget_alloc,
        'id_cabang_ppx'    => $resolved_cab,
        'kode_akun'        => $up['kode_akun'] ?: '',
        'nama_akun'        => $up['nama_akun'] ?: $up['nama_kas_cabang'],
        'peruntukan'       => $up['peruntukan'] ?: '',
        'nama_bank'        => $up['nama_bank'] ?: '',
        'nomor_rekening'   => $up['nomor_rekening'] ?: '',
        'periode_awal'     => $up['periode_awal'],
        'periode_akhir'    => $up['periode_akhir'],
        'saldo'            => $saldo_efektif,
        'saldo_formatted'  => number_format($saldo_efektif, 0, ',', '.'),
        'tanggal_posisi'   => $tanggal_posisi,
        'keterangan_saldo' => $keterangan_saldo,
    ];
}
