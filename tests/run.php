<?php

declare(strict_types=1);

/**
 * The tests.
 *
 * A plain runner rather than phpunit, and deliberately: this library has no
 * dependencies and neither should running its tests. `php tests/run.php` needs
 * php and nothing else, with no composer install, no vendor directory and no
 * network, which is also what makes it cheap in CI.
 *
 * Every xlsx assertion opens the archive. That is the whole point of this file
 * existing. The TypeScript sibling had twenty-nine passing tests while emitting
 * a workbook no reader on earth could open, because the assertions were
 * `length > 0` and "starts with PK", and a broken archive satisfies both.
 *
 *     php tests/run.php
 */

require __DIR__.'/../src/Sheet.php';
require __DIR__.'/../src/Zip.php';
require __DIR__.'/../src/Csv.php';
require __DIR__.'/../src/Xlsx.php';
require __DIR__.'/../src/Spreadsheet.php';

use Stacks\Spreadsheets\Sheet;
use Stacks\Spreadsheets\Spreadsheet;
use Stacks\Spreadsheets\Xlsx;

final class Runner
{
    public int $passed = 0;

    /** @var list<string> */
    public array $failures = [];

    public function test(string $name, callable $body): void
    {
        try {
            $body($this);
            $this->passed++;
        } catch (Throwable $error) {
            $this->failures[] = $name.': '.$error->getMessage();
        }
    }

    public function assert(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new RuntimeException($message);
        }
    }

    public function same(mixed $expected, mixed $actual, string $message): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException(sprintf(
                '%s (expected %s, got %s)',
                $message,
                json_encode($expected, JSON_UNESCAPED_SLASHES),
                json_encode($actual, JSON_UNESCAPED_SLASHES),
            ));
        }
    }
}

/**
 * Read a zip the way a reader does: find the end of central directory record,
 * walk the directory, inflate each entry and check it against its own CRC.
 *
 * Written out rather than handed to ZipArchive, so a failure points at the
 * bytes this library wrote instead of at an extension's opinion of them.
 *
 * @return array<string, string>
 */
function unzip(string $archive): array
{
    $end = strrpos($archive, "\x50\x4b\x05\x06");

    if ($end === false) {
        throw new RuntimeException('no end-of-central-directory record: this is not a zip');
    }

    $count = unpack('v', substr($archive, $end + 10, 2))[1];
    $cursor = unpack('V', substr($archive, $end + 16, 4))[1];
    $entries = [];

    for ($i = 0; $i < $count; $i++) {
        if (substr($archive, $cursor, 4) !== "\x50\x4b\x01\x02") {
            throw new RuntimeException("central directory entry {$i} has the wrong signature");
        }

        $method = unpack('v', substr($archive, $cursor + 10, 2))[1];
        $crc = unpack('V', substr($archive, $cursor + 16, 4))[1];
        $compressed = unpack('V', substr($archive, $cursor + 20, 4))[1];
        $nameLength = unpack('v', substr($archive, $cursor + 28, 2))[1];
        $extraLength = unpack('v', substr($archive, $cursor + 30, 2))[1];
        $commentLength = unpack('v', substr($archive, $cursor + 32, 2))[1];
        $localOffset = unpack('V', substr($archive, $cursor + 42, 4))[1];
        $name = substr($archive, $cursor + 46, $nameLength);

        if (substr($archive, $localOffset, 4) !== "\x50\x4b\x03\x04") {
            throw new RuntimeException("local header for {$name} has the wrong signature");
        }

        $localName = unpack('v', substr($archive, $localOffset + 26, 2))[1];
        $localExtra = unpack('v', substr($archive, $localOffset + 28, 2))[1];
        $start = $localOffset + 30 + $localName + $localExtra;
        $payload = substr($archive, $start, $compressed);

        $content = $method === 0 ? $payload : gzinflate($payload);

        if ($content === false) {
            throw new RuntimeException("{$name} did not inflate");
        }

        if (crc32($content) !== $crc) {
            throw new RuntimeException("{$name} failed its CRC");
        }

        $entries[$name] = $content;
        $cursor += 46 + $nameLength + $extraLength + $commentLength;
    }

    return $entries;
}

/** Every row of a worksheet, as the values a reader would show. */
function rowsOf(string $sheetXml): array
{
    preg_match_all('/<row[^>]*>(.*?)<\/row>/s', $sheetXml, $rowMatches);
    $rows = [];

    foreach ($rowMatches[1] as $rowBody) {
        preg_match_all('/<c\b[^>]*?(t="inlineStr")?\s*(?:\/>|>(.*?)<\/c>)/s', $rowBody, $cellMatches, PREG_SET_ORDER);
        $cells = [];

        foreach ($cellMatches as $cell) {
            $body = $cell[2] ?? '';

            if (($cell[1] ?? '') !== '') {
                preg_match('/<t[^>]*>(.*?)<\/t>/s', $body, $text);
                $cells[] = html_entity_decode($text[1] ?? '', ENT_QUOTES | ENT_XML1, 'UTF-8');

                continue;
            }

            if (preg_match('/<v>(.*?)<\/v>/s', $body, $value)) {
                $cells[] = str_contains($value[1], '.') ? (float) $value[1] : (int) $value[1];

                continue;
            }

            $cells[] = null;
        }

        $rows[] = $cells;
    }

    return $rows;
}

$run = new Runner;

$sample = new Sheet('Revenue per day', ['Point', 'Series', 'Value'], [
    ['2026-08-01T00:00:00Z', 'total', 4250],
    ['2026-08-02T00:00:00Z', 'a, comma & an ampersand', 12],
]);

/*
 * The archive.
 */
$run->test('every entry passes its own CRC', function (Runner $run) use ($sample): void {
    $entries = unzip(Spreadsheet::xlsx($sample));

    $run->same([
        '[Content_Types].xml',
        '_rels/.rels',
        'xl/workbook.xml',
        'xl/_rels/workbook.xml.rels',
        'xl/worksheets/sheet1.xml',
    ], array_keys($entries), 'expected the minimum set of parts');
});

$run->test('an empty workbook still opens', function (Runner $run): void {
    // A report where every block failed is a real thing to export, and a
    // workbook with no sheets in it will not open at all.
    $entries = unzip(Spreadsheet::xlsx([]));

    $run->assert(isset($entries['xl/worksheets/sheet1.xml']), 'expected one empty sheet');
});

/*
 * Cells.
 */
$run->test('text stays text and numbers stay numbers', function (Runner $run) use ($sample): void {
    $entries = unzip(Spreadsheet::xlsx($sample));

    // The heading row used to come back as numbers, because a string written
    // into a bare <v> is a shared string index to Excel and there is no shared
    // string table here.
    $run->same([
        ['Point', 'Series', 'Value'],
        ['2026-08-01T00:00:00Z', 'total', 4250],
        ['2026-08-02T00:00:00Z', 'a, comma & an ampersand', 12],
    ], rowsOf($entries['xl/worksheets/sheet1.xml']), 'expected the values back unchanged');
});

$run->test('a float is written at full precision, not rounded to 14 digits', function (Runner $run): void {
    // (string) (0.1 + 0.2) is "0.3", because casting uses `precision`. A
    // spreadsheet showing 0.3 where the report said 0.30000000000000004 is a
    // disagreement nobody can explain, so the value round trips instead.
    $sum = 0.1 + 0.2;
    $entries = unzip(Spreadsheet::xlsx(Sheet::of(['Value'], [[$sum], [12503.625]])));

    $run->same(
        [['Value'], [$sum], [12503.625]],
        rowsOf($entries['xl/worksheets/sheet1.xml']),
        'expected both floats back exactly',
    );
});

$run->test('an empty cell is empty, not the string nothing', function (Runner $run): void {
    $entries = unzip(Spreadsheet::xlsx(Sheet::of(['A', 'B'], [[null, 'x']])));

    $run->same([['A', 'B'], [null, 'x']], rowsOf($entries['xl/worksheets/sheet1.xml']), 'expected a blank cell');
});

$run->test('a control character does not take the workbook with it', function (Runner $run): void {
    $entries = unzip(Spreadsheet::xlsx(Sheet::of(['A'], [["bell\x07here"]])));

    $run->same([['A'], ['bellhere']], rowsOf($entries['xl/worksheets/sheet1.xml']), 'expected the byte dropped, not the file');
});

$run->test('columns are named properly past Z', function (Runner $run): void {
    $run->same('A', Xlsx::columnRef(0), 'first column');
    $run->same('Z', Xlsx::columnRef(25), 'last single letter');
    // chr(65 + 26) is '[', which is how the sibling library lost cells.
    $run->same('AA', Xlsx::columnRef(26), 'first double letter');
    $run->same('AB', Xlsx::columnRef(27), 'second double letter');
    $run->same('BA', Xlsx::columnRef(52), 'past AZ');

    $wide = Sheet::of(
        array_map(static fn (int $i): string => "H{$i}", range(0, 27)),
        [array_map(static fn (int $i): int => $i, range(0, 27))],
    );

    $entries = unzip(Spreadsheet::xlsx($wide));
    $run->assert(str_contains($entries['xl/worksheets/sheet1.xml'], 'r="AB1"'), 'expected an AB column');
    $run->same(28, count(rowsOf($entries['xl/worksheets/sheet1.xml'])[1]), 'expected every cell kept');
});

/*
 * Tabs.
 */
$run->test('one tab per sheet, named and made safe', function (Runner $run): void {
    $archive = Spreadsheet::xlsx([
        new Sheet('Revenue per day', ['Point'], [['2026-08-01']]),
        new Sheet('Orders by plan/status', ['Series'], [['processing']]),
        new Sheet('Orders by plan/status', ['Series'], [['cancelled']]),
    ]);

    $entries = unzip($archive);
    preg_match_all('/<sheet name="([^"]*)"/', $entries['xl/workbook.xml'], $names);

    // The slash is illegal in a sheet name and a repeat opens the workbook
    // with a repair prompt, so both are corrected rather than passed through.
    $run->same(
        ['Revenue per day', 'Orders by plan status', 'Orders by plan status 2'],
        $names[1],
        'expected the names cleaned and deduplicated',
    );

    $run->assert(isset($entries['xl/worksheets/sheet3.xml']), 'expected three worksheets');
});

$run->test('a name too long for Excel is cut, not refused', function (Runner $run): void {
    $entries = unzip(Spreadsheet::xlsx(new Sheet(str_repeat('long ', 20), ['A'], [['x']])));
    preg_match('/<sheet name="([^"]*)"/', $entries['xl/workbook.xml'], $name);

    $run->assert(mb_strlen($name[1]) <= 31, 'expected 31 characters at most, got '.mb_strlen($name[1]));
});

/*
 * CSV.
 */
$run->test('one sheet is a plain table', function (Runner $run) use ($sample): void {
    $run->same(
        "Point,Series,Value\n2026-08-01T00:00:00Z,total,4250\n2026-08-02T00:00:00Z,\"a, comma & an ampersand\",12",
        Spreadsheet::csv($sample),
        'expected the comma quoted and nothing else',
    );
});

$run->test('several sheets are written one after another', function (Runner $run): void {
    $csv = Spreadsheet::csv([
        new Sheet('First', ['A'], [['one']]),
        new Sheet('Second', ['B'], [['two']]),
    ]);

    $run->same("First\nA\none\n\nSecond\nB\ntwo", $csv, 'expected the names between them');
});

$run->test('a formula in a cell is defused', function (Runner $run): void {
    // The classic CSV injection: an export of somebody else's data opened in
    // Excel, where a leading = runs.
    $csv = Spreadsheet::csv(Sheet::of(['Name'], [['=1+1']]));

    $run->assert(str_contains($csv, '"'."\t".'=1+1"'), 'expected the formula prefixed, got: '.$csv);
});

$run->test('a quote is doubled rather than ending the field', function (Runner $run): void {
    $run->same("A\n\"say \"\"hi\"\"\"", Spreadsheet::csv(Sheet::of(['A'], [['say "hi"']])), 'expected doubled quotes');
});

/*
 * The front door.
 */
$run->test('the extension picks the writer', function (Runner $run) use ($sample): void {
    $path = sys_get_temp_dir().'/php-spreadsheets-'.getmypid();

    Spreadsheet::store($sample, $path.'.csv');
    Spreadsheet::store($sample, $path.'.xlsx');

    $run->assert(str_starts_with((string) file_get_contents($path.'.csv'), 'Point,'), 'expected csv text');
    $run->assert(str_starts_with((string) file_get_contents($path.'.xlsx'), "\x50\x4b"), 'expected zip bytes');

    unlink($path.'.csv');
    unlink($path.'.xlsx');
});

$run->test('a download carries the right type and length', function (Runner $run) use ($sample): void {
    $download = Spreadsheet::download($sample, 'report.xlsx');

    $run->same(
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        $download['headers']['Content-Type'],
        'expected the xlsx type',
    );
    $run->same((string) strlen($download['bytes']), $download['headers']['Content-Length'], 'expected a matching length');
    $run->same('attachment; filename="report.xlsx"', $download['headers']['Content-Disposition'], 'expected the filename');
});

$run->test('a quote in a filename cannot end the header', function (Runner $run) use ($sample): void {
    $download = Spreadsheet::download($sample, 'a"b.csv');

    $run->same('attachment; filename="ab.csv"', $download['headers']['Content-Disposition'], 'expected the quote removed');
});

$run->test('an unknown extension is refused rather than guessed', function (Runner $run) use ($sample): void {
    try {
        Spreadsheet::store($sample, '/tmp/report.pdf');
        $run->assert(false, 'expected a refusal');
    } catch (InvalidArgumentException $error) {
        $run->assert(str_contains($error->getMessage(), 'pdf'), 'expected the extension named');
    }
});

$run->test('a cell that is not a cell is refused at the door', function (Runner $run): void {
    try {
        new Sheet('x', ['A'], [[new stdClass]]);
        $run->assert(false, 'expected a refusal');
    } catch (InvalidArgumentException $error) {
        $run->assert(str_contains($error->getMessage(), 'stdClass'), 'expected the type named');
    }
});

echo "\n";

foreach ($run->failures as $failure) {
    echo "  FAIL  {$failure}\n";
}

printf("\n %d pass, %d fail\n\n", $run->passed, count($run->failures));

exit($run->failures === [] ? 0 : 1);
