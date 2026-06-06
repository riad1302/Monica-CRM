<?php

use App\Models\Account;
use App\Models\User;
use App\Models\Vault;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_jobs', function (Blueprint $table) {
            $table->uuid('id');
            $table->primary('id');

            $table->foreignIdFor(Account::class)->constrained()->cascadeOnDelete();
            $table->foreignIdFor(User::class)->constrained()->cascadeOnDelete();
            $table->foreignIdFor(Vault::class)->constrained()->cascadeOnDelete();

            $table->string('filename');
            $table->string('format')->default('csv');         // csv | vcard
            $table->string('file_disk')->nullable();
            $table->string('file_path')->nullable();
            $table->string('file_hash', 64)->nullable();

            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('processed_rows')->default(0);
            $table->unsignedInteger('failed_rows')->default(0);

            $table->string('status')->default('pending');     // pending|processing|completed|failed|cancelled
            $table->json('errors')->nullable();               // small sample for the fast detail endpoint
            $table->text('error_message')->nullable();        // fatal/infrastructure error
            $table->string('batch_id')->nullable();           // job_batches.id

            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('heartbeat_at')->nullable();

            $table->timestamps();

            $table->index(['account_id', 'status']);
            $table->index(['status', 'heartbeat_at']);
            $table->index('file_hash');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_jobs');
    }
};
