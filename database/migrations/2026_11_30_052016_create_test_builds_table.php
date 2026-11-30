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
        Schema::create('test_builds', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tester_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->string('version', 80);
            $table->string('environment', 40);
            $table->string('status', 32)->default('ready_for_qa');
            $table->string('priority', 16)->default('medium');
            $table->date('due_date')->nullable();
            $table->json('links')->nullable();
            $table->mediumText('credentials')->nullable();
            $table->text('release_notes')->nullable();
            $table->text('changes')->nullable();
            $table->text('instructions')->nullable();
            $table->text('known_issues')->nullable();
            $table->json('readiness_checklist')->nullable();
            $table->text('qa_notes')->nullable();
            $table->foreignId('passed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('passed_at')->nullable();
            $table->timestamps();

            $table->unique(['project_id', 'version']);
            $table->index(['status', 'due_date']);
            $table->index(['tester_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('test_builds');
    }
};
