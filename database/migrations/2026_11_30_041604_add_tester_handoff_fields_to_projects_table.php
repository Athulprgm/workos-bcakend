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
        Schema::table('projects', function (Blueprint $table) {
            $table->string('testing_url', 2048)->nullable();
            $table->string('testing_base_url', 2048)->nullable();
            $table->json('testing_modules')->nullable();
            $table->text('testing_credentials')->nullable();
            $table->text('testing_notes')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn([
                'testing_url',
                'testing_base_url',
                'testing_modules',
                'testing_credentials',
                'testing_notes',
            ]);
        });
    }
};
