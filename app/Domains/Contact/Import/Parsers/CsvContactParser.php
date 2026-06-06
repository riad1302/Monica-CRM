<?php

namespace App\Domains\Contact\Import\Parsers;

use App\Domains\Contact\Import\ImportRow;

use function Safe\fclose;
use function Safe\fgetcsv;
use function Safe\fopen;
use function Safe\fwrite;
use function Safe\rewind;

/**
 * Parses a CSV file whose first line is a header. Column names are normalised to
 * lowercase snake-ish keys, so "First Name" and "first_name" both work.
 */
class CsvContactParser implements ContactImportParser
{
    public function count(string $contents): int
    {
        $count = 0;
        foreach ($this->records($contents) as $ignored) {
            $count++;
        }

        return $count;
    }

    public function rows(string $contents): iterable
    {
        $number = 0;
        foreach ($this->records($contents) as $record) {
            $number++;
            yield new ImportRow($number, $record);
        }
    }

    /**
     * Stream CSV records (header excluded) as associative arrays.
     *
     * @return iterable<array<string,string>>
     */
    private function records(string $contents): iterable
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $contents);
        rewind($handle);

        $header = null;

        while (($cells = fgetcsv($handle, null, ',', '"', '\\')) !== false) {
            // Skip fully empty lines.
            if ($cells === [null] || $cells === [] || (count($cells) === 1 && trim((string) $cells[0]) === '')) {
                continue;
            }

            if ($header === null) {
                $header = array_map(fn ($h): string => $this->normalise((string) $h), $cells);

                continue;
            }

            $record = [];
            foreach ($header as $i => $key) {
                $record[$key] = isset($cells[$i]) ? trim((string) $cells[$i]) : '';
            }

            yield $record;
        }

        fclose($handle);
    }

    private function normalise(string $name): string
    {
        return str_replace([' ', '-'], '_', strtolower(trim($name)));
    }
}
