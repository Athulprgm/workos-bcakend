<?php

namespace App\Http\Controllers\Api;

use App\Enums\BugPriority;
use App\Enums\BugStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\BugResource;
use App\Models\Bug;
use App\Models\Project;
use App\Models\TestActivity;
use App\Models\TestBuild;
use App\Models\User;
use App\Services\TelegramService;
use App\Services\TestBuildStatusService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class BugController extends Controller
{
    public function __construct(
        private readonly TelegramService $telegram,
        private readonly TestBuildStatusService $buildStatus,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Bug::class);

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'status' => ['nullable', Rule::enum(BugStatus::class)],
            'priority' => ['nullable', Rule::enum(BugPriority::class)],
            'project_id' => ['nullable', 'integer'],
            'tester_id' => ['nullable', 'integer'],
            'validated' => ['nullable', 'boolean'],
            'source' => ['nullable', Rule::in(['manual', 'google_sheets', 'github', 'mailbox'])],
            'sort' => ['nullable', Rule::in(['created_at', 'updated_at', 'priority', 'status', 'number'])],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Bug::query()
            ->visibleTo($request->user())
            ->with(['project', 'tester', 'creator', 'validator', 'githubLinks']);

        $this->applyFilters($query, $request, $filters);

        $sort = $filters['sort'] ?? 'created_at';
        $direction = $filters['direction'] ?? 'desc';

        if ($sort === 'priority') {
            $query->orderByRaw(
                "case priority when 'critical' then 4 when 'high' then 3 when 'medium' then 2 else 1 end {$direction}"
            );
        } else {
            $query->orderBy($sort, $direction);
        }

        $bugs = $query->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 15)
            ->withQueryString();

        return BugResource::collection($bugs);
    }

    public function stats(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Bug::class);

        $filters = $request->validate([
            'project_id' => ['nullable', 'integer'],
        ]);

        $query = Bug::query()
            ->visibleTo($request->user())
            ->when($filters['project_id'] ?? null, fn (Builder $q, int $projectId) => $q->where('project_id', $projectId))
            ->when(
                empty($filters['project_id']) && ! $request->user()->isTester() && ($wsId = $this->resolveWorkspaceFilter($request)) !== null,
                fn (Builder $q) => $q->where('workspace_id', $this->resolveWorkspaceFilter($request))
            );

        $statusCounts = (clone $query)
            ->select('status', DB::raw('count(*) as aggregate'))
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $priorityCounts = (clone $query)
            ->select('priority', DB::raw('count(*) as aggregate'))
            ->groupBy('priority')
            ->pluck('aggregate', 'priority');

        $byStatus = [];
        foreach (BugStatus::cases() as $status) {
            $byStatus[$status->value] = (int) ($statusCounts[$status->value] ?? 0);
        }

        $byPriority = [];
        foreach (BugPriority::cases() as $priority) {
            $byPriority[$priority->value] = (int) ($priorityCounts[$priority->value] ?? 0);
        }

        return response()->json([
            'data' => [
                'total' => (int) $query->count(),
                'by_status' => $byStatus,
                'by_priority' => $byPriority,
                'open' => (int) (clone $query)->where('status', BugStatus::Open->value)->count(),
                'active' => (int) (clone $query)->whereIn('status', [
                    BugStatus::Open->value,
                    BugStatus::InProgress->value,
                    BugStatus::NotFixed->value,
                    BugStatus::Reopen->value,
                    BugStatus::Retesting->value,
                ])->count(),
                'validated' => (int) (clone $query)->where('validated', true)->count(),
                'unvalidated' => (int) (clone $query)->where('validated', false)->count(),
                'reported_last_7_days' => (int) (clone $query)->where('created_at', '>=', now()->subDays(7))->count(),
                'projects' => (int) (clone $query)->distinct()->count('project_id'),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Bug::class);

        $data = $request->validate([
            'project_id' => ['required', 'integer', 'exists:projects,id'],
            'test_build_id' => ['nullable', 'integer', 'exists:test_builds,id'],
            'title' => ['required', 'string', 'max:255'],
            'module' => ['nullable', 'string', 'max:120'],
            'details' => ['nullable', 'string', 'max:20000'],
            'priority' => ['nullable', Rule::enum(BugPriority::class)],
            'status' => ['nullable', Rule::enum(BugStatus::class)],
            'tester_id' => ['nullable', 'integer', 'exists:users,id'],
            'tester_name' => ['nullable', 'string', 'max:255'],
            'testing_notes' => ['nullable', 'string', 'max:20000'],
            'validated' => ['nullable', 'boolean'],
            'screenshot' => ['nullable', 'file', 'image', 'mimes:png,jpg,jpeg,webp,gif', 'max:5120'],
        ]);

        $user = $request->user();
        $project = $this->resolveProject($user, (int) $data['project_id']);
        if (isset($data['test_build_id']) && ! TestBuild::query()->whereKey($data['test_build_id'])->where('project_id', $project->id)->exists()) {
            throw ValidationException::withMessages(['test_build_id' => 'Choose a test build from this project.']);
        }
        if ($user->isTester() && isset($data['test_build_id']) && (int) TestBuild::whereKey($data['test_build_id'])->value('tester_id') !== (int) $user->id) {
            abort(403, 'You are not assigned to this test build.');
        }
        $module = isset($data['module']) && trim((string) $data['module']) !== ''
            ? trim((string) $data['module'])
            : null;
        $screenshotPath = $request->hasFile('screenshot')
            ? $request->file('screenshot')->store('bug-screenshots', 'local')
            : null;

        try {
            $bug = DB::transaction(function () use ($data, $project, $user, $module, $screenshotPath): Bug {
                // Lock the project row so concurrent reporters cannot allocate the
                // same sequence number.
                Project::query()->whereKey($project->id)->lockForUpdate()->first();

                $testerId = $data['tester_id'] ?? ($user->isTester() ? $user->id : null);

                if ($testerId !== null) {
                    $tester = User::find($testerId);

                    if (! $tester || $tester->role !== 'tester') {
                        throw ValidationException::withMessages([
                            'tester_id' => 'Select a valid tester account.',
                        ]);
                    }
                }

                $validated = (bool) ($data['validated'] ?? false);

                $bug = Bug::create([
                    'workspace_id' => $project->workspace_id,
                    'project_id' => $project->id,
                    'test_build_id' => $data['test_build_id'] ?? null,
                    'number' => Bug::nextNumberFor($project),
                    'title' => $data['title'],
                    'module' => $module,
                    'details' => $data['details'] ?? null,
                    'priority' => $data['priority'] ?? BugPriority::Medium->value,
                    'status' => $data['status'] ?? BugStatus::Open->value,
                    'tester_id' => $testerId,
                    'tester_name' => $data['tester_name'] ?? null,
                    'created_by' => $user->id,
                    'testing_notes' => $data['testing_notes'] ?? null,
                    'screenshot_path' => $screenshotPath,
                    'validated' => $validated,
                    'validated_by' => $validated ? $user->id : null,
                    'validated_at' => $validated ? now() : null,
                    'source' => 'manual',
                ]);

                $bug->sync_hash = $bug->syncHash();
                $bug->save();

                return $bug;
            });
        } catch (Throwable $exception) {
            if ($screenshotPath) {
                Storage::disk('local')->delete($screenshotPath);
            }

            throw $exception;
        }

        $bug = $bug->load(['project', 'tester', 'creator', 'validator', 'githubLinks']);

        if ($bug->test_build_id) {
            TestActivity::create(['test_build_id' => $bug->test_build_id, 'user_id' => $user->id, 'event' => 'issue_reported', 'subject' => $bug->title]);
            $build = TestBuild::find($bug->test_build_id);
            if ($build) {
                $this->buildStatus->recalculate($build);
            }
        }

        $this->notifyBug($bug, $user, TelegramService::EVENT_BUG_CREATED, '🐞 New bug reported');

        return BugResource::make($bug)
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, Bug $bug): BugResource
    {
        $this->authorize('view', $bug);

        return new BugResource($bug->load(['project', 'tester', 'creator', 'validator', 'githubLinks']));
    }

    public function update(Request $request, Bug $bug): BugResource
    {
        $this->authorize('update', $bug);

        $data = $request->validate([
            'project_id' => ['sometimes', 'integer', 'exists:projects,id'],
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'module' => ['sometimes', 'nullable', 'string', 'max:120'],
            'details' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'priority' => ['sometimes', Rule::enum(BugPriority::class)],
            'status' => ['sometimes', Rule::enum(BugStatus::class)],
            'tester_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'tester_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'testing_notes' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'validated' => ['sometimes', 'boolean'],
            'screenshot' => ['sometimes', 'nullable', 'file', 'image', 'mimes:png,jpg,jpeg,webp,gif', 'max:5120'],
            'remove_screenshot' => ['sometimes', 'boolean'],
        ]);

        $user = $request->user();

        $previousBuildId = $bug->test_build_id;
        $previousStatus = $bug->status;
        $previousPriority = $bug->priority;
        $previousTesterId = $bug->tester_id;
        $previousValidated = (bool) $bug->validated;
        $oldScreenshotPath = $bug->screenshot_path;

        if (array_key_exists('project_id', $data)) {
            $project = $this->resolveProject($user, (int) $data['project_id']);
            $data['workspace_id'] = $project->workspace_id;

            if ((int) $project->id !== (int) $bug->project_id) {
                $data['test_build_id'] = null;
            }
        }

        if (array_key_exists('tester_id', $data) && $data['tester_id'] !== null) {
            $tester = User::find($data['tester_id']);

            if (! $tester || $tester->role !== 'tester') {
                throw ValidationException::withMessages([
                    'tester_id' => 'Select a valid tester account.',
                ]);
            }
        }

        if (array_key_exists('module', $data)) {
            $data['module'] = $data['module'] !== null && trim((string) $data['module']) !== ''
                ? trim((string) $data['module'])
                : null;
        }

        if (array_key_exists('validated', $data)) {
            $data['validated_by'] = $data['validated'] ? $user->id : null;
            $data['validated_at'] = $data['validated'] ? now() : null;
        }

        $newScreenshotPath = null;
        if ($request->hasFile('screenshot')) {
            $newScreenshotPath = $request->file('screenshot')->store('bug-screenshots', 'local');
            $data['screenshot_path'] = $newScreenshotPath;
        } elseif (! empty($data['remove_screenshot'])) {
            $data['screenshot_path'] = null;
        }

        unset($data['screenshot'], $data['remove_screenshot']);

        $oldStatus = $previousStatus?->value;

        try {
            $bug->update($data);
            $bug->sync_hash = $bug->syncHash();
            $bug->save();

            // A status transition is appended to the task-style activity trail so
            // sync consumers can tell local edits from untouched rows.
            if ($oldStatus !== $bug->status?->value) {
                $bug->external_updated_at = now();
                $bug->save();
            }
        } catch (Throwable $exception) {
            if ($newScreenshotPath) {
                Storage::disk('local')->delete($newScreenshotPath);
            }

            throw $exception;
        }

        if (array_key_exists('screenshot_path', $data) && $oldScreenshotPath && $oldScreenshotPath !== $bug->screenshot_path) {
            Storage::disk('local')->delete($oldScreenshotPath);
        }

        $bug = $bug->load(['project', 'tester', 'creator', 'validator', 'githubLinks']);

        if ($previousBuildId && (int) $previousBuildId !== (int) $bug->test_build_id) {
            TestActivity::create([
                'test_build_id' => $previousBuildId,
                'user_id' => $user->id,
                'event' => 'issue_unlinked',
                'subject' => $bug->title,
            ]);
            if ($oldBuild = TestBuild::find($previousBuildId)) {
                $this->buildStatus->recalculate($oldBuild);
            }
        }

        if ($bug->test_build_id && $bug->status !== $previousStatus) {
            if ($build = TestBuild::find($bug->test_build_id)) {
                $this->buildStatus->recalculate($build);
            }
            TestActivity::create(['test_build_id' => $bug->test_build_id, 'user_id' => $user->id,
                'event' => match ($bug->status) {
                    BugStatus::Fixed => 'issue_ready_for_retest',
                    BugStatus::Retesting => 'issue_retesting',
                    BugStatus::Reopen => 'issue_reopened',
                    default => 'issue_status_changed',
                }, 'subject' => $bug->title, 'details' => ['from' => $previousStatus?->value, 'to' => $bug->status?->value]]);
        }

        $changes = [];
        if ($bug->status !== $previousStatus) {
            $changes['Status'] = Str::headline((string) $previousStatus?->value).' → '.Str::headline($bug->status->value);
        }
        if ($bug->priority !== $previousPriority) {
            $changes['Priority'] = Str::headline((string) $previousPriority?->value).' → '.Str::headline($bug->priority->value);
        }
        if ((int) $bug->tester_id !== (int) $previousTesterId) {
            $changes['Tester'] = $bug->displayTesterName() ?? 'Unassigned';
        }
        if ((bool) $bug->validated !== $previousValidated) {
            $changes['Validated'] = $bug->validated ? 'Yes' : 'No';
        }

        if ($changes !== []) {
            $heading = match ($bug->status) {
                BugStatus::Fixed => '✅ Bug fixed',
                BugStatus::NotFixed => '⚠️ Bug not fixed',
                BugStatus::Reopen => '🔁 Bug reopened',
                BugStatus::Closed => '🔒 Bug closed',
                default => '🔄 Bug updated',
            };

            $this->notifyBug($bug, $user, TelegramService::EVENT_BUG_UPDATED, $heading, $changes);
        }

        return new BugResource($bug);
    }

    public function destroy(Request $request, Bug $bug): Response
    {
        $this->authorize('delete', $bug);

        $screenshotPath = $bug->screenshot_path;
        $testBuildId = $bug->test_build_id;

        $bug->delete();

        if ($testBuildId && ($build = TestBuild::find($testBuildId))) {
            $this->buildStatus->recalculate($build);
        }

        if ($screenshotPath) {
            Storage::disk('local')->delete($screenshotPath);
        }

        return response()->noContent();
    }

    /**
     * Serve an uploaded bug screenshot via a signed relative URL.
     */
    public function screenshot(Bug $bug): StreamedResponse
    {
        if (! $bug->screenshot_path || ! Storage::disk('local')->exists($bug->screenshot_path)) {
            abort(404);
        }

        return Storage::disk('local')->response($bug->screenshot_path, null, [
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    /**
     * Projects available to the caller in the Testing module.
     */
    public function projects(Request $request): JsonResponse
    {
        $user = $request->user();

        $projects = $user->isTester()
            ? Project::query()->whereIn('id', $user->accessibleProjectIds() ?? [])->orderBy('name')->get()
            : $user->projects()->orderBy('name')->get();

        return response()->json([
            'data' => $projects->map(fn (Project $project): array => [
                'id' => $project->id,
                'name' => $project->name,
                'workspace_id' => $project->workspace_id,
                'testing_url' => $project->testing_url,
                'testing_base_url' => $project->testing_base_url,
                'testing_modules' => $project->testing_modules ?? [],
                'has_testing_credentials' => filled($project->testing_credentials),
                'testing_notes' => $project->testing_notes,
            ]),
        ]);
    }

    /**
     * Serve encrypted project testing credentials on demand with no-store headers.
     */
    public function projectCredentials(Request $request, Project $project): JsonResponse
    {
        $this->resolveProject($request->user(), (int) $project->id);

        return response()->json([
            'data' => $project->testing_credentials ?? [],
        ])
            ->header('Cache-Control', 'private, no-store')
            ->header('Pragma', 'no-cache');
    }

    /**
     * @param  array<string, string|null>  $extra
     */
    private function notifyBug(Bug $bug, User $actor, string $event, string $heading, array $extra = []): void
    {
        $bug->loadMissing(['project.user', 'tester', 'creator']);

        $recipients = collect([$bug->project?->user, $bug->tester, $bug->creator])
            ->filter(fn ($user): bool => $user instanceof User)
            ->unique('id')
            ->values();

        if ($recipients->isEmpty()) {
            return;
        }

        $fields = $extra + [
            'Bug' => $bug->reference().' - '.$bug->title,
            'Project' => $bug->project?->name,
            'Module' => $bug->module,
            'Status' => Str::headline($bug->status->value),
            'Priority' => Str::headline($bug->priority->value),
            'Tester' => $bug->displayTesterName(),
            'Reported by' => $bug->creator?->name,
            'By' => $actor->name,
        ];

        $this->telegram->sendToUsers($recipients, $event, $this->telegram->message($heading, $fields), [
            'workspace_id' => $bug->workspace_id,
            'payload' => [
                'bug_id' => $bug->id,
                'project_id' => $bug->project_id,
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyFilters(Builder $query, Request $request, array $filters): void
    {
        $query
            ->when($filters['status'] ?? null, fn (Builder $q, string $status) => $q->where('status', $status))
            ->when($filters['priority'] ?? null, fn (Builder $q, string $priority) => $q->where('priority', $priority))
            ->when($filters['project_id'] ?? null, fn (Builder $q, int $projectId) => $q->where('project_id', $projectId))
            ->when(
                empty($filters['project_id']) && ! $request->user()->isTester() && ($workspaceId = $this->resolveWorkspaceFilter($request)) !== null,
                fn (Builder $q) => $q->where('workspace_id', $workspaceId)
            )
            ->when($filters['tester_id'] ?? null, fn (Builder $q, int $testerId) => $q->where('tester_id', $testerId))
            ->when($filters['source'] ?? null, fn (Builder $q, string $source) => $q->where('source', $source));

        if ($request->has('validated')) {
            $query->where('validated', filter_var($request->query('validated'), FILTER_VALIDATE_BOOLEAN));
        }

        $term = $filters['search'] ?? null;

        if ($term) {
            $trimmedTerm = trim((string) $term);
            $escapedTerm = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $trimmedTerm);
            $matchedNumber = null;

            if (preg_match('/^(?:bug-?|#)?0*(\d{1,9})$/i', $trimmedTerm, $matches)) {
                $matchedNumber = (int) $matches[1];
            }

            $query->where(function (Builder $inner) use ($escapedTerm, $matchedNumber): void {
                $inner->whereRaw("title like ? escape '!'", ["%{$escapedTerm}%"])
                    ->orWhereRaw("module like ? escape '!'", ["%{$escapedTerm}%"])
                    ->orWhereRaw("details like ? escape '!'", ["%{$escapedTerm}%"])
                    ->orWhereRaw("testing_notes like ? escape '!'", ["%{$escapedTerm}%"])
                    ->orWhereRaw("tester_name like ? escape '!'", ["%{$escapedTerm}%"])
                    ->orWhereHas('project', fn (Builder $project) => $project->whereRaw("name like ? escape '!'", ["%{$escapedTerm}%"]));

                if ($matchedNumber !== null) {
                    $inner->orWhere('number', $matchedNumber);
                }
            });
        }
    }

    private function resolveWorkspaceFilter(Request $request): ?int
    {
        $raw = $request->header('X-Workspace-Id');
        if (! $raw || $raw === 'all' || ! ctype_digit((string) $raw)) {
            return null;
        }

        return (int) $raw;
    }

    /**
     * Resolve a project the caller is authorized to work with.
     */
    private function resolveProject(User $user, int $projectId): Project
    {
        $project = Project::findOrFail($projectId);

        if ($user->isTester()) {
            if (! in_array($project->id, $user->accessibleProjectIds() ?? [], true)) {
                abort(403, 'You are not authorized to access this project.');
            }

            return $project;
        }

        if ((int) $project->user_id !== (int) $user->id) {
            abort(403, 'You are not authorized to access this project.');
        }

        return $project;
    }
}
