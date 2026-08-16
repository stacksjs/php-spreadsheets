<?php

declare(strict_types=1);

namespace Stacks\Spreadsheets;

/**
 * A ZIP archive, written by hand.
 *
 * An xlsx is a zip, so this file decides whether the workbook opens at all.
 * PHP ships `ZipArchive`, and it is not used here for one reason: it is an
 * optional extension. A library whose only job is producing a file should not
 * be the reason a deploy fails on a box built without `--enable-zip`, and the
 * format is small enough to write correctly. `gzdeflate` is core.
 *
 * The TypeScript sibling got every one of these details wrong at once and
 * still returned bytes that began `PK`, which is why the tests next door open
 * the archive rather than sniffing its first two bytes. In order:
 *
 * - it compressed with gzip, which is deflate wrapped in a header and a
 *   trailer, and stored the result as though it were the raw stream a zip
 *   entry holds;
 * - it wrote the compression method into the version field, so a reader saw
 *   "stored" over deflated bytes;
 * - it left every CRC at zero;
 * - and it ended the archive with twenty-two zero bytes where the
 *   end of central directory record goes, so nothing could find the directory.
 *
 * Each of those alone makes the file unopenable. Written out here so the next
 * person to touch it knows which fields are load bearing.
 */
final class Zip
{
    /** @var list<array{name: string, bytes: string}> */
    private array $entries = [];

    public function add(string $name, string $bytes): self
    {
        $this->entries[] = ['name' => $name, 'bytes' => $bytes];

        return $this;
    }

    public function build(): string
    {
        $locals = '';
        $central = '';
        $offset = 0;

        foreach ($this->entries as $entry) {
            $name = $entry['name'];
            $bytes = $entry['bytes'];
            $crc = crc32($bytes);

            // Raw deflate, which is what method 8 means inside a zip. Stored
            // when compressing made it bigger, since a "compressed" form
            // larger than the original is a slower way to be larger.
            $deflated = gzdeflate($bytes, 9);
            $stored = $deflated === false || strlen($deflated) >= strlen($bytes);
            $payload = $stored ? $bytes : $deflated;
            $method = $stored ? 0 : 8;

            $local = "\x50\x4b\x03\x04"          // local file header signature
                .pack('v', 20)                  // version needed
                .pack('v', 0)                   // flags
                .pack('v', $method)
                .pack('v', 0)                   // modification time
                .pack('v', 0x21)                // modification date, 1 Jan 1980
                .pack('V', $crc)
                .pack('V', strlen($payload))
                .pack('V', strlen($bytes))
                .pack('v', strlen($name))
                .pack('v', 0)                   // extra field length
                .$name;

            $central .= "\x50\x4b\x01\x02"       // central directory signature
                .pack('v', 20)                  // version made by
                .pack('v', 20)                  // version needed
                .pack('v', 0)                   // flags
                .pack('v', $method)
                .pack('v', 0)                   // modification time
                .pack('v', 0x21)                // modification date
                .pack('V', $crc)
                .pack('V', strlen($payload))
                .pack('V', strlen($bytes))
                .pack('v', strlen($name))
                .pack('v', 0)                   // extra field length
                .pack('v', 0)                   // comment length
                .pack('v', 0)                   // disk number
                .pack('v', 0)                   // internal attributes
                .pack('V', 0)                   // external attributes
                .pack('V', $offset)             // where this entry's local header sits
                .$name;

            $locals .= $local.$payload;
            $offset += strlen($local) + strlen($payload);
        }

        $end = "\x50\x4b\x05\x06"                // end of central directory
            .pack('v', 0)                       // this disk
            .pack('v', 0)                       // disk holding the directory
            .pack('v', count($this->entries))
            .pack('v', count($this->entries))
            .pack('V', strlen($central))
            .pack('V', $offset)                 // where the directory starts
            .pack('v', 0);                      // comment length

        return $locals.$central.$end;
    }
}
