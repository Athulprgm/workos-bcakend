<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'workspace_id',
    'project_id',
    'created_by',
    'subject',
    'snippet',
    'message_count',
    'last_message_at',
])]
class MailThread extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'message_count' => 'integer',
            'last_message_at' => 'datetime',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(MailMessage::class, 'thread_id')->orderBy('created_at')->orderBy('id');
    }

    public function participants(): HasMany
    {
        return $this->hasMany(MailThreadUser::class, 'thread_id');
    }

    public function currentParticipant(): HasOne
    {
        return $this->hasOne(MailThreadUser::class, 'thread_id');
    }
}
