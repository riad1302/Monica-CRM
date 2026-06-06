<?php

namespace App\Domains\Contact\Import\Api\Controllers;

use App\Domains\Contact\Import\Api\Requests\StoreImportRequest;
use App\Domains\Contact\Import\Api\Resources\ImportJobErrorResource;
use App\Domains\Contact\Import\Api\Resources\ImportJobResource;
use App\Domains\Contact\Import\Exceptions\DuplicateImportException;
use App\Domains\Contact\Import\Exceptions\ImportNotCancellableException;
use App\Domains\Contact\Import\Services\CancelContactImport;
use App\Domains\Contact\Import\Services\GenerateImportErrorCsv;
use App\Domains\Contact\Import\Services\StartContactImport;
use App\Exceptions\NotEnoughPermissionException;
use App\Http\Controllers\ApiController;
use App\Models\ImportJob;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Reliable background contact import.
 *
 * @group Contact import
 */
class ImportController extends ApiController
{
    public function __construct(
        private StartContactImport $startContactImport,
        private CancelContactImport $cancelContactImport,
        private GenerateImportErrorCsv $generateImportErrorCsv,
    ) {
        $this->middleware('abilities:read')->only(['index', 'show', 'errors', 'errorsCsv']);
        $this->middleware('abilities:write')->only(['store', 'cancel']);

        parent::__construct();
    }

    /**
     * List recent imports for the user (paginated).
     */
    public function index(Request $request)
    {
        $imports = ImportJob::where('account_id', $request->user()->account_id)
            ->where('user_id', $request->user()->id)
            ->orderByDesc('created_at')
            ->paginate($this->getLimitPerPage());

        return ImportJobResource::collection($imports);
    }

    /**
     * Upload a file and start a background import. Returns within <500ms.
     */
    public function store(StoreImportRequest $request)
    {
        try {
            $import = $this->startContactImport->execute($request->toServiceData());
        } catch (DuplicateImportException $e) {
            return $this->setHTTPStatusCode(409)->respond([
                'message' => $e->getMessage(),
                'data' => (new ImportJobResource($e->existingImport))->resolve(),
            ]);
        } catch (NotEnoughPermissionException) {
            return $this->respondUnauthorized('You must be an editor of this vault to import contacts.');
        }

        return $this->setHTTPStatusCode(201)->respond([
            'data' => (new ImportJobResource($import))->resolve(),
        ]);
    }

    /**
     * Detailed status. Reads only the import_jobs row (<50ms) — never the contacts.
     */
    public function show(Request $request, string $importId)
    {
        return (new ImportJobResource($this->findImport($request, $importId)))->detailed();
    }

    /**
     * Cancel a running import. No new batches start; the running batch stops gracefully.
     */
    public function cancel(Request $request, string $importId)
    {
        try {
            $import = $this->cancelContactImport->execute([
                'account_id' => $request->user()->account_id,
                'author_id' => $request->user()->id,
                'import_job_id' => $importId,
            ]);
        } catch (ImportNotCancellableException $e) {
            return $this->setHTTPStatusCode(422)->respondWithError($e->getMessage());
        }

        return (new ImportJobResource($import))->detailed();
    }

    /**
     * Paginated per-row errors.
     */
    public function errors(Request $request, string $importId)
    {
        $errors = $this->findImport($request, $importId)
            ->errorRows()
            ->orderBy('row_number')
            ->paginate($this->getLimitPerPage());

        return ImportJobErrorResource::collection($errors);
    }

    /**
     * Download a CSV of failed rows: original columns plus an `error` column.
     */
    public function errorsCsv(Request $request, string $importId): StreamedResponse
    {
        return $this->generateImportErrorCsv->execute($this->findImport($request, $importId));
    }

    private function findImport(Request $request, string $importId): ImportJob
    {
        return ImportJob::where('account_id', $request->user()->account_id)
            ->where('user_id', $request->user()->id)
            ->findOrFail($importId);
    }
}
