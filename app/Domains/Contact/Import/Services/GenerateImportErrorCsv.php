<?php

namespace App\Domains\Contact\Import\Services;

use App\Models\ImportJob;
use App\Models\ImportJobError;
use Symfony\Component\HttpFoundation\StreamedResponse;

use function Safe\fclose;
use function Safe\fopen;
use function Safe\fputcsv;

/**
 * Builds the downloadable error CSV (original row columns + an `error` column).
 *
 * The original row data is read straight from import_job_errors.raw, so the CSV
 * is reconstructed without re-reading or re-parsing the uploaded file.
 */
class GenerateImportErrorCsv
{
    public function execute(ImportJob $import): StreamedResponse
    {
        $columns = $this->columns($import);
        $filename = pathinfo($import->filename, PATHINFO_FILENAME).'-errors.csv';

        return response()->streamDownload(function () use ($import, $columns) {
            $out = fopen('php://output', 'w');
            fputcsv($out, [...$columns, 'error']);

            $import->errorRows()->orderBy('row_number')->lazy()->each(function (ImportJobError $error) use ($out, $columns) {
                $row = array_map(fn (string $c) => data_get($error->raw, $c, ''), $columns);
                fputcsv($out, [...$row, $error->message]);
            });

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    /**
     * Union of column keys across the failed rows, so the CSV header is stable.
     *
     * @return array<int,string>
     */
    private function columns(ImportJob $import): array
    {
        $columns = [];
        $import->errorRows()->select('raw')->lazy()->each(function (ImportJobError $error) use (&$columns) {
            foreach (array_keys($error->raw ?? []) as $key) {
                if ($key !== 'vcard') {
                    $columns[$key] = true;
                }
            }
        });

        return array_keys($columns) ?: ['name', 'email', 'phone'];
    }
}
