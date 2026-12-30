<?php

namespace Tests\Concerns;

use DateTimeInterface;
use ZipArchive;

/**
 * مصنَّفُ XLSX كما يكتبه برنامجُ جداول: نصوصٌ مشتركة، وأيّامٌ أرقامٌ بتنسيقها، ومعادلاتٌ ومعها نتيجتُها أو بلاها.
 *
 * الخليّةُ نصٌّ أو عددٌ أو منطقيّةٌ أو يومٌ، أو `['f' => المعادلة, 'v' => نتيجتُها]`، أو `['xml' => ما يُكتب كما هو]`، أو null لا خليّة.
 */
trait MakesAWorkbook
{
    /**
     * @param  array<string, list<list<mixed>>>  $sheets  بالاسم
     * @param  array<string, ?string>  $parts  أجزاءٌ تحلّ محلَّ أخرى أو تُزاد، وnull لا يُكتب
     */
    protected static function workbook(array $sheets, array $parts = []): string
    {
        $texts = $names = $rels = $made = [];
        foreach (array_keys($sheets) as $at => $name) {
            $rows = '';
            foreach ($sheets[$name] as $line => $cells) {
                $rows .= '<row r="' . ($line + 1) . '">';
                foreach ($cells as $column => $cell) $rows .= self::cell(chr(65 + $column) . ($line + 1), $cell, $texts);
                $rows .= '</row>';
            }
            $nth = $at + 1;
            $made["xl/worksheets/sheet{$nth}.xml"] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>' . $rows . '</sheetData></worksheet>';
            $names[] = '<sheet name="' . htmlspecialchars($name, ENT_XML1) . '" sheetId="' . $nth . '" r:id="rId' . $nth . '"/>';
            $rels[] = '<Relationship Id="rId' . $nth . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $nth . '.xml"/>';
        }
        $all = $parts + $made + [
            '[Content_Types].xml' => '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>',
            'xl/workbook.xml' => '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><workbookPr/><sheets>' . implode('', $names) . '</sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . implode('', $rels)
                . '<Relationship Id="rId90" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/><Relationship Id="rId91" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="/xl/styles.xml"/></Relationships>',
            'xl/styles.xml' => '<?xml version="1.0"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><numFmts count="2"><numFmt numFmtId="164" formatCode="dd/mm/yyyy hh:mm"/><numFmt numFmtId="165" formatCode="#,##0.00\ &quot;KD ymd&quot;[Red]"/></numFmts>'
                . '<cellStyleXfs count="1"><xf numFmtId="14"/></cellStyleXfs><cellXfs count="4"><xf numFmtId="0"/><xf numFmtId="14"/><xf numFmtId="164"/><xf numFmtId="165"/></cellXfs></styleSheet>',
            'xl/sharedStrings.xml' => '<?xml version="1.0"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' . implode('', array_map(static fn (string $one): string => '<si><t xml:space="preserve">' . htmlspecialchars($one, ENT_XML1) . '</t></si>', $texts)) . '</sst>',
        ];

        return self::archive(array_filter($all, static fn (?string $part): bool => $part !== null));
    }

    /** @param  array<string, string>  $parts */
    protected static function archive(array $parts): string
    {
        $path = tempnam(sys_get_temp_dir(), 'made');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        foreach ($parts as $name => $said) $zip->addFromString($name, $said);
        $zip->close();
        $made = (string) file_get_contents($path);
        unlink($path);

        return $made;
    }

    /** @param  list<string>  $texts */
    private static function cell(string $place, mixed $cell, array &$texts): string
    {
        if ($cell === null) return '';
        if ($cell instanceof DateTimeInterface) {
            $hasATime = $cell->format('His') !== '000000';
            $days = ($cell->getTimestamp() - (int) strtotime('1899-12-30 00:00:00 UTC')) / 86_400;

            return "<c r=\"{$place}\" s=\"" . ($hasATime ? 2 : 1) . '"><v>' . json_encode($days) . '</v></c>';
        }
        if (is_array($cell)) return $cell['xml'] ?? "<c r=\"{$place}\"><f>" . htmlspecialchars($cell['f'], ENT_XML1) . '</f>' . ($cell['v'] === null ? '' : "<v>{$cell['v']}</v>") . '</c>';
        if (is_bool($cell)) return "<c r=\"{$place}\" t=\"b\"><v>" . ($cell ? 1 : 0) . '</v></c>';
        if (is_int($cell) || is_float($cell)) return "<c r=\"{$place}\"><v>" . json_encode($cell) . '</v></c>';

        $nth = array_search($cell, $texts, true);
        if ($nth === false) {
            $nth = count($texts);
            $texts[] = $cell;
        }

        return "<c r=\"{$place}\" t=\"s\"><v>{$nth}</v></c>";
    }
}
