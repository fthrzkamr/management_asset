<?php
/**
 * Shared UI Partial: Tabel Rincian Anggaran (Editable saat tahap Approval Asmen / Manager Finance,
 * Read-Only jika sudah diproses) + tombol Simpan Perubahan / Setujui / Tolak.
 *
 * Variabel yang diharapkan dari halaman pemanggil:
 * - $budget (array row ppx_monthly_budget)
 * - $items_data (array rows ppx_monthly_budget_item_detail)
 * - $categories (array active ppx_budget_category)
 * - $can_edit_items (bool)
 * - $can_process_approval (bool)
 * - $stage_label (string, mis. 'Asmen Finance' / 'Manager Finance')
 * - $reject_mode_label (string, mis. 'Tolak Anggaran' / 'Kembalikan untuk Revisi')
 */
$satuan_options = ['', 'pcs', 'unit', 'kg', 'meter', 'box', 'set', 'ltr', 'dll'];
$current_total_sum = 0;
foreach ($items_data as $_it) {
    $current_total_sum += isset($_it['total']) ? (float)$_it['total'] : ((int)$_it['qty'] * (float)$_it['harga_satuan']);
}
?>

<?php if ($can_process_approval): ?>
<form method="POST" action="detail.php?id=<?= (int)$budget['id_budget'] ?>" id="approvalDetailForm">
<?php endif; ?>

<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap" style="gap: 8px;">
        <div>
            <h4 class="card-title mb-0">
                <i class="fas fa-list-ul mr-1 text-primary"></i> Rincian Alokasi per Kategori
            </h4>
            <?php if ($can_edit_items): ?>
                <small class="text-muted">Anda dapat mengubah qty / harga, menambah item baru, atau menghapus item sebelum menyetujui anggaran.</small>
            <?php endif; ?>
        </div>
        <?php if ($can_edit_items): ?>
            <button type="button" class="btn btn-sm btn-success font-weight-bold" id="btnAddBudgetItemRow">
                <i class="fas fa-plus mr-1"></i> Tambah Item Anggaran
            </button>
        <?php endif; ?>
    </div>

    <div class="card-body">
        <?php if ($can_edit_items): ?>
            <div class="table-responsive">
                <table class="table table-bordered table-sm table-hover mb-0" id="editableBudgetItemsTable">
                    <thead class="thead-light">
                        <tr>
                            <th width="4%" class="text-center">No</th>
                            <th width="18%">Kategori <span class="text-danger">*</span></th>
                            <th width="22%">Rincian Item <span class="text-danger">*</span></th>
                            <th width="7%" class="text-center">Qty <span class="text-danger">*</span></th>
                            <th width="9%" class="text-center">Satuan</th>
                            <th width="7%" class="text-center">Hari</th>
                            <th width="7%" class="text-center">Minggu</th>
                            <th width="13%" class="text-right">Harga Satuan (Rp) <span class="text-danger">*</span></th>
                            <th width="13%" class="text-right">Total (Rp)</th>
                            <th width="5%" class="text-center">Hapus</th>
                        </tr>
                    </thead>
                    <tbody id="editableItemsBody">
                        <?php
                        $idx = 0;
                        foreach ($items_data as $item):
                            $idx++;
                            $item_key = 'row_' . $idx;
                            $harga_int = (int)round((float)$item['harga_satuan']);
                            $total_int = isset($item['total']) && (int)$item['total'] > 0
                                ? (int)$item['total']
                                : ((int)$item['qty'] * (max(1, (int)($item['jumlah_hari'] ?? 0))) * (max(1, (int)($item['jumlah_minggu'] ?? 0))) * $harga_int);
                        ?>
                        <tr class="budget-item-row">
                            <td class="text-center font-weight-bold row-no" style="vertical-align: middle;"><?= $idx ?></td>
                            <td>
                                <input type="hidden" name="items[<?= $item_key ?>][id]" value="<?= (int)$item['id'] ?>">
                                <select name="items[<?= $item_key ?>][category]" class="form-control form-control-sm item-category" required>
                                    <option value="">-- Pilih Kategori --</option>
                                    <?php foreach ($categories as $cat): ?>
                                        <option value="<?= (int)$cat['id_category'] ?>" <?= ((int)$cat['id_category'] === (int)$item['id_category']) ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($cat['category_name']) ?> (<?= htmlspecialchars($cat['category_code']) ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td>
                                <input type="text" name="items[<?= $item_key ?>][rincian]" class="form-control form-control-sm item-rincian" value="<?= htmlspecialchars($item['rincian']) ?>" placeholder="Deskripsi item" required>
                            </td>
                            <td>
                                <input type="number" name="items[<?= $item_key ?>][qty]" class="form-control form-control-sm text-center item-qty" value="<?= max(1, (int)$item['qty']) ?>" min="1" required>
                            </td>
                            <td>
                                <select name="items[<?= $item_key ?>][satuan]" class="form-control form-control-sm item-satuan">
                                    <?php foreach ($satuan_options as $opt): ?>
                                        <option value="<?= htmlspecialchars($opt) ?>" <?= (strtolower((string)$item['satuan']) === $opt) ? 'selected' : '' ?>>
                                            <?= $opt === '' ? '-' : htmlspecialchars($opt) ?>
                                        </option>
                                    <?php endforeach; ?>
                                    <?php if (!empty($item['satuan']) && !in_array(strtolower((string)$item['satuan']), $satuan_options, true)): ?>
                                        <option value="<?= htmlspecialchars($item['satuan']) ?>" selected><?= htmlspecialchars($item['satuan']) ?></option>
                                    <?php endif; ?>
                                </select>
                            </td>
                            <td>
                                <input type="number" name="items[<?= $item_key ?>][jumlah_hari]" class="form-control form-control-sm text-center item-hari" value="<?= (int)($item['jumlah_hari'] ?? 0) ?>" min="0">
                            </td>
                            <td>
                                <input type="number" name="items[<?= $item_key ?>][jumlah_minggu]" class="form-control form-control-sm text-center item-minggu" value="<?= (int)($item['jumlah_minggu'] ?? 0) ?>" min="0">
                            </td>
                            <td>
                                <input type="text" name="items[<?= $item_key ?>][harga]" class="form-control form-control-sm text-right item-harga" value="<?= number_format($harga_int, 0, ',', '.') ?>" required>
                            </td>
                            <td>
                                <input type="text" name="items[<?= $item_key ?>][total]" class="form-control form-control-sm text-right font-weight-bold item-total" value="<?= number_format($total_int, 0, ',', '.') ?>">
                            </td>
                            <td class="text-center" style="vertical-align: middle;">
                                <button type="button" class="btn btn-sm btn-outline-danger btn-remove-item" title="Hapus Item">
                                    <i class="fas fa-trash-alt"></i>
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <!-- Live Summary Perubahan & Tombol Simpan Perubahan -->
            <div class="mt-3 p-3 rounded border bg-light d-flex justify-content-between align-items-center flex-wrap" style="gap: 12px;">
                <div class="d-flex align-items-center flex-wrap" style="gap: 20px;">
                    <div>
                        <small class="text-muted d-block font-weight-bold text-uppercase">Total Saat Ini</small>
                        <strong class="text-dark" style="font-size: 16px;" id="lblOriginalTotal">Rp <?= number_format($current_total_sum, 0, ',', '.') ?></strong>
                    </div>
                    <div>
                        <small class="text-muted d-block font-weight-bold text-uppercase">Total Setelah Perubahan</small>
                        <strong class="text-primary" style="font-size: 18px;" id="lblLiveTotal">Rp <?= number_format($current_total_sum, 0, ',', '.') ?></strong>
                        <span class="badge badge-secondary ml-1" id="lblTotalDiff" style="display:none;"></span>
                    </div>
                </div>
                <div>
                    <button type="button" class="btn btn-outline-primary font-weight-bold" onclick="submitDetailApproval('save_items')">
                        <i class="fas fa-save mr-1"></i> Simpan Perubahan Rincian
                    </button>
                </div>
            </div>

        <?php else: ?>
            <!-- Read-only grouped table (jika sudah melewati tahap approval ini) -->
            <div class="table-responsive">
                <table class="table table-bordered table-hover table-sm mb-0">
                    <thead class="bg-light">
                        <tr>
                            <th width="5%">No</th>
                            <th width="10%">Kode</th>
                            <th width="22%">Kategori</th>
                            <th>Rincian</th>
                            <th width="8%" class="text-center">Qty</th>
                            <th width="8%" class="text-center">Satuan</th>
                            <th width="14%" class="text-right">Harga Satuan</th>
                            <th width="14%" class="text-right">Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($items_data)): ?>
                            <tr><td colspan="8" class="text-center py-3 text-muted">Tidak ada rincian item.</td></tr>
                        <?php else:
                            $grouped = [];
                            foreach ($items_data as $it) {
                                $grouped[$it['category_name'] ?: 'Tanpa Kategori'][] = $it;
                            }
                            $grand_total = 0;
                            foreach ($grouped as $cat_name => $rows):
                                $sub_total = 0;
                                $no_item = 1;
                        ?>
                            <tr class="table-secondary">
                                <td colspan="8"><strong>Kategori: <?= htmlspecialchars($cat_name) ?></strong></td>
                            </tr>
                            <?php foreach ($rows as $r):
                                $line_total = isset($r['total']) ? (float)$r['total'] : ((int)$r['qty'] * (float)$r['harga_satuan']);
                                $sub_total += $line_total;
                                $grand_total += $line_total;
                            ?>
                            <tr>
                                <td><?= $no_item++ ?></td>
                                <td><?= htmlspecialchars($r['category_code'] ?? '-') ?></td>
                                <td><?= htmlspecialchars($r['category_name'] ?? '-') ?></td>
                                <td><?= htmlspecialchars($r['rincian']) ?></td>
                                <td class="text-center"><?= (int)$r['qty'] ?></td>
                                <td class="text-center"><?= htmlspecialchars($r['satuan'] ?: '-') ?></td>
                                <td class="text-right">Rp <?= number_format((float)$r['harga_satuan'], 0, ',', '.') ?></td>
                                <td class="text-right font-weight-bold">Rp <?= number_format($line_total, 0, ',', '.') ?></td>
                            </tr>
                            <?php endforeach; ?>
                            <tr class="font-weight-bold bg-light">
                                <td colspan="7" class="text-right">Total <?= htmlspecialchars($cat_name) ?>:</td>
                                <td class="text-right">Rp <?= number_format($sub_total, 0, ',', '.') ?></td>
                            </tr>
                        <?php endforeach; ?>
                            <tr class="bg-dark text-white font-weight-bold">
                                <td colspan="7" class="text-right">GRAND TOTAL:</td>
                                <td class="text-right">Rp <?= number_format($grand_total, 0, ',', '.') ?></td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php if ($can_process_approval): ?>
<div class="card border-warning mb-4">
    <div class="card-header bg-warning text-dark">
        <h5 class="mb-0"><i class="fas fa-tasks mr-2"></i>Tindakan Persetujuan (<?= htmlspecialchars($stage_label) ?>)</h5>
    </div>
    <div class="card-body">
        <div class="form-group">
            <label class="font-weight-bold">Catatan Approval <small class="text-muted">(Opsional saat menyetujui, wajib diisi saat menolak)</small></label>
            <textarea name="approval_notes" id="approval_notes" class="form-control" rows="3" placeholder="Tulis catatan approval atau alasan penolakan..."></textarea>
        </div>
        <div class="d-flex flex-wrap align-items-center" style="gap: 10px;">
            <button type="button" class="btn btn-success font-weight-bold px-4" onclick="submitDetailApproval('approve')">
                <i class="fas fa-check-circle mr-1"></i> Simpan &amp; Setujui Anggaran
            </button>
            <button type="button" class="btn btn-danger font-weight-bold px-4" onclick="submitDetailApproval('reject')">
                <i class="fas fa-times-circle mr-1"></i> <?= htmlspecialchars($reject_mode_label) ?>
            </button>
            <a href="dashboard.php" class="btn btn-secondary ml-auto">
                <i class="fas fa-arrow-left mr-1"></i> Kembali
            </a>
        </div>
        <input type="hidden" name="action" id="approvalActionInput" value="">
    </div>
</div>
</form>

<template id="budgetItemRowTemplate">
    <tr class="budget-item-row">
        <td class="text-center font-weight-bold row-no" style="vertical-align: middle;"></td>
        <td>
            <input type="hidden" name="items[__IDX__][id]" value="0">
            <select name="items[__IDX__][category]" class="form-control form-control-sm item-category" required>
                <option value="">-- Pilih Kategori --</option>
                <?php foreach ($categories as $cat): ?>
                    <option value="<?= (int)$cat['id_category'] ?>">
                        <?= htmlspecialchars($cat['category_name']) ?> (<?= htmlspecialchars($cat['category_code']) ?>)
                    </option>
                <?php endforeach; ?>
            </select>
        </td>
        <td>
            <input type="text" name="items[__IDX__][rincian]" class="form-control form-control-sm item-rincian" placeholder="Deskripsi item" required>
        </td>
        <td>
            <input type="number" name="items[__IDX__][qty]" class="form-control form-control-sm text-center item-qty" value="1" min="1" required>
        </td>
        <td>
            <select name="items[__IDX__][satuan]" class="form-control form-control-sm item-satuan">
                <?php foreach ($satuan_options as $opt): ?>
                    <option value="<?= htmlspecialchars($opt) ?>"><?= $opt === '' ? '-' : htmlspecialchars($opt) ?></option>
                <?php endforeach; ?>
            </select>
        </td>
        <td>
            <input type="number" name="items[__IDX__][jumlah_hari]" class="form-control form-control-sm text-center item-hari" value="0" min="0">
        </td>
        <td>
            <input type="number" name="items[__IDX__][jumlah_minggu]" class="form-control form-control-sm text-center item-minggu" value="0" min="0">
        </td>
        <td>
            <input type="text" name="items[__IDX__][harga]" class="form-control form-control-sm text-right item-harga" value="0" required>
        </td>
        <td>
            <input type="text" name="items[__IDX__][total]" class="form-control form-control-sm text-right font-weight-bold item-total" value="0">
        </td>
        <td class="text-center" style="vertical-align: middle;">
            <button type="button" class="btn btn-sm btn-outline-danger btn-remove-item" title="Hapus Item">
                <i class="fas fa-trash-alt"></i>
            </button>
        </td>
    </tr>
</template>
<?php endif; ?>
