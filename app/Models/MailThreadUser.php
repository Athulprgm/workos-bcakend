<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'thread_id',
    'user_id',
    'in_inbox',
    'in_sent',
    'has_draft',
    'is_archived',
    'is_trashed',
    'is_read',
    'is_starred',
    'last_read_at',
])]
class MailThreadUser extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'in_inbox' => 'boolean',
            'in_sent' => 'boolean',
            'has_draft' => 'boolean',
            'is_archived' => 'boolean',
            'is_trashed' => 'boolean',
            'is_read' => 'boolean',
            'is_starred' => 'boolean',
            'last_read_at' => 'datetime',
        ];
    }

    public function thread(): BelongsTo
    {
        return $this->belongsTo(MailThread::class, 'thread_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
