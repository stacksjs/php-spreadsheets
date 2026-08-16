<?php

declare(strict_types=1);

namespace Stacks\Spreadsheets;

/**
 * Sheets in, CSV text out.
 *
 * CSV has no word for a tab. Several sheets are written one after another with
 * the name on a row of its own and a blank line between them: no reader will
 * split that back into tabs, and it is not meant to. It is the arrangement
 * somebody scrolling the file can follow, where three heading rows silently
 * concatenated is not.
 */
final class Csv
{
    /** @param list<Sheet> $sheets */
    public static function build(array $sheets): string
    {
        if (count($sheets) === 1) {
            return self::rows($sheets[0]);
        }

        return implode("\n\n", array_map(
            static fn (Sheet $sheet): string => self::cell($sheet->name)."\n".self::rows($sheet),
            $sheets,
        ));
    }

    private static function rows(Sheet $sheet): string
    {
        return implode("\n", array_map(
            static fn (array $row): string => implode(',', array_map(
                static fn (string|int|float|null $cell): string => self::cell($cell),
                array_values($row),
            )),
            $sheet->toRows(),
        ));
    }

    /**
     * One cell, quoted only where a reader would otherwise misparse it.
     *
     * A lone carriage return breaks a row for the same reason a newline does,
     * and Excel writes them, so it is quoted too. A leading `=`, `+`, `-` or
     * `@` is prefixed with a tab: those are how a spreadsheet is talked into
     * running a formula out of a downloaded file, and an export of somebody
     * else's data is exactly the file that arrives carrying one.
     */
    private static function cell(string|int|float|null $cell): string
    {
        if ($cell === null) {
            return '';
        }

        if (is_int($cell) || is_float($cell)) {
            return (string) json_encode($cell);
        }

        $text = $cell;

        if ($text !== '' && str_contains('=+-@', $text[0])) {
            $text = "\t".$text;
        }

        if (
            str_contains($text, ',')
            || str_contains($text, '"')
            || str_contains($text, "\n")
            || str_contains($text, "\r")
            || str_contains($text, "\t")
        ) {
            return '"'.str_replace('"', '""', $text).'"';
        }

        return $text;
    }
}
