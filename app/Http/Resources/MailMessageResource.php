<?php

namespace App\Http\Resources;

use App\Models\MailMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin MailMessage
 */
class MailMessageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'thread_id' => $this->thread_id,
            'sender_id' => $this->sender_id,
            'sender_name' => $this->sender_name,
            'sender_email' => $this->sender_email,
            'to_emails' => $this->to_emails ?? [],
            'cc_emails' => $this->cc_emails ?? [],
            'subject' => $this->subject,
            'body' => $this->body,
            'is_draft' => (bool) $this->is_draft,
            'is_external_outbound' => (bool) $this->is_external_outbound,
            'delivery_status' => $this->delivery_status,
            'delivery_error' => $this->delivery_error,
            'sent_at' => $this->sent_at?->toIso8601String(),
            'converted_task_id' => $this->converted_task_id,
            'converted_task' => $this->whenLoaded('convertedTask', fn () => $this->convertedTask ? [
                'id' => $this->convertedTask->id,
                'title' => $this->convertedTask->title,
                'status' => $this->convertedTask->status?->value,
                'project_id' => $this->convertedTask->project_id,
            ] : null),
            'converted_bug_id' => $this->converted_bug_id,
            'converted_bug' => $this->whenLoaded('convertedBug', fn () => $this->convertedBug ? [
                'id' => $this->convertedBug->id,
                'bug_id' => $this->convertedBug->reference(),
                'title' => $this->convertedBug->title,
                'status' => $this->convertedBug->status?->value,
                'project_id' => $this->convertedBug->project_id,
            ] : null),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
