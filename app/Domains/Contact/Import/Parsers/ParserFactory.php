<?php

namespace App\Domains\Contact\Import\Parsers;

use App\Models\ImportJob;
use InvalidArgumentException;

class ParserFactory
{
    public static function for(string $format): ContactImportParser
    {
        return match ($format) {
            ImportJob::FORMAT_CSV => new CsvContactParser,
            ImportJob::FORMAT_VCARD => new VCardContactParser,
            default => throw new InvalidArgumentException("Unsupported import format: {$format}"),
        };
    }

    /**
     * Guess the format from a filename extension.
     */
    public static function guessFormat(string $filename): string
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        return in_array($extension, ['vcf', 'vcard'], true)
            ? ImportJob::FORMAT_VCARD
            : ImportJob::FORMAT_CSV;
    }
}
