<?php

namespace App\Http\Controllers\Api;

use App\Enums\BugPriority;
use App\Enums\BugStatus;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\BugResource;
use App\Http\Resources\MailMessageResource;
use App\Http\Resources\MailThreadResource;
use App\Http\Resources\TaskResource;
use App\Models\MailMessage;
use App\Models\MailThread;
use App\Models\Project;
use App\Models\User;
use App\Services\MailboxService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class MailboxController extends Controller
{
    public function __construct(private readonly MailboxService $mailbox) {}

    public function status(Request $request): JsonResponse
    {
        $workspaceId = $this->resolveWorkspaceFilter($request);

        return response()->json([
            'data' => $this->mailbox->statusFor($request->user(), $workspaceId),
        ]);
    }

    public function recipients(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $term = trim((string) ($filters['q'] ?? ''));

        $userId = (int) $request->user()->id;

        $users = User::query()
            ->where(function (Builder $query): void {
                $query->whereNull('is_active')
                    ->orWhere('is_active', true);
            })
            ->when($term !== '', function (Builder $query) use ($term): void {
                $query->where(function (Builder $inner) use ($term): void {
                    $inner->where('name', 'like', "%{$term}%")
                        ->orWhere('email', 'like', "%{$term}%");
                });
            })
            ->orderByRaw("case when id = {$userId} then 0 else 1 end")
            ->orderBy('name')
            ->limit(30)
            ->get(['id', 'name', 'email', 'role'])
            ->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role_label' => $user->roleLabel(),
                'is_self' => (int) $user->id === $userId,
            ]);

        return response()->json(['data' => $users]);
    }

    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'folder' => ['nullable', Rule::in(['inbox', 'starred', 'sent', 'drafts', 'archive', 'trash', 'all'])],
            'workspace_id' => ['nullable'],
            'project_id' => ['nullable', 'integer', 'exists:projects,id'],
            'unread' => ['nullable', 'boolean'],
            'q' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $user = $request->user();
        $folder = $filters['folder'] ?? 'inbox';
        $workspaceId = $this->resolveWorkspaceFilter($request, $filters['workspace_id'] ?? null);
        $term = trim((string) ($filters['q'] ?? ''));
        $onlyUnread = filter_var($filters['unread'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $threads = MailThread::query()
            ->whereHas('participants', function (Builder $query) use ($user, $folder, $onlyUnread): void {
                $query->where('user_id', $user->id);
                $this->applyFolderFilter($query, $folder);

                if ($onlyUnread) {
                    $query->where('is_read', false);
                }
            })
            ->with([
                'workspace',
                'project',
                'currentParticipant' => fn ($query) => $query->where('user_id', $user->id),
                'messages:id,thread_id,sender_id,sender_name,sender_email,to_emails,is_draft,converted_task_id,converted_bug_id',
            ])
            ->when($workspaceId !== null, fn (Builder $query) => $query->where('workspace_id', $workspaceId))
            ->when($filters['project_id'] ?? null, fn (Builder $query, int|string $projectId) => $query->where('project_id', $projectId))
            ->when($term !== '', function (Builder $query) use ($term, $user): void {
                $query->where(function (Builder $inner) use ($term, $user): void {
                    $inner->where('subject', 'like', "%{$term}%")
                        ->orWhere('snippet', 'like', "%{$term}%")
                        ->orWhereHas('messages', function (Builder $msgQuery) use ($term, $user): void {
                            $msgQuery->where(function (Builder $visible) use ($user): void {
                                $visible->where('is_draft', false)->orWhere('sender_id', $user->id);
                            })->where(function (Builder $content) use ($term): void {
                                $content->where('body', 'like', "%{$term}%")
                                    ->orWhere('sender_name', 'like', "%{$term}%")
                                    ->orWhere('sender_email', 'like', "%{$term}%")
                                    ->orWhere('to_emails', 'like', "%{$term}%");
                            });
                        });
                });
            })
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 25)
            ->withQueryString();

        return MailThreadResource::collection($threads);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'to' => ['nullable', 'array', 'max:30'],
            'to.*' => ['required', 'string', 'max:255'],
            'cc' => ['nullable', 'array', 'max:30'],
            'cc.*' => ['required', 'string', 'max:255'],
            'subject' => ['nullable', 'string', 'max:255'],
            'body' => ['required_unless:is_draft,true', 'nullable', 'string', 'max:50000'],
            'workspace_id' => ['nullable'],
            'project_id' => ['nullable', 'integer', 'exists:projects,id'],
            'is_draft' => ['sometimes', 'boolean'],
            'send_external' => ['sometimes', 'boolean'],
        ]);

        if (! isset($data['workspace_id'])) {
            $data['workspace_id'] = $this->resolveWorkspaceFilter($request);
        }

        $thread = $this->mailbox->createThread($request->user(), $data);
        $thread->load([
            'workspace',
            'project',
            'currentParticipant' => fn ($query) => $query->where('user_id', $request->user()->id),
            'messages.convertedTask',
            'messages.convertedBug',
        ]);

        return MailThreadResource::make($thread)
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, MailThread $thread): MailThreadResource
    {
        $user = $request->user();
        $participant = $this->mailbox->ensureParticipant($thread, $user);

        if (! filter_var($request->query('no_mark_read', false), FILTER_VALIDATE_BOOLEAN) && ! $participant->is_read) {
            $participant->update([
                'is_read' => true,
                'last_read_at' => now(),
            ]);
        }

        $thread->load([
            'workspace',
            'project',
            'currentParticipant' => fn ($query) => $query->where('user_id', $user->id),
            'messages.convertedTask',
            'messages.convertedBug',
        ]);

        return new MailThreadResource($thread);
    }

    public function update(Request $request, MailThread $thread): MailThreadResource
    {
        $user = $request->user();
        $participant = $this->mailbox->ensureParticipant($thread, $user);

        $data = $request->validate([
            'is_read' => ['sometimes', 'boolean'],
            'is_starred' => ['sometimes', 'boolean'],
            'folder' => ['sometimes', Rule::in(['inbox', 'archive', 'trash', 'restore'])],
            'workspace_id' => ['sometimes', 'nullable'],
            'project_id' => ['sometimes', 'nullable', 'integer', 'exists:projects,id'],
        ]);

        $participantUpdates = [];

        if (array_key_exists('is_read', $data)) {
            $participantUpdates['is_read'] = (bool) $data['is_read'];
            $participantUpdates['last_read_at'] = $data['is_read'] ? now() : null;
        }

        if (array_key_exists('is_starred', $data)) {
            $participantUpdates['is_starred'] = (bool) $data['is_starred'];
        }

        if (isset($data['folder'])) {
            match ($data['folder']) {
                'inbox', 'restore' => $participantUpdates += [
                    'in_inbox' => true,
                    'is_archived' => false,
                    'is_trashed' => false,
                ],
                'archive' => $participantUpdates += [
                    'in_inbox' => false,
                    'is_archived' => true,
                    'is_trashed' => false,
                ],
                'trash' => $participantUpdates += [
                    'is_trashed' => true,
                ],
            };
        }

        if ($participantUpdates !== []) {
            $participant->update($participantUpdates);
        }

        $threadUpdates = [];
        if (array_key_exists('workspace_id', $data)) {
            $ws = $data['workspace_id'];
            if ($ws === null || $ws === '' || $ws === 'all') {
                $threadUpdates['workspace_id'] = null;
            } else {
                $wsId = (int) $ws;
                if (! $user->workspaces()->where('id', $wsId)->exists()) {
                    abort(403, 'Unauthorized access to this workspace.');
                }
                $threadUpdates['workspace_id'] = $wsId;
            }
        }

        if (array_key_exists('project_id', $data)) {
            if ($data['project_id'] === null) {
                $threadUpdates['project_id'] = null;
            } else {
                $project = Project::query()->where('user_id', $user->id)->findOrFail((int) $data['project_id']);
                $threadUpdates['project_id'] = $project->id;
                $threadUpdates['workspace_id'] ??= $project->workspace_id;
            }
        }

        if ($threadUpdates !== []) {
            $thread->update($threadUpdates);
        }

        $thread->load([
            'workspace',
            'project',
            'currentParticipant' => fn ($query) => $query->where('user_id', $user->id),
            'messages.convertedTask',
            'messages.convertedBug',
        ]);

        return new MailThreadResource($thread);
    }

    public function destroy(Request $request, MailThread $thread): JsonResponse|Response
    {
        $user = $request->user();
        $participant = $this->mailbox->ensureParticipant($thread, $user);

        if (! $participant->is_trashed) {
            $participant->update(['is_trashed' => true]);

            return response()->json(['message' => 'Thread moved to Trash.']);
        }

        DB::transaction(function () use ($thread, $participant, $user): void {
            // Delete any drafts owned by this user in the thread, then remove participation.
            $thread->messages()
                ->where('sender_id', $user->id)
                ->where('is_draft', true)
                ->delete();

            $participant->delete();

            if (! $thread->participants()->exists()) {
                $thread->delete();
            }
        });

        return response()->noContent();
    }

    public function reply(Request $request, MailThread $thread): JsonResponse
    {
        $data = $request->validate([
            'to' => ['nullable', 'array', 'max:30'],
            'to.*' => ['required', 'string', 'max:255'],
            'cc' => ['nullable', 'array', 'max:30'],
            'cc.*' => ['required', 'string', 'max:255'],
            'subject' => ['nullable', 'string', 'max:255'],
            'body' => ['required_unless:is_draft,true', 'nullable', 'string', 'max:50000'],
            'is_draft' => ['sometimes', 'boolean'],
            'send_external' => ['sometimes', 'boolean'],
        ]);

        $message = $this->mailbox->replyToThread($thread, $request->user(), $data);

        return MailMessageResource::make($message)
            ->response()
            ->setStatusCode(201);
    }

    public function updateMessage(Request $request, MailMessage $message): MailMessageResource
    {
        $data = $request->validate([
            'to' => ['sometimes', 'array', 'max:30'],
            'to.*' => ['required', 'string', 'max:255'],
            'cc' => ['sometimes', 'array', 'max:30'],
            'cc.*' => ['required', 'string', 'max:255'],
            'subject' => ['sometimes', 'nullable', 'string', 'max:255'],
            'body' => ['sometimes', 'nullable', 'string', 'max:50000'],
            'workspace_id' => ['sometimes', 'nullable'],
            'project_id' => ['sometimes', 'nullable', 'integer', 'exists:projects,id'],
            'send' => ['sometimes', 'boolean'],
            'send_external' => ['sometimes', 'boolean'],
        ]);

        $updated = $this->mailbox->updateDraft($message, $request->user(), $data);

        return new MailMessageResource($updated);
    }

    public function sendDraft(Request $request, MailMessage $message): MailMessageResource
    {
        $data = $request->validate([
            'send_external' => ['sometimes', 'boolean'],
        ]);

        $sent = $this->mailbox->updateDraft($message, $request->user(), [
            'send' => true,
            'send_external' => $data['send_external'] ?? true,
        ]);

        return new MailMessageResource($sent);
    }

    public function destroyMessage(Request $request, MailMessage $message): Response
    {
        $this->mailbox->deleteDraft($message, $request->user());

        return response()->noContent();
    }

    public function convertToTask(Request $request, MailMessage $message): JsonResponse
    {
        $data = $request->validate([
            'project_id' => ['required', 'integer', 'exists:projects,id'],
            'title' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:20000'],
            'priority' => ['nullable', Rule::enum(TaskPriority::class)],
            'status' => ['nullable', Rule::enum(TaskStatus::class)],
            'due_at' => ['nullable', 'date'],
        ]);

        $task = $this->mailbox->convertToTask($message, $request->user(), $data);
        $message->refresh()->load(['convertedTask', 'convertedBug']);

        return response()->json([
            'message' => 'Email converted to task.',
            'data' => [
                'task' => new TaskResource($task),
                'mail_message' => new MailMessageResource($message),
            ],
        ], 201);
    }

    public function convertToBug(Request $request, MailMessage $message): JsonResponse
    {
        $data = $request->validate([
            'project_id' => ['required', 'integer', 'exists:projects,id'],
            'title' => ['nullable', 'string', 'max:255'],
            'module' => ['nullable', 'string', 'max:120'],
            'details' => ['nullable', 'string', 'max:20000'],
            'priority' => ['nullable', Rule::enum(BugPriority::class)],
            'status' => ['nullable', Rule::enum(BugStatus::class)],
        ]);

        $bug = $this->mailbox->convertToBug($message, $request->user(), $data);
        $message->refresh()->load(['convertedTask', 'convertedBug']);

        return response()->json([
            'message' => 'Email converted to bug report.',
            'data' => [
                'bug' => new BugResource($bug),
                'mail_message' => new MailMessageResource($message),
            ],
        ], 201);
    }

    private function applyFolderFilter(Builder $query, string $folder): void
    {
        match ($folder) {
            'inbox' => $query->where('in_inbox', true)->where('is_trashed', false),
            'starred' => $query->where('is_starred', true)->where('is_trashed', false),
            'sent' => $query->where('in_sent', true)->where('is_trashed', false),
            'drafts' => $query->where('has_draft', true)->where('is_trashed', false),
            'archive' => $query->where('is_archived', true)->where('is_trashed', false),
            'trash' => $query->where('is_trashed', true),
            'all' => $query->where('is_trashed', false),
        };
    }

    private function resolveWorkspaceFilter(Request $request, mixed $explicit = null): ?int
    {
        $workspaceId = $explicit ?? $request->query('workspace_id') ?? $request->header('X-Workspace-Id');

        if ($workspaceId === null || $workspaceId === '' || $workspaceId === 'all') {
            return null;
        }

        $id = (int) $workspaceId;

        if (! $request->user()->workspaces()->where('id', $id)->exists()) {
            abort(403, 'Unauthorized access to this workspace.');
        }

        return $id;
    }
}
