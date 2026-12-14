<?php
/**
 * Shared data loader & COA resolver untuk Laporan Realisasi Kas (Petty Cash BKK/BKM).
 */

function report_realisasi_load_data($conn, $auth, array $filters): array {
    $filter_bulan  = trim($filters['bulan'] ?? date('m'));
    $filter_tahun  = trim($filters['tahun'] ?? date('Y'));
    $filter_cabang = trim($filters['cabang'] ?? '');
    $filter_tipe   = trim($filters['tipe_anggaran'] ?? '');
    $filter_jenis  = trim($filters['jenis'] ?? '');
    $filter_status = trim($filters['status'] ?? 'Disetujui');

    $user_id = (int)($_SESSION['id_user'] ?? 0);
    $u_res = mysqli_query($conn, "SELECT id_cabang FROM user_dfm WHERE id_user = $user_id LIMIT 1");
    $u_row = $u_res ? mysqli_fetch_assoc($u_res) : [];
    $user_cabang_id = (int)($u_row['id_cabang'] ?? 0);

    $base_where = ["COALESCE(rd.delete_status, 'None') <> 'Approved'"];
    $vis_cond = $auth->getMonthlyBudgetVisibilityCondition('mb', 'u', 'creator_div_name', $user_cabang_id);
    if ($vis_cond !== '') {
        $base_where[] = $vis_cond;
    }
    if ($filter_cabang !== '') {
        $cab_esc = mysqli_real_escape_string($conn, $filter_cabang);
        $base_where[] = "c.nama_cabang = '$cab_esc'";
    }
    if ($filter_tipe !== '') {
        $tipe_esc = mysqli_real_escape_string($conn, $filter_tipe);
        $base_where[] = "mb.tipe_anggaran = '$tipe_esc'";
    }
    if ($filter_jenis !== '' && in_array($filter_jenis, ['BKK', 'BKM'], true)) {
        $base_where[] = "rd.jenis_transaksi = '" . mysqli_real_escape_string($conn, $filter_jenis) . "'";
    }
    if ($filter_status !== '' && $filter_status !== 'all') {
        $base_where[] = "rd.status = '" . mysqli_real_escape_string($conn, $filter_status) . "'";
    }

    $tahun_int = (int)$filter_tahun;
    $bulan_int = ($filter_bulan !== '' && $filter_bulan !== 'all') ? (int)$filter_bulan : 0;

    // 1. Hitung Saldo Awal sebelum periode yang dipilih (dari transaksi Disetujui sebelumnya)
    $saldo_awal = 0.0;
    $period_start = $bulan_int > 0
        ? sprintf('%04d-%02d-01', $tahun_int, $bulan_int)
        : sprintf('%04d-01-01', $tahun_int);

    if ($filter_jenis === '') {
        $open_where = ["COALESCE(rd.delete_status, 'None') <> 'Approved'", "rd.status = 'Disetujui'", "rd.tanggal_realisasi < '$period_start'"];
        if ($vis_cond !== '') $open_where[] = $vis_cond;
        if ($filter_cabang !== '') $open_where[] = "c.nama_cabang = '" . mysqli_real_escape_string($conn, $filter_cabang) . "'";
        if ($filter_tipe !== '') $open_where[] = "mb.tipe_anggaran = '" . mysqli_real_escape_string($conn, $filter_tipe) . "'";

        $q_open = mysqli_query($conn, "
            SELECT
                COALESCE(SUM(CASE WHEN rd.jenis_transaksi = 'BKM' THEN (CASE WHEN rd.uang_kembali > 0 THEN rd.uang_kembali ELSE rd.nominal_realisasi END) ELSE 0 END), 0) AS tot_in,
                COALESCE(SUM(CASE WHEN rd.jenis_transaksi = 'BKK' THEN rd.nominal_realisasi ELSE 0 END), 0) AS tot_out
            FROM ppx_realisasi_detail2 rd
            JOIN ppx_monthly_budget mb ON rd.id_budget = mb.id_budget
            LEFT JOIN user_dfm u ON mb.created_by = u.id_user
            LEFT JOIN divisi creator_div_name ON u.divisi = creator_div_name.id_divisi
            LEFT JOIN master_cabang c ON u.id_cabang = c.id_cabang
            WHERE " . implode(' AND ', $open_where)
        );
        if ($q_open && $ro = mysqli_fetch_assoc($q_open)) {
            $saldo_awal = (float)$ro['tot_in'] - (float)$ro['tot_out'];
        }
    }

    // 2. Query transaksi pada periode yang dipilih
    $period_where = $base_where;
    $period_where[] = "YEAR(rd.tanggal_realisasi) = $tahun_int";
    if ($bulan_int > 0) {
        $period_where[] = "MONTH(rd.tanggal_realisasi) = $bulan_int";
    }
    $where_sql = implode(' AND ', $period_where);

    $sql = "
        SELECT
            rd.*,
            mb.budget_name,
            mb.tipe_anggaran,
            mb.budget_type,
            COALESCE(u_creator.nama_user, u.nama_user) AS pic_name,
            COALESCE(c.nama_cabang, 'Pusat') AS cabang_name,
            mbd.rincian AS item_rincian,
            mbd.qty AS item_qty,
            bc.category_code,
            bc.category_name,
            (
                SELECT coa_d.kode_akun
                FROM acc_jurnal_detail jd
                JOIN acc_coa coa_d ON jd.id_coa = coa_d.id_coa
                WHERE jd.id_jurnal = rd.id_jurnal AND jd.posisi = 'Debit'
                ORDER BY jd.id_jurnal_detail ASC LIMIT 1
            ) AS jurnal_kode_akun,
            (
                SELECT coa_d.nama_akun
                FROM acc_jurnal_detail jd
                JOIN acc_coa coa_d ON jd.id_coa = coa_d.id_coa
                WHERE jd.id_jurnal = rd.id_jurnal AND jd.posisi = 'Debit'
                ORDER BY jd.id_jurnal_detail ASC LIMIT 1
            ) AS jurnal_nama_akun
        FROM ppx_realisasi_detail2 rd
        JOIN ppx_monthly_budget mb ON rd.id_budget = mb.id_budget
        LEFT JOIN user_dfm u ON mb.created_by = u.id_user
        LEFT JOIN user_dfm u_creator ON rd.created_by = u_creator.id_user
        LEFT JOIN divisi creator_div_name ON u.divisi = creator_div_name.id_divisi
        LEFT JOIN master_cabang c ON u.id_cabang = c.id_cabang
        LEFT JOIN ppx_monthly_budget_item_detail mbd ON rd.id_detail_budget = mbd.id
        LEFT JOIN ppx_budget_category bc ON COALESCE(mbd.id_category, rd.id_category_non_budget) = bc.id_category
        WHERE $where_sql
        ORDER BY rd.tanggal_realisasi ASC, rd.id_real_detail ASC
    ";

    $res = mysqli_query($conn, $sql);
    if (!$res) {
        die("Query Error: " . mysqli_error($conn));
    }

    // Cache lookup COA untuk fallback jika belum ada jurnal
    $coa_beban_list = [];
    $coa_kas_list = [];
    $q_coa = mysqli_query($conn, "SELECT kode_akun, nama_akun, kategori_akun FROM acc_coa WHERE status = 'Aktif' AND is_header = 0 ORDER BY kode_akun ASC");
    if ($q_coa) {
        while ($cc = mysqli_fetch_assoc($q_coa)) {
            if (strpos($cc['kode_akun'], '1101') === 0 || strpos($cc['kode_akun'], '1102') === 0) {
                $coa_kas_list[] = $cc;
            } elseif ($cc['kategori_akun'] === 'Beban Operasional') {
                $coa_beban_list[] = $cc;
            }
        }
    }

    $rows = [];
    $running_saldo = $saldo_awal;
    $tot_masuk = 0.0;
    $tot_keluar = 0.0;
    $no_trx = 1;

    // Jika ada Saldo Awal dari bulan sebelumnya, tampilkan sebagai baris #1 seperti template Excel
    if (abs($saldo_awal) > 0.001) {
        $daftar_bulan_nama = [
            1=>'Januari',2=>'Februari',3=>'Maret',4=>'April',5=>'Mei',6=>'Juni',
            7=>'Juli',8=>'Agustus',9=>'September',10=>'Oktober',11=>'November',12=>'Desember'
        ];
        $lbl_per = ($bulan_int > 0 ? $daftar_bulan_nama[$bulan_int] . ' ' : '') . $tahun_int;
        $rows[] = [
            'is_opening'       => true,
            'no_trx'           => $no_trx++,
            'no_realisasi'     => '-',
            'tanggal'          => $period_start,
            'tanggal_disp'     => date('d M y', strtotime($period_start)),
            'no_akun'          => '',
            'nama_akun'        => '',
            'deskripsi'        => 'Saldo Awal ' . $lbl_per,
            'pic'              => 'Finance',
            'cabang'           => $filter_cabang ?: 'Semua Cabang',
            'lawan_transaksi'  => $filter_tipe ?: 'Saldo Periode Sebelumnya',
            'qty'              => 1,
            'harga'            => abs($saldo_awal),
            'total_harga'      => abs($saldo_awal),
            'rutin'            => 'Rutin',
            'mk'               => $saldo_awal >= 0 ? 'M' : 'K',
            'kas_masuk'        => $saldo_awal >= 0 ? $saldo_awal : 0.0,
            'kas_keluar'       => $saldo_awal < 0 ? abs($saldo_awal) : 0.0,
            'saldo'            => $saldo_awal,
            'status'           => 'Disetujui',
        ];
    }

    while ($r = mysqli_fetch_assoc($res)) {
        $is_bkm = ($r['jenis_transaksi'] === 'BKM');
        $nom = $is_bkm
            ? (float)($r['uang_kembali'] > 0 ? $r['uang_kembali'] : $r['nominal_realisasi'])
            : (float)$r['nominal_realisasi'];

        $kas_masuk  = $is_bkm ? $nom : 0.0;
        $kas_keluar = $is_bkm ? 0.0 : $nom;

        // Hanya transaksi Disetujui (atau jika filter memang semua/menunggu) yang menggerakkan saldo berjalan
        $running_saldo += ($kas_masuk - $kas_keluar);
        $tot_masuk  += $kas_masuk;
        $tot_keluar += $kas_keluar;

        // Resolve NO AKUN & NAMA AKUN
        $no_akun   = $r['jurnal_kode_akun'] ?? '';
        $nama_akun = $r['jurnal_nama_akun'] ?? '';
        if ($no_akun === '') {
            if ($is_bkm) {
                $kw = strtolower($r['cabang_name'] ?? '');
                foreach ($coa_kas_list as $ck) {
                    if ($kw !== '' && stripos($ck['nama_akun'], $kw) !== false) {
                        $no_akun = $ck['kode_akun'];
                        $nama_akun = $ck['nama_akun'];
                        break;
                    }
                }
                if ($no_akun === '' && !empty($coa_kas_list)) {
                    $no_akun = $coa_kas_list[0]['kode_akun'];
                    $nama_akun = $coa_kas_list[0]['nama_akun'];
                }
            } else {
                $cat_kw = trim((string)($r['category_name'] ?? ''));
                if ($cat_kw !== '') {
                    foreach ($coa_beban_list as $cb) {
                        if (stripos($cb['nama_akun'], $cat_kw) !== false) {
                            $no_akun = $cb['kode_akun'];
                            $nama_akun = $cb['nama_akun'];
                            break;
                        }
                    }
                }
                if ($no_akun === '') {
                    $no_akun = $r['category_code'] ?: '-';
                    $nama_akun = $r['category_name'] ?: ($r['bkm_kategori'] ?: 'Biaya Operasional');
                }
            }
        }

        // Deskripsi
        $desk = trim((string)($r['keperluan'] ?: $r['catatan'] ?: ''));
        if (!empty($r['item_rincian']) && stripos($desk, $r['item_rincian']) === false) {
            $desk = $desk !== '' ? ($r['item_rincian'] . ' — ' . $desk) : $r['item_rincian'];
        }
        if ($desk === '') {
            $desk = $r['budget_name'] ?: $r['no_realisasi'];
        }

        $is_non_rutin = (($r['bkm_kategori'] ?? '') === 'Non Budget')
            || (!$is_bkm && (int)($r['id_detail_budget'] ?? 0) === 0);

        $rows[] = [
            'is_opening'       => false,
            'no_trx'           => $no_trx++,
            'no_realisasi'     => $r['no_realisasi'],
            'tanggal'          => $r['tanggal_realisasi'],
            'tanggal_disp'     => !empty($r['tanggal_realisasi']) ? date('d M y', strtotime($r['tanggal_realisasi'])) : '-',
            'no_akun'          => $no_akun,
            'nama_akun'        => $nama_akun,
            'deskripsi'        => $desk,
            'pic'              => $r['pic_name'] ?: '-',
            'cabang'           => $r['cabang_name'] ?: '-',
            'lawan_transaksi'  => $r['dibayar_kepada'] ?: '-',
            'qty'              => 1,
            'harga'            => $nom,
            'total_harga'      => $nom,
            'rutin'            => $is_non_rutin ? 'Non Rutin' : 'Rutin',
            'mk'               => $is_bkm ? 'M' : 'K',
            'kas_masuk'        => $kas_masuk,
            'kas_keluar'       => $kas_keluar,
            'saldo'            => $running_saldo,
            'status'           => $r['status'],
        ];
    }

    return [
        'rows'       => $rows,
        'saldo_awal' => $saldo_awal,
        'tot_masuk'  => $tot_masuk,
        'tot_keluar' => $tot_keluar,
        'saldo_akhir'=> $running_saldo,
    ];
}
