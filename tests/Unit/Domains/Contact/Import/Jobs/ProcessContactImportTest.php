<?php

namespace Tests\Unit\Domains\Contact\Import\Jobs;

use App\Domains\Contact\Import\ImportRow;
use App\Domains\Contact\Import\Jobs\ProcessContactImport;
use App\Domains\Contact\Import\Jobs\ProcessImportBatch;
use App\Models\Contact;
use App\Models\ContactInformationType;
use App\Models\ImportJob;
use App\Models\Vault;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProcessContactImportTest extends TestCase
{
    use DatabaseTransactions;

    private function makeImport(string $csv, Vault $vault, string $userId): ImportJob
    {
        Storage::fake('local');
        $path = 'imports/test.csv';
        Storage::disk('local')->put($path, $csv);

        return ImportJob::create([
            'account_id' => $vault->account_id,
            'user_id' => $userId,
            'vault_id' => $vault->id,
            'filename' => 'contacts.csv',
            'format' => ImportJob::FORMAT_CSV,
            'file_disk' => 'local',
            'file_path' => $path,
            'status' => ImportJob::STATUS_PENDING,
        ]);
    }

    /** @test */
    public function it_processes_rows_in_the_background_and_isolates_row_errors(): void
    {
        $user = $this->createUser();
        $vault = $this->createVaultUser($user, Vault::PERMISSION_EDIT);
        ContactInformationType::factory()->create(['account_id' => $user->account_id, 'type' => 'email']);

        $csv = "name,email,phone\nJohn Doe,john@example.com,1\nJane,not-an-email,2\n";
        $import = $this->makeImport($csv, $vault, $user->id);

        (new ProcessContactImport($import->id))->handle();

        $import->refresh();
        $this->assertSame(ImportJob::STATUS_COMPLETED, $import->status);
        $this->assertSame(2, $import->total_rows);
        $this->assertSame(2, $import->processed_rows);
        $this->assertSame(1, $import->failed_rows);

        // Valid row created a contact; invalid row was recorded, not created.
        $this->assertTrue(Contact::where('vault_id', $vault->id)->where('first_name', 'John')->exists());
        $this->assertSame(1, $import->errorRows()->count());
        $this->assertStringContainsString('Invalid email', $import->errorRows()->first()->message);
    }

    /** @test */
    public function it_marks_the_import_failed_when_every_row_fails(): void
    {
        $user = $this->createUser();
        $vault = $this->createVaultUser($user, Vault::PERMISSION_EDIT);

        $csv = "name,email\n,a@example.com\n,b@example.com\n"; // both missing name
        $import = $this->makeImport($csv, $vault, $user->id);

        (new ProcessContactImport($import->id))->handle();

        $import->refresh();
        $this->assertSame(ImportJob::STATUS_FAILED, $import->status);
        $this->assertSame(2, $import->failed_rows);
    }

    /** @test */
    public function a_batch_does_no_work_once_the_import_is_cancelled(): void
    {
        $user = $this->createUser();
        $vault = $this->createVaultUser($user, Vault::PERMISSION_EDIT);

        $import = ImportJob::factory()->processing()->create([
            'account_id' => $user->account_id,
            'user_id' => $user->id,
            'vault_id' => $vault->id,
        ]);
        $import->update(['status' => ImportJob::STATUS_CANCELLED]);

        $before = Contact::where('vault_id', $vault->id)->count();

        (new ProcessImportBatch($import->id, [new ImportRow(1, ['name' => 'Should Not Import'])]))->handle();

        $import->refresh();
        $this->assertSame(0, $import->processed_rows);
        $this->assertSame($before, Contact::where('vault_id', $vault->id)->count());
    }
}
