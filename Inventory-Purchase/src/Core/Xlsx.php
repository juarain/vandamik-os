<?php

declare(strict_types=1);

namespace VanDamik\Inventory\Core;

/**
 * Minimal Excel (.xlsx) writer — no external library. Numbers stay numbers so
 * totals can be summed in Excel. Falls back to CSV (UTF-8 with BOM, opens in
 * Excel) when the hosting has no ZipArchive.
 */
final class Xlsx
{
    /**
     * @param array<string, array{headers: list<string>, rows: list<list<string|int|float|null>>, numeric?: list<int>}> $sheets
     * @return array{content: string, type: string, ext: string}
     */
    public static function build(array $sheets): array
    {
        if (!class_exists(\ZipArchive::class)) {
            return self::csv($sheets);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::OVERWRITE);

        $sheetXml = [];
        $i = 0;
        foreach ($sheets as $name => $sheet) {
            $i++;
            $sheetXml[$i] = self::sheet($sheet['headers'], $sheet['rows'], $sheet['numeric'] ?? []);
        }

        $names = array_keys($sheets);
        $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
        $workbookSheets = '';
        $workbookRels = '';
        foreach ($names as $index => $name) {
            $n = $index + 1;
            $contentTypes .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $safe = self::esc(mb_substr(preg_replace('/[\\\\\/\?\*\[\]:]/', ' ', (string) $name) ?? 'Data', 0, 31));
            $workbookSheets .= '<sheet name="' . $safe . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
            $workbookRels .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
        }
        $contentTypes .= '</Types>';
        $workbookRels .= '<Relationship Id="rId' . (count($names) + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

        $zip->addFromString('[Content_Types].xml', $contentTypes);
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' . $workbookSheets . '</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $workbookRels . '</Relationships>');
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs></styleSheet>');
        foreach ($sheetXml as $n => $xml) {
            $zip->addFromString('xl/worksheets/sheet' . $n . '.xml', $xml);
        }
        $zip->close();
        $content = (string) file_get_contents($tmp);
        @unlink($tmp);

        return ['content' => $content, 'type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'ext' => 'xlsx'];
    }

    /**
     * @param list<string> $headers
     * @param list<list<string|int|float|null>> $rows
     * @param list<int> $numeric column indexes written as numbers
     */
    private static function sheet(array $headers, array $rows, array $numeric): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        $xml .= self::row(1, $headers, [], 1);
        foreach ($rows as $index => $row) {
            $xml .= self::row($index + 2, $row, $numeric, 0);
        }

        return $xml . '</sheetData></worksheet>';
    }

    /** @param list<string|int|float|null> $cells @param list<int> $numeric */
    private static function row(int $r, array $cells, array $numeric, int $style): string
    {
        $xml = '<row r="' . $r . '">';
        foreach (array_values($cells) as $c => $value) {
            $ref = self::col($c) . $r;
            $s = $style > 0 ? ' s="' . $style . '"' : '';
            if ($value === null || $value === '') {
                $xml .= '<c r="' . $ref . '"' . $s . '/>';
            } elseif (in_array($c, $numeric, true) && is_numeric($value)) {
                $xml .= '<c r="' . $ref . '"' . $s . '><v>' . self::esc((string) $value) . '</v></c>';
            } else {
                $xml .= '<c r="' . $ref . '" t="inlineStr"' . $s . '><is><t xml:space="preserve">' . self::esc((string) $value) . '</t></is></c>';
            }
        }

        return $xml . '</row>';
    }

    private static function col(int $index): string
    {
        $name = '';
        $index++;
        while ($index > 0) {
            $mod = ($index - 1) % 26;
            $name = chr(65 + $mod) . $name;
            $index = intdiv($index - 1, 26);
        }

        return $name;
    }

    private static function esc(string $value): string
    {
        $value = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value);

        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /**
     * @param array<string, array{headers: list<string>, rows: list<list<string|int|float|null>>}> $sheets
     * @return array{content: string, type: string, ext: string}
     */
    private static function csv(array $sheets): array
    {
        $out = fopen('php://temp', 'w+');
        fwrite($out, "\xEF\xBB\xBF");
        foreach ($sheets as $name => $sheet) {
            if (count($sheets) > 1) {
                fputcsv($out, [(string) $name], ';', '"', '');
            }
            fputcsv($out, $sheet['headers'], ';', '"', '');
            foreach ($sheet['rows'] as $row) {
                // Prevent formula injection when opened in Excel.
                $row = array_map(static fn ($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) === 1 ? "'" . $v : $v, $row);
                fputcsv($out, $row, ';', '"', '');
            }
            fwrite($out, "\n");
        }
        rewind($out);
        $content = (string) stream_get_contents($out);
        fclose($out);

        return ['content' => $content, 'type' => 'text/csv; charset=utf-8', 'ext' => 'csv'];
    }
}
