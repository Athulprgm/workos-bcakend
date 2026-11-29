<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_threads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->string('subject');
            $table->string('snippet', 500)->nullable();
            $table->unsignedInteger('message_count')->default(0);
            $table->timestamp('last_message_at')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'last_message_at']);
            $table->index(['project_id']);
            $table->index(['last_message_at']);
        });

        Schema::create('mail_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('thread_id')->constrained('mail_threads')->cascadeOnDelete();
            $table->foreignId('sender_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('sender_name');
            $table->string('sender_email');
            $table->json('to_emails');
            $table->json('cc_emails')->nullable();
            $table->string('subject');
            $table->text('body');
            $table->boolean('is_draft')->default(false);
            $table->boolean('is_external_outbound')->default(false);
            $table->string('delivery_status', 32)->default('internal');
            $table->text('delivery_error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->foreignId('converted_task_id')->nullable()->constrained('tasks')->nullOnDelete();
            $table->foreignId('converted_bug_id')->nullable()->constrained('bugs')->nullOnDelete();
            $table->timestamps();

            $table->index(['thread_id', 'created_at']);
            $table->index(['sender_id', 'is_draft']);
        });

        Schema::create('mail_thread_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('thread_id')->constrained('mail_threads')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->boolean('in_inbox')->default(false);
            $table->boolean('in_sent')->default(false);
            $table->boolean('has_draft')->default(false);
            $table->boolean('is_archived')->default(false);
            $table->boolean('is_trashed')->default(false);
            $table->boolean('is_read')->default(false);
            $table->boolean('is_starred')->default(false);
            $table->timestamp('last_read_at')->nullable();
            $table->timestamps();

            $table->unique(['thread_id', 'user_id']);
            $table->index(['user_id', 'in_inbox', 'is_trashed', 'is_read']);
            $table->index(['user_id', 'is_starred', 'is_trashed']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_thread_users');
        Schema::dropIfExists('mail_messages');
        Schema::dropIfExists('mail_threads');
    }
};
