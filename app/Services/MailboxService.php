<?php

namespace App\Services;

use App\Enums\BugPriority;
use App\Enums\BugSource;
use App\Enums\BugStatus;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\Bug;
use App\Models\MailMessage;
use App\Models\MailThread;
use App\Models\MailThreadUser;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Mail\Message;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class MailboxService
{
    public function __construct(private readonly TelegramService $telegram) {}

    /**
     * Mailer configuration summary + per-folder counts for the caller.
     *
     * @return array<string, mixed>
     */
    public function statusFor(User $user, ?int $workspaceId = null): array
    {
        $mailer = (string) config('mail.default', 'log');
        $smtpHost = (string) config('mail.mailers.smtp.host', '');
        $smtpConfigured = match ($mailer) {
            'smtp' => $smtpHost !== '' && $smtpHost !== '127.0.0.1' && ! empty(config('mail.mailers.smtp.username')),
            'ses', 'postmark', 'resend', 'sendmail' => true,
            default => false,
        };

        return [
            'mailer' => $mailer,
            'smtp_configured' => $smtpConfigured,
            'from_address' => config('mail.from.address'),
            'from_name' => config('mail.from.name'),
            'counts' => $this->folderCounts($user, $workspaceId),
        ];
    }

    /**
     * @return array<string, int>
     */
    public function folderCounts(User $user, ?int $workspaceId = null): array
    {
        $base = MailThreadUser::query()
            ->where('user_id', $user->id)
            ->when($workspaceId !== null, function ($query) use ($workspaceId): void {
                $query->whereHas('thread', fn ($t) => $t->where('workspace_id', $workspaceId));
            });

        return [
            'inbox' => (clone $base)->where('in_inbox', true)->where('is_trashed', false)->count(),
            'unread' => (clone $base)->where('in_inbox', true)->where('is_trashed', false)->where('is_read', false)->count(),
            'starred' => (clone $base)->where('is_starred', true)->where('is_trashed', false)->count(),
            'sent' => (clone $base)->where('in_sent', true)->where('is_trashed', false)->count(),
            'drafts' => (clone $base)->where('has_draft', true)->where('is_trashed', false)->count(),
            'archive' => (clone $base)->where('is_archived', true)->where('is_trashed', false)->count(),
            'trash' => (clone $base)->where('is_trashed', true)->count(),
        ];
    }

    /**
     * Create a new thread and its initial message (sent or draft).
     *
     * @param  array<string, mixed>  $data
     */
    public function createThread(User $sender, array $data): MailThread
    {
        $isDraft = (bool) ($data['is_draft'] ?? false);
        $toRecipients = $this->resolveRecipients($data['to'] ?? []);
        $ccRecipients = $this->resolveRecipients($data['cc'] ?? []);

        if (! $isDraft && $toRecipients === []) {
            throw ValidationException::withMessages([
                'to' => 'Add at least one valid recipient email address.',
            ]);
        }

        $workspaceId = $this->validateWorkspaceId($sender, $data['workspace_id'] ?? null);
        $projectId = $this->validateProjectId($sender, $data['project_id'] ?? null, $workspaceId);
        $subject = trim((string) ($data['subject'] ?? '')) ?: '(No subject)';
        $body = (string) ($data['body'] ?? '');
        $sendEmailCopy = (bool) ($data['send_external'] ?? true);

        return DB::transaction(function () use (
            $sender,
            $isDraft,
            $toRecipients,
            $ccRecipients,
            $workspaceId,
            $projectId,
            $subject,
            $body,
            $sendEmailCopy
        ): MailThread {
            $thread = MailThread::create([
                'workspace_id' => $workspaceId,
                'project_id' => $projectId,
                'created_by' => $sender->id,
                'subject' => $subject,
                'snippet' => $this->makeSnippet($body),
                'message_count' => $isDraft ? 0 : 1,
                'last_message_at' => now(),
            ]);

            $message = $thread->messages()->create([
                'sender_id' => $sender->id,
                'sender_name' => $sender->name,
                'sender_email' => $sender->email,
                'to_emails' => $toRecipients,
                'cc_emails' => $ccRecipients,
                'subject' => $subject,
                'body' => $body,
                'is_draft' => $isDraft,
                'delivery_status' => $isDraft ? 'draft' : 'internal',
                'sent_at' => $isDraft ? null : now(),
            ]);

            if ($isDraft) {
                $this->syncParticipant($thread, $sender, [
                    'has_draft' => true,
                    'is_read' => true,
                    'last_read_at' => now(),
                ]);
            } else {
                $this->deliverMessage($thread, $message, $sender, $sendEmailCopy);
            }

            return $thread->fresh(['messages', 'workspace', 'project']);
        });
    }

    /**
     * Reply to an existing thread (or save a draft reply).
     *
     * @param  array<string, mixed>  $data
     */
    public function replyToThread(MailThread $thread, User $sender, array $data): MailMessage
    {
        $this->ensureParticipant($thread, $sender);

        $isDraft = (bool) ($data['is_draft'] ?? false);
        $toRecipients = $this->resolveRecipients($data['to'] ?? []);
        $ccRecipients = $this->resolveRecipients($data['cc'] ?? []);

        if ($toRecipients === []) {
            $toRecipients = $this->defaultReplyRecipients($thread, $sender);
        }

        if (! $isDraft && $toRecipients === []) {
            throw ValidationException::withMessages([
                'to' => 'Add at least one valid recipient email address.',
            ]);
        }

        $body = (string) ($data['body'] ?? '');
        $subject = trim((string) ($data['subject'] ?? '')) ?: (str_starts_with(strtolower($thread->subject), 're:')
            ? $thread->subject
            : 'Re: '.$thread->subject);
        $sendEmailCopy = (bool) ($data['send_external'] ?? true);

        return DB::transaction(function () use (
            $thread,
            $sender,
            $isDraft,
            $toRecipients,
            $ccRecipients,
            $subject,
            $body,
            $sendEmailCopy
        ): MailMessage {
            $message = $thread->messages()->create([
                'sender_id' => $sender->id,
                'sender_name' => $sender->name,
                'sender_email' => $sender->email,
                'to_emails' => $toRecipients,
                'cc_emails' => $ccRecipients,
                'subject' => $subject,
                'body' => $body,
                'is_draft' => $isDraft,
                'delivery_status' => $isDraft ? 'draft' : 'internal',
                'sent_at' => $isDraft ? null : now(),
            ]);

            if ($isDraft) {
                $this->syncParticipant($thread, $sender, [
                    'has_draft' => true,
                    'is_trashed' => false,
                    'is_read' => true,
                ]);
            } else {
                $this->deliverMessage($thread, $message, $sender, $sendEmailCopy);
                $this->refreshThreadSummary($thread);
            }

            return $message->fresh(['convertedTask', 'convertedBug']);
        });
    }

    /**
     * Update a draft message, and optionally send it immediately.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateDraft(MailMessage $message, User $sender, array $data): MailMessage
    {
        if (! $message->is_draft || (int) $message->sender_id !== (int) $sender->id) {
            abort(403, 'Only your own draft messages can be edited.');
        }

        $thread = $message->thread;
        $sendNow = (bool) ($data['send'] ?? false);

        $toRecipients = array_key_exists('to', $data)
            ? $this->resolveRecipients($data['to'] ?? [])
            : ($message->to_emails ?? []);
        $ccRecipients = array_key_exists('cc', $data)
            ? $this->resolveRecipients($data['cc'] ?? [])
            : ($message->cc_emails ?? []);

        if ($sendNow && $toRecipients === []) {
            throw ValidationException::withMessages([
                'to' => 'Add at least one valid recipient email address before sending.',
            ]);
        }

        $subject = array_key_exists('subject', $data)
            ? (trim((string) $data['subject']) ?: '(No subject)')
            : $message->subject;
        $body = array_key_exists('body', $data) ? (string) $data['body'] : $message->body;
        $sendEmailCopy = (bool) ($data['send_external'] ?? true);

        return DB::transaction(function () use (
            $thread,
            $message,
            $sender,
            $sendNow,
            $toRecipients,
            $ccRecipients,
            $subject,
            $body,
            $sendEmailCopy,
            $data
        ): MailMessage {
            if ($thread->message_count === 0) {
                $workspaceId = array_key_exists('workspace_id', $data)
                    ? $this->validateWorkspaceId($sender, $data['workspace_id'])
                    : $thread->workspace_id;
                $projectId = array_key_exists('project_id', $data)
                    ? $this->validateProjectId($sender, $data['project_id'], $workspaceId)
                    : $thread->project_id;

                $thread->update([
                    'workspace_id' => $workspaceId,
                    'project_id' => $projectId,
                    'subject' => $subject,
                    'snippet' => $this->makeSnippet($body),
                    'last_message_at' => now(),
                ]);
            }

            $message->update([
                'to_emails' => $toRecipients,
                'cc_emails' => $ccRecipients,
                'subject' => $subject,
                'body' => $body,
                'is_draft' => ! $sendNow,
                'delivery_status' => $sendNow ? 'internal' : 'draft',
                'sent_at' => $sendNow ? now() : null,
            ]);

            if ($sendNow) {
                $this->deliverMessage($thread, $message, $sender, $sendEmailCopy);
                $this->refreshHasDraftFlag($thread, $sender);
                $this->refreshThreadSummary($thread);
            }

            return $message->fresh(['convertedTask', 'convertedBug']);
        });
    }

    public function deleteDraft(MailMessage $message, User $user): void
    {
        if (! $message->is_draft || (int) $message->sender_id !== (int) $user->id) {
            abort(403, 'Only your own draft messages can be deleted.');
        }

        DB::transaction(function () use ($message, $user): void {
            $thread = $message->thread;
            $message->delete();

            if ($thread->messages()->count() === 0) {
                $thread->delete();

                return;
            }

            $this->refreshHasDraftFlag($thread, $user);
            $this->refreshThreadSummary($thread);
        });
    }

    /**
     * Convert an email message into a WorkOS Task.
     *
     * @param  array<string, mixed>  $data
     */
    public function convertToTask(MailMessage $message, User $user, array $data): Task
    {
        $this->ensureCanAccessMessage($message, $user);

        if ($message->converted_task_id && Task::query()->whereKey($message->converted_task_id)->exists()) {
            throw ValidationException::withMessages([
                'message' => 'This email has already been converted into a task.',
            ]);
        }

        $project = Project::query()
            ->where('user_id', $user->id)
            ->findOrFail((int) $data['project_id']);

        return DB::transaction(function () use ($message, $user, $project, $data): Task {
            $title = trim((string) ($data['title'] ?? '')) ?: Str::limit($message->subject, 255, '');
            $description = array_key_exists('description', $data) && trim((string) $data['description']) !== ''
                ? (string) $data['description']
                : $this->defaultTaskDescription($message);

            $task = $project->tasks()->create([
                'workspace_id' => $project->workspace_id,
                'user_id' => $user->id,
                'title' => $title,
                'description' => $description,
                'status' => $data['status'] ?? TaskStatus::Todo->value,
                'priority' => $data['priority'] ?? TaskPriority::Medium->value,
                'due_at' => $data['due_at'] ?? null,
                'activity_history' => [
                    [
                        'event' => 'created',
                        'description' => "Created from Mailbox email #{$message->id}",
                        'timestamp' => now()->toIso8601String(),
                        'user' => $user->name,
                    ],
                ],
            ]);

            $message->update(['converted_task_id' => $task->id]);

            $thread = $message->thread;
            if (! $thread->project_id) {
                $thread->update([
                    'project_id' => $project->id,
                    'workspace_id' => $thread->workspace_id ?? $project->workspace_id,
                ]);
            }

            return $task->load(['tags', 'assignee', 'dependencies', 'project'])->loadCount('subtasks');
        });
    }

    /**
     * Convert an email message into a WorkOS Bug report.
     *
     * @param  array<string, mixed>  $data
     */
    public function convertToBug(MailMessage $message, User $user, array $data): Bug
    {
        $this->ensureCanAccessMessage($message, $user);

        if ($message->converted_bug_id && Bug::query()->whereKey($message->converted_bug_id)->exists()) {
            throw ValidationException::withMessages([
                'message' => 'This email has already been converted into a bug report.',
            ]);
        }

        $project = Project::query()
            ->where('user_id', $user->id)
            ->findOrFail((int) $data['project_id']);

        $bug = DB::transaction(function () use ($message, $user, $project, $data): Bug {
            Project::query()->whereKey($project->id)->lockForUpdate()->first();

            $title = trim((string) ($data['title'] ?? '')) ?: Str::limit($message->subject, 255, '');
            $details = array_key_exists('details', $data) && trim((string) $data['details']) !== ''
                ? (string) $data['details']
                : $this->defaultBugDetails($message);

            $bug = Bug::create([
                'workspace_id' => $project->workspace_id,
                'project_id' => $project->id,
                'number' => Bug::nextNumberFor($project),
                'title' => $title,
                'module' => isset($data['module']) && trim((string) $data['module']) !== ''
                    ? trim((string) $data['module'])
                    : null,
                'details' => $details,
                'priority' => $data['priority'] ?? BugPriority::Medium->value,
                'status' => $data['status'] ?? BugStatus::Open->value,
                'created_by' => $user->id,
                'validated' => false,
                'source' => BugSource::Mailbox->value,
                'external_key' => 'mail-msg-'.$message->id,
            ]);

            $bug->sync_hash = $bug->syncHash();
            $bug->save();

            $message->update(['converted_bug_id' => $bug->id]);

            $thread = $message->thread;
            if (! $thread->project_id) {
                $thread->update([
                    'project_id' => $project->id,
                    'workspace_id' => $thread->workspace_id ?? $project->workspace_id,
                ]);
            }

            return $bug->load(['project', 'tester', 'creator', 'validator', 'githubLinks']);
        });

        $this->telegram->sendToUsers(collect([$user]), TelegramService::EVENT_BUG_CREATED, $this->telegram->message('🐞 Bug logged from Mailbox', [
            'Bug' => $bug->reference().' — '.$bug->title,
            'Project' => $bug->project?->name,
            'Priority' => Str::headline($bug->priority->value),
            'From' => $message->sender_email,
        ]), [
            'workspace_id' => $bug->workspace_id,
            'payload' => [
                'bug_id' => $bug->id,
                'project_id' => $bug->project_id,
            ],
        ]);

        return $bug;
    }

    public function ensureParticipant(MailThread $thread, User $user): MailThreadUser
    {
        $participant = $thread->participants()->where('user_id', $user->id)->first();

        if (! $participant) {
            abort(403, 'You do not have access to this mailbox thread.');
        }

        return $participant;
    }

    public function ensureCanAccessMessage(MailMessage $message, User $user): MailThreadUser
    {
        $participant = $this->ensureParticipant($message->thread, $user);

        if ($message->is_draft && (int) $message->sender_id !== (int) $user->id) {
            abort(403, 'You cannot access another user\'s draft.');
        }

        return $participant;
    }

    /**
     * Deliver a non-draft message internally to WorkOS users and optionally externally via Laravel Mail.
     */
    private function deliverMessage(MailThread $thread, MailMessage $message, User $sender, bool $sendExternal): void
    {
        $allRecipients = collect(array_merge($message->to_emails ?? [], $message->cc_emails ?? []))
            ->unique('email')
            ->values();

        // Sender participation: appears in Sent; kept out of Trash; marked read for sender.
        $senderUpdates = [
            'in_sent' => true,
            'is_trashed' => false,
            'is_read' => true,
            'last_read_at' => now(),
        ];

        $senderAlsoRecipient = $allRecipients->contains(
            fn (array $recipient): bool => (int) ($recipient['user_id'] ?? 0) === (int) $sender->id
        );
        if ($senderAlsoRecipient) {
            $senderUpdates['in_inbox'] = true;
            $senderUpdates['is_archived'] = false;
        }

        $this->syncParticipant($thread, $sender, $senderUpdates);

        // Internal WorkOS recipient delivery
        $internalUsers = User::query()
            ->whereIn('id', $allRecipients->pluck('user_id')->filter()->all())
            ->where('id', '!=', $sender->id)
            ->get();

        foreach ($internalUsers as $recipient) {
            $this->syncParticipant($thread, $recipient, [
                'in_inbox' => true,
                'is_archived' => false,
                'is_trashed' => false,
                'is_read' => false,
            ]);
        }

        $externalAddresses = $allRecipients
            ->filter(fn (array $recipient): bool => empty($recipient['user_id']))
            ->pluck('email')
            ->values()
            ->all();

        $toExternal = collect($message->to_emails ?? [])
            ->filter(fn (array $recipient): bool => $sendExternal && empty($recipient['user_id']))
            ->pluck('email')
            ->values()
            ->all();

        $ccExternal = collect($message->cc_emails ?? [])
            ->filter(fn (array $recipient): bool => $sendExternal && empty($recipient['user_id']))
            ->pluck('email')
            ->values()
            ->all();

        if (! $sendExternal || ($toExternal === [] && $ccExternal === [])) {
            $message->update([
                'is_external_outbound' => $externalAddresses !== [],
                'delivery_status' => $externalAddresses !== [] ? 'logged' : 'internal',
            ]);

            return;
        }

        // If external recipients only appeared in CC, promote them to Mail::to so Laravel Mail has a To recipient.
        if ($toExternal === [] && $ccExternal !== []) {
            $toExternal = $ccExternal;
            $ccExternal = [];
        }

        $mailer = (string) config('mail.default', 'log');

        try {
            Mail::raw($message->body, function (Message $mail) use ($toExternal, $ccExternal, $message, $sender): void {
                $mail->to($toExternal)
                    ->subject($message->subject)
                    ->replyTo($sender->email, $sender->name);

                if ($ccExternal !== []) {
                    $mail->cc($ccExternal);
                }
            });

            $message->update([
                'is_external_outbound' => true,
                'delivery_status' => $mailer === 'log' ? 'logged' : 'sent',
                'delivery_error' => null,
            ]);
        } catch (Throwable $exception) {
            Log::warning('Mailbox outbound email delivery failed', [
                'message_id' => $message->id,
                'mailer' => $mailer,
                'error' => $exception->getMessage(),
            ]);

            $message->update([
                'is_external_outbound' => true,
                'delivery_status' => 'failed',
                'delivery_error' => Str::limit($exception->getMessage(), 500),
            ]);
        }
    }

    /**
     * @param  array<int, string|array<string, mixed>>  $rawRecipients
     * @return array<int, array{email: string, name: string|null, user_id: int|null}>
     */
    private function resolveRecipients(array $rawRecipients): array
    {
        $parsed = Collection::make($rawRecipients)
            ->map(function ($item): ?array {
                if (is_array($item)) {
                    $email = strtolower(trim((string) ($item['email'] ?? '')));
                    $name = isset($item['name']) ? trim((string) $item['name']) : null;
                } else {
                    $email = strtolower(trim((string) $item));
                    $name = null;
                }

                if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    return null;
                }

                return ['email' => $email, 'name' => $name ?: null];
            })
            ->filter()
            ->unique('email')
            ->values();

        if ($parsed->isEmpty()) {
            return [];
        }

        $usersByEmail = User::query()
            ->whereIn('email', $parsed->pluck('email')->all())
            ->where('is_active', true)
            ->get(['id', 'name', 'email'])
            ->keyBy(fn (User $u): string => strtolower($u->email));

        return $parsed->map(function (array $entry) use ($usersByEmail): array {
            /** @var User|null $user */
            $user = $usersByEmail->get($entry['email']);

            return [
                'email' => $entry['email'],
                'name' => $user?->name ?? $entry['name'],
                'user_id' => $user?->id,
            ];
        })->all();
    }

    /**
     * @return array<int, array{email: string, name: string|null, user_id: int|null}>
     */
    private function defaultReplyRecipients(MailThread $thread, User $sender): array
    {
        $lastSent = $thread->messages()
            ->where('is_draft', false)
            ->latest('id')
            ->first();

        if (! $lastSent) {
            return [];
        }

        if ((int) $lastSent->sender_id !== (int) $sender->id) {
            return [[
                'email' => strtolower($lastSent->sender_email),
                'name' => $lastSent->sender_name,
                'user_id' => $lastSent->sender_id,
            ]];
        }

        return collect($lastSent->to_emails ?? [])
            ->filter(fn (array $r): bool => strtolower((string) ($r['email'] ?? '')) !== strtolower($sender->email))
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function syncParticipant(MailThread $thread, User $user, array $attributes): MailThreadUser
    {
        $existing = MailThreadUser::query()
            ->where('thread_id', $thread->id)
            ->where('user_id', $user->id)
            ->first();

        if ($existing) {
            $existing->update($attributes);

            return $existing;
        }

        return MailThreadUser::create(array_merge([
            'thread_id' => $thread->id,
            'user_id' => $user->id,
            'in_inbox' => false,
            'in_sent' => false,
            'has_draft' => false,
            'is_archived' => false,
            'is_trashed' => false,
            'is_read' => false,
            'is_starred' => false,
        ], $attributes));
    }

    private function refreshHasDraftFlag(MailThread $thread, User $user): void
    {
        $hasDraft = $thread->messages()
            ->where('sender_id', $user->id)
            ->where('is_draft', true)
            ->exists();

        MailThreadUser::query()
            ->where('thread_id', $thread->id)
            ->where('user_id', $user->id)
            ->update(['has_draft' => $hasDraft]);
    }

    private function refreshThreadSummary(MailThread $thread): void
    {
        $latestSent = $thread->messages()->where('is_draft', false)->latest('id')->first();
        $latestAny = $latestSent ?? $thread->messages()->latest('id')->first();

        $thread->update([
            'message_count' => $thread->messages()->where('is_draft', false)->count(),
            'snippet' => $latestAny ? $this->makeSnippet($latestAny->body) : '',
            'last_message_at' => $latestSent?->sent_at ?? $latestAny?->updated_at ?? now(),
        ]);
    }

    private function makeSnippet(string $body): string
    {
        $plain = trim((string) preg_replace('/\s+/', ' ', strip_tags($body)));

        return Str::limit($plain, 160);
    }

    private function validateWorkspaceId(User $user, mixed $workspaceId): ?int
    {
        if ($workspaceId === null || $workspaceId === '' || $workspaceId === 'all') {
            return null;
        }

        $id = (int) $workspaceId;

        if (! $user->workspaces()->where('id', $id)->exists()) {
            abort(403, 'Unauthorized access to this workspace.');
        }

        return $id;
    }

    private function validateProjectId(User $user, mixed $projectId, ?int $workspaceId): ?int
    {
        if ($projectId === null || $projectId === '') {
            return null;
        }

        $project = Project::query()->where('user_id', $user->id)->findOrFail((int) $projectId);

        if ($workspaceId !== null && $project->workspace_id && (int) $project->workspace_id !== $workspaceId) {
            abort(422, 'The selected project does not belong to the chosen workspace.');
        }

        return $project->id;
    }

    private function defaultTaskDescription(MailMessage $message): string
    {
        $sentAt = $message->sent_at?->toDayDateTimeString() ?? $message->created_at?->toDayDateTimeString();

        return trim("From: {$message->sender_name} <{$message->sender_email}>\nSent: {$sentAt}\n\n{$message->body}");
    }

    private function defaultBugDetails(MailMessage $message): string
    {
        $sentAt = $message->sent_at?->toDayDateTimeString() ?? $message->created_at?->toDayDateTimeString();

        return trim("Reported via Mailbox by {$message->sender_name} <{$message->sender_email}> ({$sentAt})\n\n{$message->body}");
    }
}
