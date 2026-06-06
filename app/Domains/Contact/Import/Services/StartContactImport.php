<?php

namespace App\Domains\Contact\Import\Services;

use App\Domains\Contact\Import\Exceptions\DuplicateImportException;
use App\Domains\Contact\Import\Jobs\ProcessContactImport;
use App\Domains\Contact\Import\Parsers\ParserFactory;
use App\Interfaces\ServiceInterface;
use App\Models\ImportJob;
use App\Services\BaseService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Validates an upload, persists the raw file, creates the import_jobs record in
 * the `pending` state, and dispatches the background orchestrator — fast enough
 * to keep the HTTP request under 500ms (it never touches contact rows).
 */
class StartContactImport extends BaseService implements ServiceInterface
{
    /**
     * Get the validation rules that apply to the service.
     */
    public function rules(): array
    {
        return [
            'account_id' => 'required|uuid|exists:accounts,id',
            'author_id' => 'required|uuid|exists:users,id',
            'vault_id' => 'required|uuid|exists:vaults,id',
            'filename' => 'required|string',
            'contents' => 'required|string',
            'format' => 'nullable|in:csv,vcard',
        ];
    }

    /**
     * Get the permissions that apply to the user calling the service.
     */
    public function permissions(): array
    {
        return [
            'author_must_belong_to_account',
            'vault_must_belong_to_account',
            'author_must_be_vault_editor',
        ];
    }

    /**
     * Start a background contact import.
     *
     * @throws DuplicateImportException
     */
    public function execute(array $data): ImportJob
    {
        $this->validateRules($data);

        $contents = $data['contents'];
        $filename = $data['filename'];
        $format = Arr::get($data, 'format') ?? ParserFactory::guessFormat($filename);
        $hash = hash('sha256', $contents);

        if (($duplicate = $this->findDuplicate($hash)) !== null) {
            throw new DuplicateImportException($duplicate);
        }

        // Quick row count for the immediate response; the orchestrator re-counts authoritatively.
        $totalRows = ParserFactory::for($format)->count($contents);

        $disk = config('import.disk', 'local');
        $path = $this->storeFile($disk, $contents, $hash, $format);

        $import = ImportJob::create([
            'account_id' => $this->vault->account_id,
            'user_id' => $this->author->id,
            'vault_id' => $this->vault->id,
            'filename' => $filename,
            'format' => $format,
            'file_disk' => $disk,
            'file_path' => $path,
            'file_hash' => $hash,
            'total_rows' => $totalRows,
            'status' => ImportJob::STATUS_PENDING,
        ]);

        ProcessContactImport::dispatch($import->id);

        return $import;
    }

    private function storeFile(string $disk, string $contents, string $hash, string $format): string
    {
        $extension = $format === ImportJob::FORMAT_VCARD ? 'vcf' : 'csv';
        $path = trim((string) config('import.directory', 'imports'), '/').'/'.$hash.'-'.Str::random(8).'.'.$extension;

        Storage::disk($disk)->put($path, $contents);

        return $path;
    }

    private function findDuplicate(string $hash): ?ImportJob
    {
        if (! config('import.duplicate_detection', true)) {
            return null;
        }

        $window = (int) config('import.duplicate_window_minutes', 1440);
        if ($window <= 0) {
            return null;
        }

        return ImportJob::where('vault_id', $this->vault->id)
            ->where('file_hash', $hash)
            ->whereNotIn('status', [ImportJob::STATUS_FAILED, ImportJob::STATUS_CANCELLED])
            ->where('created_at', '>=', now()->subMinutes($window))
            ->latest()
            ->first();
    }
}
