<?php

namespace Tests\Unit\Domains\Contact\Import\Console;

use App\Models\ImportJob;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class RecoverStuckImportsTest extends TestCase
{
    use DatabaseTransactions;

    /** @test */
    public function it_fails_imports_stuck_in_processing(): void
    {
        $stuck = ImportJob::factory()->processing()->create([
            'heartbeat_at' => now()->subMinutes(60),
        ]);
        $healthy = ImportJob::factory()->processing()->create([
            'heartbeat_at' => now()->subMinute(),
        ]);

        $this->artisan('imports:recover-stuck')->assertExitCode(0);

        $this->assertSame(ImportJob::STATUS_FAILED, $stuck->fresh()->status);
        $this->assertSame(ImportJob::STATUS_PROCESSING, $healthy->fresh()->status);
    }

    /** @test */
    public function dry_run_does_not_change_anything(): void
    {
        $stuck = ImportJob::factory()->processing()->create([
            'heartbeat_at' => now()->subMinutes(60),
        ]);

        $this->artisan('imports:recover-stuck --dry-run')->assertExitCode(0);

        $this->assertSame(ImportJob::STATUS_PROCESSING, $stuck->fresh()->status);
    }
}
