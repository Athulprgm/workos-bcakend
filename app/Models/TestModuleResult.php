<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TestModuleResult extends Model
{
    protected $fillable = ['test_build_id', 'module', 'status', 'notes', 'updated_by', 'tested_at'];

    protected function casts(): array
    {
        return ['tested_at' => 'datetime'];
    }

    public function build(): BelongsTo
    {
        return $this->belongsTo(TestBuild::class, 'test_build_id');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
