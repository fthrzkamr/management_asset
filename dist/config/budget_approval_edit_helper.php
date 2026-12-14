<?php
/**
 * Helper untuk mengedit / menambah / menghapus item rincian anggaran
 * pada tahap approval Asmen Finance dan Manager Finance.
 */

if (!function_exists('budget_approval_get_active_categories')) {
    function budget_approval_get_active_categories($conn): array {
        $cats = [];
        $q = mysqli_query($conn, "SELECT id_category, category_code, category_name FROM ppx_budget_category WHERE is_active = 1 ORDER BY category_name ASC");
        if ($q) {
            while ($r = mysqli_fetch_assoc($q)) {
                $cats[] = $r;
            }
        }
        return $cats;
    }
}

if (!function_exists('budget_approval_get_items')) {
    function budget_approval_get_items($conn, int $id_budget): array {
        $rows = [];
        $stmt = mysqli_prepare($conn, "
            SELECT d.*, bc.category_name, bc.category_code
            FROM ppx_monthly_budget_item_detail d
            LEFT JOIN ppx_budget_category bc ON d.id_category = bc.id_category
            WHERE d.id_budget = ?
            ORDER BY bc.category_name ASC, d.id ASC
        ");
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, 'i', $id_budget);
            mysqli_stmt_execute($stmt);
            $res = mysqli_stmt_get_result($stmt);
            while ($r = mysqli_fetch_assoc($res)) {
                $rows[] = $r;
            }
            mysqli_stmt_close($stmt);
        }
        return $rows;
    }
}

if (!function_exists('budget_approval_parse_rp')) {
    function budget_approval_parse_rp($val): int {
        $digits = preg_replace('/[^\d]/', '', (string)$val);
        return $digits === '' ? 0 : (int)$digits;
    }
}

if (!function_exists('budget_approval_save_items')) {
    /**
     * Menyimpan perubahan (tambah / ubah / hapus) item rincian anggaran
     * dan menyinkronkan ppx_monthly_budget_item + ppx_monthly_budget.
     *
     * @return array ['old_total' => float, 'new_total' => float, 'changed' => bool, 'item_count' => int, 'notes' => string]
     * @throws Exception
     */
    function budget_approval_save_items($conn, int $id_budget, array $items, int $editor_user_id, string $editor_label): array {
        // Ambil header budget saat ini
        $stmt_cur = mysqli_prepare($conn, "
            SELECT id_budget, master_id, total_allocation, approved_allocation, total_used, master_allocation, master_allocated, notes
            FROM ppx_monthly_budget
            WHERE id_budget = ?
            LIMIT 1
        ");
        mysqli_stmt_bind_param($stmt_cur, 'i', $id_budget);
        mysqli_stmt_execute($stmt_cur);
        $cur_budget = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_cur));
        mysqli_stmt_close($stmt_cur);

        if (!$cur_budget) {
            throw new Exception('Data budget tidak ditemukan.');
        }

        // Snapshot item lama untuk deteksi perubahan
        $existing_items = [];
        $stmt_old = mysqli_prepare($conn, "SELECT id, id_category, rincian, qty, satuan, jumlah_hari, jumlah_minggu, harga_satuan, total FROM ppx_monthly_budget_item_detail WHERE id_budget = ? ORDER BY id ASC");
        mysqli_stmt_bind_param($stmt_old, 'i', $id_budget);
        mysqli_stmt_execute($stmt_old);
        $res_old = mysqli_stmt_get_result($stmt_old);
        while ($or = mysqli_fetch_assoc($res_old)) {
            $existing_items[(int)$or['id']] = $or;
        }
        mysqli_stmt_close($stmt_old);

        $old_total = (float)$cur_budget['total_allocation'];

        // Validasi & hitung total baru
        $parsed_items = [];
        $categoryAllocations = [];
        $new_total = 0;

        foreach ($items as $it) {
            if (!is_array($it)) continue;
            $item_id       = (int)($it['id'] ?? 0);
            $cat_id        = (int)($it['category'] ?? 0);
            $rincian       = trim((string)($it['rincian'] ?? ''));
            $qty           = (int)($it['qty'] ?? 0);
            $satuan        = trim((string)($it['satuan'] ?? ''));
            $jumlah_hari   = max(0, (int)($it['jumlah_hari'] ?? 0));
            $jumlah_minggu = max(0, (int)($it['jumlah_minggu'] ?? 0));
            $harga         = budget_approval_parse_rp($it['harga'] ?? '0');
            $manual_total  = budget_approval_parse_rp($it['total'] ?? '0');

            // Lewati baris yang benar-benar kosong
            if ($item_id <= 0 && $cat_id <= 0 && $rincian === '' && $harga <= 0 && $manual_total <= 0) {
                continue;
            }

            if ($cat_id <= 0) {
                throw new Exception("Kategori wajib dipilih untuk item '" . ($rincian ?: 'tanpa rincian') . "'.");
            }
            if ($rincian === '') {
                throw new Exception("Rincian item tidak boleh kosong.");
            }
            if ($qty <= 0) {
                throw new Exception("Qty untuk item '$rincian' harus minimal 1.");
            }
            if ($harga <= 0 && $manual_total <= 0) {
                throw new Exception("Harga satuan untuk item '$rincian' harus lebih dari 0.");
            }

            $hari_mult   = $jumlah_hari > 0 ? $jumlah_hari : 1;
            $minggu_mult = $jumlah_minggu > 0 ? $jumlah_minggu : 1;
            $calc_total  = $qty * $hari_mult * $minggu_mult * $harga;
            $line_total  = ($manual_total > 0) ? $manual_total : $calc_total;

            if ($line_total <= 0) {
                throw new Exception("Total nominal untuk item '$rincian' harus lebih dari 0.");
            }

            $parsed_items[] = [
                'id'            => $item_id,
                'category'      => $cat_id,
                'rincian'       => $rincian,
                'qty'           => $qty,
                'satuan'        => $satuan,
                'jumlah_hari'   => $jumlah_hari,
                'jumlah_minggu' => $jumlah_minggu,
                'harga_satuan'  => $harga,
                'total'         => $line_total,
            ];

            $new_total += $line_total;
            if (!isset($categoryAllocations[$cat_id])) {
                $categoryAllocations[$cat_id] = 0;
            }
            $categoryAllocations[$cat_id] += $line_total;
        }

        if (empty($parsed_items) || $new_total <= 0) {
            throw new Exception('Minimal harus ada 1 item anggaran dengan total lebih dari Rp 0.');
        }

        // Cek apakah ada perubahan dibanding snapshot lama
        $changed = (count($parsed_items) !== count($existing_items)) || (abs((float)$new_total - $old_total) > 0.01);
        if (!$changed) {
            foreach ($parsed_items as $pi) {
                $eid = $pi['id'];
                if ($eid <= 0 || !isset($existing_items[$eid])) {
                    $changed = true;
                    break;
                }
                $old = $existing_items[$eid];
                if (
                    (int)$old['id_category'] !== $pi['category'] ||
                    trim((string)$old['rincian']) !== $pi['rincian'] ||
                    (int)$old['qty'] !== $pi['qty'] ||
                    trim((string)$old['satuan']) !== $pi['satuan'] ||
                    (int)($old['jumlah_hari'] ?? 0) !== $pi['jumlah_hari'] ||
                    (int)($old['jumlah_minggu'] ?? 0) !== $pi['jumlah_minggu'] ||
                    (int)$old['harga_satuan'] !== $pi['harga_satuan'] ||
                    (int)$old['total'] !== $pi['total']
                ) {
                    $changed = true;
                    break;
                }
            }
        }

        // STEP 1: Sync ringkasan per kategori di ppx_monthly_budget_item
        $category_to_budget_item = [];
        foreach ($categoryAllocations as $cat_id => $alloc) {
            $stmt_cs = mysqli_prepare($conn, "SELECT id_budget_item, used_amount FROM ppx_monthly_budget_item WHERE id_budget = ? AND id_category = ? LIMIT 1");
            mysqli_stmt_bind_param($stmt_cs, 'ii', $id_budget, $cat_id);
            mysqli_stmt_execute($stmt_cs);
            $row_cs = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_cs));
            mysqli_stmt_close($stmt_cs);

            if ($row_cs) {
                $id_bi = (int)$row_cs['id_budget_item'];
                $used_cat = (float)($row_cs['used_amount'] ?? 0);
                $rem_cat = max(0, (float)$alloc - $used_cat);
                $alloc_f = (float)$alloc;
                $stmt_us = mysqli_prepare($conn, "UPDATE ppx_monthly_budget_item SET allocation = ?, remaining = ? WHERE id_budget_item = ?");
                mysqli_stmt_bind_param($stmt_us, 'ddi', $alloc_f, $rem_cat, $id_bi);
                if (!mysqli_stmt_execute($stmt_us)) {
                    throw new Exception('Gagal update ringkasan kategori: ' . mysqli_error($conn));
                }
                mysqli_stmt_close($stmt_us);
                $category_to_budget_item[$cat_id] = $id_bi;
            } else {
                $alloc_f = (float)$alloc;
                $stmt_is = mysqli_prepare($conn, "INSERT INTO ppx_monthly_budget_item (id_budget, id_category, allocation, remaining) VALUES (?, ?, ?, ?)");
                mysqli_stmt_bind_param($stmt_is, 'iidd', $id_budget, $cat_id, $alloc_f, $alloc_f);
                if (!mysqli_stmt_execute($stmt_is)) {
                    throw new Exception('Gagal menambah ringkasan kategori: ' . mysqli_error($conn));
                }
                $category_to_budget_item[$cat_id] = mysqli_insert_id($conn);
                mysqli_stmt_close($stmt_is);
            }
        }

        // Hapus ringkasan kategori yang item-nya sudah dihapus semua
        $cat_ids_str = implode(',', array_map('intval', array_keys($categoryAllocations)));
        mysqli_query($conn, "DELETE FROM ppx_monthly_budget_item WHERE id_budget = $id_budget AND id_category NOT IN ($cat_ids_str) AND COALESCE(used_amount, 0) = 0");

        // STEP 2: Sync detail item di ppx_monthly_budget_item_detail
        $processed_ids = [];
        $stmt_upd_det = mysqli_prepare($conn, "
            UPDATE ppx_monthly_budget_item_detail
            SET id_budget_item = ?, id_category = ?, rincian = ?, qty = ?, satuan = ?,
                jumlah_hari = ?, jumlah_minggu = ?, harga_satuan = ?, total = ?
            WHERE id = ? AND id_budget = ?
        ");
        $stmt_ins_det = mysqli_prepare($conn, "
            INSERT INTO ppx_monthly_budget_item_detail
                (id_budget, id_budget_item, id_category, rincian, qty, satuan, jumlah_hari, jumlah_minggu, harga_satuan, total, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");

        foreach ($parsed_items as $pi) {
            $id_bi = $category_to_budget_item[$pi['category']];
            if ($pi['id'] > 0 && isset($existing_items[$pi['id']])) {
                $eid = $pi['id'];
                mysqli_stmt_bind_param(
                    $stmt_upd_det,
                    'iisisiidiii',
                    $id_bi, $pi['category'], $pi['rincian'], $pi['qty'], $pi['satuan'],
                    $pi['jumlah_hari'], $pi['jumlah_minggu'], $pi['harga_satuan'], $pi['total'],
                    $eid, $id_budget
                );
                if (!mysqli_stmt_execute($stmt_upd_det)) {
                    throw new Exception('Gagal update item rincian: ' . mysqli_error($conn));
                }
                $processed_ids[] = $eid;
            } else {
                mysqli_stmt_bind_param(
                    $stmt_ins_det,
                    'iiisisiiiii',
                    $id_budget, $id_bi, $pi['category'], $pi['rincian'], $pi['qty'], $pi['satuan'],
                    $pi['jumlah_hari'], $pi['jumlah_minggu'], $pi['harga_satuan'], $pi['total'],
                    $editor_user_id
                );
                if (!mysqli_stmt_execute($stmt_ins_det)) {
                    throw new Exception('Gagal menambah item rincian: ' . mysqli_error($conn));
                }
                $processed_ids[] = mysqli_insert_id($conn);
            }
        }
        mysqli_stmt_close($stmt_upd_det);
        mysqli_stmt_close($stmt_ins_det);

        // Hapus item yang dihapus dari form
        foreach ($existing_items as $old_id => $_) {
            if (!in_array($old_id, $processed_ids, true)) {
                $stmt_del = mysqli_prepare($conn, "DELETE FROM ppx_monthly_budget_item_detail WHERE id = ? AND id_budget = ?");
                mysqli_stmt_bind_param($stmt_del, 'ii', $old_id, $id_budget);
                if (!mysqli_stmt_execute($stmt_del)) {
                    throw new Exception('Gagal menghapus item rincian: ' . mysqli_error($conn));
                }
                mysqli_stmt_close($stmt_del);
            }
        }

        // STEP 3: Update header ppx_monthly_budget
        $new_total_f = (float)$new_total;
        $total_used_f = (float)($cur_budget['total_used'] ?? 0);
        $new_rem_f = max(0, $new_total_f - $total_used_f);
        $updated_notes = trim((string)($cur_budget['notes'] ?? ''));

        if ($changed) {
            $audit = "[Koreksi {$editor_label} " . date('d/m/Y H:i') . "]: Total anggaran diubah dari Rp "
                . number_format($old_total, 0, ',', '.') . " menjadi Rp "
                . number_format($new_total_f, 0, ',', '.') . " (" . count($parsed_items) . " item).";
            $updated_notes = $updated_notes !== '' ? ($updated_notes . "\n" . $audit) : $audit;

            $stmt_hd = mysqli_prepare($conn, "
                UPDATE ppx_monthly_budget
                SET total_allocation = ?,
                    total_remaining = ?,
                    approved_allocation = ?,
                    review_decision = 'Dikoreksi',
                    reviewed_by = ?,
                    reviewed_at = NOW(),
                    notes = ?
                WHERE id_budget = ?
            ");
            mysqli_stmt_bind_param($stmt_hd, 'dddisi', $new_total_f, $new_rem_f, $new_total_f, $editor_user_id, $updated_notes, $id_budget);
            if (!mysqli_stmt_execute($stmt_hd)) {
                throw new Exception('Gagal update total anggaran: ' . mysqli_error($conn));
            }
            mysqli_stmt_close($stmt_hd);
        }

        return [
            'old_total'  => $old_total,
            'new_total'  => $new_total_f,
            'changed'    => $changed,
            'item_count' => count($parsed_items),
            'notes'      => $updated_notes,
        ];
    }
}
