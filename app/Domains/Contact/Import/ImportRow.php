<?php

namespace App\Domains\Contact\Import;

/**
 * A single parsed unit of an import (one CSV data row or one vCard entry).
 */
class ImportRow
{
    /**
     * @param  int  $number  1-based source row number (excluding the CSV header).
     * @param  array<string,mixed>  $data  Original row data, preserved for the error CSV.
     */
    public function __construct(
        public readonly int $number,
        public readonly array $data,
    ) {}
}
