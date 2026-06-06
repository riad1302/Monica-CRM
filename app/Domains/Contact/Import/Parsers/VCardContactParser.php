<?php

namespace App\Domains\Contact\Import\Parsers;

use App\Domains\Contact\Import\ImportRow;

use function Safe\preg_split;

/**
 * Splits a (possibly multi-card) vCard file into individual VCARD entries. The
 * raw card string is preserved and later handed to Monica's existing ImportVCard
 * service, so we reuse all of the established per-field import logic.
 */
class VCardContactParser implements ContactImportParser
{
    public function count(string $contents): int
    {
        return substr_count(strtoupper($contents), 'BEGIN:VCARD');
    }

    public function rows(string $contents): iterable
    {
        $number = 0;
        foreach ($this->cards($contents) as $card) {
            $number++;
            yield new ImportRow($number, ['vcard' => $card]);
        }
    }

    /**
     * @return iterable<string>
     */
    private function cards(string $contents): iterable
    {
        $lines = preg_split('/\r\n|\r|\n/', $contents);
        $current = [];
        $inside = false;

        foreach ($lines as $line) {
            if (stripos($line, 'BEGIN:VCARD') === 0) {
                $inside = true;
                $current = [$line];

                continue;
            }

            if (! $inside) {
                continue;
            }

            $current[] = $line;

            if (stripos($line, 'END:VCARD') === 0) {
                yield implode("\r\n", $current)."\r\n";
                $inside = false;
                $current = [];
            }
        }
    }
}
