<?php
/**
 * Parser file Mutasi Rekening (.xlsx / .xls BIFF8 & XML / .csv / .pdf)
 * Mendukung:
 * 1. Format Rekap Excel (Nomor Rekening, Bank, Cabang, Atas nama, Peruntukan + NO | TANGGAL | UANG MASUK | UANG KELUAR | SALDO BANK | KETERANGAN | BULAN)
 * 2. Format Mandiri MCM transaction_inquiry_report (Account No, Period, Branch + Posting Date | Remark | Reference No | Debit | Credit | Balance)
 * 3. Format BCA Mutasi Rekening PDF/Excel (No. | Tanggal Efektif | Tanggal Transaksi | Keterangan | Cabang | No Referensi | Debit | Kredit | Saldo)
 */

function mutasi_col_letters_to_index(string $letters): int {
    $letters = strtoupper(preg_replace('/[^A-Z]/', '', $letters));
    $idx = 0;
    $len = strlen($letters);
    for ($i = 0; $i < $len; $i++) {
        $idx = $idx * 26 + (ord($letters[$i]) - ord('A') + 1);
    }
    return max(0, $idx - 1);
}

function mutasi_parse_number($val): float {
    if (is_int($val) || is_float($val)) {
        return (float)$val;
    }
    $s = trim((string)$val);
    if ($s === '' || $s === '-') return 0.0;
    $neg = false;
    if (strpos($s, '-') !== false || (substr($s, 0, 1) === '(' && substr($s, -1) === ')')) {
        $neg = true;
    }
    $s = preg_replace('/[^0-9.,]/', '', $s);
    if ($s === '') return 0.0;

    $hasComma = strpos($s, ',') !== false;
    $hasDot   = strpos($s, '.') !== false;

    if ($hasComma && $hasDot) {
        $lastComma = strrpos($s, ',');
        $lastDot   = strrpos($s, '.');
        if ($lastDot > $lastComma) {
            // 250,000,000.00
            $s = str_replace(',', '', $s);
        } else {
            // 250.000.000,00
            $s = str_replace('.', '', $s);
            $s = str_replace(',', '.', $s);
        }
    } elseif ($hasComma) {
        $parts = explode(',', $s);
        if (count($parts) === 2 && strlen($parts[1]) <= 2) {
            $s = str_replace(',', '.', $s);
        } else {
            $s = str_replace(',', '', $s);
        }
    } elseif ($hasDot) {
        $parts = explode('.', $s);
        if (count($parts) > 2 || (count($parts) === 2 && strlen($parts[1]) === 3)) {
            $s = str_replace('.', '', $s);
        }
    }

    $num = (float)$s;
    return $neg ? -$num : $num;
}

function mutasi_parse_date($val, bool $isExcelDateCell = false): array {
    $raw = trim((string)$val);
    if ($raw === '') {
        return ['date' => null, 'display' => '', 'month' => ''];
    }

    // Excel serial number
    if (is_numeric($raw) && ((float)$raw > 20000 && (float)$raw < 80000) && ($isExcelDateCell || strpos($raw, '-') === false)) {
        $serial = (float)$raw;
        $unix = (int)round(($serial - 25569) * 86400);
        return [
            'date'    => gmdate('Y-m-d', $unix),
            'display' => gmdate('d M y', $unix),
            'month'   => gmdate('F', $unix),
        ];
    }

    // Format umum: 01 Dec 26, 01 Des 26, 01/11/2026 04:02:07, 02/12/2026, 2026-12-01
    $idMonths = [
        'januari' => 'Jan', 'februari' => 'Feb', 'maret' => 'Mar', 'april' => 'Apr',
        'mei' => 'May', 'juni' => 'Jun', 'juli' => 'Jul', 'agustus' => 'Aug',
        'agu' => 'Aug', 'ags' => 'Aug', 'september' => 'Sep', 'oktober' => 'Oct',
        'okt' => 'Oct', 'november' => 'Nov', 'desember' => 'Dec', 'des' => 'Dec',
    ];
    $norm = preg_replace('/\s+/', ' ', str_replace(['/', '.'], ['-', '-'], $raw));
    $norm = preg_replace_callback('/\b[a-zA-Z]+\b/', function($m) use ($idMonths) {
        $k = strtolower($m[0]);
        return $idMonths[$k] ?? $m[0];
    }, $norm);

    $formats = [
        'd-m-Y H:i:s', 'd-m-Y H:i', 'Y-m-d H:i:s', 'Y-m-d H:i',
        'd M y H:i:s', 'd M Y H:i:s', 'd-M-y', 'd M y', 'd-M-Y', 'd M Y',
        'Y-m-d', 'd-m-Y', 'd-m-y', 'j M y', 'j M Y',
    ];
    foreach ($formats as $fmt) {
        $d = DateTime::createFromFormat('!' . $fmt, $norm);
        if ($d && $d->format($fmt) === $norm) {
            return [
                'date'    => $d->format('Y-m-d'),
                'display' => $d->format('d M y'),
                'month'   => $d->format('F'),
            ];
        }
    }

    $ts = strtotime($norm);
    if ($ts !== false && $ts > 0) {
        return [
            'date'    => date('Y-m-d', $ts),
            'display' => date('d M y', $ts),
            'month'   => date('F', $ts),
        ];
    }

    return ['date' => null, 'display' => $raw, 'month' => ''];
}

function mutasi_is_date_format_code(string $code): bool {
    $c = strtolower(preg_replace('/\[[^\]]*\]|"[^"]*"/', '', $code));
    return (bool)(preg_match('/[ymd]/', $c) && !preg_match('/0\.0|#/', $c));
}

function mutasi_read_xlsx_rows(string $filePath): array {
    if (!class_exists('ZipArchive')) {
        throw new Exception('Ekstensi PHP ZipArchive tidak tersedia di server.');
    }
    $zip = new ZipArchive();
    if ($zip->open($filePath) !== true) {
        throw new Exception('File XLSX tidak valid atau rusak.');
    }

    $sharedStrings = [];
    $ssXml = $zip->getFromName('xl/sharedStrings.xml');
    if ($ssXml !== false) {
        $ss = @simplexml_load_string($ssXml);
        if ($ss) {
            foreach ($ss->si as $si) {
                if (isset($si->t)) {
                    $sharedStrings[] = (string)$si->t;
                } else {
                    $buf = '';
                    foreach ($si->r as $r) $buf .= (string)$r->t;
                    $sharedStrings[] = $buf;
                }
            }
        }
    }

    $dateStyleIndices = [];
    $stylesXml = $zip->getFromName('xl/styles.xml');
    if ($stylesXml !== false) {
        $st = @simplexml_load_string($stylesXml);
        if ($st) {
            $customDateFmts = [];
            if (isset($st->numFmts->numFmt)) {
                foreach ($st->numFmts->numFmt as $nf) {
                    $id = (int)$nf['numFmtId'];
                    if (mutasi_is_date_format_code((string)$nf['formatCode'])) {
                        $customDateFmts[$id] = true;
                    }
                }
            }
            $builtInDateIds = array_flip([14, 15, 16, 17, 18, 19, 20, 21, 22, 27, 30, 36, 45, 46, 47, 50, 57]);
            if (isset($st->cellXfs->xf)) {
                $xfIdx = 0;
                foreach ($st->cellXfs->xf as $xf) {
                    $fmtId = (int)$xf['numFmtId'];
                    if (isset($builtInDateIds[$fmtId]) || isset($customDateFmts[$fmtId])) {
                        $dateStyleIndices[$xfIdx] = true;
                    }
                    $xfIdx++;
                }
            }
        }
    }

    $sheetPath = 'xl/worksheets/sheet1.xml';
    $wbXml = $zip->getFromName('xl/workbook.xml');
    $relsXml = $zip->getFromName('xl/_rels/workbook.xml.rels');
    if ($wbXml !== false && $relsXml !== false) {
        $wb   = @simplexml_load_string($wbXml);
        $rels = @simplexml_load_string($relsXml);
        if ($wb && $rels && isset($wb->sheets->sheet[0])) {
            $firstSheet = $wb->sheets->sheet[0];
            $nsR = $firstSheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
            $rid = (string)($nsR['id'] ?? '');
            if ($rid !== '') {
                foreach ($rels->Relationship as $rel) {
                    if ((string)$rel['Id'] === $rid) {
                        $target = ltrim((string)$rel['Target'], '/');
                        if (strpos($target, 'xl/') !== 0) $target = 'xl/' . $target;
                        if ($zip->locateName($target) !== false) $sheetPath = $target;
                        break;
                    }
                }
            }
        }
    }

    $sheetXml = $zip->getFromName($sheetPath);
    $zip->close();
    if ($sheetXml === false) {
        throw new Exception('Worksheet pada file XLSX tidak ditemukan.');
    }

    $sx = @simplexml_load_string($sheetXml);
    if (!$sx || !isset($sx->sheetData->row)) {
        throw new Exception('Isi worksheet XLSX tidak dapat dibaca.');
    }

    $rows = [];
    foreach ($sx->sheetData->row as $rowNode) {
        $rowArr = [];
        $dateCols = [];
        foreach ($rowNode->c as $c) {
            $ref = (string)$c['r'];
            $colIdx = $ref !== '' ? mutasi_col_letters_to_index($ref) : count($rowArr);
            $type = (string)$c['t'];
            $styleIdx = isset($c['s']) ? (int)$c['s'] : -1;
            $val = '';

            if ($type === 's') {
                $val = $sharedStrings[(int)$c->v] ?? '';
            } elseif ($type === 'inlineStr') {
                if (isset($c->is->t)) $val = (string)$c->is->t;
                elseif (isset($c->is->r)) foreach ($c->is->r as $r) $val .= (string)$r->t;
            } else {
                $val = isset($c->v) ? (string)$c->v : '';
            }

            if ($styleIdx >= 0 && isset($dateStyleIndices[$styleIdx])) {
                $dateCols[$colIdx] = true;
            }
            $rowArr[$colIdx] = $val;
        }
        if (!empty($rowArr)) {
            $maxCol = max(array_keys($rowArr));
            $filled = [];
            for ($i = 0; $i <= $maxCol; $i++) $filled[$i] = $rowArr[$i] ?? '';
            $rows[] = ['cells' => $filled, 'dateCols' => $dateCols];
        }
    }

    return $rows;
}

/**
 * Ekstrak stream Workbook dari file OLE2 / Compound Binary (.xls 97-2003) secara pure-PHP.
 */
function mutasi_ole_extract_workbook(string $raw): string {
    $len = strlen($raw);
    if ($len < 512) throw new Exception('File XLS tidak lengkap.');

    $u16 = fn($off) => unpack('v', substr($raw, $off, 2))[1];
    $u32 = fn($off) => unpack('V', substr($raw, $off, 4))[1];
    $s32 = function($off) use ($raw) {
        $v = unpack('V', substr($raw, $off, 4))[1];
        return ($v >= 0x80000000) ? $v - 0x100000000 : $v;
    };

    $sectorShift     = $u16(30);
    $miniSectorShift = $u16(32);
    $sectorSize      = 1 << $sectorShift;
    $miniSectorSize  = 1 << $miniSectorShift;
    $firstDirSector  = $s32(48);
    $miniCutoff      = $u32(56);
    $firstMiniFat    = $s32(60);
    $numMiniFat      = $u32(64);
    $firstDifat      = $s32(68);
    $numDifat        = $u32(72);

    $readSec = function(int $sec) use ($raw, $sectorSize): string {
        $off = ($sec + 1) * $sectorSize;
        return substr($raw, $off, $sectorSize);
    };

    // Build FAT sector list via header DIFAT + chained DIFAT sectors
    $fatSectors = [];
    for ($i = 0; $i < 109; $i++) {
        $s = $s32(76 + $i * 4);
        if ($s >= 0) $fatSectors[] = $s;
    }
    $difatSec = $firstDifat;
    $guard = 0;
    while ($difatSec >= 0 && $guard < $numDifat + 16) {
        $guard++;
        $buf = $readSec($difatSec);
        $cnt = (int)($sectorSize / 4) - 1;
        for ($i = 0; $i < $cnt; $i++) {
            $s = unpack('V', substr($buf, $i * 4, 4))[1];
            if ($s < 0xFFFFFFFC) $fatSectors[] = $s;
        }
        $nextVal = unpack('V', substr($buf, $cnt * 4, 4))[1];
        $difatSec = ($nextVal >= 0x80000000) ? $nextVal - 0x100000000 : $nextVal;
        if ($difatSec < 0) break;
    }

    $fat = [];
    foreach ($fatSectors as $fs) {
        $buf = $readSec($fs);
        $n = (int)(strlen($buf) / 4);
        for ($i = 0; $i < $n; $i++) {
            $v = unpack('V', substr($buf, $i * 4, 4))[1];
            $fat[] = ($v >= 0x80000000) ? $v - 0x100000000 : $v;
        }
    }

    $readChain = function(int $startSec, int $limitBytes = 0) use ($fat, $readSec): string {
        $out = '';
        $sec = $startSec;
        $seen = [];
        while ($sec >= 0 && !isset($seen[$sec]) && count($seen) < 200000) {
            $seen[$sec] = true;
            $out .= $readSec($sec);
            if ($limitBytes > 0 && strlen($out) >= $limitBytes) {
                return substr($out, 0, $limitBytes);
            }
            $sec = $fat[$sec] ?? -2;
        }
        return $limitBytes > 0 ? substr($out, 0, $limitBytes) : $out;
    };

    // Build MiniFAT
    $miniFat = [];
    if ($firstMiniFat >= 0 && $numMiniFat > 0) {
        $mfRaw = $readChain($firstMiniFat);
        $n = (int)(strlen($mfRaw) / 4);
        for ($i = 0; $i < $n; $i++) {
            $v = unpack('V', substr($mfRaw, $i * 4, 4))[1];
            $miniFat[] = ($v >= 0x80000000) ? $v - 0x100000000 : $v;
        }
    }

    $dirRaw = $readChain($firstDirSector);
    $dirCount = (int)(strlen($dirRaw) / 128);
    $rootStart = -2;
    $rootSize  = 0;
    $wbEntry   = null;

    for ($i = 0; $i < $dirCount; $i++) {
        $ent = substr($dirRaw, $i * 128, 128);
        $nameLen = unpack('v', substr($ent, 64, 2))[1];
        $type    = ord($ent[66]);
        if ($nameLen < 2 || $nameLen > 64) continue;
        $rawName = substr($ent, 0, $nameLen - 2);
        $name    = @iconv('UTF-16LE', 'UTF-8//IGNORE', $rawName) ?: '';
        $startS  = unpack('V', substr($ent, 116, 4))[1];
        if ($startS >= 0x80000000) $startS -= 0x100000000;
        $sizeS   = unpack('V', substr($ent, 120, 4))[1];

        if ($type === 5) {
            $rootStart = $startS;
            $rootSize  = $sizeS;
        } elseif ($type === 2 && in_array(strtolower($name), ['workbook', 'book'], true)) {
            $wbEntry = ['start' => $startS, 'size' => $sizeS];
        }
    }

    if (!$wbEntry) {
        throw new Exception('Stream Workbook tidak ditemukan di dalam file XLS.');
    }

    if ($wbEntry['size'] >= $miniCutoff || $rootStart < 0 || empty($miniFat)) {
        return $readChain($wbEntry['start'], $wbEntry['size']);
    }

    $miniStream = $readChain($rootStart, $rootSize);
    $out = '';
    $sec = $wbEntry['start'];
    $seen = [];
    while ($sec >= 0 && !isset($seen[$sec]) && strlen($out) < $wbEntry['size']) {
        $seen[$sec] = true;
        $out .= substr($miniStream, $sec * $miniSectorSize, $miniSectorSize);
        $sec = $miniFat[$sec] ?? -2;
    }
    return substr($out, 0, $wbEntry['size']);
}

function mutasi_decode_rk(int $rk): float {
    $isInt = ($rk & 0x02) !== 0;
    $div100 = ($rk & 0x01) !== 0;
    if ($isInt) {
        $signed = ($rk >= 0x80000000) ? ($rk - 0x100000000) : $rk;
        $val = (float)($signed >> 2);
    } else {
        $hi = $rk & 0xFFFFFFFC;
        $bin = pack('VV', 0, $hi);
        $val = unpack('d', $bin)[1];
    }
    return $div100 ? ($val / 100.0) : $val;
}

function mutasi_biff8_read_string(array &$chunks, int &$cIdx, int &$pos, bool $is16Len): string {
    $ensure = function(int $need) use (&$chunks, &$cIdx, &$pos): bool {
        while ($cIdx < count($chunks)) {
            if ($pos + $need <= strlen($chunks[$cIdx])) return true;
            if ($pos >= strlen($chunks[$cIdx])) {
                $cIdx++;
                $pos = 0;
                continue;
            }
            return false;
        }
        return false;
    };

    $readBytes = function(int $n) use (&$chunks, &$cIdx, &$pos): string {
        $out = '';
        while ($n > 0 && $cIdx < count($chunks)) {
            $avail = strlen($chunks[$cIdx]) - $pos;
            if ($avail <= 0) {
                $cIdx++;
                $pos = 0;
                continue;
            }
            $take = min($n, $avail);
            $out .= substr($chunks[$cIdx], $pos, $take);
            $pos += $take;
            $n   -= $take;
        }
        return $out;
    };

    if (!$ensure($is16Len ? 2 : 1)) return '';
    $charCount = $is16Len ? unpack('v', $readBytes(2))[1] : ord($readBytes(1));
    if (!$ensure(1)) return '';
    $flags = ord($readBytes(1));
    $isUtf16 = ($flags & 0x01) !== 0;
    $hasExt  = ($flags & 0x04) !== 0;
    $hasRich = ($flags & 0x08) !== 0;

    $richRuns = $hasRich ? unpack('v', $readBytes(2))[1] : 0;
    $extSize  = $hasExt  ? unpack('V', $readBytes(4))[1] : 0;

    $result = '';
    $rem = $charCount;
    while ($rem > 0 && $cIdx < count($chunks)) {
        $availBytes = strlen($chunks[$cIdx]) - $pos;
        if ($availBytes <= 0) {
            $cIdx++;
            $pos = 0;
            if ($cIdx >= count($chunks)) break;
            // BIFF8 CONTINUE fragment header: 1-byte compression flag
            $contFlag = ord($chunks[$cIdx][0]);
            $pos = 1;
            $isUtf16 = ($contFlag & 0x01) !== 0;
            $availBytes = strlen($chunks[$cIdx]) - $pos;
        }
        $bpc = $isUtf16 ? 2 : 1;
        $canChars = (int)floor($availBytes / $bpc);
        if ($canChars <= 0) {
            $cIdx++;
            $pos = 0;
            continue;
        }
        $takeChars = min($rem, $canChars);
        $rawStr = substr($chunks[$cIdx], $pos, $takeChars * $bpc);
        $pos += $takeChars * $bpc;
        $rem -= $takeChars;

        if ($isUtf16) {
            $result .= @iconv('UTF-16LE', 'UTF-8//IGNORE', $rawStr) ?: '';
        } else {
            $result .= @iconv('WINDOWS-1252', 'UTF-8//IGNORE', $rawStr) ?: $rawStr;
        }
    }

    if ($richRuns > 0) $readBytes($richRuns * 4);
    if ($extSize > 0)  $readBytes($extSize);

    return $result;
}

function mutasi_read_biff8_rows(string $raw): array {
    $stream = mutasi_ole_extract_workbook($raw);
    $slen = strlen($stream);

    // Kumpulkan record BIFF
    $records = [];
    $off = 0;
    while ($off + 4 <= $slen) {
        $recType = unpack('v', substr($stream, $off, 2))[1];
        $recLen  = unpack('v', substr($stream, $off + 2, 2))[1];
        $off += 4;
        $data = ($recLen > 0 && $off + $recLen <= $slen) ? substr($stream, $off, $recLen) : '';
        $off += $recLen;
        $records[] = ['type' => $recType, 'data' => $data];
    }

    $sharedStrings = [];
    $customFmts = [];
    $dateXf = [];
    $builtInDateIds = array_flip([14, 15, 16, 17, 18, 19, 20, 21, 22, 27, 30, 36, 45, 46, 47, 50, 57]);
    $xfIdx = 0;
    $sheetBounds = [];
    $rowsRaw = [];

    $inWorkbookGlobals = false;
    $inFirstSheet = false;
    $firstSheetFound = false;
    $lastFormulaPos = null;

    $nRec = count($records);
    for ($i = 0; $i < $nRec; $i++) {
        $type = $records[$i]['type'];
        $data = $records[$i]['data'];

        if ($type === 0x0809) { // BOF
            $subType = strlen($data) >= 4 ? unpack('v', substr($data, 2, 2))[1] : 0;
            if ($subType === 0x0005) {
                $inWorkbookGlobals = true;
            } elseif ($subType === 0x0010 && !$firstSheetFound) {
                $inWorkbookGlobals = false;
                $inFirstSheet = true;
                $firstSheetFound = true;
            } else {
                $inWorkbookGlobals = false;
                $inFirstSheet = false;
            }
            continue;
        }

        if ($type === 0x000A) { // EOF
            $inWorkbookGlobals = false;
            if ($inFirstSheet) break;
            continue;
        }

        if ($inWorkbookGlobals) {
            if ($type === 0x041E && strlen($data) >= 5) { // FORMAT
                $fmtId = unpack('v', substr($data, 0, 2))[1];
                $chunks = [substr($data, 2)];
                $ci = 0; $cp = 0;
                $fmtStr = mutasi_biff8_read_string($chunks, $ci, $cp, true);
                if (mutasi_is_date_format_code($fmtStr)) {
                    $customFmts[$fmtId] = true;
                }
            } elseif ($type === 0x00E0 && strlen($data) >= 4) { // XF
                $fmtId = unpack('v', substr($data, 2, 2))[1];
                if (isset($builtInDateIds[$fmtId]) || isset($customFmts[$fmtId])) {
                    $dateXf[$xfIdx] = true;
                }
                $xfIdx++;
            } elseif ($type === 0x00FC && strlen($data) >= 8) { // SST
                $totalUnique = unpack('V', substr($data, 4, 4))[1];
                $chunks = [substr($data, 8)];
                while ($i + 1 < $nRec && $records[$i + 1]['type'] === 0x003C) { // CONTINUE
                    $i++;
                    $chunks[] = $records[$i]['data'];
                }
                $ci = 0; $cp = 0;
                for ($s = 0; $s < $totalUnique; $s++) {
                    $sharedStrings[] = mutasi_biff8_read_string($chunks, $ci, $cp, true);
                }
            }
            continue;
        }

        if (!$inFirstSheet) continue;

        if ($type === 0x00FD && strlen($data) >= 10) { // LABELSST
            $r = unpack('v', substr($data, 0, 2))[1];
            $c = unpack('v', substr($data, 2, 2))[1];
            $xf = unpack('v', substr($data, 4, 2))[1];
            $sstIdx = unpack('V', substr($data, 6, 4))[1];
            $rowsRaw[$r]['cells'][$c] = $sharedStrings[$sstIdx] ?? '';
            if (isset($dateXf[$xf])) $rowsRaw[$r]['dateCols'][$c] = true;
        } elseif (($type === 0x0204 || $type === 0x00D6) && strlen($data) >= 8) { // LABEL / RSTRING
            $r = unpack('v', substr($data, 0, 2))[1];
            $c = unpack('v', substr($data, 2, 2))[1];
            $xf = unpack('v', substr($data, 4, 2))[1];
            $chunks = [substr($data, 6)];
            $ci = 0; $cp = 0;
            $rowsRaw[$r]['cells'][$c] = mutasi_biff8_read_string($chunks, $ci, $cp, true);
            if (isset($dateXf[$xf])) $rowsRaw[$r]['dateCols'][$c] = true;
        } elseif ($type === 0x0203 && strlen($data) >= 14) { // NUMBER
            $r = unpack('v', substr($data, 0, 2))[1];
            $c = unpack('v', substr($data, 2, 2))[1];
            $xf = unpack('v', substr($data, 4, 2))[1];
            $num = unpack('d', substr($data, 6, 8))[1];
            $rowsRaw[$r]['cells'][$c] = (string)$num;
            if (isset($dateXf[$xf])) $rowsRaw[$r]['dateCols'][$c] = true;
        } elseif ($type === 0x027E && strlen($data) >= 10) { // RK
            $r = unpack('v', substr($data, 0, 2))[1];
            $c = unpack('v', substr($data, 2, 2))[1];
            $xf = unpack('v', substr($data, 4, 2))[1];
            $rk = unpack('V', substr($data, 6, 4))[1];
            $rowsRaw[$r]['cells'][$c] = (string)mutasi_decode_rk($rk);
            if (isset($dateXf[$xf])) $rowsRaw[$r]['dateCols'][$c] = true;
        } elseif ($type === 0x00BD && strlen($data) >= 6) { // MULRK
            $r = unpack('v', substr($data, 0, 2))[1];
            $cFirst = unpack('v', substr($data, 2, 2))[1];
            $rkCount = (int)((strlen($data) - 6) / 6);
            for ($k = 0; $k < $rkCount; $k++) {
                $xf = unpack('v', substr($data, 4 + $k * 6, 2))[1];
                $rk = unpack('V', substr($data, 6 + $k * 6, 4))[1];
                $c = $cFirst + $k;
                $rowsRaw[$r]['cells'][$c] = (string)mutasi_decode_rk($rk);
                if (isset($dateXf[$xf])) $rowsRaw[$r]['dateCols'][$c] = true;
            }
        } elseif ($type === 0x0006 && strlen($data) >= 14) { // FORMULA
            $r = unpack('v', substr($data, 0, 2))[1];
            $c = unpack('v', substr($data, 2, 2))[1];
            $xf = unpack('v', substr($data, 4, 2))[1];
            $resBytes = substr($data, 6, 8);
            if (substr($resBytes, 6, 2) === "\xFF\xFF") {
                $kind = ord($resBytes[0]);
                if ($kind === 0) {
                    $lastFormulaPos = ['r' => $r, 'c' => $c, 'xf' => $xf];
                }
            } else {
                $num = unpack('d', $resBytes)[1];
                $rowsRaw[$r]['cells'][$c] = (string)$num;
                if (isset($dateXf[$xf])) $rowsRaw[$r]['dateCols'][$c] = true;
            }
        } elseif ($type === 0x0207 && $lastFormulaPos !== null && strlen($data) >= 3) { // STRING (formula result)
            $chunks = [$data];
            while ($i + 1 < $nRec && $records[$i + 1]['type'] === 0x003C) {
                $i++;
                $chunks[] = $records[$i]['data'];
            }
            $ci = 0; $cp = 0;
            $val = mutasi_biff8_read_string($chunks, $ci, $cp, true);
            $r = $lastFormulaPos['r']; $c = $lastFormulaPos['c']; $xf = $lastFormulaPos['xf'];
            $rowsRaw[$r]['cells'][$c] = $val;
            if (isset($dateXf[$xf])) $rowsRaw[$r]['dateCols'][$c] = true;
            $lastFormulaPos = null;
        }
    }

    if (empty($rowsRaw)) {
        throw new Exception('Tidak ada baris data yang terbaca dari file XLS.');
    }

    ksort($rowsRaw);
    $rows = [];
    foreach ($rowsRaw as $rObj) {
        $cells = $rObj['cells'] ?? [];
        if (empty($cells)) continue;
        $maxCol = max(array_keys($cells));
        $filled = [];
        for ($c = 0; $c <= $maxCol; $c++) $filled[$c] = $cells[$c] ?? '';
        $rows[] = ['cells' => $filled, 'dateCols' => $rObj['dateCols'] ?? []];
    }
    return $rows;
}

function mutasi_read_xls_rows(string $filePath): array {
    $raw = file_get_contents($filePath);
    if ($raw === false || $raw === '') {
        throw new Exception('Gagal membaca file XLS.');
    }
    if (substr($raw, 0, 8) === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") {
        return mutasi_read_biff8_rows($raw);
    }
    // Cek jika ternyata XLSX atau HTML/XML yang berekstensi .xls
    if (substr($raw, 0, 2) === "PK") {
        return mutasi_read_xlsx_rows($filePath);
    }
    $rows = [];
    if (stripos($raw, '<Worksheet') !== false || stripos($raw, '<Row') !== false) {
        $xml = @simplexml_load_string($raw);
        if ($xml) {
            $xml->registerXPathNamespace('ss', 'urn:schemas-microsoft-com:office:spreadsheet');
            $rowNodes = $xml->xpath('//ss:Table/ss:Row') ?: $xml->xpath('//Table/Row');
            foreach ($rowNodes as $rn) {
                $cells = [];
                $colIdx = 0;
                foreach ($rn->children() as $cell) {
                    $attrs = $cell->attributes('urn:schemas-microsoft-com:office:spreadsheet');
                    if (isset($attrs['Index'])) $colIdx = max(0, (int)$attrs['Index'] - 1);
                    $cells[$colIdx] = isset($cell->Data) ? (string)$cell->Data : (string)$cell;
                    $colIdx++;
                }
                if (!empty($cells)) {
                    $max = max(array_keys($cells));
                    $filled = [];
                    for ($i = 0; $i <= $max; $i++) $filled[$i] = $cells[$i] ?? '';
                    $rows[] = ['cells' => $filled, 'dateCols' => []];
                }
            }
        }
    } elseif (stripos($raw, '<tr') !== false) {
        $dom = new DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">' . $raw);
        foreach ($dom->getElementsByTagName('tr') as $tr) {
            $cells = [];
            foreach ($tr->childNodes as $td) {
                if ($td instanceof DOMElement && in_array(strtolower($td->tagName), ['td', 'th'], true)) {
                    $cells[] = trim(preg_replace('/\s+/', ' ', $td->textContent));
                }
            }
            if (!empty(array_filter($cells, fn($v) => $v !== ''))) {
                $rows[] = ['cells' => $cells, 'dateCols' => []];
            }
        }
    }
    if (empty($rows)) {
        throw new Exception('File .xls tidak dapat dibaca.');
    }
    return $rows;
}

function mutasi_read_csv_rows(string $filePath): array {
    $raw = file_get_contents($filePath);
    if ($raw === false) throw new Exception('Gagal membaca file CSV.');
    $lines = preg_split('/\r\n|\r|\n/', $raw);
    $delimiter = ',';
    foreach ($lines as $ln) {
        if (trim($ln) === '') continue;
        $semi  = substr_count($ln, ';');
        $comma = substr_count($ln, ',');
        $tab   = substr_count($ln, "\t");
        if ($semi > $comma && $semi >= $tab) $delimiter = ';';
        elseif ($tab > $comma && $tab > $semi) $delimiter = "\t";
        break;
    }

    $rows = [];
    $fp = fopen($filePath, 'r');
    if (!$fp) throw new Exception('Tidak dapat membuka file CSV.');
    while (($data = fgetcsv($fp, 0, $delimiter)) !== false) {
        if (isset($data[0])) $data[0] = preg_replace('/^\xEF\xBB\xBF/', '', $data[0]);
        if (count(array_filter($data, fn($v) => trim((string)$v) !== '')) === 0) continue;
        $rows[] = ['cells' => $data, 'dateCols' => []];
    }
    fclose($fp);
    return $rows;
}

/**
 * Ekstraksi baris teks dari PDF mutasi bank (mis. BCA e-Statement) secara pure-PHP.
 */
function mutasi_decode_pdf_literal(string $s): string {
    $out = '';
    $len = strlen($s);
    for ($i = 0; $i < $len; $i++) {
        $ch = $s[$i];
        if ($ch === '\\' && $i + 1 < $len) {
            $n = $s[++$i];
            if ($n === 'n') $out .= "\n";
            elseif ($n === 'r') $out .= "\r";
            elseif ($n === 't') $out .= "\t";
            elseif ($n === 'b') $out .= "\x08";
            elseif ($n === 'f') $out .= "\f";
            elseif ($n === '(' || $n === ')' || $n === '\\') $out .= $n;
            elseif ($n === "\r") {
                if ($i + 1 < $len && $s[$i + 1] === "\n") $i++;
            } elseif ($n === "\n") {
                // PDF line continuation
            } elseif ($n >= '0' && $n <= '7') {
                $oct = $n;
                if ($i + 1 < $len && $s[$i + 1] >= '0' && $s[$i + 1] <= '7') $oct .= $s[++$i];
                if ($i + 1 < $len && $s[$i + 1] >= '0' && $s[$i + 1] <= '7') $oct .= $s[++$i];
                $out .= chr(octdec($oct));
            } else {
                $out .= $n;
            }
        } else {
            $out .= $ch;
        }
    }
    return $out;
}

function mutasi_parse_tounicode_cmap(string $cmap): array {
    $map = [];
    $is2Byte = (
        stripos($cmap, '<0000><FFFF>') !== false
        || stripos($cmap, '<0000> <FFFF>') !== false
        || (bool)preg_match('/<[0-9a-fA-F]{4}>\s*<[0-9a-fA-F]{4}>/', $cmap)
    );
    $hexToUtf8 = function(string $hex): string {
        if ($hex === '') return '';
        if (strlen($hex) % 2 === 1) $hex = '0' . $hex;
        $bin = @hex2bin($hex);
        if ($bin === false) return '';
        if (strlen($bin) >= 2 && function_exists('mb_convert_encoding')) {
            return @mb_convert_encoding($bin, 'UTF-8', 'UTF-16BE');
        }
        return $bin;
    };

    if (preg_match_all('/beginbfchar\s*(.*?)\s*endbfchar/s', $cmap, $secs)) {
        foreach ($secs[1] as $sec) {
            if (preg_match_all('/<([0-9a-fA-F]+)>\s*<([0-9a-fA-F]+)>/', $sec, $pairs, PREG_SET_ORDER)) {
                foreach ($pairs as $p) {
                    $map[hexdec($p[1])] = $hexToUtf8($p[2]);
                }
            }
        }
    }
    if (preg_match_all('/beginbfrange\s*(.*?)\s*endbfrange/s', $cmap, $secs)) {
        foreach ($secs[1] as $sec) {
            if (preg_match_all('/<([0-9a-fA-F]+)>\s*<([0-9a-fA-F]+)>\s*\[(.*?)\]/s', $sec, $arrRanges, PREG_SET_ORDER)) {
                foreach ($arrRanges as $ar) {
                    $s = hexdec($ar[1]);
                    if (preg_match_all('/<([0-9a-fA-F]+)>/', $ar[3], $dsts)) {
                        foreach ($dsts[1] as $idx => $dhex) {
                            $map[$s + $idx] = $hexToUtf8($dhex);
                        }
                    }
                }
            }
            if (preg_match_all('/<([0-9a-fA-F]+)>\s*<([0-9a-fA-F]+)>\s*<([0-9a-fA-F]+)>/', $sec, $ranges, PREG_SET_ORDER)) {
                foreach ($ranges as $r) {
                    $s = hexdec($r[1]);
                    $e = hexdec($r[2]);
                    $u = hexdec($r[3]);
                    for ($c = $s; $c <= $e && ($c - $s) <= 4096; $c++) {
                        $cp = $u + ($c - $s);
                        if (function_exists('mb_chr')) {
                            $map[$c] = mb_chr($cp, 'UTF-8');
                        } else {
                            $map[$c] = @mb_convert_encoding(pack('N', $cp), 'UTF-8', 'UCS-4BE');
                        }
                    }
                }
            }
        }
    }
    return ['is2Byte' => $is2Byte, 'map' => $map];
}

function mutasi_decode_pdf_bytes_with_font(string $bytes, string $fontName, array $fontCMaps): string {
    if ($bytes === '') return '';
    if (!isset($fontCMaps[$fontName]) || empty($fontCMaps[$fontName]['map'])) {
        return $bytes;
    }
    $cmap = $fontCMaps[$fontName];
    $out = '';
    $len = strlen($bytes);
    if ($cmap['is2Byte']) {
        for ($i = 0; $i + 1 < $len; $i += 2) {
            $code = (ord($bytes[$i]) << 8) | ord($bytes[$i + 1]);
            $out .= $cmap['map'][$code] ?? '';
        }
    } else {
        for ($i = 0; $i < $len; $i++) {
            $code = ord($bytes[$i]);
            $out .= $cmap['map'][$code] ?? $bytes[$i];
        }
    }
    return $out;
}

function mutasi_extract_pdf_bt_rows(string $contentStream, array $fontCMaps): array {
    $rowsByY = [];
    $fallbackLines = [];
    if (!preg_match_all('/\bBT\b(.*?)\bET\b/s', $contentStream, $btBlocks)) {
        return [];
    }

    $curFont = '';
    $curX = 0.0;
    $curY = 0.0;
    $hasTm = false;

    foreach ($btBlocks[1] as $blk) {
        // Tokenize operators inside BT..ET without breaking on multi-line (...) literals
        $pos = 0;
        $len = strlen($blk);
        $operands = [];

        while ($pos < $len) {
            $ch = $blk[$pos];
            if ($ch === ' ' || $ch === "\t" || $ch === "\r" || $ch === "\n" || $ch === "\f" || $ch === "\0") {
                $pos++;
                continue;
            }
            if ($ch === '%') {
                $nl = strpos($blk, "\n", $pos);
                $pos = ($nl === false) ? $len : ($nl + 1);
                continue;
            }
            if ($ch === '(') {
                $depth = 1;
                $start = ++$pos;
                while ($pos < $len && $depth > 0) {
                    $c = $blk[$pos];
                    if ($c === '\\') {
                        $pos += 2;
                        continue;
                    }
                    if ($c === '(') $depth++;
                    elseif ($c === ')') $depth--;
                    $pos++;
                }
                $litRaw = substr($blk, $start, max(0, $pos - 1 - $start));
                $operands[] = ['type' => 'str', 'val' => mutasi_decode_pdf_literal($litRaw)];
                continue;
            }
            if ($ch === '<') {
                if ($pos + 1 < $len && $blk[$pos + 1] === '<') {
                    $endDict = strpos($blk, '>>', $pos + 2);
                    $pos = ($endDict === false) ? $len : ($endDict + 2);
                    continue;
                }
                $endHex = strpos($blk, '>', $pos + 1);
                $hexRaw = ($endHex === false) ? '' : substr($blk, $pos + 1, $endHex - $pos - 1);
                $pos = ($endHex === false) ? $len : ($endHex + 1);
                $hexClean = preg_replace('/[^0-9a-fA-F]/', '', $hexRaw);
                if (strlen($hexClean) % 2 === 1) $hexClean .= '0';
                $bin = $hexClean !== '' ? (@hex2bin($hexClean) ?: '') : '';
                $operands[] = ['type' => 'str', 'val' => $bin];
                continue;
            }
            if ($ch === '[') {
                $arrItems = [];
                $pos++;
                while ($pos < $len) {
                    $ac = $blk[$pos];
                    if ($ac === ']') { $pos++; break; }
                    if ($ac === '(') {
                        $depth = 1;
                        $start = ++$pos;
                        while ($pos < $len && $depth > 0) {
                            $c = $blk[$pos];
                            if ($c === '\\') { $pos += 2; continue; }
                            if ($c === '(') $depth++;
                            elseif ($c === ')') $depth--;
                            $pos++;
                        }
                        $litRaw = substr($blk, $start, max(0, $pos - 1 - $start));
                        $arrItems[] = mutasi_decode_pdf_literal($litRaw);
                        continue;
                    }
                    if ($ac === '<') {
                        $endHex = strpos($blk, '>', $pos + 1);
                        $hexRaw = ($endHex === false) ? '' : substr($blk, $pos + 1, $endHex - $pos - 1);
                        $pos = ($endHex === false) ? $len : ($endHex + 1);
                        $hexClean = preg_replace('/[^0-9a-fA-F]/', '', $hexRaw);
                        if (strlen($hexClean) % 2 === 1) $hexClean .= '0';
                        if ($hexClean !== '') $arrItems[] = (@hex2bin($hexClean) ?: '');
                        continue;
                    }
                    $pos++;
                }
                $operands[] = ['type' => 'arr', 'val' => $arrItems];
                continue;
            }
            if ($ch === '/') {
                $pos++;
                $start = $pos;
                while ($pos < $len && !preg_match('/[\s\(\)<>\[\]\/%]/', $blk[$pos])) $pos++;
                $operands[] = ['type' => 'name', 'val' => substr($blk, $start, $pos - $start)];
                continue;
            }
            $start = $pos;
            while ($pos < $len && !preg_match('/[\s\(\)<>\[\]\/%]/', $blk[$pos])) $pos++;
            $tok = substr($blk, $start, $pos - $start);
            if ($tok === '') { $pos++; continue; }

            if (is_numeric($tok)) {
                $operands[] = ['type' => 'num', 'val' => (float)$tok];
                continue;
            }

            // PDF Text Operator
            if ($tok === 'Tf' && count($operands) >= 2) {
                $nameOp = $operands[count($operands) - 2];
                if ($nameOp['type'] === 'name') $curFont = $nameOp['val'];
            } elseif ($tok === 'Tm' && count($operands) >= 6) {
                $curX = (float)$operands[count($operands) - 2]['val'];
                $curY = round((float)$operands[count($operands) - 1]['val'], 1);
                $hasTm = true;
            } elseif (($tok === 'Td' || $tok === 'TD') && count($operands) >= 2) {
                $curX += (float)$operands[count($operands) - 2]['val'];
                $curY = round($curY + (float)$operands[count($operands) - 1]['val'], 1);
                $hasTm = true;
            } elseif ($tok === 'T*') {
                $curY = round($curY - 10.0, 1);
            } elseif (($tok === 'Tj' || $tok === "'" || $tok === '"') && count($operands) >= 1) {
                if ($tok === "'") $curY = round($curY - 10.0, 1);
                $last = end($operands);
                if ($last['type'] === 'str') {
                    $txt = trim(mutasi_decode_pdf_bytes_with_font($last['val'], $curFont, $fontCMaps));
                    if ($txt !== '') {
                        if ($hasTm) $rowsByY[] = ['x' => $curX, 'y' => $curY, 'txt' => $txt];
                        else $fallbackLines[] = $txt;
                    }
                }
            } elseif ($tok === 'TJ' && count($operands) >= 1) {
                $last = end($operands);
                if ($last['type'] === 'arr') {
                    $joined = '';
                    foreach ($last['val'] as $pieceBytes) {
                        $joined .= mutasi_decode_pdf_bytes_with_font($pieceBytes, $curFont, $fontCMaps);
                    }
                    $joined = trim($joined);
                    if ($joined !== '') {
                        if ($hasTm) $rowsByY[] = ['x' => $curX, 'y' => $curY, 'txt' => $joined];
                        else $fallbackLines[] = $joined;
                    }
                }
            }
            $operands = [];
        }
    }

    // Group rows with Y tolerance 1.5pt
    $grouped = [];
    if (!empty($rowsByY)) {
        usort($rowsByY, fn($a, $b) => ($b['y'] <=> $a['y']) ?: ($a['x'] <=> $b['x']));
        foreach ($rowsByY as $it) {
            $placed = false;
            for ($g = count($grouped) - 1; $g >= max(0, count($grouped) - 3); $g--) {
                if (abs($grouped[$g]['y'] - $it['y']) <= 1.5) {
                    $grouped[$g]['items'][] = ['x' => $it['x'], 'txt' => $it['txt']];
                    $placed = true;
                    break;
                }
            }
            if (!$placed) {
                $grouped[] = [
                    'y'     => $it['y'],
                    'items' => [['x' => $it['x'], 'txt' => $it['txt']]],
                ];
            }
        }
        foreach ($grouped as &$gr) {
            usort($gr['items'], fn($a, $b) => $a['x'] <=> $b['x']);
            $gr['text'] = trim(implode(' ', array_column($gr['items'], 'txt')));
        }
        unset($gr);
    }
    foreach ($fallbackLines as $fl) {
        $grouped[] = ['y' => 0.0, 'items' => [['x' => 0.0, 'txt' => $fl]], 'text' => $fl];
    }
    return $grouped;
}

function mutasi_parse_pdf_bca_or_text(string $filePath, ?string $periodeAwal = null, ?string $periodeAkhir = null): array {
    $raw = file_get_contents($filePath);
    if ($raw === false || substr($raw, 0, 4) !== '%PDF') {
        throw new Exception('File PDF tidak valid.');
    }

    // 1. Parse all indirect objects cleanly
    $objs = [];
    if (preg_match_all('/(\d+)\s+\d+\s+obj\b(.*?)endobj/s', $raw, $om, PREG_SET_ORDER)) {
        foreach ($om as $m) {
            $id = (int)$m[1];
            $body = $m[2];
            $stream = null;
            if (preg_match('/^(.*?)stream(?:\r\n|\n)(.*?)(?:\r\n|\n)?endstream/s', $body, $sm)) {
                $dict = $sm[1];
                $sdata = $sm[2];
                if (stripos($dict, '/FlateDecode') !== false && function_exists('gzuncompress')) {
                    $dec = @gzuncompress($sdata);
                    if ($dec === false) $dec = @gzinflate(substr($sdata, 2));
                    if ($dec !== false) $sdata = $dec;
                }
                $stream = $sdata;
            } else {
                $dict = $body;
            }
            $objs[$id] = ['dict' => $dict, 'stream' => $stream];
        }
    }

    // Helper: resolve Font dict => fontCMaps
    $resolveFonts = function(string $dict) use ($objs): array {
        $fontCMaps = [];
        $fontDictStr = '';
        if (preg_match('/\/Font\s*<<(.*?)>>/s', $dict, $fm)) {
            $fontDictStr = $fm[1];
        } elseif (preg_match('/\/Font\s+(\d+)\s+\d+\s+R/', $dict, $fref) && isset($objs[(int)$fref[1]])) {
            $fontDictStr = $objs[(int)$fref[1]]['dict'];
        }
        if ($fontDictStr !== '' && preg_match_all('/\/([A-Za-z0-9_]+)\s+(\d+)\s+\d+\s+R/', $fontDictStr, $refs, PREG_SET_ORDER)) {
            foreach ($refs as $rf) {
                $fname = $rf[1];
                $fobjId = (int)$rf[2];
                if (isset($objs[$fobjId]) && preg_match('/\/ToUnicode\s+(\d+)\s+\d+\s+R/', $objs[$fobjId]['dict'], $tum)) {
                    $tuId = (int)$tum[1];
                    if (isset($objs[$tuId]['stream'])) {
                        $fontCMaps[$fname] = mutasi_parse_tounicode_cmap($objs[$tuId]['stream']);
                    }
                }
            }
        }
        return $fontCMaps;
    };

    // 2. Collect rows per Page object in order
    $allRowObjs = [];
    $globalFontCMaps = [];
    foreach ($objs as $o) {
        $globalFontCMaps = $globalFontCMaps + $resolveFonts($o['dict']);
    }

    $foundPage = false;
    foreach ($objs as $o) {
        if (!preg_match('/\/Type\s*\/Page\b(?!s)/', $o['dict'])) continue;
        $foundPage = true;

        $resDict = $o['dict'];
        if (preg_match('/\/Resources\s+(\d+)\s+\d+\s+R/', $o['dict'], $rref) && isset($objs[(int)$rref[1]])) {
            $resDict = $objs[(int)$rref[1]]['dict'];
        }
        $pageFonts = $resolveFonts($resDict);
        if (empty($pageFonts) && preg_match('/\/Parent\s+(\d+)\s+\d+\s+R/', $o['dict'], $pref) && isset($objs[(int)$pref[1]])) {
            $pageFonts = $resolveFonts($objs[(int)$pref[1]]['dict']);
        }
        if (empty($pageFonts)) $pageFonts = $globalFontCMaps;

        $contentIds = [];
        if (preg_match('/\/Contents\s*\[(.*?)\]/s', $o['dict'], $carr)) {
            if (preg_match_all('/(\d+)\s+\d+\s+R/', $carr[1], $cids)) {
                foreach ($cids[1] as $cid) $contentIds[] = (int)$cid;
            }
        } elseif (preg_match('/\/Contents\s+(\d+)\s+\d+\s+R/', $o['dict'], $csingle)) {
            $contentIds[] = (int)$csingle[1];
        }

        $combinedStream = '';
        foreach ($contentIds as $cid) {
            if (isset($objs[$cid]['stream'])) {
                $combinedStream .= "\n" . $objs[$cid]['stream'];
            }
        }
        if ($combinedStream !== '') {
            foreach (mutasi_extract_pdf_bt_rows($combinedStream, $pageFonts) as $gr) {
                $allRowObjs[] = $gr;
            }
        }
    }

    // Fallback if PDF has no explicit /Page objects
    if (!$foundPage || empty($allRowObjs)) {
        foreach ($objs as $o) {
            if ($o['stream'] !== null && strpos($o['stream'], 'BT') !== false && (strpos($o['stream'], 'Tj') !== false || strpos($o['stream'], 'TJ') !== false)) {
                foreach (mutasi_extract_pdf_bt_rows($o['stream'], $globalFontCMaps) as $gr) {
                    $allRowObjs[] = $gr;
                }
            }
        }
    }

    $allText = implode("\n", array_column($allRowObjs, 'text'));
    $meta = [
        'judul_mutasi'   => 'MUTASI REKENING',
        'nomor_rekening' => '',
        'nama_bank'      => (stripos($allText, 'BCA') !== false || stripos($raw, 'BCA') !== false) ? 'BCA' : ((stripos($allText, 'Mandiri') !== false) ? 'Mandiri' : ''),
        'cabang_bank'    => '',
        'atas_nama'      => '',
        'peruntukan'     => '',
    ];

    $rawTx = [];
    $allDates = [];
    $inTxSection = false;
    $footerStops = ['SALDO AWAL', 'MUTASI KREDIT', 'MUTASI DEBIT', 'SALDO AKHIR', 'DI-REQUEST OLEH', 'TOTAL AMOUNT', 'CLOSING BALANCE'];

    foreach ($allRowObjs as $row) {
        $clean = trim(preg_replace('/\s+/', ' ', $row['text']));
        if ($clean === '') continue;
        $upper = strtoupper($clean);

        if (preg_match('/^Nama Rekening\s+(.+)$/i', $clean, $m)) {
            $meta['atas_nama'] = trim($m[1]);
            continue;
        }
        if (preg_match('/^Nomor Rekening\s+(.+)$/i', $clean, $m)) {
            $meta['nomor_rekening'] = trim($m[1]);
            continue;
        }
        if (preg_match('/^Jenis Rekening\s+(.+)$/i', $clean, $m)) {
            $meta['peruntukan'] = trim($m[1]);
            continue;
        }
        if (preg_match('/^Periode\s+(.+)$/i', $clean, $m)) {
            $meta['judul_mutasi'] = 'MUTASI REKENING (' . trim($m[1]) . ')';
            continue;
        }

        // Stop wrapping continuation on footers / page headers
        $isStop = false;
        foreach ($footerStops as $fs) {
            if (strpos($upper, $fs) === 0) {
                $isStop = true;
                break;
            }
        }
        if ($isStop || preg_match('/^\d+\s*\/\s*\d+$/', $clean)) {
            $inTxSection = false;
            continue;
        }
        if (stripos($clean, 'No.') === 0 && stripos($clean, 'Keterangan') !== false) {
            $inTxSection = true;
            continue;
        }
        if (preg_match('/^(Efektif\s+Transaksi|Detail Mutasi|Mutasi Rekening|Total Transaksi)/i', $clean)) {
            continue;
        }

        // BCA format: No | Tgl Efektif | Tgl Transaksi | Keterangan | Cabang (4 digit / -) | No Referensi | Debit | Kredit | Saldo
        if (preg_match('/^(\d+)\s+(\d{2}\/\d{2}\/\d{4})\s+(\d{2}\/\d{2}\/\d{4})\s+(.+?)\s+(\d{4}|-)\s+(\S+)\s+([\d,.\-]+)\s+([\d,.\-]+)\s+([\-]?[\d,.]+)$/', $clean, $m)) {
            $inTxSection = true;
            $pd = mutasi_parse_date($m[3]);
            if ($pd['date']) $allDates[] = $pd['date'];
            $rawTx[] = [
                'no_urut'     => (int)$m[1],
                'tanggal_raw' => $pd['display'] ?: $m[3],
                'tanggal'     => $pd['date'],
                'uang_masuk'  => mutasi_parse_number($m[8]),
                'uang_keluar' => mutasi_parse_number($m[7]),
                'saldo_bank'  => mutasi_parse_number($m[9]),
                'keterangan'  => trim($m[4]),
                'ref'         => ($m[6] !== '000000000' && $m[6] !== '-') ? $m[6] : '',
                'bulan'       => $pd['month'],
            ];
            continue;
        }

        // Continuation line for multi-line Keterangan in BCA PDF
        if ($inTxSection && !empty($rawTx)) {
            $lastIdx = count($rawTx) - 1;
            $rawTx[$lastIdx]['keterangan'] = trim($rawTx[$lastIdx]['keterangan'] . ' ' . $clean);
        }
    }

    $details = [];
    foreach ($rawTx as $tx) {
        if ($tx['tanggal'] !== null) {
            if (!empty($periodeAwal) && $tx['tanggal'] < $periodeAwal) continue;
            if (!empty($periodeAkhir) && $tx['tanggal'] > $periodeAkhir) continue;
        }
        $ket = $tx['keterangan'];
        if ($tx['ref'] !== '') {
            $ket .= ' [Ref: ' . $tx['ref'] . ']';
        }
        $details[] = [
            'no_urut'     => $tx['no_urut'],
            'tanggal_raw' => $tx['tanggal_raw'],
            'tanggal'     => $tx['tanggal'],
            'uang_masuk'  => $tx['uang_masuk'],
            'uang_keluar' => $tx['uang_keluar'],
            'saldo_bank'  => $tx['saldo_bank'],
            'keterangan'  => $ket,
            'bulan'       => $tx['bulan'],
        ];
    }

    if (empty($details)) {
        if (!empty($allDates)) {
            $minD = date('d M Y', strtotime(min($allDates)));
            $maxD = date('d M Y', strtotime(max($allDates)));
            $p1D  = $periodeAwal ? date('d M Y', strtotime($periodeAwal)) : '-';
            $p2D  = $periodeAkhir ? date('d M Y', strtotime($periodeAkhir)) : '-';
            throw new Exception("File PDF terbaca (" . count($rawTx) . " transaksi periode $minD s/d $maxD), tetapi tidak ada transaksi dalam Rentang Waktu yang Anda pilih ($p1D s/d $p2D). Silakan sesuaikan Rentang Waktu dengan periode file.");
        }
        throw new Exception('Isi tabel PDF tidak dapat diekstrak secara otomatis. Pastikan PDF adalah e-Statement asli dari bank (bukan hasil scan gambar).');
    }

    return ['meta' => $meta, 'details' => $details];
}

function mutasi_parse_file(string $filePath, string $ext, ?string $periodeAwal = null, ?string $periodeAkhir = null): array {
    $ext = strtolower($ext);
    if ($ext === 'pdf') {
        return mutasi_parse_pdf_bca_or_text($filePath, $periodeAwal, $periodeAkhir);
    }

    if ($ext === 'xlsx') {
        $rawRows = mutasi_read_xlsx_rows($filePath);
    } elseif ($ext === 'xls') {
        $rawRows = mutasi_read_xls_rows($filePath);
    } elseif ($ext === 'csv') {
        $rawRows = mutasi_read_csv_rows($filePath);
    } else {
        throw new Exception("Format file .$ext tidak didukung. Gunakan file Excel (.xls / .xlsx), CSV, atau PDF.");
    }

    $meta = [
        'judul_mutasi'   => '',
        'nomor_rekening' => '',
        'nama_bank'      => '',
        'cabang_bank'    => '',
        'atas_nama'      => '',
        'peruntukan'     => '',
    ];

    $headerRowIdx = -1;
    $colMap = [
        'no'          => -1,
        'tanggal'     => -1,
        'uang_masuk'  => -1,
        'uang_keluar' => -1,
        'saldo_bank'  => -1,
        'keterangan'  => -1,
        'ref_no'      => -1,
        'bulan'       => -1,
    ];
    $isMandiriMcm = false;

    foreach ($rawRows as $rIdx => $rObj) {
        $cells = $rObj['cells'];
        $upperCells = array_map(fn($c) => strtoupper(trim(preg_replace('/\s+/', ' ', (string)$c))), $cells);

        $idxNo = -1; $idxTgl = -1; $idxMasuk = -1; $idxKeluar = -1; $idxSaldo = -1; $idxKet = -1; $idxRef = -1; $idxBln = -1;
        foreach ($upperCells as $cIdx => $txt) {
            if ($txt === '') continue;
            if ($txt === 'NO' || $txt === 'NO.') {
                $idxNo = $cIdx;
            } elseif ($txt === 'TANGGAL' || $txt === 'TGL' || $txt === 'POSTING DATE' || $txt === 'TANGGAL TRANSAKSI') {
                $idxTgl = $cIdx;
            } elseif ($idxTgl < 0 && $txt === 'TANGGAL EFEKTIF') {
                $idxTgl = $cIdx;
            } elseif (strpos($txt, 'UANG MASUK') !== false || $txt === 'MASUK' || $txt === 'CREDIT' || $txt === 'KREDIT' || $txt === 'MUTASI KREDIT') {
                $idxMasuk = $cIdx;
            } elseif (strpos($txt, 'UANG KELUAR') !== false || $txt === 'KELUAR' || $txt === 'DEBIT' || $txt === 'MUTASI DEBIT') {
                $idxKeluar = $cIdx;
            } elseif ($txt === 'SALDO BANK' || $txt === 'SALDO' || $txt === 'BALANCE') {
                $idxSaldo = $cIdx;
            } elseif (strpos($txt, 'KETERANGAN') !== false || strpos($txt, 'URAIAN') !== false || $txt === 'REMARK') {
                $idxKet = $cIdx;
            } elseif ($txt === 'REFERENCE NO' || $txt === 'NO REFERENSI' || $txt === 'NO. REFERENSI') {
                $idxRef = $cIdx;
            } elseif ($txt === 'BULAN' || $txt === 'MONTH') {
                $idxBln = $cIdx;
            }
        }

        if ($idxTgl >= 0 && ($idxMasuk >= 0 || $idxKeluar >= 0) && ($idxKet >= 0 || $idxSaldo >= 0)) {
            $headerRowIdx = $rIdx;
            $colMap = [
                'no'          => $idxNo,
                'tanggal'     => $idxTgl,
                'uang_masuk'  => $idxMasuk,
                'uang_keluar' => $idxKeluar,
                'saldo_bank'  => $idxSaldo,
                'keterangan'  => $idxKet,
                'ref_no'      => $idxRef,
                'bulan'       => $idxBln,
            ];
            if (in_array('POSTING DATE', $upperCells, true) && in_array('REMARK', $upperCells, true)) {
                $isMandiriMcm = true;
            }
            break;
        }

        // Ambil metadata rekening sebelum header tabel
        foreach ($cells as $cIdx => $val) {
            $label = strtolower(trim(str_replace(':', '', (string)$val)));
            if ($label === '') continue;
            if ($meta['judul_mutasi'] === '' && strpos($label, 'mutasi rekening') !== false) {
                $meta['judul_mutasi'] = trim((string)$val);
            }
            $nextVal = '';
            for ($k = $cIdx + 1; $k < count($cells); $k++) {
                $cand = trim((string)$cells[$k]);
                if ($cand !== '' && $cand !== ':') {
                    $nextVal = $cand;
                    break;
                }
            }
            if ($nextVal === '') continue;
            if ($meta['nomor_rekening'] === '' && (strpos($label, 'nomor rekening') !== false || strpos($label, 'no rekening') !== false || strpos($label, 'no. rekening') !== false || $label === 'account no')) {
                if (is_numeric($nextVal) && stripos($nextVal, 'e') !== false) {
                    $nextVal = sprintf('%.0f', (float)$nextVal);
                }
                $meta['nomor_rekening'] = $nextVal;
            } elseif ($meta['nama_bank'] === '' && $label === 'bank') {
                $meta['nama_bank'] = $nextVal;
            } elseif ($meta['cabang_bank'] === '' && ($label === 'cabang' || $label === 'branch')) {
                $meta['cabang_bank'] = $nextVal;
            } elseif ($meta['atas_nama'] === '' && (strpos($label, 'atas nama') !== false || strpos($label, 'nama rekening') !== false)) {
                $meta['atas_nama'] = $nextVal;
            } elseif ($meta['peruntukan'] === '' && (strpos($label, 'peruntukan') !== false || strpos($label, 'jenis rekening') !== false)) {
                $meta['peruntukan'] = $nextVal;
            } elseif ($meta['judul_mutasi'] === '' && $label === 'period') {
                $meta['judul_mutasi'] = 'MUTASI REKENING (' . $nextVal . ')';
            }
        }
    }

    if ($headerRowIdx < 0) {
        throw new Exception('Header tabel mutasi tidak ditemukan di file.');
    }

    if ($meta['nama_bank'] === '' && $isMandiriMcm) {
        $meta['nama_bank'] = 'Mandiri';
    }
    if ($meta['judul_mutasi'] === '') {
        $meta['judul_mutasi'] = 'MUTASI REKENING';
    }

    $footerStopKeywords = [
        'NO OF DEBIT', 'TOTAL AMOUNT DEBITED', 'NO OF CREDIT', 'TOTAL AMOUNT CREDITED',
        'CLOSING BALANCE', 'SALDO AWAL', 'SALDO AKHIR', 'MUTASI KREDIT', 'MUTASI DEBIT',
    ];

    $allRowsPreFilter = [];
    $allDates = [];
    $seqFallback = 1;

    for ($i = $headerRowIdx + 1; $i < count($rawRows); $i++) {
        $cells = $rawRows[$i]['cells'];
        $dateCols = $rawRows[$i]['dateCols'];

        // Deteksi baris summary footer (mis. Closing Balance / No of Debit di Mandiri MCM)
        $rowUpper = array_map(fn($c) => strtoupper(trim((string)$c)), $cells);
        $isFooter = false;
        foreach ($rowUpper as $ru) {
            if ($ru === '') continue;
            if (in_array($ru, $footerStopKeywords, true)) {
                $isFooter = true;
                break;
            }
        }
        if ($isFooter) break;

        $rawTgl   = $colMap['tanggal'] >= 0 ? trim((string)($cells[$colMap['tanggal']] ?? '')) : '';
        $rawKet   = $colMap['keterangan'] >= 0 ? trim(preg_replace('/\s+/', ' ', (string)($cells[$colMap['keterangan']] ?? ''))) : '';
        $rawRef   = $colMap['ref_no'] >= 0 ? trim((string)($cells[$colMap['ref_no']] ?? '')) : '';
        $rawMasuk = $colMap['uang_masuk'] >= 0 ? ($cells[$colMap['uang_masuk']] ?? '') : '';
        $rawKeluar= $colMap['uang_keluar'] >= 0 ? ($cells[$colMap['uang_keluar']] ?? '') : '';
        $rawSaldo = $colMap['saldo_bank'] >= 0 ? ($cells[$colMap['saldo_bank']] ?? '') : '';
        $rawNo    = $colMap['no'] >= 0 ? trim((string)($cells[$colMap['no']] ?? '')) : '';
        $rawBulan = $colMap['bulan'] >= 0 ? trim((string)($cells[$colMap['bulan']] ?? '')) : '';

        if ($rawTgl === '' && $rawKet === '' && $rawMasuk === '' && $rawKeluar === '' && $rawSaldo === '') {
            continue;
        }
        if (strpos(strtoupper($rawKet), 'TOTAL') === 0 || strpos(strtoupper($rawTgl), 'TOTAL') === 0) {
            continue;
        }

        // Baris lanjutan merged Remark tanpa tanggal dan tanpa nominal (contoh row 112 di Mandiri MCM)
        if ($rawTgl === '' && $rawMasuk === '' && $rawKeluar === '' && $rawSaldo === '' && $rawKet !== '' && !empty($allRowsPreFilter)) {
            $lastIdx = count($allRowsPreFilter) - 1;
            $allRowsPreFilter[$lastIdx]['keterangan'] = trim($allRowsPreFilter[$lastIdx]['keterangan'] . ' ' . $rawKet);
            continue;
        }

        $isDateCell = $colMap['tanggal'] >= 0 && isset($dateCols[$colMap['tanggal']]);
        $parsedDate = mutasi_parse_date($rawTgl, $isDateCell);
        $masuk  = mutasi_parse_number($rawMasuk);
        $keluar = mutasi_parse_number($rawKeluar);
        $saldo  = mutasi_parse_number($rawSaldo);

        if ($parsedDate['date'] === null && $masuk == 0 && $keluar == 0 && $saldo == 0) {
            continue;
        }

        if ($parsedDate['date'] !== null) {
            $allDates[] = $parsedDate['date'];
        }

        $ketFinal = $rawKet;
        if ($rawRef !== '' && $rawRef !== '-' && stripos($ketFinal, $rawRef) === false) {
            $ketFinal = trim($ketFinal . ' [Ref: ' . $rawRef . ']');
        }

        $allRowsPreFilter[] = [
            'no_urut'     => is_numeric($rawNo) ? (int)$rawNo : $seqFallback,
            'tanggal_raw' => $parsedDate['display'] ?: $rawTgl,
            'tanggal'     => $parsedDate['date'],
            'uang_masuk'  => $masuk,
            'uang_keluar' => $keluar,
            'saldo_bank'  => $saldo,
            'keterangan'  => $ketFinal,
            'bulan'       => $rawBulan !== '' ? $rawBulan : $parsedDate['month'],
        ];
        $seqFallback++;
    }

    $details = [];
    foreach ($allRowsPreFilter as $rowItem) {
        if ($rowItem['tanggal'] !== null) {
            if (!empty($periodeAwal) && $rowItem['tanggal'] < $periodeAwal) continue;
            if (!empty($periodeAkhir) && $rowItem['tanggal'] > $periodeAkhir) continue;
        }
        $details[] = $rowItem;
    }

    if (empty($details)) {
        if (!empty($allRowsPreFilter) && !empty($allDates) && (!empty($periodeAwal) || !empty($periodeAkhir))) {
            $minD = date('d M Y', strtotime(min($allDates)));
            $maxD = date('d M Y', strtotime(max($allDates)));
            $p1D  = $periodeAwal ? date('d M Y', strtotime($periodeAwal)) : '-';
            $p2D  = $periodeAkhir ? date('d M Y', strtotime($periodeAkhir)) : '-';
            throw new Exception("File terbaca (" . count($allRowsPreFilter) . " baris transaksi periode $minD s/d $maxD), tetapi tidak ada transaksi dalam Rentang Waktu yang Anda pilih ($p1D s/d $p2D). Silakan sesuaikan Rentang Waktu dengan periode file.");
        }
        throw new Exception('Tidak ada data transaksi mutasi yang dapat dibaca dari file.');
    }

    return [
        'meta'    => $meta,
        'details' => $details,
    ];
}
