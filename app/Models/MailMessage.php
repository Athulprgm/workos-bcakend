<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'thread_id',
    'sender_id',
    'sender_name',
    'sender_email',
    'to_emails',
    'cc_emails',
    'subject',
    'body',
    'is_draft',
    'is_external_outbound',
    'delivery_status',
    'delivery_error',
    'sent_at',
    'converted_task_id',
    'converted_bug_id',
])]
class MailMessage extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'to_emails' => 'array',
            'cc_emails' => 'array',
            'is_draft' => 'boolean',
            'is_external_outbound' => 'boolean',
            'sent_at' => 'datetime',
        ];
    }

    public function thread(): BelongsTo
    {
        return $this->belongsTo(MailThread::class, 'thread_id');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    public function convertedTask(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'converted_task_id');
    }

    public function convertedBug(): BelongsTo
    {
        return $this->belongsTo(Bug::class, 'converted_bug_id');
    }
}
