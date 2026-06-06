<?php

use App\Models\ImportJob;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_job_errors', function (Blueprint $table) {
            $table->id();
            $table->foreignIdFor(ImportJob::class)->constrained()->cascadeOnDelete();
            $table->unsignedInteger('row_number');
            $table->json('raw');          // original row data, to rebuild the error CSV
            $table->text('message');
            $table->timestamp('created_at')->nullable();

            $table->index(['import_job_id', 'row_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_job_errors');
    }
};
