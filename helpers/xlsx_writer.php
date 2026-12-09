<?php
// helpers/xlsx_writer.php — penulis .xlsx minimal tanpa library (ZipArchive + SpreadsheetML). LAPAK-TB, TB-3.
// Fitur: banyak sheet, header tebal + latar, sel angka bertipe number (format ribuan), lebar kolom otomatis,
// baris header dibekukan (freeze), baris total tebal opsional. String ditulis sebagai inline string.
//
// Pemakaian:
//   $x = new XlsxWriter();
//   $x->addSheet('Ringkasan', ['Bulan', 'Pendapatan'], [['Januari', 1000]], ['formats' => [1 => 'int'], 'total_row' => true]);
//   $x->download('Laporan.xlsx');
// Format kolom: 'text' | 'int' (#,##0) | 'dec' (#,##0.00) | 'date' (teks YYYY-MM-DD apa adanya). Default: angka → 'int', lainnya → 'text'.

class XlsxWriter
{
    // Indeks style di styles.xml (cellXfs)
    const S_DEFAULT = 0;
    const S_HEADER = 1;
    const S_INT = 2;
    const S_DEC = 3;
    const S_TEXT_BOLD = 4;
    const S_INT_BOLD = 5;
    const S_DEC_BOLD = 6;

    private $sheets = [];

    public function addSheet(string $name, array $headers, array $rows, array $opts = []): void
    {
        $name = preg_replace('/[\[\]\:\*\?\/\\\\]/', ' ', $name);
        $name = mb_substr(trim($name) !== '' ? trim($name) : 'Sheet' . (count($this->sheets) + 1), 0, 31);
        $this->sheets[] = [
            'name' => $name,
            'headers' => array_values($headers),
            'rows' => array_values($rows),
            'formats' => $opts['formats'] ?? [],
            'total_row' => !empty($opts['total_row']),
            'min_width' => $opts['min_width'] ?? 8,
            'max_width' => $opts['max_width'] ?? 50,
        ];
    }

    /** Tulis ke file. Mengembalikan true bila berhasil. */
    public function save(string $path): bool
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('Ekstensi ZipArchive tidak tersedia.');
        }
        if (!$this->sheets) {
            $this->addSheet('Sheet1', [], []);
        }
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Gagal membuat file xlsx.');
        }
        $n = count($this->sheets);
        $zip->addFromString('[Content_Types].xml', $this->contentTypes($n));
        $zip->addFromString('_rels/.rels',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
            . '</Relationships>');
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $zip->addFromString('docProps/core.xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<dc:creator>Lapak Bangsawan</dc:creator>'
            . '<dcterms:created xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:created>'
            . '<dcterms:modified xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:modified>'
            . '</cp:coreProperties>');
        $zip->addFromString('docProps/app.xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"><Application>Lapak Bangsawan</Application></Properties>');
        $zip->addFromString('xl/workbook.xml', $this->workbook());
        $zip->addFromString('xl/_rels/workbook.xml.rels', $this->workbookRels($n));
        $zip->addFromString('xl/styles.xml', $this->styles());
        foreach ($this->sheets as $i => $sheet) {
            $zip->addFromString('xl/worksheets/sheet' . ($i + 1) . '.xml', $this->sheetXml($sheet));
        }
        return $zip->close();
    }

    /** Kirim sebagai unduhan lalu exit. */
    public function download(string $filename): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
        try {
            $this->save($tmp);
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            $safe = preg_replace('/[^A-Za-z0-9._-]/', '-', $filename);
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="' . $safe . '"');
            header('Content-Length: ' . filesize($tmp));
            header('Cache-Control: no-store, max-age=0');
            header('X-Content-Type-Options: nosniff');
            readfile($tmp);
        } finally {
            @unlink($tmp);
        }
        exit;
    }

    // ------------------------------------------------------------------

    private static function esc($s): string
    {
        $s = (string) $s;
        if (!mb_check_encoding($s, 'UTF-8')) {
            $s = mb_convert_encoding($s, 'UTF-8', 'ISO-8859-1');
        }
        // Buang karakter kontrol yang tidak sah di XML 1.0
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s);
        return htmlspecialchars($s, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private static function colLetter(int $i): string
    {
        $s = '';
        $i++;
        while ($i > 0) {
            $m = ($i - 1) % 26;
            $s = chr(65 + $m) . $s;
            $i = intdiv($i - 1, 26);
        }
        return $s;
    }

    private function sheetXml(array $sheet): string
    {
        $headers = $sheet['headers'];
        $rows = $sheet['rows'];
        $formats = $sheet['formats'];
        $ncol = count($headers);
        foreach ($rows as $r) {
            $ncol = max($ncol, count($r));
        }

        // Lebar kolom: panjang isi terpanjang (angka diformat), dibatasi min/max
        $widths = array_fill(0, max($ncol, 1), $sheet['min_width']);
        foreach ($headers as $c => $h) {
            $widths[$c] = max($widths[$c], mb_strlen((string) $h) + 3);
        }
        foreach ($rows as $r) {
            foreach (array_values($r) as $c => $v) {
                $fmt = $formats[$c] ?? null;
                if (is_int($v) || is_float($v) || ($fmt === 'int' || $fmt === 'dec') && is_numeric($v)) {
                    $len = strlen(number_format((float) $v, $fmt === 'dec' ? 2 : 0)) + 2;
                } else {
                    $len = mb_strlen((string) $v) + 2;
                }
                $widths[$c] = max($widths[$c], $len);
            }
        }

        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">';
        $xml .= '<sheetViews><sheetView workbookViewId="0"' . ($headers ? '' : ' tabSelected="0"') . '>';
        if ($headers) {
            $xml .= '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/><selection pane="bottomLeft" activeCell="A2" sqref="A2"/>';
        }
        $xml .= '</sheetView></sheetViews><sheetFormatPr defaultRowHeight="15"/>';
        $xml .= '<cols>';
        foreach ($widths as $c => $w) {
            $w = min($sheet['max_width'], $w);
            $xml .= '<col min="' . ($c + 1) . '" max="' . ($c + 1) . '" width="' . $w . '" customWidth="1"/>';
        }
        $xml .= '</cols><sheetData>';

        $rowNum = 0;
        if ($headers) {
            $rowNum++;
            $xml .= '<row r="1">';
            foreach ($headers as $c => $h) {
                $xml .= '<c r="' . self::colLetter($c) . '1" t="inlineStr" s="' . self::S_HEADER . '"><is><t>' . self::esc($h) . '</t></is></c>';
            }
            $xml .= '</row>';
        }
        $last = count($rows) - 1;
        foreach ($rows as $ri => $r) {
            $rowNum++;
            $bold = $sheet['total_row'] && $ri === $last;
            $xml .= '<row r="' . $rowNum . '">';
            foreach (array_values($r) as $c => $v) {
                if ($v === null || $v === '') {
                    continue;
                }
                $ref = self::colLetter($c) . $rowNum;
                $fmt = $formats[$c] ?? null;
                $isNum = (is_int($v) || is_float($v)) ? $fmt !== 'text' && $fmt !== 'date' : (($fmt === 'int' || $fmt === 'dec') && is_numeric($v));
                if ($isNum) {
                    $num = (float) $v;
                    $style = ($fmt === 'dec' || ($fmt === null && is_float($v) && floor($num) != $num))
                        ? ($bold ? self::S_DEC_BOLD : self::S_DEC)
                        : ($bold ? self::S_INT_BOLD : self::S_INT);
                    $xml .= '<c r="' . $ref . '" s="' . $style . '"><v>' . self::numStr($num) . '</v></c>';
                } else {
                    $xml .= '<c r="' . $ref . '" t="inlineStr"' . ($bold ? ' s="' . self::S_TEXT_BOLD . '"' : '') . '><is><t xml:space="preserve">' . self::esc($v) . '</t></is></c>';
                }
            }
            $xml .= '</row>';
        }
        $xml .= '</sheetData>';
        if ($headers && $rowNum > 1) {
            $xml .= '<autoFilter ref="A1:' . self::colLetter(max(count($headers), 1) - 1) . ($sheet['total_row'] ? $rowNum - 1 : $rowNum) . '"/>';
        }
        $xml .= '<pageMargins left="0.5" right="0.5" top="0.75" bottom="0.75" header="0.3" footer="0.3"/></worksheet>';
        return $xml;
    }

    private static function numStr(float $n): string
    {
        if (floor($n) == $n && abs($n) < 1e15) {
            return number_format($n, 0, '.', '');
        }
        return rtrim(rtrim(number_format($n, 6, '.', ''), '0'), '.');
    }

    private function workbook(): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<bookViews><workbookView activeTab="0"/></bookViews><sheets>';
        $used = [];
        foreach ($this->sheets as $i => $s) {
            $name = $s['name'];
            $k = 2;
            while (isset($used[mb_strtolower($name)])) {
                $name = mb_substr($s['name'], 0, 28) . ' ' . $k++;
            }
            $used[mb_strtolower($name)] = true;
            $xml .= '<sheet name="' . self::esc($name) . '" sheetId="' . ($i + 1) . '" r:id="rId' . ($i + 1) . '"/>';
        }
        // Filter otomatis memerlukan nama tersembunyi _xlnm._FilterDatabase per sheet
        $xml .= '</sheets><definedNames>';
        foreach ($this->sheets as $i => $s) {
            if ($s['headers'] && count($s['rows']) > 0) {
                $lastRow = count($s['rows']) + 1 - ($s['total_row'] ? 1 : 0);
                if ($lastRow < 2) {
                    continue;
                }
                $col = self::colLetter(count($s['headers']) - 1);
                $xml .= '<definedName name="_xlnm._FilterDatabase" localSheetId="' . $i . '" hidden="1">\''
                    . self::esc(str_replace("'", "''", $s['name'])) . '\'!$A$1:$' . $col . '$' . $lastRow . '</definedName>';
            }
        }
        $xml .= '</definedNames></workbook>';
        return str_replace('<definedNames></definedNames>', '', $xml);
    }

    private function workbookRels(int $n): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        for ($i = 1; $i <= $n; $i++) {
            $xml .= '<Relationship Id="rId' . $i . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $i . '.xml"/>';
        }
        $xml .= '<Relationship Id="rId' . ($n + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
        return $xml . '</Relationships>';
    }

    private function contentTypes(int $n): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            . '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>';
        for ($i = 1; $i <= $n; $i++) {
            $xml .= '<Override PartName="/xl/worksheets/sheet' . $i . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }
        return $xml . '</Types>';
    }

    private function styles(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.00"/></numFmts>'
            . '<fonts count="2">'
            . '<font><sz val="11"/><name val="Calibri"/><family val="2"/></font>'
            . '<font><b/><sz val="11"/><name val="Calibri"/><family val="2"/></font>'
            . '</fonts>'
            . '<fills count="3">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFE2E8F0"/><bgColor indexed="64"/></patternFill></fill>'
            . '</fills>'
            . '<borders count="2">'
            . '<border><left/><right/><top/><bottom/><diagonal/></border>'
            . '<border><left/><right/><top/><bottom style="thin"><color rgb="FF94A3B8"/></bottom><diagonal/></border>'
            . '</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="7">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'                                                    // 0 default
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/>'      // 1 header
            . '<xf numFmtId="3" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'                             // 2 #,##0
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'                           // 3 #,##0.00
            . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'                                     // 4 teks tebal
            . '<xf numFmtId="3" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyNumberFormat="1"/>'               // 5 #,##0 tebal
            . '<xf numFmtId="164" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyNumberFormat="1"/>'             // 6 #,##0.00 tebal
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }
}
