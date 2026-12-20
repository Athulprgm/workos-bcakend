<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\TestActivity;
use App\Models\TestBuild;
use App\Models\TesterInvitation;
use App\Models\TestModuleResult;
use App\Models\User;
use App\Services\TestBuildStatusService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TestBuildController extends Controller
{
    private const MODULE_STATES = ['not_tested', 'testing', 'passed', 'failed', 'blocked'];

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate(['status' => ['nullable', 'string', 'max:32'], 'q' => ['nullable', 'string', 'max:100']]);
        $builds = TestBuild::query()
            ->with(['project:id,name', 'tester:id,name,email', 'modules'])
            ->withCount(['bugs as open_issue_count' => fn (Builder $query) => $query->whereNotIn('status', ['closed'])])
            ->whereHas('project', fn (Builder $query) => $this->scopeProject($query, $request->user()))
            ->when($request->user()->isTester(), fn (Builder $query) => $query->where('tester_id', $request->user()->id))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->when($filters['q'] ?? null, fn (Builder $query, string $term) => $query->where(fn (Builder $inner) => $inner->where('version', 'like', "%{$term}%")
                ->orWhereHas('project', fn (Builder $project) => $project->where('name', 'like', "%{$term}%"))))
            ->latest('id')->get();

        return response()->json(['data' => $builds->map(fn (TestBuild $build): array => $this->serialize($build))]);
    }

    public function testers(Request $request): JsonResponse
    {
        $data = $request->validate(['project_id' => ['required', 'integer', 'exists:projects,id']]);
        $project = Project::findOrFail($data['project_id']);
        abort_unless(! $request->user()->isTester() && $request->user()->can('view', $project), 403);

        $unlinkedInvitations = TesterInvitation::query()
            ->where('owner_id', $request->user()->id)
            ->whereNull('tester_user_id')
            ->whereIn('status', ['pending', 'active'])
            ->whereNull('revoked_at')
            ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->get();

        foreach ($unlinkedInvitations as $invitation) {
            $tester = User::query()->where('email', $invitation->email)->first();
            if ($tester && ! $tester->isTester()) {
                continue;
            }

            $tester ??= User::create([
                'name' => $invitation->name ?: 'Tester',
                'email' => $invitation->email,
                'password' => Hash::make(Str::random(48)),
                'role' => 'tester',
                'email_verified_at' => now(),
            ]);

            if (! $tester->isActive()) {
                continue;
            }

            $invitation->update(['tester_user_id' => $tester->id, 'status' => 'active']);
        }

        $testers = User::query()->where('role', 'tester')->where('is_active', true)->whereHas('testerAccessInvitations', fn (Builder $query) => $query->active()->where('owner_id', $request->user()->id))
            ->orderBy('name')->get(['id', 'name', 'email']);

        return response()->json(['data' => $testers]);
    }

    public function store(Request $request, Project $project): JsonResponse
    {
        abort_unless(! $request->user()->isTester() && $request->user()->can('update', $project), 403);
        abort_unless(in_array($project->status?->value, ['completed', 'ready_for_delivery'], true), 422, 'Complete this project before sending it to testing.');
        $data = $request->validate([
            'version' => ['required', 'string', 'max:80', Rule::unique('test_builds', 'version')->where('project_id', $project->id)],
            'environment' => ['required', Rule::in(['developer', 'staging', 'uat', 'live', 'production', 'production_like', 'other'])],
            'priority' => ['required', Rule::in(['low', 'medium', 'high', 'urgent'])],
            'due_date' => ['nullable', 'date', 'after_or_equal:today'], 'tester_id' => ['nullable', 'integer', 'exists:users,id'],
            'links' => ['required', 'array', 'min:1', 'max:20'], 'links.*' => ['required', 'array:name,type,url'],
            'links.*.name' => ['required', 'string', 'max:120'], 'links.*.type' => ['required', 'string', 'max:40'],
            'links.*.url' => ['required', 'url:http,https', 'max:2048'],
            'credentials' => ['nullable', 'array', 'max:50'],
            'credentials.*' => ['required', 'array:label,module,role,login_url,username,password,notes'],
            'credentials.*.label' => ['required', 'string', 'max:120'],
            'credentials.*.module' => ['nullable', 'string', 'max:120'], 'credentials.*.role' => ['nullable', 'string', 'max:120'],
            'credentials.*.login_url' => ['nullable', 'url:http,https', 'max:2048'], 'credentials.*.username' => ['nullable', 'string', 'max:255'],
            'credentials.*.password' => ['nullable', 'string', 'max:1000'], 'credentials.*.notes' => ['nullable', 'string', 'max:1000'],
            'modules' => ['required', 'array', 'min:1', 'max:100'], 'modules.*' => ['required', 'string', 'max:120', 'distinct'],
            'release_notes' => ['nullable', 'string', 'max:10000'], 'changes' => ['nullable', 'string', 'max:10000'],
            'instructions' => ['required', 'string', 'max:20000'], 'known_issues' => ['nullable', 'string', 'max:10000'],
            'readiness_checklist' => ['required', 'array', 'min:1'], 'readiness_checklist.*' => ['required', 'boolean'],
            'copy_from_build_id' => ['nullable', 'integer', 'exists:test_builds,id'],
        ]);

        $testerInvitation = isset($data['tester_id'])
            ? $this->assertAssignedTester((int) $data['tester_id'], (int) $request->user()->id)
            : null;
        $modules = array_values(array_map(fn (string $m): string => trim($m), $data['modules']));
        $normalizedModules = array_map(fn (string $m): string => Str::lower($m), $modules);
        if (count($normalizedModules) !== count(array_unique($normalizedModules))) {
            throw ValidationException::withMessages(['modules' => 'Module names must be unique (case-insensitive).']);
        }
        $data['modules'] = $modules;

        if (! empty($data['credentials'])) {
            foreach ($data['credentials'] as $idx => $cred) {
                $credModule = isset($cred['module']) ? trim((string) $cred['module']) : '';
                if ($credModule !== '' && ! in_array(Str::lower($credModule), $normalizedModules, true)) {
                    throw ValidationException::withMessages([
                        "credentials.{$idx}.module" => "Credential module \"{$credModule}\" does not match any declared build module.",
                    ]);
                }
            }
        }

        if (empty($data['readiness_checklist']['deployment']) || empty($data['readiness_checklist']['login'])
            || in_array(false, $data['readiness_checklist'], true) || in_array(0, $data['readiness_checklist'], true)) {
            throw ValidationException::withMessages(['readiness_checklist' => 'Complete every readiness check before sending to QA.']);
        }

        $build = DB::transaction(function () use ($data, $project, $request, $testerInvitation): TestBuild {
            $testerInvitation?->projects()->syncWithoutDetaching([$project->id]);
            $build = TestBuild::create([
                'project_id' => $project->id, 'created_by' => $request->user()->id, 'tester_id' => $data['tester_id'] ?? null,
                'version' => $data['version'], 'environment' => $data['environment'], 'priority' => $data['priority'],
                'due_date' => $data['due_date'] ?? null, 'links' => $data['links'], 'credentials' => $data['credentials'] ?? [],
                'release_notes' => $data['release_notes'] ?? null, 'changes' => $data['changes'] ?? null,
                'instructions' => $data['instructions'], 'known_issues' => $data['known_issues'] ?? null,
                'readiness_checklist' => $data['readiness_checklist'], 'status' => 'ready_for_qa', 'sent_at' => now(),
            ]);
            foreach ($data['modules'] as $module) {
                $build->modules()->create(['module' => $module]);
            }
            TestActivity::create(['test_build_id' => $build->id, 'user_id' => $request->user()->id, 'event' => 'build_sent', 'subject' => $build->version]);
            if ($build->tester_id) {
                TestActivity::create(['test_build_id' => $build->id, 'user_id' => $request->user()->id, 'event' => 'tester_assigned']);
            }
            if ($project->status?->value === 'ready_for_delivery') {
                $project->update(['status' => 'completed']);
            }

            return $build;
        });

        return response()->json(['data' => $this->serialize($build->load(['project:id,name', 'tester:id,name,email', 'modules', 'activities.user:id,name']))], 201);
    }

    public function update(Request $request, TestBuild $build): JsonResponse
    {
        $this->authorizeBuildManagement($request->user(), $build);
        $data = $request->validate([
            'version' => ['sometimes', 'required', 'string', 'max:80', Rule::unique('test_builds', 'version')->where('project_id', $build->project_id)->ignore($build->id)],
            'environment' => ['sometimes', 'required', Rule::in(['developer', 'staging', 'uat', 'live', 'production', 'production_like', 'other'])],
            'priority' => ['sometimes', 'required', Rule::in(['low', 'medium', 'high', 'urgent'])],
            'due_date' => ['sometimes', 'nullable', 'date'],
            'tester_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'links' => ['sometimes', 'required', 'array', 'min:1', 'max:20'],
            'links.*' => ['required', 'array:name,type,url'],
            'links.*.name' => ['required', 'string', 'max:120'],
            'links.*.type' => ['required', 'string', 'max:40'],
            'links.*.url' => ['required', 'url:http,https', 'max:2048'],
            'release_notes' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'changes' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'instructions' => ['sometimes', 'required', 'string', 'max:20000'],
            'known_issues' => ['sometimes', 'nullable', 'string', 'max:10000'],
        ]);

        $testerInvitation = null;
        if (array_key_exists('tester_id', $data) && $data['tester_id'] !== null) {
            $testerInvitation = $this->assertAssignedTester((int) $data['tester_id'], (int) $request->user()->id);
        }

        $userId = $request->user()->id;
        DB::transaction(function () use ($build, $data, $testerInvitation, $userId): void {
            $testerInvitation?->projects()->syncWithoutDetaching([$build->project_id]);
            $build->update($data);
            TestActivity::create([
                'test_build_id' => $build->id,
                'user_id' => $userId,
                'event' => 'build_updated',
                'subject' => $build->version,
            ]);
        });

        return response()->json(['data' => $this->serialize($build->fresh()->load(['project:id,name', 'tester:id,name,email', 'modules', 'activities.user:id,name']))]);
    }

    public function destroy(Request $request, TestBuild $build): Response
    {
        $this->authorizeBuildManagement($request->user(), $build);

        DB::transaction(function () use ($build): void {
            $project = Project::query()->whereKey($build->project_id)->lockForUpdate()->first();
            $wasLastPassedBuild = $build->status === 'qa_passed'
                && ! TestBuild::query()
                    ->where('project_id', $build->project_id)
                    ->where('status', 'qa_passed')
                    ->whereKeyNot($build->id)
                    ->exists();

            $build->delete();

            if ($wasLastPassedBuild && $project && $project->status?->value === 'ready_for_delivery') {
                $project->update(['status' => 'completed']);
            }
        });

        return response()->noContent();
    }

    public function show(Request $request, TestBuild $build): JsonResponse
    {
        $this->authorizeBuild($request->user(), $build);
        $data = $this->serialize($build->load(['project:id,name', 'tester:id,name,email', 'modules.updater:id,name', 'activities.user:id,name', 'bugs']));
        $data['build_history'] = TestBuild::query()->where('project_id', $build->project_id)->whereKeyNot($build->id)
            ->latest('id')->get(['id', 'version', 'environment', 'status', 'created_at'])
            ->map(fn (TestBuild $previous): array => ['id' => $previous->id, 'version' => $previous->version,
                'environment' => $previous->environment, 'status' => $previous->status, 'created_at' => $previous->created_at?->toIso8601String()]);

        return response()->json(['data' => $data]);
    }

    public function credentials(Request $request, TestBuild $build): JsonResponse
    {
        $this->authorizeBuild($request->user(), $build);

        return response()->json(['data' => $build->credentials ?? []])
            ->header('Cache-Control', 'private, no-store')
            ->header('Pragma', 'no-cache');
    }

    public function updateModule(Request $request, TestBuild $build, string $module, TestBuildStatusService $statusService): JsonResponse
    {
        $this->authorizeBuild($request->user(), $build);
        if ($build->status === 'qa_passed') {
            throw ValidationException::withMessages([
                'status' => 'This build has already passed QA and is locked.',
            ]);
        }
        $data = $request->validate(['status' => ['required', Rule::in(self::MODULE_STATES)], 'notes' => ['nullable', 'string', 'max:10000']]);
        $result = $build->modules()->where('module', $module)->firstOrFail();
        $previousStatus = $result->status;

        DB::transaction(function () use ($build, $result, $data, $previousStatus, $module, $request, $statusService): void {
            $result->update([
                'status' => $data['status'],
                'notes' => array_key_exists('notes', $data) ? $data['notes'] : $result->notes,
                'updated_by' => $request->user()->id,
                'tested_at' => $data['status'] === 'not_tested' ? null : now(),
            ]);
            $statusService->recalculate($build);
            TestActivity::create(['test_build_id' => $build->id, 'user_id' => $request->user()->id,
                'event' => 'module_'.$data['status'], 'subject' => $module,
                'details' => ['from' => $previousStatus, 'to' => $data['status']]]);
        });

        return response()->json(['data' => $this->serialize($build->fresh()->load(['project:id,name', 'tester:id,name,email', 'modules', 'activities.user:id,name']))]);
    }

    public function pass(Request $request, TestBuild $build): JsonResponse
    {
        $this->authorizeBuild($request->user(), $build);
        $data = $request->validate(['qa_notes' => ['nullable', 'string', 'max:10000']]);
        if ($build->modules()->where('status', '!=', 'passed')->exists() || $build->bugs()->whereNotIn('status', ['closed'])->exists()) {
            throw ValidationException::withMessages(['status' => 'All modules must pass and all build issues must be closed before QA can pass.']);
        }
        $build->update(['status' => 'qa_passed', 'qa_notes' => $data['qa_notes'] ?? null, 'passed_by' => $request->user()->id, 'passed_at' => now()]);
        if (! TestBuild::query()->where('project_id', $build->project_id)->where('id', '>', $build->id)->exists()) {
            $build->project()->update(['status' => 'ready_for_delivery']);
        }
        TestActivity::create(['test_build_id' => $build->id, 'user_id' => $request->user()->id, 'event' => 'qa_passed']);

        return response()->json(['data' => $this->serialize($build->fresh()->load(['project:id,name', 'tester:id,name,email', 'modules', 'passer:id,name', 'activities.user:id,name']))]);
    }

    private function authorizeBuild(User $user, TestBuild $build): void
    {
        if ($user->isTester()) {
            abort_unless((int) $build->tester_id === (int) $user->id
                && in_array((int) $build->project_id, $user->accessibleProjectIds() ?? [], true), 403);

            return;
        }
        abort_unless($user->can('view', $build->project), 403);
    }

    private function authorizeBuildManagement(User $user, TestBuild $build): void
    {
        abort_unless(! $user->isTester() && $user->can('update', $build->project), 403);
    }

    private function scopeProject(Builder $query, User $user): void
    {
        if ($user->isTester()) {
            $query->whereIn('id', $user->accessibleProjectIds() ?? []);
        } else {
            $query->where('user_id', $user->id);
        }
    }

    private function assertAssignedTester(int $testerId, int $ownerId): TesterInvitation
    {
        $invitation = TesterInvitation::query()
            ->where('owner_id', $ownerId)
            ->where('tester_user_id', $testerId)
            ->active()
            ->whereHas('tester', fn (Builder $query) => $query->where('role', 'tester')->where('is_active', true))
            ->first();

        if (! $invitation) {
            throw ValidationException::withMessages(['tester_id' => 'Select an active tester invited to your workspace.']);
        }

        return $invitation;
    }

    /** @return array<string, mixed> */
    private function serialize(TestBuild $build): array
    {
        $passed = $build->modules->where('status', 'passed')->count();
        $total = $build->modules->count();

        return [
            'id' => $build->id, 'project_id' => $build->project_id,
            'project' => $build->project ? ['id' => $build->project->id, 'name' => $build->project->name] : null,
            'version' => $build->version, 'environment' => $build->environment, 'status' => $build->status,
            'priority' => $build->priority, 'tester' => $build->tester ? ['id' => $build->tester->id, 'name' => $build->tester->name, 'email' => $build->tester->email] : null,
            'due_date' => $build->due_date?->format('Y-m-d'), 'sent_at' => $build->sent_at?->toIso8601String(),
            'passed' => $passed, 'total' => $total, 'progress' => $total ? (int) round($passed / $total * 100) : 0,
            'issue_count' => $build->open_issue_count ?? $build->bugs()->whereNotIn('status', ['closed'])->count(), 'links' => $build->links ?? [],
            'release_notes' => $build->release_notes, 'changes' => $build->changes, 'instructions' => $build->instructions,
            'known_issues' => $build->known_issues, 'readiness_checklist' => $build->readiness_checklist ?? [],
            'modules' => $build->modules->map(fn (TestModuleResult $module): array => [
                'id' => $module->id, 'module' => $module->module, 'status' => $module->status, 'notes' => $module->notes,
                'tested_at' => $module->tested_at?->toIso8601String(), 'updated_by' => $module->updater?->name,
            ])->values(),
            'qa_notes' => $build->qa_notes, 'passed_at' => $build->passed_at?->toIso8601String(),
            'passed_by' => $build->passer?->name, 'created_at' => $build->created_at?->toIso8601String(),
            'issues' => $build->relationLoaded('bugs') ? $build->bugs->map(fn ($bug): array => [
                'id' => $bug->id,
                'bug_id' => $bug->reference(),
                'number' => $bug->number,
                'title' => $bug->title,
                'module' => $bug->module,
                'details' => $bug->details,
                'status' => $bug->status?->value,
                'priority' => $bug->priority?->value,
                'created_at' => $bug->created_at?->toIso8601String(),
            ])->values() : [],
            'activity' => $build->relationLoaded('activities') ? $build->activities->map(fn ($activity): array => [
                'id' => $activity->id, 'event' => $activity->event, 'subject' => $activity->subject,
                'details' => $activity->details, 'user' => $activity->user?->name, 'created_at' => $activity->created_at?->toIso8601String(),
            ])->values() : [],
        ];
    }
}
