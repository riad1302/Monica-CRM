<?php

namespace App\Domains\Contact\Import\Exceptions;

use App\Models\ImportJob;
use Exception;

/**
 * Thrown when an identical file (same content hash) was already imported into the
 * same vault within the configured window. Carries the existing import so the
 * caller can point the user at it.
 */
class DuplicateImportException extends Exception
{
    public function __construct(public readonly ImportJob $existingImport)
    {
        parent::__construct('An identical file was already imported recently.');
    }
}
