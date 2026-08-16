<?php

declare(strict_types=1);

namespace Stacks\Spreadsheets;

/**
 * One tab of a workbook: a name, a heading row, and the rows under it.
 *
 * Deliberately a value object rather than an array shape. The TypeScript
 * sibling models a sheet as `{ name, headings, data }` and a caller who
 * mistypes one of those keys gets an empty column with no complaint; here the
 * constructor is the check, and a sheet that exists is a sheet that is whole.
 *
 * Cells are strings, numbers or null. Anything else is the caller's own type
 * confusion arriving in a spreadsheet, and it is refused at the door rather
 * than stringified into a cell somebody later reads as data.
 */
final class Sheet
{
    /** @var list<list<string|int|float|null>> */
    public readonly array $rows;

    /** @var list<string> */
    public readonly array $headings;

    /**
     * @param  list<string>  $headings
     * @param  list<list<string|int|float|null>>  $rows
     */
    public function __construct(
        public readonly string $name,
        array $headings = [],
        array $rows = [],
    ) {
        foreach ($headings as $index => $heading) {
            if (! is_string($heading)) {
                throw new \InvalidArgumentException("Heading {$index} is not a string.");
            }
        }

        foreach ($rows as $index => $row) {
            if (! is_array($row)) {
                throw new \InvalidArgumentException("Row {$index} is not an array.");
            }

            foreach ($row as $cell) {
                if ($cell !== null && ! is_string($cell) && ! is_int($cell) && ! is_float($cell)) {
                    $type = get_debug_type($cell);
                    throw new \InvalidArgumentException("Row {$index} holds a {$type}; cells are strings, numbers or null.");
                }
            }
        }

        $this->headings = array_values($headings);
        $this->rows = array_values($rows);
    }

    /**
     * A single unnamed sheet, which is what a caller with one table has.
     *
     * `Sheet1` is the name Excel itself defaults to, so a workbook built this
     * way is indistinguishable from one made by hand.
     *
     * @param  list<string>  $headings
     * @param  list<list<string|int|float|null>>  $rows
     */
    public static function of(array $headings, array $rows): self
    {
        return new self('Sheet1', $headings, $rows);
    }

    /** The heading row followed by the data, which is what both writers emit. */
    public function toRows(): array
    {
        return $this->headings === [] ? $this->rows : [$this->headings, ...$this->rows];
    }
}
