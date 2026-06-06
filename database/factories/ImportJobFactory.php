<?php

namespace Database\Factories;

use App\Models\ImportJob;
use App\Models\User;
use App\Models\Vault;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\ImportJob>
 */
class ImportJobFactory extends Factory
{
    protected $model = ImportJob::class;

    public function definition(): array
    {
        $user = User::factory()->create();
        $vault = Vault::factory()->create(['account_id' => $user->account_id]);

        return [
            'account_id' => $user->account_id,
            'user_id' => $user->id,
            'vault_id' => $vault->id,
            'filename' => 'contacts.csv',
            'format' => ImportJob::FORMAT_CSV,
            'total_rows' => 0,
            'processed_rows' => 0,
            'failed_rows' => 0,
            'status' => ImportJob::STATUS_PENDING,
        ];
    }

    public function processing(): static
    {
        return $this->state(fn () => [
            'status' => ImportJob::STATUS_PROCESSING,
            'started_at' => now(),
            'heartbeat_at' => now(),
        ]);
    }
}
