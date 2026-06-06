<?php

namespace App\Domains\Contact\Import\Services;

use App\Domains\Contact\Import\Exceptions\ImportNotCancellableException;
use App\Interfaces\ServiceInterface;
use App\Models\ImportJob;
use App\Services\BaseService;
use Illuminate\Support\Facades\Bus;

/**
 * Cancels a running import: marks it cancelled and cancels the Bus batch so no
 * new batches start and the running batch stops gracefully at its next row.
 */
class CancelContactImport extends BaseService implements ServiceInterface
{
    public function rules(): array
    {
        return [
            'account_id' => 'required|uuid|exists:accounts,id',
            'author_id' => 'required|uuid|exists:users,id',
            'import_job_id' => 'required|uuid|exists:import_jobs,id',
        ];
    }

    public function permissions(): array
    {
        return [
            'author_must_belong_to_account',
        ];
    }

    /**
     * @throws ImportNotCancellableException
     */
    public function execute(array $data): ImportJob
    {
        $this->validateRules($data);

        $import = ImportJob::where('account_id', $this->author->account_id)
            ->where('user_id', $this->author->id)
            ->findOrFail($data['import_job_id']);

        if ($import->isFinished()) {
            throw new ImportNotCancellableException('This import has already finished.');
        }

        $import->update([
            'status' => ImportJob::STATUS_CANCELLED,
            'cancelled_at' => now(),
            'completed_at' => now(),
        ]);

        if ($import->batch_id !== null) {
            Bus::findBatch($import->batch_id)?->cancel();
        }

        return $import->refresh();
    }
}
