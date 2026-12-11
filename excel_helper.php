<?php
/**
 * RE_LOCATE / aBility Manager — Lightweight Native Excel (.xlsx) & CSV Helper
 * Zero external dependencies: builds valid OpenXML .xlsx workbooks (with live
 * Reference_Lists sheet + Excel Data Validation dropdowns) and parses uploaded
 * .xlsx or .csv spreadsheets using PHP built-in XML + ZipArchive (with pure-PHP
 * ZIP fallback).
 */

declare(strict_types=1);

if (!function_exists('xlsxXmlEscape')) {
    function xlsxXmlEscape(string $value): string
    {
        // Strip XML 1.0 illegal control characters
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);
        if ($clean === null) {
            $clean = $value;
        }
        return htmlspecialchars($clean, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('xlsxColLetters')) {
    function xlsxColLetters(int $indexZeroBased): string
    {
        $n = $indexZeroBased + 1;
        $letters = '';
        while ($n > 0) {
            $rem = ($n - 1) % 26;
            $letters = chr(65 + $rem) . $letters;
            $n = intdiv($n - 1, 26);
        }
        return $letters;
    }
}

if (!function_exists('xlsxColToIndex')) {
    function xlsxColToIndex(string $cellRef): int
    {
        if (!preg_match('/^([A-Za-z]+)/', $cellRef, $m)) {
            return -1;
        }
        $letters = strtoupper($m[1]);
        $index = 0;
        $len = strlen($letters);
        for ($i = 0; $i < $len; $i++) {
            $index = $index * 26 + (ord($letters[$i]) - 64);
        }
        return $index - 1;
    }
}

if (!function_exists('xlsxCreateZipBinary')) {
    /**
     * Packages an associative array of ['path/in/zip' => 'raw bytes'] into a valid ZIP binary.
     * Uses ZipArchive when available; falls back to a pure-PHP STORE ZIP writer.
     */
    function xlsxCreateZipBinary(array $entries): string
    {
        if (class_exists('ZipArchive')) {
            $tmpFile = tempnam(sys_get_temp_dir(), 'relocate_xlsx_');
            if ($tmpFile !== false) {
                $zip = new ZipArchive();
                if ($zip->open($tmpFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
                    foreach ($entries as $name => $content) {
                        $zip->addFromString((string) $name, (string) $content);
                    }
                    $zip->close();
                    $bin = @file_get_contents($tmpFile);
                    @unlink($tmpFile);
                    if ($bin !== false && strlen($bin) > 0) {
                        return $bin;
                    }
                } else {
                    @unlink($tmpFile);
                }
            }
        }

        // Pure-PHP ZIP writer fallback (STORE method = 0, universally compatible with Excel)
        $localData = '';
        $centralDir = '';
        $offset = 0;
        $count = 0;
        $dosTime = 0;
        $dosDate = ((2026 - 1980) << 9) | (1 << 5) | 1;

        foreach ($entries as $name => $content) {
            $nameStr = str_replace('\\', '/', (string) $name);
            $data = (string) $content;
            $crc = crc32($data);
            $size = strlen($data);
            $nameLen = strlen($nameStr);

            $localHeader = "\x50\x4b\x03\x04"
                . pack('vvvvvVVVvv', 20, 0, 0, $dosTime, $dosDate, $crc, $size, $size, $nameLen, 0)
                . $nameStr;
            $localData .= $localHeader . $data;

            $centralHeader = "\x50\x4b\x01\x02"
                . pack('vvvvvvVVVvvvvvVV', 20, 20, 0, 0, $dosTime, $dosDate, $crc, $size, $size, $nameLen, 0, 0, 0, 0, 0, $offset)
                . $nameStr;
            $centralDir .= $centralHeader;

            $offset += strlen($localHeader) + $size;
            $count++;
        }

        $eocd = "\x50\x4b\x05\x06"
            . pack('vvvvVVv', 0, 0, $count, $count, strlen($centralDir), $offset, 0);

        return $localData . $centralDir . $eocd;
    }
}

if (!function_exists('xlsxReadZipEntries')) {
    /**
     * Reads ZIP entries from a .xlsx file into ['path/in/zip' => 'raw bytes'].
     * Uses ZipArchive when available; falls back to pure-PHP central-directory parser + gzinflate.
     */
    function xlsxReadZipEntries(string $filePath): array
    {
        $entries = [];
        if (class_exists('ZipArchive')) {
            $zip = new ZipArchive();
            if ($zip->open($filePath) === true) {
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $name = $zip->getNameIndex($i);
                    if ($name === false) {
                        continue;
                    }
                    $norm = ltrim(str_replace('\\', '/', $name), '/');
                    $data = $zip->getFromIndex($i);
                    if ($data !== false) {
                        $entries[$norm] = $data;
                    }
                }
                $zip->close();
                return $entries;
            }
        }

        // Pure-PHP ZIP reader fallback
        $raw = @file_get_contents($filePath);
        if ($raw === false || strlen($raw) < 22) {
            return [];
        }
        $eocdPos = strrpos($raw, "\x50\x4b\x05\x06");
        if ($eocdPos === false) {
            return [];
        }
        $eocd = unpack('vdisc/vcdDisc/vcdEntries/vtotalEntries/VcdSize/VcdOffset/vcommentLen', substr($raw, $eocdPos + 4, 18));
        if (!$eocd) {
            return [];
        }
        $pos = (int) $eocd['cdOffset'];
        $end = $pos + (int) $eocd['cdSize'];
        $rawLen = strlen($raw);

        while ($pos + 46 <= $end && $pos + 46 <= $rawLen) {
            if (substr($raw, $pos, 4) !== "\x50\x4b\x01\x02") {
                break;
            }
            $hdr = unpack('vverMade/vverNeed/vflags/vmethod/vtime/vdate/Vcrc/VcompSize/VuncompSize/vnameLen/vextraLen/vcommentLen/vdisk/vintAttr/VextAttr/VlocalOff', substr($raw, $pos + 4, 42));
            if (!$hdr) {
                break;
            }
            $name = substr($raw, $pos + 46, (int) $hdr['nameLen']);
            $pos += 46 + (int) $hdr['nameLen'] + (int) $hdr['extraLen'] + (int) $hdr['commentLen'];

            $locOff = (int) $hdr['localOff'];
            if ($locOff + 30 > $rawLen || substr($raw, $locOff, 4) !== "\x50\x4b\x03\x04") {
                continue;
            }
            $loc = unpack('vver/vflags/vmethod/vtime/vdate/Vcrc/VcompSize/VuncompSize/vnameLen/vextraLen', substr($raw, $locOff + 4, 26));
            if (!$loc) {
                continue;
            }
            $dataOff = $locOff + 30 + (int) $loc['nameLen'] + (int) $loc['extraLen'];
            $compData = substr($raw, $dataOff, (int) $hdr['compSize']);
            $method = (int) $hdr['method'];
            if ($method === 0) {
                $content = $compData;
            } elseif ($method === 8 && function_exists('gzinflate')) {
                $content = @gzinflate($compData);
                if ($content === false) {
                    continue;
                }
            } else {
                continue;
            }
            $norm = ltrim(str_replace('\\', '/', $name), '/');
            $entries[$norm] = $content;
        }
        return $entries;
    }
}

if (!function_exists('xlsxInlineCell')) {
    function xlsxInlineCell(string $ref, string $val, int $styleIdx = 0): string
    {
        $sAttr = $styleIdx > 0 ? ' s="' . $styleIdx . '"' : '';
        return '<c r="' . $ref . '"' . $sAttr . ' t="inlineStr"><is><t xml:space="preserve">' . xlsxXmlEscape($val) . '</t></is></c>';
    }
}

if (!function_exists('buildBulkUsersTemplateXlsx')) {
    /**
     * Builds a styled, Excel-ready .xlsx template for bulk adding users.
     * Includes:
     *   - Sheet 1 (`Users_Upload`): headers, 2 realistic example rows, frozen header,
     *     and Excel Data Validation dropdowns for Department, Role, and Status.
     *   - Sheet 2 (`Reference_Lists`): live Departments & Roles from DB + quick instructions.
     */
    function buildBulkUsersTemplateXlsx(array $departments, array $roles): string
    {
        $deptNames = [];
        foreach ($departments as $d) {
            $name = trim((string) (is_array($d) ? ($d['name'] ?? '') : $d));
            $isActive = is_array($d) ? (int) ($d['is_active'] ?? 1) : 1;
            if ($name !== '' && $isActive === 1 && !in_array($name, $deptNames, true)) {
                $deptNames[] = $name;
            }
        }
        if (empty($deptNames)) {
            $deptNames = ['Audio', 'Sound', 'Lighting', 'Video', 'Electrical', 'Rigging', 'Interpretation', 'Support Staff', 'Operations', 'Warehouse', 'Security', 'Logistics', 'Executive'];
        }

        $roleItems = [];
        foreach ($roles as $r) {
            if (!is_array($r)) {
                continue;
            }
            $key = trim((string) ($r['role_key'] ?? ''));
            $isActive = (int) ($r['is_active'] ?? 1);
            if ($key === '' || $isActive !== 1) {
                continue;
            }
            $roleItems[] = [
                'role_key' => $key,
                'title' => trim((string) ($r['title'] ?? ucwords(str_replace('_', ' ', $key)))),
                'clearance_code' => trim((string) ($r['clearance_code'] ?? 'L2')),
                'department' => trim((string) ($r['department'] ?? 'Operations')),
            ];
        }
        if (empty($roleItems)) {
            $roleItems = [
                ['role_key' => 'technician', 'title' => 'Technician', 'clearance_code' => 'L2', 'department' => 'Sound'],
                ['role_key' => 'sound_engineer', 'title' => 'Sound Engineer', 'clearance_code' => 'L2', 'department' => 'Sound'],
                ['role_key' => 'lighting_tech', 'title' => 'Lighting Technician', 'clearance_code' => 'L2', 'department' => 'Lighting'],
                ['role_key' => 'video_director', 'title' => 'Video Director', 'clearance_code' => 'L2', 'department' => 'Video'],
                ['role_key' => 'rigging_lead', 'title' => 'Rigging Lead', 'clearance_code' => 'L2', 'department' => 'Rigging'],
                ['role_key' => 'support_staff', 'title' => 'Support Staff', 'clearance_code' => 'L1', 'department' => 'Support Staff'],
                ['role_key' => 'security', 'title' => 'Security Officer', 'clearance_code' => 'L1', 'department' => 'Security'],
                ['role_key' => 'driver', 'title' => 'Logistics Driver', 'clearance_code' => 'L1', 'department' => 'Logistics'],
                ['role_key' => 'stock_controller', 'title' => 'Gate Controller', 'clearance_code' => 'L3', 'department' => 'Warehouse'],
                ['role_key' => 'stock_manager', 'title' => 'Site Manager', 'clearance_code' => 'L4', 'department' => 'Warehouse'],
                ['role_key' => 'tech_lead', 'title' => 'Technical Lead', 'clearance_code' => 'L4', 'department' => 'Operations'],
                ['role_key' => 'project_manager', 'title' => 'Project Manager', 'clearance_code' => 'L4', 'department' => 'Operations'],
                ['role_key' => 'admin', 'title' => 'Administrator', 'clearance_code' => 'L4', 'department' => 'Executive'],
            ];
        }

        // Sheet 1: Users_Upload
        $headers1 = [
            'Full Name *',
            'Username',
            'Email',
            'Phone',
            'Department',
            'Role',
            'Password',
            'Badge Code',
            'RFID UID',
            'Status',
        ];
        $firstDept = $deptNames[0] ?? 'Operations';
        foreach ($deptNames as $dn) {
            if (in_array(strtolower($dn), ['sound', 'audio', 'video', 'lighting', 'operations', 'production'], true)) {
                $firstDept = $dn;
                break;
            }
        }
        $sampleRoleKey = $roleItems[0]['role_key'] ?? 'technician';
        foreach ($roleItems as $riItem) {
            $rkLow = strtolower((string) ($riItem['role_key'] ?? ''));
            if ($rkLow === 'technician') {
                $sampleRoleKey = $riItem['role_key'];
                break;
            }
            if (!in_array($rkLow, ['admin', 'administrator', 'manager'], true)) {
                $sampleRoleKey = $riItem['role_key'];
            }
        }
        $sampleRows1 = [
            [
                'Jean Claude Mugisha',
                'jcmugisha',
                'jc.mugisha@ability.rw',
                '+250 788 110 201',
                $firstDept,
                $sampleRoleKey,
                '',
                '',
                '',
                'active',
            ],
            [
                'Alice Uwimana',
                '',
                'alice.uwimana@ability.rw',
                '+250 788 110 202',
                '',
                '',
                '',
                '',
                '',
                'active',
            ],
        ];

        $sheet1RowsXml = '';
        // Row 1 (Header, style 1 = indigo header)
        $sheet1RowsXml .= '<row r="1" ht="26" customHeight="1">';
        foreach ($headers1 as $ci => $h) {
            $ref = xlsxColLetters($ci) . '1';
            $sheet1RowsXml .= xlsxInlineCell($ref, $h, 1);
        }
        $sheet1RowsXml .= '</row>';

        // Sample rows (Row 2-3, style 2 = light subtle tint so users know they can edit/replace)
        foreach ($sampleRows1 as $ri => $rowVals) {
            $rNum = $ri + 2;
            $sheet1RowsXml .= '<row r="' . $rNum . '" ht="21" customHeight="1">';
            foreach ($rowVals as $ci => $v) {
                $ref = xlsxColLetters($ci) . $rNum;
                $sheet1RowsXml .= xlsxInlineCell($ref, (string) $v, 2);
            }
            $sheet1RowsXml .= '</row>';
        }

        $deptEndRow = count($deptNames) + 1;
        $roleEndRow = count($roleItems) + 1;

        $sheet1Xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheetViews><sheetView tabSelected="1" workbookViewId="0">'
            . '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>'
            . '</sheetView></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="20"/>'
            . '<cols>'
            . '<col min="1" max="1" width="26" customWidth="1"/>'
            . '<col min="2" max="2" width="18" customWidth="1"/>'
            . '<col min="3" max="3" width="28" customWidth="1"/>'
            . '<col min="4" max="4" width="20" customWidth="1"/>'
            . '<col min="5" max="5" width="20" customWidth="1"/>'
            . '<col min="6" max="6" width="22" customWidth="1"/>'
            . '<col min="7" max="7" width="18" customWidth="1"/>'
            . '<col min="8" max="8" width="20" customWidth="1"/>'
            . '<col min="9" max="9" width="16" customWidth="1"/>'
            . '<col min="10" max="10" width="14" customWidth="1"/>'
            . '</cols>'
            . '<sheetData>' . $sheet1RowsXml . '</sheetData>'
            . '<dataValidations count="3">'
            . '<dataValidation type="list" allowBlank="1" showInputMessage="1" showErrorMessage="0" sqref="E2:E500" promptTitle="Department" prompt="Pick a department or leave blank to bulk-edit in the app after upload.">'
            . '<formula1>Reference_Lists!$A$2:$A$' . $deptEndRow . '</formula1>'
            . '</dataValidation>'
            . '<dataValidation type="list" allowBlank="1" showInputMessage="1" showErrorMessage="0" sqref="F2:F500" promptTitle="Role" prompt="Pick a role key (or type a Role Title), or leave blank to bulk-edit after upload.">'
            . '<formula1>Reference_Lists!$B$2:$B$' . $roleEndRow . '</formula1>'
            . '</dataValidation>'
            . '<dataValidation type="list" allowBlank="1" showInputMessage="1" showErrorMessage="1" sqref="J2:J500" promptTitle="Status" prompt="Choose active or suspended (defaults to active).">'
            . '<formula1>"active,suspended"</formula1>'
            . '</dataValidation>'
            . '</dataValidations>'
            . '</worksheet>';

        // Sheet 2: Reference_Lists
        $tips = [
            '1. Only "Full Name *" (Column A) is required for every row.',
            '2. Leave "Department" or "Role" blank if you want to assign/edit them in bulk right after uploading!',
            '3. Both Role Keys (e.g. sound_engineer) and Role Titles (e.g. Sound Engineer) are accepted in Column F.',
            '4. Leave "Username", "Password", "Badge Code", or "RFID UID" blank to auto-generate them safely.',
            '5. Sample rows 2-3 in Users_Upload can be edited or deleted before you upload.',
            '6. Save as .xlsx (or .csv) and upload in RE_LOCATE -> Staff & Roles -> Bulk Upload (Excel).',
        ];

        $maxRefRows = max(count($deptNames), count($roleItems), count($tips));
        $headers2 = [
            'Valid Departments',
            'Valid Role Keys',
            'Role Titles (Also Accepted)',
            'Clearance Tier',
            'Role Default Dept',
            'How To Use This Template',
        ];

        $sheet2RowsXml = '<row r="1" ht="24" customHeight="1">';
        foreach ($headers2 as $ci => $h) {
            $sheet2RowsXml .= xlsxInlineCell(xlsxColLetters($ci) . '1', $h, 3);
        }
        $sheet2RowsXml .= '</row>';

        for ($i = 0; $i < $maxRefRows; $i++) {
            $rNum = $i + 2;
            $sheet2RowsXml .= '<row r="' . $rNum . '" ht="20" customHeight="1">';
            $dVal = $deptNames[$i] ?? '';
            $rItem = $roleItems[$i] ?? null;
            $tipVal = $tips[$i] ?? '';
            $sheet2RowsXml .= xlsxInlineCell('A' . $rNum, $dVal, 0);
            $sheet2RowsXml .= xlsxInlineCell('B' . $rNum, $rItem ? $rItem['role_key'] : '', 0);
            $sheet2RowsXml .= xlsxInlineCell('C' . $rNum, $rItem ? $rItem['title'] : '', 0);
            $sheet2RowsXml .= xlsxInlineCell('D' . $rNum, $rItem ? $rItem['clearance_code'] : '', 0);
            $sheet2RowsXml .= xlsxInlineCell('E' . $rNum, $rItem ? $rItem['department'] : '', 0);
            $sheet2RowsXml .= xlsxInlineCell('F' . $rNum, $tipVal, $tipVal !== '' ? 4 : 0);
            $sheet2RowsXml .= '</row>';
        }

        $sheet2Xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheetViews><sheetView workbookViewId="0">'
            . '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>'
            . '</sheetView></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="20"/>'
            . '<cols>'
            . '<col min="1" max="1" width="22" customWidth="1"/>'
            . '<col min="2" max="2" width="22" customWidth="1"/>'
            . '<col min="3" max="3" width="28" customWidth="1"/>'
            . '<col min="4" max="4" width="16" customWidth="1"/>'
            . '<col min="5" max="5" width="20" customWidth="1"/>'
            . '<col min="6" max="6" width="76" customWidth="1"/>'
            . '</cols>'
            . '<sheetData>' . $sheet2RowsXml . '</sheetData>'
            . '</worksheet>';

        $stylesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="4">'
            . '<font><sz val="11"/><color rgb="FF0F172A"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            . '<font><i/><sz val="11"/><color rgb="FF334155"/><name val="Calibri"/></font>'
            . '<font><sz val="10"/><color rgb="FF1E293B"/><name val="Calibri"/></font>'
            . '</fonts>'
            . '<fills count="6">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF4338CA"/><bgColor indexed="64"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFEEF2FF"/><bgColor indexed="64"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF0F766E"/><bgColor indexed="64"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFF8FAFC"/><bgColor indexed="64"/></patternFill></fill>'
            . '</fills>'
            . '<borders count="2">'
            . '<border><left/><right/><top/><bottom/><diagonal/></border>'
            . '<border>'
            . '<left style="thin"><color rgb="FFCBD5E1"/></left>'
            . '<right style="thin"><color rgb="FFCBD5E1"/></right>'
            . '<top style="thin"><color rgb="FFCBD5E1"/></top>'
            . '<bottom style="thin"><color rgb="FFCBD5E1"/></bottom>'
            . '<diagonal/>'
            . '</border>'
            . '</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="5">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            . '<xf numFmtId="0" fontId="2" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            . '<xf numFmtId="0" fontId="1" fillId="4" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            . '<xf numFmtId="0" fontId="3" fillId="5" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            . '</cellXfs>'
            . '</styleSheet>';

        $contentTypesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '</Types>';

        $relsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';

        $workbookXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>'
            . '<sheet name="Users_Upload" sheetId="1" r:id="rId1"/>'
            . '<sheet name="Reference_Lists" sheetId="2" r:id="rId2"/>'
            . '</sheets>'
            . '</workbook>';

        $workbookRelsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>';

        return xlsxCreateZipBinary([
            '[Content_Types].xml' => $contentTypesXml,
            '_rels/.rels' => $relsXml,
            'xl/workbook.xml' => $workbookXml,
            'xl/_rels/workbook.xml.rels' => $workbookRelsXml,
            'xl/styles.xml' => $stylesXml,
            'xl/worksheets/sheet1.xml' => $sheet1Xml,
            'xl/worksheets/sheet2.xml' => $sheet2Xml,
        ]);
    }
}

if (!function_exists('parseXlsxMatrix')) {
    /**
     * Parses the first (or `Users_Upload`) worksheet of an .xlsx file into a 2D array of strings.
     */
    function parseXlsxMatrix(string $filePath): array
    {
        $entries = xlsxReadZipEntries($filePath);
        if (empty($entries)) {
            return ['ok' => false, 'error' => 'Could not read Excel (.xlsx) archive. Make sure the file is a valid .xlsx workbook.'];
        }

        // 1. Shared strings table
        $sharedStrings = [];
        if (isset($entries['xl/sharedStrings.xml'])) {
            $prevUseErrors = libxml_use_internal_errors(true);
            $sst = @simplexml_load_string($entries['xl/sharedStrings.xml']);
            libxml_clear_errors();
            libxml_use_internal_errors($prevUseErrors);
            if ($sst !== false) {
                $sst->registerXPathNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                $siNodes = $sst->xpath('//s:si');
                if (is_array($siNodes)) {
                    foreach ($siNodes as $si) {
                        $si->registerXPathNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                        $tNodes = $si->xpath('.//s:t');
                        $buf = '';
                        if (is_array($tNodes)) {
                            foreach ($tNodes as $tn) {
                                $buf .= (string) $tn;
                            }
                        }
                        $sharedStrings[] = $buf;
                    }
                }
            }
        }

        // 2. Locate target worksheet path
        $targetSheetPath = '';
        if (isset($entries['xl/workbook.xml']) && isset($entries['xl/_rels/workbook.xml.rels'])) {
            $prevUseErrors = libxml_use_internal_errors(true);
            $wb = @simplexml_load_string($entries['xl/workbook.xml']);
            $rels = @simplexml_load_string($entries['xl/_rels/workbook.xml.rels']);
            libxml_clear_errors();
            libxml_use_internal_errors($prevUseErrors);

            $relMap = [];
            if ($rels !== false) {
                foreach ($rels->Relationship as $rel) {
                    $rid = (string) ($rel['Id'] ?? '');
                    $tgt = (string) ($rel['Target'] ?? '');
                    if ($rid !== '' && $tgt !== '') {
                        $relMap[$rid] = ltrim(str_replace('\\', '/', $tgt), '/');
                    }
                }
            }

            if ($wb !== false) {
                $wb->registerXPathNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                $sheets = $wb->xpath('//s:sheets/s:sheet');
                if (is_array($sheets) && !empty($sheets)) {
                    $chosen = $sheets[0];
                    foreach ($sheets as $sh) {
                        $shName = strtolower(trim((string) ($sh['name'] ?? '')));
                        if (in_array($shName, ['users_upload', 'users', 'staff', 'personnel'], true)) {
                            $chosen = $sh;
                            break;
                        }
                    }
                    $rAttrs = $chosen->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                    $rid = (string) ($rAttrs['id'] ?? '');
                    if ($rid !== '' && isset($relMap[$rid])) {
                        $tgt = $relMap[$rid];
                        $targetSheetPath = strpos($tgt, 'xl/') === 0 ? $tgt : 'xl/' . $tgt;
                    }
                }
            }
        }

        if ($targetSheetPath === '' || !isset($entries[$targetSheetPath])) {
            foreach (array_keys($entries) as $k) {
                if (preg_match('#^xl/worksheets/sheet\d+\.xml$#i', $k)) {
                    $targetSheetPath = $k;
                    break;
                }
            }
        }

        if ($targetSheetPath === '' || !isset($entries[$targetSheetPath])) {
            return ['ok' => false, 'error' => 'No worksheet found inside the uploaded .xlsx file.'];
        }

        // 3. Parse worksheet rows
        $prevUseErrors = libxml_use_internal_errors(true);
        $ws = @simplexml_load_string($entries[$targetSheetPath]);
        libxml_clear_errors();
        libxml_use_internal_errors($prevUseErrors);
        if ($ws === false) {
            return ['ok' => false, 'error' => 'Unable to parse worksheet XML inside the uploaded .xlsx file.'];
        }

        $ws->registerXPathNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $rowNodes = $ws->xpath('//s:sheetData/s:row');
        $matrix = [];
        if (is_array($rowNodes)) {
            foreach ($rowNodes as $rNode) {
                $rNode->registerXPathNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                $cellNodes = $rNode->xpath('./s:c');
                if (!is_array($cellNodes) || empty($cellNodes)) {
                    continue;
                }
                $rowArr = [];
                $maxCol = -1;
                $fallbackCol = 0;
                foreach ($cellNodes as $cNode) {
                    $ref = (string) ($cNode['r'] ?? '');
                    $colIdx = $ref !== '' ? xlsxColToIndex($ref) : $fallbackCol;
                    if ($colIdx < 0) {
                        $colIdx = $fallbackCol;
                    }
                    $fallbackCol = $colIdx + 1;

                    $type = (string) ($cNode['t'] ?? '');
                    $val = '';
                    if ($type === 's') {
                        $idx = (int) ((string) ($cNode->v ?? -1));
                        $val = $sharedStrings[$idx] ?? '';
                    } elseif ($type === 'inlineStr') {
                        $cNode->registerXPathNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                        $tNodes = $cNode->xpath('.//s:t');
                        if (is_array($tNodes)) {
                            foreach ($tNodes as $tn) {
                                $val .= (string) $tn;
                            }
                        }
                    } elseif ($type === 'b') {
                        $val = ((string) ($cNode->v ?? '')) === '1' ? 'TRUE' : 'FALSE';
                    } else {
                        $val = (string) ($cNode->v ?? '');
                    }

                    $rowArr[$colIdx] = trim($val);
                    if ($colIdx > $maxCol) {
                        $maxCol = $colIdx;
                    }
                }
                if ($maxCol >= 0) {
                    $dense = [];
                    $hasNonEmpty = false;
                    for ($c = 0; $c <= $maxCol; $c++) {
                        $v = $rowArr[$c] ?? '';
                        if ($v !== '') {
                            $hasNonEmpty = true;
                        }
                        $dense[] = $v;
                    }
                    if ($hasNonEmpty) {
                        $matrix[] = [
                            'excel_row' => (int) ((string) ($rNode['r'] ?? (count($matrix) + 1))),
                            'cells' => $dense,
                        ];
                    }
                }
            }
        }

        return ['ok' => true, 'rows' => $matrix];
    }
}

if (!function_exists('parseCsvMatrix')) {
    function parseCsvMatrix(string $filePath): array
    {
        $raw = @file_get_contents($filePath);
        if ($raw === false) {
            return ['ok' => false, 'error' => 'Could not read uploaded CSV file.'];
        }
        // Strip UTF-8 BOM
        if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) {
            $raw = substr($raw, 3);
        }
        $lines = preg_split("/\r\n|\n|\r/", $raw);
        if (!$lines || empty($lines)) {
            return ['ok' => false, 'error' => 'The uploaded CSV file is empty.'];
        }
        // Detect delimiter from first non-empty line
        $firstLine = '';
        foreach ($lines as $ln) {
            if (trim($ln) !== '') {
                $firstLine = $ln;
                break;
            }
        }
        $delimiter = ',';
        $commaCnt = substr_count($firstLine, ',');
        $semiCnt = substr_count($firstLine, ';');
        $tabCnt = substr_count($firstLine, "\t");
        if ($semiCnt > $commaCnt && $semiCnt >= $tabCnt) {
            $delimiter = ';';
        } elseif ($tabCnt > $commaCnt && $tabCnt > $semiCnt) {
            $delimiter = "\t";
        }

        $fp = fopen('php://temp', 'r+');
        if (!$fp) {
            return ['ok' => false, 'error' => 'Internal error creating temporary CSV stream.'];
        }
        fwrite($fp, $raw);
        rewind($fp);

        $matrix = [];
        $rowNum = 0;
        while (($row = fgetcsv($fp, 0, $delimiter)) !== false) {
            $rowNum++;
            $cleaned = array_map(static function ($v) {
                return trim((string) $v);
            }, $row);
            $hasNonEmpty = false;
            foreach ($cleaned as $v) {
                if ($v !== '') {
                    $hasNonEmpty = true;
                    break;
                }
            }
            if ($hasNonEmpty) {
                $matrix[] = [
                    'excel_row' => $rowNum,
                    'cells' => $cleaned,
                ];
            }
        }
        fclose($fp);
        return ['ok' => true, 'rows' => $matrix];
    }
}

if (!function_exists('parseBulkUsersSpreadsheet')) {
    /**
     * Parses an uploaded .xlsx or .csv file into normalized user record rows.
     */
    function parseBulkUsersSpreadsheet(string $filePath, string $originalFileName): array
    {
        $ext = strtolower(pathinfo($originalFileName, PATHINFO_EXTENSION));
        $fh = @fopen($filePath, 'rb');
        $magic = $fh ? (string) fread($fh, 4) : '';
        if ($fh) {
            fclose($fh);
        }

        $isZip = ($magic === "PK\x03\x04");
        if ($ext === 'xlsx' || $isZip) {
            $parsed = parseXlsxMatrix($filePath);
        } elseif (in_array($ext, ['csv', 'txt'], true)) {
            $parsed = parseCsvMatrix($filePath);
        } elseif ($ext === 'xls') {
            return ['ok' => false, 'error' => 'Legacy .xls format is not supported. Please save your workbook as .xlsx (Excel Workbook) or .csv and upload again.'];
        } else {
            return ['ok' => false, 'error' => 'Unsupported file format. Please upload an Excel (.xlsx) or CSV (.csv) file.'];
        }

        if (empty($parsed['ok'])) {
            return $parsed;
        }

        $rows = $parsed['rows'] ?? [];
        if (count($rows) < 2) {
            return ['ok' => false, 'error' => 'The file has no data rows below the header row. Add at least one user row and try again.'];
        }

        // Map header row to canonical fields
        $headerAliases = [
            'fullname' => 'full_name',
            'name' => 'full_name',
            'staffname' => 'full_name',
            'employeename' => 'full_name',
            'personname' => 'full_name',
            'membername' => 'full_name',
            'username' => 'username',
            'login' => 'username',
            'userid' => 'username',
            'handle' => 'username',
            'email' => 'email',
            'emailaddress' => 'email',
            'mail' => 'email',
            'phone' => 'phone',
            'phonenumber' => 'phone',
            'mobile' => 'phone',
            'telephone' => 'phone',
            'tel' => 'phone',
            'contact' => 'phone',
            'department' => 'department',
            'dept' => 'department',
            'division' => 'department',
            'team' => 'department',
            'unit' => 'department',
            'role' => 'role',
            'rolekey' => 'role',
            'roletitle' => 'role',
            'designation' => 'role',
            'position' => 'role',
            'jobtitle' => 'role',
            'title' => 'role',
            'password' => 'password',
            'initialpassword' => 'password',
            'pass' => 'password',
            'badgecode' => 'badge_code',
            'badge' => 'badge_code',
            'badgebarcode' => 'badge_code',
            'rfiduid' => 'rfid_uid',
            'rfid' => 'rfid_uid',
            'rfidcode' => 'rfid_uid',
            'status' => 'status',
            'badgestatus' => 'status',
            'accountstatus' => 'status',
        ];

        $headerCells = $rows[0]['cells'] ?? [];
        $colMap = [];
        foreach ($headerCells as $idx => $hRaw) {
            $norm = strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', (string) $hRaw));
            if ($norm !== '' && isset($headerAliases[$norm])) {
                $field = $headerAliases[$norm];
                if (!isset($colMap[$field])) {
                    $colMap[$field] = $idx;
                }
            }
        }

        // Also support First Name + Last Name split columns if present
        $firstNameIdx = null;
        $lastNameIdx = null;
        if (!isset($colMap['full_name'])) {
            foreach ($headerCells as $idx => $hRaw) {
                $norm = strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', (string) $hRaw));
                if (in_array($norm, ['firstname', 'givenname', 'fname'], true)) {
                    $firstNameIdx = $idx;
                } elseif (in_array($norm, ['lastname', 'surname', 'familyname', 'lname'], true)) {
                    $lastNameIdx = $idx;
                }
            }
        }

        if (!isset($colMap['full_name']) && $firstNameIdx === null) {
            return [
                'ok' => false,
                'error' => 'Missing required "Full Name" column in header row. Please download and use the Excel template provided.',
            ];
        }

        $records = [];
        $rowCount = count($rows);
        for ($i = 1; $i < $rowCount; $i++) {
            $cells = $rows[$i]['cells'] ?? [];
            $excelRow = (int) ($rows[$i]['excel_row'] ?? ($i + 1));

            $getCell = static function (string $field) use ($colMap, $cells): string {
                if (!isset($colMap[$field])) {
                    return '';
                }
                return trim((string) ($cells[$colMap[$field]] ?? ''));
            };

            $fullName = $getCell('full_name');
            if ($fullName === '' && $firstNameIdx !== null) {
                $fn = trim((string) ($cells[$firstNameIdx] ?? ''));
                $ln = $lastNameIdx !== null ? trim((string) ($cells[$lastNameIdx] ?? '')) : '';
                $fullName = trim($fn . ' ' . $ln);
            }

            $rec = [
                'excel_row' => $excelRow,
                'full_name' => $fullName,
                'username' => $getCell('username'),
                'email' => $getCell('email'),
                'phone' => $getCell('phone'),
                'department' => $getCell('department'),
                'role' => $getCell('role'),
                'password' => $getCell('password'),
                'badge_code' => $getCell('badge_code'),
                'rfid_uid' => $getCell('rfid_uid'),
                'status' => strtolower($getCell('status')),
            ];

            // Skip completely blank records
            if (
                $rec['full_name'] === ''
                && $rec['username'] === ''
                && $rec['email'] === ''
                && $rec['phone'] === ''
            ) {
                continue;
            }

            $records[] = $rec;
            if (count($records) >= 500) {
                break;
            }
        }

        if (empty($records)) {
            return ['ok' => false, 'error' => 'No user rows found in the uploaded file.'];
        }

        return [
            'ok' => true,
            'records' => $records,
            'detected_columns' => array_keys($colMap),
        ];
    }
}
