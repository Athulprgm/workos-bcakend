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
        Schema::table('bugs', function (Blueprint $table): void {
            $table->foreignId('test_build_id')->nullable()->after('project_id')->constrained()->nullOnDelete();
            $table->index(['test_build_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('bugs', function (Blueprint $table): void {
            $table->dropForeign(['test_build_id']);
            $table->dropIndex(['test_build_id', 'status']);
            $table->dropColumn('test_build_id');
        });
    }
};
