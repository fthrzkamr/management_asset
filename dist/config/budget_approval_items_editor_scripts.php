<script>
(function() {
    var originalTotal = <?= json_encode((int)round($current_total_sum)) ?>;
    var rowCounter = <?= count($items_data ?? []) ?> + 100;

    function parseRp(str) {
        var digits = String(str || '').replace(/[^\d]/g, '');
        return digits === '' ? 0 : parseInt(digits, 10);
    }

    function fmtRp(num) {
        var n = parseInt(num, 10) || 0;
        return n.toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    }

    function renumberRows() {
        $('#editableItemsBody tr.budget-item-row').each(function(idx) {
            $(this).find('.row-no').text(idx + 1);
        });
    }

    function recalcLiveTotals() {
        var sum = 0;
        $('#editableItemsBody tr.budget-item-row').each(function() {
            sum += parseRp($(this).find('.item-total').val());
        });
        $('#lblLiveTotal').text('Rp ' + fmtRp(sum));
        var diff = sum - originalTotal;
        var $diff = $('#lblTotalDiff');
        if (diff === 0) {
            $diff.hide();
        } else {
            var sign = diff > 0 ? '+' : '-';
            $diff.removeClass('badge-secondary badge-success badge-danger')
                 .addClass(diff > 0 ? 'badge-success' : 'badge-danger')
                 .text(sign + ' Rp ' + fmtRp(Math.abs(diff)))
                 .show();
        }
    }

    function recalcRowTotal($row) {
        var qty = parseInt($row.find('.item-qty').val(), 10) || 0;
        var harga = parseRp($row.find('.item-harga').val());
        var hariRaw = $row.find('.item-hari').val();
        var mingguRaw = $row.find('.item-minggu').val();
        var hari = (hariRaw === '' || parseInt(hariRaw, 10) <= 0) ? 1 : parseInt(hariRaw, 10);
        var minggu = (mingguRaw === '' || parseInt(mingguRaw, 10) <= 0) ? 1 : parseInt(mingguRaw, 10);
        var tot = qty * hari * minggu * harga;
        $row.find('.item-total').val(fmtRp(tot));
        recalcLiveTotals();
    }

    $(document).on('input keyup', '#editableItemsBody .item-harga', function() {
        var val = parseRp($(this).val());
        $(this).val(fmtRp(val));
        recalcRowTotal($(this).closest('tr'));
    });

    $(document).on('input change', '#editableItemsBody .item-qty, #editableItemsBody .item-hari, #editableItemsBody .item-minggu', function() {
        recalcRowTotal($(this).closest('tr'));
    });

    $(document).on('input keyup', '#editableItemsBody .item-total', function() {
        var val = parseRp($(this).val());
        $(this).val(fmtRp(val));
        recalcLiveTotals();
    });

    $('#btnAddBudgetItemRow').on('click', function() {
        var tpl = document.getElementById('budgetItemRowTemplate');
        if (!tpl) return;
        rowCounter++;
        var html = tpl.innerHTML.replace(/__IDX__/g, 'new_' + rowCounter);
        var $newRow = $(html);
        $('#editableItemsBody').append($newRow);
        renumberRows();
        recalcLiveTotals();
        $newRow.find('.item-category').focus();
    });

    $(document).on('click', '#editableItemsBody .btn-remove-item', function() {
        var $rows = $('#editableItemsBody tr.budget-item-row');
        if ($rows.length <= 1) {
            if (typeof showAlert === 'function') {
                showAlert('Minimal harus tersisa 1 item anggaran. Untuk membatalkan seluruh pengajuan, gunakan tombol Tolak.', 'warning');
            }
            return;
        }
        var $row = $(this).closest('tr');
        var rincian = $row.find('.item-rincian').val() || 'item ini';
        var doRemove = function() {
            $row.remove();
            renumberRows();
            recalcLiveTotals();
        };
        if (typeof showConfirm === 'function') {
            showConfirm('Hapus item "' + rincian + '" dari pengajuan anggaran?', doRemove, 'delete');
        } else {
            doRemove();
        }
    });

    function validateItemsBeforeSubmit() {
        var ok = true;
        var errMsg = '';
        var $rows = $('#editableItemsBody tr.budget-item-row');
        if ($rows.length === 0) {
            return { ok: false, msg: 'Minimal harus ada 1 item anggaran.' };
        }
        $rows.each(function(idx) {
            var $r = $(this);
            var cat = $r.find('.item-category').val();
            var rincian = ($r.find('.item-rincian').val() || '').trim();
            var qty = parseInt($r.find('.item-qty').val(), 10) || 0;
            var total = parseRp($r.find('.item-total').val());
            if (!cat) {
                ok = false; errMsg = 'Baris #' + (idx + 1) + ': Kategori wajib dipilih.'; return false;
            }
            if (!rincian) {
                ok = false; errMsg = 'Baris #' + (idx + 1) + ': Rincian item wajib diisi.'; return false;
            }
            if (qty < 1) {
                ok = false; errMsg = 'Baris #' + (idx + 1) + ': Qty minimal 1.'; return false;
            }
            if (total <= 0) {
                ok = false; errMsg = 'Baris #' + (idx + 1) + ': Harga / Total nominal harus lebih dari Rp 0.'; return false;
            }
        });
        return { ok: ok, msg: errMsg };
    }

    window.submitDetailApproval = function(action) {
        var form = document.getElementById('approvalDetailForm');
        if (!form) return;
        var notesEl = document.getElementById('approval_notes');
        var notes = notesEl ? notesEl.value.trim() : '';
        var actionEl = document.getElementById('approvalActionInput');

        if (action === 'reject') {
            if (notes === '') {
                if (typeof showAlert === 'function') {
                    showAlert('Catatan / alasan penolakan wajib diisi!', 'warning');
                }
                if (notesEl) notesEl.focus();
                return;
            }
            var doReject = function() {
                form.noValidate = true;
                actionEl.value = 'reject';
                form.submit();
            };
            if (typeof showConfirm === 'function') {
                showConfirm('Anda yakin ingin menolak / mengembalikan anggaran ini?', doReject, 'delete');
            } else {
                doReject();
            }
            return;
        }

        if (action === 'save_items') {
            if ($('#editableItemsBody').length > 0) {
                var chkSave = validateItemsBeforeSubmit();
                if (!chkSave.ok) {
                    if (typeof showAlert === 'function') {
                        showAlert(chkSave.msg, 'warning');
                    }
                    return;
                }
            }
            form.noValidate = false;
            actionEl.value = 'save_items';
            form.submit();
            return;
        }

        if (action === 'approve') {
            if ($('#editableItemsBody').length > 0) {
                var chk = validateItemsBeforeSubmit();
                if (!chk.ok) {
                    if (typeof showAlert === 'function') {
                        showAlert(chk.msg, 'warning');
                    }
                    return;
                }
            }
            var liveTotal = 0;
            $('#editableItemsBody tr.budget-item-row').each(function() {
                liveTotal += parseRp($(this).find('.item-total').val());
            });
            var msg = (liveTotal !== originalTotal && $('#editableItemsBody').length > 0)
                ? 'Total anggaran berubah dari Rp ' + fmtRp(originalTotal) + ' menjadi Rp ' + fmtRp(liveTotal) + '. Simpan perubahan rincian dan setujui anggaran ini?'
                : 'Simpan dan setujui pengajuan anggaran ini?';

            var doApprove = function() {
                form.noValidate = false;
                actionEl.value = 'approve';
                form.submit();
            };
            if (typeof showConfirm === 'function') {
                showConfirm(msg, doApprove);
            } else {
                doApprove();
            }
        }
    };
})();
</script>
