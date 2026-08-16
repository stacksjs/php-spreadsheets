<?php

declare(strict_types=1);

namespace Stacks\Spreadsheets;

/**
 * Sheets in, the bytes of an `.xlsx` file out.
 *
 * The minimum set of parts a reader needs: the content types, the package
 * relationships, the workbook and its relationships, and one worksheet each.
 * No styles, no shared strings, no calc chain. Every one of those is optional,
 * and the shared string table in particular is where the sibling library went
 * wrong: it wrote text into a bare `<v>`, which means "index into the shared
 * strings" to Excel, and pointed at a table that was never written.
 */
final class Xlsx
{
    private const MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const RELS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** @param list<Sheet> $sheets */
    public static function build(array $sheets): string
    {
        if ($sheets === []) {
            // A workbook with no sheets will not open. An empty export is a
            // real thing to ask for, so it gets an empty sheet rather than an
            // error or a file that fails on the far side.
            $sheets = [new Sheet('Sheet1')];
        }

        $taken = [];
        $named = [];

        foreach ($sheets as $sheet) {
            $named[] = new Sheet(
                self::safeName($sheet->name, $taken),
                $sheet->headings,
                $sheet->rows,
            );
        }

        $zip = new Zip;
        $zip->add('[Content_Types].xml', self::contentTypes(count($named)));
        $zip->add('_rels/.rels', self::packageRels());
        $zip->add('xl/workbook.xml', self::workbook($named));
        $zip->add('xl/_rels/workbook.xml.rels', self::workbookRels(count($named)));

        foreach ($named as $index => $sheet) {
            $zip->add('xl/worksheets/sheet'.($index + 1).'.xml', self::worksheet($sheet));
        }

        return $zip->build();
    }

    /**
     * A sheet name Excel will actually open.
     *
     * The rules are Excel's: at most 31 characters, none of `: \ / ? * [ ]`,
     * not blank, and unique in the workbook. A name that breaks one is
     * corrected rather than refused, because a report called "Revenue / cost"
     * is a reasonable thing to call a report and losing the export over the
     * slash is not a reasonable answer to it.
     *
     * @param  array<string, true>  $taken
     */
    private static function safeName(string $name, array &$taken): string
    {
        $cleaned = trim(preg_replace('/[:\\\\\/?*\[\]]/', ' ', $name) ?? '');
        $cleaned = mb_substr($cleaned, 0, 31);

        if ($cleaned === '') {
            $cleaned = 'Sheet';
        }

        $candidate = $cleaned;
        $suffix = 2;

        // Excel compares sheet names case insensitively, so uniqueness has to
        // as well, or the workbook opens with a repair prompt.
        while (isset($taken[mb_strtolower($candidate)])) {
            $room = 31 - strlen((string) $suffix) - 1;
            $candidate = mb_substr($cleaned, 0, $room).' '.$suffix;
            $suffix++;
        }

        $taken[mb_strtolower($candidate)] = true;

        return $candidate;
    }

    /** `A`, `Z`, `AA`, `AB`. Past column 26 a single letter runs into `[`. */
    public static function columnRef(int $index): string
    {
        $ref = '';
        $n = $index;

        do {
            $ref = chr(65 + $n % 26).$ref;
            $n = intdiv($n, 26) - 1;
        } while ($n >= 0);

        return $ref;
    }

    /**
     * XML 1.0 cannot represent most control characters at all, and one stray
     * byte makes the whole workbook unreadable rather than one cell. Tab,
     * newline and carriage return are the three that are legal, so they are the
     * three left alone.
     */
    public static function escape(string $value): string
    {
        $escaped = htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');

        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $escaped) ?? $escaped;
    }

    private static function worksheet(Sheet $sheet): string
    {
        $body = '';

        foreach ($sheet->toRows() as $rowIndex => $row) {
            $cells = '';

            foreach (array_values($row) as $cellIndex => $cell) {
                $ref = self::columnRef($cellIndex).($rowIndex + 1);

                if (is_int($cell) || (is_float($cell) && is_finite($cell))) {
                    // `json_encode` rather than a cast, because casting a float
                    // to string uses `precision`, which is 14 by default and
                    // rounds. An average of 0.30000000000000004 becomes "0.3"
                    // and the spreadsheet quietly disagrees with the report it
                    // came from. `serialize_precision` round trips instead.
                    //
                    // Exponent form, which both produce for very small numbers,
                    // is fine: a numeric `<v>` is an xsd:double and 1.0e-6 is a
                    // valid one.
                    $cells .= '<c r="'.$ref.'"><v>'.json_encode($cell).'</v></c>';

                    continue;
                }

                if ($cell === null || $cell === '') {
                    $cells .= '<c r="'.$ref.'"/>';

                    continue;
                }

                $cells .= '<c r="'.$ref.'" t="inlineStr"><is><t xml:space="preserve">'
                    .self::escape((string) $cell)
                    .'</t></is></c>';
            }

            $body .= '<row r="'.($rowIndex + 1).'">'.$cells.'</row>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="'.self::MAIN.'">'
            .'<sheetData>'.$body.'</sheetData>'
            .'</worksheet>';
    }

    private static function contentTypes(int $count): string
    {
        $overrides = '';

        for ($index = 1; $index <= $count; $index++) {
            $overrides .= '<Override PartName="/xl/worksheets/sheet'.$index.'.xml"'
                .' ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml"'
            .' ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .$overrides
            .'</Types>';
    }

    private static function packageRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="'.self::RELS.'/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';
    }

    /** @param list<Sheet> $sheets */
    private static function workbook(array $sheets): string
    {
        $entries = '';

        foreach ($sheets as $index => $sheet) {
            $entries .= '<sheet name="'.self::escape($sheet->name).'"'
                .' sheetId="'.($index + 1).'" r:id="rId'.($index + 1).'"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="'.self::MAIN.'" xmlns:r="'.self::RELS.'">'
            .'<sheets>'.$entries.'</sheets>'
            .'</workbook>';
    }

    private static function workbookRels(int $count): string
    {
        $entries = '';

        for ($index = 1; $index <= $count; $index++) {
            $entries .= '<Relationship Id="rId'.$index.'" Type="'.self::RELS.'/worksheet"'
                .' Target="worksheets/sheet'.$index.'.xml"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .$entries
            .'</Relationships>';
    }
}
