<?php

namespace App\Domains\Contact\Import\Exceptions;

use Exception;

/**
 * Thrown when a single row cannot be imported. It is caught per-row by the batch
 * job, recorded, and processing continues with the next row (error isolation).
 */
class ImportRowException extends Exception {}
