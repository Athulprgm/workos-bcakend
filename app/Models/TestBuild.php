<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TestBuild extends Model
{
    use HasFactory;

    protected $fillable = [
        'project_id', 'tester_id', 'created_by', 'version', 'environment', 'status',
        'priority', 'due_date', 'links', 'credentials', 'release_notes', 'changes',
        'instructions', 'known_issues', 'readiness_checklist', 'qa_notes', 'passed_by',
        'sent_at', 'passed_at',
    ];

    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return [
            'links' => 'array',
            'credentials' => 'encrypted:array',
            'readiness_checklist' => 'array',
            'due_date' => 'date:Y-m-d',
            'sent_at' => 'datetime',
            'passed_at' => 'datetime',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function tester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'tester_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function passer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'passed_by');
    }

    public function modules(): HasMany
    {
        return $this->hasMany(TestModuleResult::class)->orderBy('id');
    }

    public function bugs(): HasMany
    {
        return $this->hasMany(Bug::class);
    }

    public function activities(): HasMany
    {
        return $this->hasMany(TestActivity::class);
    }
}
