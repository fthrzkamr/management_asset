<?php
/**
 * PPX Helper & Fase 2 Business Logic
 * PT Dua Farma Mahakarsa
 */

if (!function_exists('init_ppx_fase2_db')) {
    function init_ppx_fase2_db($conn) {
        static $initialized = false;
        if ($initialized) return;
        $initialized = true;

        // 1. Table ppx_master_cabang
        $sql_cab = "CREATE TABLE IF NOT EXISTS ppx_master_cabang (
            id_cabang_ppx INT(11) NOT NULL AUTO_INCREMENT,
            kode_cabang VARCHAR(20) NOT NULL UNIQUE,
            nama_cabang VARCHAR(100) NOT NULL,
            id_cabang_asset VARCHAR(10) NULL,
            alamat TEXT NULL,
            telepon VARCHAR(50) NULL,
            status ENUM('Aktif', 'Nonaktif') NOT NULL DEFAULT 'Aktif',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id_cabang_ppx),
            KEY (kode_cabang),
            KEY (id_cabang_asset)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
        @mysqli_query($conn, $sql_cab);

        // Seed default branches if empty
        $chk_seed = @mysqli_query($conn, "SELECT COUNT(*) FROM ppx_master_cabang");
        if ($chk_seed) {
            $cnt_seed = (int)mysqli_fetch_row($chk_seed)[0];
            if ($cnt_seed === 0) {
                $seed_data = [
                    ['kode' => 'JKT', 'nama' => 'Jakarta',     'asset' => 'CAB001'],
                    ['kode' => 'CBN', 'nama' => 'Cibinong',    'asset' => 'CAB002'],
                    ['kode' => 'BKS', 'nama' => 'Bekasi',      'asset' => 'CAB003'],
                    ['kode' => 'MDN', 'nama' => 'Medan',       'asset' => 'CAB004'],
                    ['kode' => 'DPS', 'nama' => 'Bali',        'asset' => 'CAB005'],
                    ['kode' => 'MLG', 'nama' => 'Malang',      'asset' => 'CAB006'],
                    ['kode' => 'SBY', 'nama' => 'Surabaya',    'asset' => 'CAB007'],
                    ['kode' => 'BJM', 'nama' => 'Banjarmasin', 'asset' => 'CAB008'],
                    ['kode' => 'GOR', 'nama' => 'Gorontalo',   'asset' => 'CAB009'],
                    ['kode' => 'PLM', 'nama' => 'Palembang',   'asset' => 'CAB010'],
                ];
                foreach ($seed_data as $s) {
                    @mysqli_query($conn, "INSERT INTO ppx_master_cabang (kode_cabang, nama_cabang, id_cabang_asset) 
                                         VALUES ('{$s['kode']}', '{$s['nama']}', '{$s['asset']}')");
                }
            }
        }

        // 2. Extra columns in ppx_realisasi_detail2
        $cols = [
            'delete_status'       => "ALTER TABLE ppx_realisasi_detail2 ADD COLUMN delete_status ENUM('None','Requested','Approved','Rejected') NOT NULL DEFAULT 'None' AFTER status",
            'delete_reason'       => "ALTER TABLE ppx_realisasi_detail2 ADD COLUMN delete_reason TEXT NULL AFTER delete_status",
            'delete_requested_by' => "ALTER TABLE ppx_realisasi_detail2 ADD COLUMN delete_requested_by INT(11) NULL AFTER delete_reason",
            'delete_requested_at' => "ALTER TABLE ppx_realisasi_detail2 ADD COLUMN delete_requested_at DATETIME NULL AFTER delete_requested_by",
            'delete_approved_by'  => "ALTER TABLE ppx_realisasi_detail2 ADD COLUMN delete_approved_by INT(11) NULL AFTER delete_requested_at",
            'delete_approved_at'  => "ALTER TABLE ppx_realisasi_detail2 ADD COLUMN delete_approved_at DATETIME NULL AFTER delete_approved_by",
            'nota_susulan_files'  => "ALTER TABLE ppx_realisasi_detail2 ADD COLUMN nota_susulan_files TEXT NULL AFTER bukti_files",
            'id_jurnal'             => "ALTER TABLE ppx_realisasi_detail2 ADD COLUMN id_jurnal INT(11) NULL AFTER bukti_files",
            'bkm_kategori'          => "ALTER TABLE ppx_realisasi_detail2 ADD COLUMN bkm_kategori VARCHAR(50) NULL DEFAULT NULL AFTER jenis_transaksi",
            'no_ppx_ref'            => "ALTER TABLE ppx_realisasi_detail2 ADD COLUMN no_ppx_ref VARCHAR(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL DEFAULT NULL AFTER bkm_kategori",
            'id_category_non_budget'=> "ALTER TABLE ppx_realisasi_detail2 ADD COLUMN id_category_non_budget INT(11) NULL DEFAULT NULL AFTER id_detail_budget",
        ];
        foreach ($cols as $col => $alt_sql) {
            $c_res = @mysqli_query($conn, "SHOW COLUMNS FROM ppx_realisasi_detail2 LIKE '$col'");
            if ($c_res && mysqli_num_rows($c_res) === 0) {
                @mysqli_query($conn, $alt_sql);
            }
        }
    }
}

if (!function_exists('get_kode_cabang_ppx')) {
    function get_kode_cabang_ppx($conn, $id_budget, $user_id = null) {
        static $cache = [];
        $cache_key = "b_{$id_budget}_u_{$user_id}";
        if (isset($cache[$cache_key])) return $cache[$cache_key];

        $kode = 'JKT';
        
        $q = mysqli_query($conn, "
            SELECT u.id_cabang, mc.nama_cabang, pmc.kode_cabang AS ppx_kode
            FROM ppx_monthly_budget mb
            JOIN user_dfm u ON mb.created_by = u.id_user
            LEFT JOIN master_cabang mc ON u.id_cabang = mc.id_cabang
            LEFT JOIN ppx_master_cabang pmc ON (pmc.id_cabang_asset = u.id_cabang OR pmc.nama_cabang = mc.nama_cabang)
            WHERE mb.id_budget = " . (int)$id_budget . " LIMIT 1
        ");
        if ($q && $r = mysqli_fetch_assoc($q)) {
            if (!empty($r['ppx_kode'])) {
                $kode = strtoupper($r['ppx_kode']);
            } elseif (!empty($r['nama_cabang'])) {
                $q2 = mysqli_query($conn, "SELECT kode_cabang FROM ppx_master_cabang WHERE nama_cabang LIKE '%" . mysqli_real_escape_string($conn, $r['nama_cabang']) . "%' LIMIT 1");
                if ($q2 && $r2 = mysqli_fetch_assoc($q2)) {
                    $kode = strtoupper($r2['kode_cabang']);
                } else {
                    $kode = strtoupper(substr(preg_replace('/[^a-zA-Z]/', '', $r['nama_cabang']), 0, 3));
                }
            }
        }
        
        $cache[$cache_key] = $kode;
        return $kode;
    }
}

if (!function_exists('generate_no_transaksi_ppx')) {
    function generate_no_transaksi_ppx($conn, $jenis, $id_budget, $tanggal = null) {
        $jenis = in_array(strtoupper($jenis), ['BKK', 'BKM']) ? strtoupper($jenis) : 'BKK';
        $tgl   = !empty($tanggal) ? strtotime($tanggal) : time();
        $dd    = date('d', $tgl);
        $mm    = date('m', $tgl);
        $yyyy  = date('Y', $tgl);

        $kode_cabang = get_kode_cabang_ppx($conn, $id_budget);

        $like_pattern = "{$jenis}/{$kode_cabang}-%/{$yyyy}/{$mm}/%";
        $q = mysqli_query($conn, "SELECT no_realisasi FROM ppx_realisasi_detail2 WHERE no_realisasi LIKE '" . mysqli_real_escape_string($conn, $like_pattern) . "' ORDER BY id_real_detail DESC LIMIT 1");
        $seq = 1;
        if ($q && mysqli_num_rows($q) > 0) {
            $last_no = mysqli_fetch_assoc($q)['no_realisasi'];
            $parts   = explode('/', $last_no);
            $last_seq = end($parts);
            if (is_numeric($last_seq)) {
                $seq = (int)$last_seq + 1;
            }
        }
        $seq_padded = str_pad($seq, 4, '0', STR_PAD_LEFT);
        return "{$jenis}/{$kode_cabang}-{$dd}-{$mm}/{$yyyy}/{$mm}/{$seq_padded}";
    }
}

if (!function_exists('check_realisasi_threshold')) {
    /**
     * Cek apakah transaksi realisasi wajib approval Asmen:
     * 1. Nominal > 5.000.000
     * 2. Over budget (realisasi item melebihi total alokasi item atau alokasi budget)
     */
    function check_realisasi_threshold($conn, $id_budget, $items_input, $jenis = 'BKK') {
        $max_threshold = 5000000; // Rp 5.000.000
        $needs_approval = false;
        $reasons = [];

        $total_transaksi = 0;
        foreach ($items_input as $it) {
            $total_transaksi += (float)($it['nominal'] ?? 0);
        }

        // Cek threshold nominal > 5jt
        if ($total_transaksi > $max_threshold) {
            $needs_approval = true;
            $reasons[] = "Nominal transaksi (Rp " . number_format($total_transaksi, 0, ',', '.') . ") melebihi batas Rp 5.000.000";
        }

        // Cek alokasi per item jika BKK (pengeluaran)
        if ($jenis === 'BKK') {
            foreach ($items_input as $it) {
                $det_id = (int)($it['id_detail'] ?? 0);
                $nom    = (float)($it['nominal'] ?? 0);
                if ($nom <= 0) continue;

                if (!empty($it['is_non_budget']) || $det_id <= 0) {
                    $needs_approval = true;
                    $reasons[] = "Pengeluaran Di Luar Anggaran / Non-Budget (Rp " . number_format($nom, 0, ',', '.') . ") wajib persetujuan Asmen Finance";
                    continue;
                }

                $q_it = mysqli_query($conn, "SELECT total, rincian FROM ppx_monthly_budget_item_detail WHERE id = $det_id LIMIT 1");
                if ($q_it && $r_it = mysqli_fetch_assoc($q_it)) {
                    $alokasi_item = (float)$r_it['total'];

                    // Hitung realisasi saat ini
                    $q_sp = mysqli_query($conn, "
                        SELECT 
                            SUM(CASE WHEN jenis_transaksi = 'BKK' AND status = 'Disetujui' AND COALESCE(delete_status, 'None') <> 'Approved' THEN nominal_realisasi ELSE 0 END) AS spent_bkk,
                            SUM(CASE WHEN jenis_transaksi = 'BKM' AND (bkm_kategori IS NULL OR bkm_kategori = '') AND status = 'Disetujui' AND COALESCE(delete_status, 'None') <> 'Approved' THEN (CASE WHEN uang_kembali > 0 THEN uang_kembali ELSE nominal_realisasi END) ELSE 0 END) AS back_bkm
                        FROM ppx_realisasi_detail2
                        WHERE id_detail_budget = $det_id
                    ");
                    $cur_spent = 0;
                    if ($q_sp && $r_sp = mysqli_fetch_assoc($q_sp)) {
                        $cur_spent = max(0, (float)$r_sp['spent_bkk'] - (float)$r_sp['back_bkm']);
                    }

                    if ($alokasi_item > 0 && ($cur_spent + $nom) > $alokasi_item) {
                        $needs_approval = true;
                        $reasons[] = "Item '{$r_it['rincian']}' over budget (Alokasi: Rp " . number_format($alokasi_item, 0, ',', '.') . ", Terealisasi akan jadi: Rp " . number_format($cur_spent + $nom, 0, ',', '.') . ")";
                    }
                }
            }

            // Cek total budget allocation - jika sudah dialokasikan dari Master Budget, gunakan dana cair aktual (master_allocation)
            // agar realisasi & threshold mengikuti penyaluran bertahap maupun penuh.
            $q_bg = mysqli_query($conn, "SELECT total_allocation, approved_allocation, master_id, master_allocation FROM ppx_monthly_budget WHERE id_budget = " . (int)$id_budget . " LIMIT 1");
            if ($q_bg && $r_bg = mysqli_fetch_assoc($q_bg)) {
                $base_alloc = $r_bg['approved_allocation'] !== null ? (float)$r_bg['approved_allocation'] : (float)$r_bg['total_allocation'];
                $tot_alloc = (!empty($r_bg['master_id']) && (float)$r_bg['master_allocation'] > 0)
                    ? (float)$r_bg['master_allocation']
                    : $base_alloc;
                $q_bg_sp = mysqli_query($conn, "
                    SELECT 
                        SUM(CASE WHEN jenis_transaksi = 'BKK' AND status = 'Disetujui' AND COALESCE(delete_status, 'None') <> 'Approved' THEN nominal_realisasi ELSE 0 END) AS spent_bkk,
                        SUM(CASE WHEN jenis_transaksi = 'BKM' AND (bkm_kategori IS NULL OR bkm_kategori = '') AND status = 'Disetujui' AND COALESCE(delete_status, 'None') <> 'Approved' THEN (CASE WHEN uang_kembali > 0 THEN uang_kembali ELSE nominal_realisasi END) ELSE 0 END) AS back_bkm
                    FROM ppx_realisasi_detail2
                    WHERE id_budget = " . (int)$id_budget
                );
                $cur_tot_spent = 0;
                if ($q_bg_sp && $r_bg_sp = mysqli_fetch_assoc($q_bg_sp)) {
                    $cur_tot_spent = max(0, (float)$r_bg_sp['spent_bkk'] - (float)$r_bg_sp['back_bkm']);
                }
                if ($tot_alloc > 0 && ($cur_tot_spent + $total_transaksi) > $tot_alloc) {
                    $needs_approval = true;
                    $reasons[] = "Total anggaran bulanan over budget (Alokasi: Rp " . number_format($tot_alloc, 0, ',', '.') . ", Terealisasi akan jadi: Rp " . number_format($cur_tot_spent + $total_transaksi, 0, ',', '.') . ")";
                }
            }
        }

        return [
            'needs_approval' => $needs_approval,
            'reasons'        => $reasons
        ];
    }
}

if (!function_exists('recalc_budget_remaining')) {
    /**
     * Hitung ulang total_used, total_remaining pada ppx_monthly_budget serta
     * used_amount dan remaining per kategori pada ppx_monthly_budget_item
     * langsung dari transaksi ppx_realisasi_detail2 yang Disetujui dan tidak dihapus.
     */
    function recalc_budget_remaining($conn, $id_budget) {
        $id_b = (int)$id_budget;
        if ($id_b <= 0) return;

        $q_real_tot = mysqli_query($conn, "
            SELECT
                COALESCE(SUM(CASE WHEN jenis_transaksi = 'BKK' THEN nominal_realisasi ELSE 0 END), 0) AS sum_bkk,
                COALESCE(SUM(CASE WHEN jenis_transaksi = 'BKM' AND (bkm_kategori IS NULL OR bkm_kategori = '') THEN (CASE WHEN uang_kembali > 0 THEN uang_kembali ELSE nominal_realisasi END) ELSE 0 END), 0) AS sum_bkm
            FROM ppx_realisasi_detail2
            WHERE id_budget = $id_b
              AND status = 'Disetujui'
              AND COALESCE(delete_status, 'None') <> 'Approved'
        ");
        $net_used = 0.0;
        if ($q_real_tot && $rt = mysqli_fetch_assoc($q_real_tot)) {
            $net_used = max(0.0, (float)$rt['sum_bkk'] - (float)$rt['sum_bkm']);
        }

        mysqli_query($conn, "UPDATE ppx_monthly_budget
            SET total_used = $net_used,
                total_remaining = (
                    CASE
                        WHEN master_id IS NOT NULL AND master_id <> '' AND master_allocation > 0 THEN master_allocation
                        ELSE COALESCE(approved_allocation, total_allocation)
                    END
                ) - $net_used
            WHERE id_budget = $id_b");

        $cat_used = [];
        $q_cat = mysqli_query($conn, "
            SELECT mbd.id_category,
                   COALESCE(SUM(CASE WHEN rd.jenis_transaksi = 'BKK' THEN rd.nominal_realisasi ELSE 0 END), 0) AS bkk,
                   COALESCE(SUM(CASE WHEN rd.jenis_transaksi = 'BKM' AND (rd.bkm_kategori IS NULL OR rd.bkm_kategori = '') THEN (CASE WHEN rd.uang_kembali > 0 THEN rd.uang_kembali ELSE rd.nominal_realisasi END) ELSE 0 END), 0) AS bkm
            FROM ppx_realisasi_detail2 rd
            JOIN ppx_monthly_budget_item_detail mbd ON rd.id_detail_budget = mbd.id
            WHERE rd.id_budget = $id_b
              AND rd.status = 'Disetujui'
              AND COALESCE(rd.delete_status, 'None') <> 'Approved'
            GROUP BY mbd.id_category
        ");
        if ($q_cat) {
            while ($rc = mysqli_fetch_assoc($q_cat)) {
                $cat_used[(int)$rc['id_category']] = max(0.0, (float)$rc['bkk'] - (float)$rc['bkm']);
            }
        }

        $q_mbi = mysqli_query($conn, "SELECT id_budget_item, id_category, allocation FROM ppx_monthly_budget_item WHERE id_budget = $id_b");
        if ($q_mbi) {
            while ($mi = mysqli_fetch_assoc($q_mbi)) {
                $used_c = $cat_used[(int)$mi['id_category']] ?? 0.0;
                $rem_c  = (float)$mi['allocation'] - $used_c;
                mysqli_query($conn, "UPDATE ppx_monthly_budget_item
                    SET used_amount = $used_c,
                        remaining = $rem_c
                    WHERE id_budget_item = " . (int)$mi['id_budget_item']);
            }
        }
    }
}

if (!function_exists('get_approved_ppx_for_bkm_non_budget')) {
    /**
     * Ambil daftar Pengajuan PPX (ppx_request) yang sudah disetujui / dicairkan ('Uang Muka', 'Done', 'Selesai')
     * dan belum terpakai di BKM Non Budget aktif lain, untuk referensi wajib BKM Non Budget.
     */
    function get_approved_ppx_for_bkm_non_budget($conn, int $owner_user_id, int $exclude_real_detail_id = 0, bool $is_admin = false): array {
        $where = ["pr.status IN ('Uang Muka', 'Done', 'Selesai')"];

        if (!$is_admin && $owner_user_id > 0) {
            $u_q = mysqli_query($conn, "
                SELECT u.id_cabang, mc.nama_cabang
                FROM user_dfm u
                LEFT JOIN master_cabang mc ON u.id_cabang = mc.id_cabang
                WHERE u.id_user = $owner_user_id
                LIMIT 1
            ");
            $u_row = $u_q ? mysqli_fetch_assoc($u_q) : null;
            $conds = ["pr.user_id = $owner_user_id"];
            if ($u_row) {
                $cab_id = trim((string)($u_row['id_cabang'] ?? ''));
                $cab_nm = trim((string)($u_row['nama_cabang'] ?? ''));
                if ($cab_id !== '') {
                    $conds[] = "pr.cabang_user = '" . mysqli_real_escape_string($conn, $cab_id) . "'";
                }
                if ($cab_nm !== '') {
                    $conds[] = "pr.cabang = '" . mysqli_real_escape_string($conn, $cab_nm) . "'";
                }
            }
            $where[] = '(' . implode(' OR ', $conds) . ')';
        }

        $excl_id = (int)$exclude_real_detail_id;
        $where[] = "NOT EXISTS (
            SELECT 1 FROM ppx_realisasi_detail2 rd
            WHERE rd.no_ppx_ref = pr.no_ppx
              AND rd.id_real_detail <> $excl_id
              AND rd.status <> 'Ditolak'
              AND COALESCE(rd.delete_status, 'None') <> 'Approved'
        )";

        $sql = "
            SELECT pr.no_ppx, pr.tanggal_pengajuan, pr.tujuan_pencarian, pr.status, pr.cabang, pr.nama_pic,
                   pr.nominal_ppx, pr.uang_muka, pr.nominal_tf,
                   COALESCE(SUM(prd.total_harga), 0) AS sum_detail
            FROM ppx_request pr
            LEFT JOIN ppx_request_detail prd ON pr.no_ppx = prd.no_ppx
            WHERE " . implode(' AND ', $where) . "
            GROUP BY pr.no_ppx
            ORDER BY pr.tanggal_pengajuan DESC, pr.no_ppx DESC
            LIMIT 100
        ";

        $list = [];
        $res = mysqli_query($conn, $sql);
        if ($res) {
            while ($r = mysqli_fetch_assoc($res)) {
                $parse_num = function($v) {
                    $clean = preg_replace('/[^0-9]/', '', (string)$v);
                    return $clean !== '' ? (float)$clean : 0.0;
                };
                $nom = $parse_num($r['uang_muka'] ?? '');
                if ($nom <= 0) $nom = $parse_num($r['nominal_tf'] ?? '');
                if ($nom <= 0) $nom = $parse_num($r['nominal_ppx'] ?? '');
                if ($nom <= 0) $nom = (float)($r['sum_detail'] ?? 0);

                $list[] = [
                    'no_ppx'   => (string)$r['no_ppx'],
                    'tanggal'  => $r['tanggal_pengajuan'] ? date('d/m/Y', strtotime($r['tanggal_pengajuan'])) : '-',
                    'tujuan'   => (string)($r['tujuan_pencarian'] ?: '-'),
                    'status'   => (string)$r['status'],
                    'cabang'   => (string)($r['cabang'] ?: '-'),
                    'pic'      => (string)($r['nama_pic'] ?: '-'),
                    'nominal'  => $nom,
                ];
            }
        }
        return $list;
    }
}
