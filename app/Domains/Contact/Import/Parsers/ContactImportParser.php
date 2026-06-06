<?php

namespace App\Domains\Contact\Import\Parsers;

use App\Domains\Contact\Import\ImportRow;

interface ContactImportParser
{
    /**
     * Count the number of importable rows without holding the whole file in memory.
     */
    public function count(string $contents): int;

    /**
     * Yield each importable row.
     *
     * @return iterable<ImportRow>
     */
    public function rows(string $contents): iterable;
}
