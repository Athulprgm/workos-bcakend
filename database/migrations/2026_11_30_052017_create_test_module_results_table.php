<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('test_module_results', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('test_build_id')->constrained()->cascadeOnDelete();
            $table->string('module', 120);
            $table->string('status', 24)->default('not_tested');
            $table->text('notes')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('tested_at')->nullable();
            $table->timestamps();

            $table->unique(['test_build_id', 'module']);
            $table->index(['test_build_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('test_module_results');
    }
};
