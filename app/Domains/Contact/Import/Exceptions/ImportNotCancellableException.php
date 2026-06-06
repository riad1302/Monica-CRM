<?php

namespace App\Domains\Contact\Import\Exceptions;

use Exception;

/**
 * Thrown when a cancel is requested for an import that has already finished.
 */
class ImportNotCancellableException extends Exception {}
