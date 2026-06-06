<?php

namespace Tests\Unit\Domains\Contact\Import\Api\Controllers;

use App\Domains\Contact\Import\Jobs\ProcessContactImport;
use App\Models\ImportJob;
use App\Models\ImportJobError;
use App\Models\Vault;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Tests\ApiTestCase;

class ImportControllerTest extends ApiTestCase
{
    use DatabaseTransactions;

    private string $csv = "name,email,phone\nJohn Doe,john@example.com,1\nJane,not-an-email,2\n";

    /** @test */
    public function it_starts_an_import_quickly_and_dispatches_the_job(): void
    {
        Bus::fake();
        Storage::fake('local');
        $user = $this->createUser(['read', 'write']);
        $vault = $this->createVaultUser($user, Vault::PERMISSION_EDIT);

        $file = UploadedFile::fake()->createWithContent('contacts.csv', $this->csv);

        $response = $this->post('/api/import', ['file' => $file, 'vault_id' => $vault->id]);

        $response->assertStatus(201);
        $response->assertJsonPath('data.status', ImportJob::STATUS_PENDING);
        $response->assertJsonPath('data.total_rows', 2);
        $response->assertJsonPath('data.filename', 'contacts.csv');

        $this->assertDatabaseHas('import_jobs', [
            'vault_id' => $vault->id,
            'status' => ImportJob::STATUS_PENDING,
            'total_rows' => 2,
        ]);
        Bus::assertDispatched(ProcessContactImport::class);
    }

    /** @test */
    public function it_rejects_a_duplicate_upload(): void
    {
        Bus::fake();
        Storage::fake('local');
        $user = $this->createUser(['read', 'write']);
        $vault = $this->createVaultUser($user, Vault::PERMISSION_EDIT);

        ImportJob::factory()->create([
            'account_id' => $user->account_id,
            'user_id' => $user->id,
            'vault_id' => $vault->id,
            'file_hash' => hash('sha256', $this->csv),
            'status' => ImportJob::STATUS_PROCESSING,
        ]);

        $file = UploadedFile::fake()->createWithContent('contacts.csv', $this->csv);
        $response = $this->post('/api/import', ['file' => $file, 'vault_id' => $vault->id]);

        $response->assertStatus(409);
        Bus::assertNotDispatched(ProcessContactImport::class);
    }

    /** @test */
    public function it_lists_recent_imports(): void
    {
        $user = $this->createUser(['read', 'write']);
        ImportJob::factory()->count(2)->create([
            'account_id' => $user->account_id,
            'user_id' => $user->id,
        ]);

        $response = $this->get('/api/import');

        $response->assertStatus(200);
        $response->assertJsonCount(2, 'data');
        $response->assertJsonStructure(['data' => [['id', 'status', 'progress_pct', 'total_rows']]]);
    }

    /** @test */
    public function it_returns_detailed_progress_without_querying_contacts(): void
    {
        $user = $this->createUser(['read', 'write']);
        $import = ImportJob::factory()->processing()->create([
            'account_id' => $user->account_id,
            'user_id' => $user->id,
            'total_rows' => 500,
            'processed_rows' => 320,
            'failed_rows' => 2,
            'errors' => [['row' => 42, 'message' => "Invalid email: 'not-an-email'"]],
        ]);

        $response = $this->get('/api/import/'.$import->id);

        $response->assertStatus(200);
        $response->assertJsonPath('data.progress_pct', 64);
        $response->assertJsonPath('data.processed_rows', 320);
        $response->assertJsonPath('data.errors.0.row', 42);
    }

    /** @test */
    public function it_cancels_a_running_import(): void
    {
        $user = $this->createUser(['read', 'write']);
        $import = ImportJob::factory()->processing()->create([
            'account_id' => $user->account_id,
            'user_id' => $user->id,
        ]);

        $response = $this->post('/api/import/'.$import->id.'/cancel');

        $response->assertStatus(200);
        $response->assertJsonPath('data.status', ImportJob::STATUS_CANCELLED);
        $this->assertDatabaseHas('import_jobs', [
            'id' => $import->id,
            'status' => ImportJob::STATUS_CANCELLED,
        ]);
    }

    /** @test */
    public function it_cannot_cancel_a_finished_import(): void
    {
        $user = $this->createUser(['read', 'write']);
        $import = ImportJob::factory()->create([
            'account_id' => $user->account_id,
            'user_id' => $user->id,
            'status' => ImportJob::STATUS_COMPLETED,
        ]);

        $this->post('/api/import/'.$import->id.'/cancel')->assertStatus(422);
    }

    /** @test */
    public function it_paginates_per_row_errors(): void
    {
        $user = $this->createUser(['read', 'write']);
        $import = ImportJob::factory()->create([
            'account_id' => $user->account_id,
            'user_id' => $user->id,
        ]);
        ImportJobError::insert([
            ['import_job_id' => $import->id, 'row_number' => 42, 'raw' => json_encode(['name' => 'John']), 'message' => 'Invalid email', 'created_at' => now()],
            ['import_job_id' => $import->id, 'row_number' => 87, 'raw' => json_encode(['name' => '']), 'message' => 'Missing required field: name', 'created_at' => now()],
        ]);

        $response = $this->get('/api/import/'.$import->id.'/errors');

        $response->assertStatus(200);
        $response->assertJsonCount(2, 'data');
        $response->assertJsonPath('data.0.row', 42);
        $response->assertJsonPath('data.1.message', 'Missing required field: name');
    }

    /** @test */
    public function it_generates_an_error_csv_with_original_row_data(): void
    {
        $user = $this->createUser(['read', 'write']);
        $import = ImportJob::factory()->create([
            'account_id' => $user->account_id,
            'user_id' => $user->id,
        ]);
        ImportJobError::insert([
            ['import_job_id' => $import->id, 'row_number' => 42, 'raw' => json_encode(['name' => 'John Doe', 'email' => 'not-an-email', 'phone' => '']), 'message' => "Invalid email: 'not-an-email'", 'created_at' => now()],
            ['import_job_id' => $import->id, 'row_number' => 87, 'raw' => json_encode(['name' => '', 'email' => 'jane@x.com', 'phone' => '']), 'message' => 'Missing required field: name', 'created_at' => now()],
        ]);

        $response = $this->get('/api/import/'.$import->id.'/errors.csv');

        $response->assertStatus(200);
        $content = $response->streamedContent();
        $this->assertStringContainsString('name,email,phone,error', $content);
        $this->assertStringContainsString("Invalid email: 'not-an-email'", $content);
        $this->assertStringContainsString('Missing required field: name', $content);
    }

    /** @test */
    public function it_validates_the_upload(): void
    {
        $this->createUser(['read', 'write']);

        $response = $this->postJson('/api/import', []);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['file', 'vault_id']);
    }

    /** @test */
    public function it_requires_editor_permission_on_the_vault(): void
    {
        Storage::fake('local');
        $user = $this->createUser(['read', 'write']);
        $vault = $this->createVaultUser($user, Vault::PERMISSION_VIEW);

        $file = UploadedFile::fake()->createWithContent('contacts.csv', $this->csv);
        $this->post('/api/import', ['file' => $file, 'vault_id' => $vault->id])->assertStatus(401);
    }
}
