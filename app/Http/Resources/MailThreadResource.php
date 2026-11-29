<?php

namespace App\Http\Resources;

use App\Models\MailThread;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin MailThread
 */
class MailThreadResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $userId = (int) $request->user()?->id;
        $participant = $this->relationLoaded('currentParticipant')
            ? $this->currentParticipant
            : ($this->relationLoaded('participants')
                ? $this->participants->firstWhere('user_id', $userId)
                : null);

        $latestMessage = $this->relationLoaded('messages')
            ? $this->messages->filter(fn ($m): bool => ! $m->is_draft || (int) $m->sender_id === $userId)->last()
            : null;

        return [
            'id' => $this->id,
            'workspace_id' => $this->workspace_id,
            'workspace' => $this->whenLoaded('workspace', fn () => $this->workspace ? [
                'id' => $this->workspace->id,
                'name' => $this->workspace->name,
                'color' => $this->workspace->color,
            ] : null),
            'project_id' => $this->project_id,
            'project' => $this->whenLoaded('project', fn () => $this->project ? [
                'id' => $this->project->id,
                'name' => $this->project->name,
            ] : null),
            'subject' => $this->subject,
            'snippet' => $this->snippet,
            'message_count' => $this->message_count,
            'last_message_at' => $this->last_message_at?->toIso8601String(),
            'in_inbox' => (bool) ($participant?->in_inbox ?? false),
            'in_sent' => (bool) ($participant?->in_sent ?? false),
            'has_draft' => (bool) ($participant?->has_draft ?? false),
            'is_archived' => (bool) ($participant?->is_archived ?? false),
            'is_trashed' => (bool) ($participant?->is_trashed ?? false),
            'is_read' => (bool) ($participant?->is_read ?? true),
            'is_starred' => (bool) ($participant?->is_starred ?? false),
            'latest_sender' => $latestMessage ? [
                'name' => $latestMessage->sender_name,
                'email' => $latestMessage->sender_email,
            ] : null,
            'latest_to' => $latestMessage?->to_emails ?? [],
            'has_converted_items' => $this->whenLoaded('messages', fn (): bool => $this->messages->contains(
                fn ($m): bool => $m->converted_task_id !== null || $m->converted_bug_id !== null
            )),
            'messages' => $this->when(
                $this->relationLoaded('messages') && ! $request->routeIs('mailbox.threads.index'),
                fn () => MailMessageResource::collection(
                    $this->messages
                        ->filter(fn ($m): bool => ! $m->is_draft || (int) $m->sender_id === $userId)
                        ->values()
                ),
            ),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
