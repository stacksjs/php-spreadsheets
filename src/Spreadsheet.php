<?php

declare(strict_types=1);

namespace Stacks\Spreadsheets;

/**
 * The one class an application touches.
 *
 * ```php
 * $sheet = new Sheet('Revenue per day', ['Point', 'Value'], [['2026-08-01', 4250]]);
 *
 * Spreadsheet::csv($sheet);            // a string
 * Spreadsheet::xlsx([$sheet, $other]); // a string of bytes, one tab each
 * Spreadsheet::store($sheet, 'report.xlsx');
 * ```
 *
 * Both writers take one sheet or many, so a caller with a single table never
 * has to think about workbooks. The format follows the extension in `store`,
 * because a file called `.xlsx` holding CSV is a support ticket rather than a
 * flexible API.
 *
 * The API mirrors `ts-spreadsheets` deliberately: the two libraries produce the
 * exports of the same product from different halves of the stack, and one of
 * them being `->generateExcel()` while the other is `::xlsx()` is a small tax
 * paid on every reading of either.
 */
final class Spreadsheet
{
    /** @param Sheet|list<Sheet> $sheets */
    public static function csv(Sheet|array $sheets): string
    {
        return Csv::build(self::normalise($sheets));
    }

    /** @param Sheet|list<Sheet> $sheets */
    public static function xlsx(Sheet|array $sheets): string
    {
        return Xlsx::build(self::normalise($sheets));
    }

    /**
     * Write to a path, choosing the writer from the extension.
     *
     * @param  Sheet|list<Sheet>  $sheets
     */
    public static function store(Sheet|array $sheets, string $path): void
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        $bytes = match ($extension) {
            'csv' => self::csv($sheets),
            'xlsx' => self::xlsx($sheets),
            default => throw new \InvalidArgumentException("Cannot write a {$extension} file; this writes .csv and .xlsx."),
        };

        if (@file_put_contents($path, $bytes) === false) {
            throw new \RuntimeException("Could not write to {$path}.");
        }
    }

    /**
     * The headers a download needs, alongside the bytes.
     *
     * Returned rather than sent, so this stays free of any framework's
     * response object and works the same in Laravel, in a plain script and in
     * a queued job writing to storage.
     *
     * @param  Sheet|list<Sheet>  $sheets
     * @return array{bytes: string, headers: array<string, string>}
     */
    public static function download(Sheet|array $sheets, string $filename): array
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        $bytes = match ($extension) {
            'csv' => self::csv($sheets),
            'xlsx' => self::xlsx($sheets),
            default => throw new \InvalidArgumentException("Cannot write a {$extension} file; this writes .csv and .xlsx."),
        };

        $type = $extension === 'csv'
            ? 'text/csv; charset=utf-8'
            : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

        return [
            'bytes' => $bytes,
            'headers' => [
                'Content-Type' => $type,
                'Content-Length' => (string) strlen($bytes),
                // Quoted and stripped of quotes of its own: a filename carrying
                // one ends the header early and the browser saves the rest of
                // it as the name.
                'Content-Disposition' => 'attachment; filename="'.str_replace('"', '', $filename).'"',
            ],
        ];
    }

    /**
     * @param  Sheet|list<Sheet>  $sheets
     * @return list<Sheet>
     */
    private static function normalise(Sheet|array $sheets): array
    {
        if ($sheets instanceof Sheet) {
            return [$sheets];
        }

        foreach ($sheets as $index => $sheet) {
            if (! $sheet instanceof Sheet) {
                $type = get_debug_type($sheet);
                throw new \InvalidArgumentException("Sheet {$index} is a {$type}, not a Sheet.");
            }
        }

        return array_values($sheets);
    }
}
