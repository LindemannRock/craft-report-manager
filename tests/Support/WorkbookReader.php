<?php
/**
 * LindemannRock Report Manager
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\reportmanager\tests\Support;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PHPUnit\Framework\Assert;
use RuntimeException;
use XMLReader;
use ZipArchive;

/**
 * Read the standard inline-string workbook independently of the writer.
 *
 * @since 5.7.0
 */
final class WorkbookReader
{
    /**
     * @param list<int> $counts Physical rows per sheet, including any header.
     * @return \Generator<int, array>
     */
    public static function rows(string $path, array $counts, int|array $width, array $titles = []): \Generator
    {
        $zip = new ZipArchive();
        Assert::assertTrue($zip->open($path, ZipArchive::CHECKCONS) === true);
        try {
            $book = simplexml_load_string($zip->getFromName('xl/workbook.xml'), options: LIBXML_NONET);
            $rels = simplexml_load_string($zip->getFromName('xl/_rels/workbook.xml.rels'), options: LIBXML_NONET);
            $targets = [];
            foreach ($rels->Relationship as $rel) {
                if (str_ends_with((string)$rel['Type'], '/worksheet')) {
                    $targets[(string)$rel['Id']] = (string)$rel['Target'];
                }
            }
            $parts = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (str_starts_with($name, 'xl/worksheets/')) {
                    $parts[] = $name;
                }
            }
            Assert::assertCount(count($counts), $parts);
            Assert::assertCount(count($counts), $targets);
            Assert::assertCount(count($counts), $book->sheets->sheet);
            foreach ($counts as $index => $count) {
                $sheet = $book->sheets->sheet[$index];
                $target = 'worksheets/sheet' . ($index + 1) . '.xml';
                Assert::assertSame($target, $targets[(string)$sheet->attributes('r', true)['id']]);
                Assert::assertContains('xl/' . $target, $parts);
                if ($titles !== []) {
                    Assert::assertSame($titles[$index], (string)$sheet['name']);
                }
                foreach (self::sheet("zip://$path#xl/$target", $count, is_array($width) ? $width[$index] : $width) as $row) {
                    yield $row;
                }
            }
        } finally {
            $zip->close();
        }
    }

    private static function decode(string $text): string
    {
        // Decode once. A protected underscore must not expose a second escape.
        return str_contains($text, '_') ? preg_replace_callback(
            '/_[xX]([0-9a-fA-F]{4})_/',
            static fn(array $match): string => mb_chr(hexdec($match[1]), 'UTF-8'),
            $text,
        ) : $text;
    }

    private static function sheet(string $uri, int $expected, int $width): \Generator
    {
        $reader = new XMLReader();
        Assert::assertTrue($reader->open($uri, null, LIBXML_NONET));
        $columns = array_map(Coordinate::stringFromColumnIndex(...), range(1, $width));
        $number = 0;
        $closed = false;
        $row = null;
        try {
            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::END_ELEMENT) {
                    if ($reader->localName === 'worksheet') {
                        $closed = true;
                    } elseif ($reader->localName === 'row') {
                        if (count($row) !== $width) {
                            throw new RuntimeException("Unexpected width at row $number.");
                        }
                        yield $row;
                        $row = null;
                    }
                    continue;
                }
                if ($reader->nodeType !== XMLReader::ELEMENT) {
                    continue;
                }
                if ($reader->localName === 'row') {
                    if ($row !== null || $reader->getAttribute('r') !== (string)++$number) {
                        throw new RuntimeException('Unexpected worksheet row.');
                    }
                    $row = [];
                } elseif ($reader->localName === 'c') {
                    $address = $columns[count($row)] . $number;
                    if ($reader->getAttribute('r') !== $address) {
                        throw new RuntimeException("Expected cell $address.");
                    }
                    $type = $reader->getAttribute('t');
                    $text = $reader->readString();
                    $row[] = match (true) {
                        $type === 'inlineStr' => self::decode($text),
                        $type === 'n' && is_numeric($text) => $text + 0,
                        $type === 'b' && in_array($text, ['0', '1'], true) => $text === '1',
                        $type === null && $reader->isEmptyElement => null,
                        default => throw new RuntimeException("Unexpected type at $address."),
                    };
                } elseif ($reader->localName === 'f') {
                    throw new RuntimeException('Unexpected formula.');
                }
            }
            Assert::assertTrue($closed && $row === null);
            Assert::assertSame($expected, $number);
        } finally {
            $reader->close();
        }
    }
}
