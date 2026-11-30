<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TestActivity extends Model
{
    protected $fillable = ['test_build_id', 'user_id', 'event', 'subject', 'details'];

    protected function casts(): array
    {
        return ['details' => 'array'];
    }

    public function build(): BelongsTo
    {
        return $this->belongsTo(TestBuild::class, 'test_build_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
