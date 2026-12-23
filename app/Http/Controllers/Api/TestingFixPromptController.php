<?php

namespace App\Http\Controllers\Api;

use App\Enums\BugPriority;
use App\Enums\BugStatus;
use App\Http\Controllers\Controller;
use App\Models\Bug;
use App\Models\Project;
use App\Models\TestBuild;
use App\Services\GeminiService;
use App\Services\GroqService;
use App\Services\OllamaService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

class TestingFixPromptController extends Controller
{
    public function generate(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless(! $user->isTester(), 403, 'Fix prompt generation is available to workspace owners and developers only.');

        $data = $request->validate([
            'project_id' => ['nullable', 'integer', 'exists:projects,id'],
            'test_build_id' => ['nullable', 'integer', 'exists:test_builds,id'],
            'bug_date' => ['nullable', 'date_format:Y-m-d'],
            'timezone' => ['nullable', 'string', 'timezone:all_with_bc'],
            'include_closed' => ['nullable', 'boolean'],
            'include_passed_modules' => ['nullable', 'boolean'],
            'include_date_modules' => ['nullable', 'boolean'],
            'extra_context' => ['nullable', 'string', 'max:8000'],
            'use_ai' => ['nullable', 'boolean'],
            'tone' => ['nullable', 'string', Rule::in(['principal', 'concise', 'step_by_step'])],
        ]);

        $project = null;
        if (! empty($data['project_id'])) {
            $project = Project::query()->whereKey((int) $data['project_id'])->firstOrFail();
            abort_unless((int) $project->user_id === (int) $user->id, 403, 'You are not authorized to access this project.');
        }

        $build = null;
        if (! empty($data['test_build_id'])) {
            $build = TestBuild::query()
                ->with(['project:id,name,user_id,workspace_id', 'modules'])
                ->findOrFail((int) $data['test_build_id']);
            abort_unless($build->project && (int) $build->project->user_id === (int) $user->id, 403, 'You are not authorized to access this test build.');
            if ($project && (int) $build->project_id !== (int) $project->id) {
                abort(422, 'The selected test build does not belong to the chosen project.');
            }
            $project ??= $build->project;
        }

        $bugDate = ! empty($data['bug_date']) ? (string) $data['bug_date'] : null;
        $timezone = ! empty($data['timezone']) ? (string) $data['timezone'] : (string) config('app.timezone', 'UTC');
        $dbTimezone = (string) config('app.timezone', 'UTC');
        $dateStart = null;
        $dateEndExclusive = null;

        if ($bugDate !== null) {
            $localStart = Carbon::createFromFormat('!Y-m-d', $bugDate, $timezone)->startOfDay();
            $dateStart = $localStart->copy()->setTimezone($dbTimezone)->toDateTimeString();
            $dateEndExclusive = $localStart->copy()->addDay()->startOfDay()->setTimezone($dbTimezone)->toDateTimeString();
        }

        $includeClosed = (bool) ($data['include_closed'] ?? false);
        $includePassedModules = (bool) ($data['include_passed_modules'] ?? false);
        $includeDateModules = (bool) ($data['include_date_modules'] ?? false);
        $extraContext = trim((string) ($data['extra_context'] ?? ''));
        $useAi = array_key_exists('use_ai', $data) ? (bool) $data['use_ai'] : true;
        $tone = $data['tone'] ?? 'principal';

        $workspaceId = $this->resolveWorkspaceFilter($request);

        $bugs = Bug::query()
            ->visibleTo($user)
            ->with(['project:id,name', 'tester:id,name'])
            ->when($project, fn (Builder $q) => $q->where('project_id', $project->id))
            ->when($build, fn (Builder $q) => $q->where('test_build_id', $build->id))
            ->when(! $project && ! $build && $workspaceId !== null, fn (Builder $q) => $q->where('workspace_id', $workspaceId))
            ->when(
                $dateStart !== null && $dateEndExclusive !== null,
                fn (Builder $q) => $q->where('created_at', '>=', $dateStart)->where('created_at', '<', $dateEndExclusive)
            )
            ->when(! $includeClosed, fn (Builder $q) => $q->where('status', '!=', BugStatus::Closed->value))
            ->orderByRaw("case priority when 'critical' then 4 when 'high' then 3 when 'medium' then 2 else 1 end desc")
            ->orderByDesc('id')
            ->limit(80)
            ->get();

        // When a specific testing date is chosen, default to bugs added on that date only.
        $shouldIncludeModules = $bugDate === null || $includeDateModules;
        $builds = collect();
        $flaggedModules = collect();

        if ($shouldIncludeModules) {
            $builds = $build
                ? collect([$build])
                : TestBuild::query()
                    ->with(['project:id,name', 'modules'])
                    ->whereHas('project', function (Builder $q) use ($user, $project, $workspaceId): void {
                        $q->where('user_id', $user->id)
                            ->when($project, fn (Builder $pq) => $pq->whereKey($project->id))
                            ->when(! $project && $workspaceId !== null, fn (Builder $pq) => $pq->where('workspace_id', $workspaceId));
                    })
                    ->whereIn('status', ['changes_required', 'ready_for_retest', 'retesting', 'testing', 'ready_for_qa'])
                    ->latest('id')
                    ->limit(15)
                    ->get();

            foreach ($builds as $candidateBuild) {
                foreach ($candidateBuild->modules as $mod) {
                    if ($dateStart !== null && $dateEndExclusive !== null) {
                        if (! $mod->tested_at) {
                            continue;
                        }
                        $testedAtDb = $mod->tested_at->copy()->setTimezone($dbTimezone)->toDateTimeString();
                        if ($testedAtDb < $dateStart || $testedAtDb >= $dateEndExclusive) {
                            continue;
                        }
                    }

                    $isFlagged = in_array($mod->status, ['failed', 'blocked'], true);
                    if ($isFlagged || ($includePassedModules && $mod->status === 'passed')) {
                        $flaggedModules->push([
                            'build_id' => $candidateBuild->id,
                            'version' => $candidateBuild->version,
                            'environment' => $candidateBuild->environment,
                            'project' => $candidateBuild->project?->name,
                            'module' => $mod->module,
                            'status' => $mod->status,
                            'notes' => $mod->notes,
                            'tested_at' => $mod->tested_at?->toIso8601String(),
                        ]);
                    }
                }
            }
        }

        $summary = [
            'bug_count' => $bugs->count(),
            'critical_count' => $bugs->where('priority', BugPriority::Critical)->count(),
            'high_count' => $bugs->where('priority', BugPriority::High)->count(),
            'failed_modules' => $flaggedModules->where('status', 'failed')->count(),
            'blocked_modules' => $flaggedModules->where('status', 'blocked')->count(),
            'builds_analyzed' => $builds->count(),
        ];

        $structuredIssues = $bugs->map(fn (Bug $bug): array => [
            'id' => $bug->id,
            'bug_id' => $bug->reference(),
            'project' => $bug->project?->name,
            'module' => $bug->module,
            'title' => $bug->title,
            'priority' => $bug->priority?->value,
            'status' => $bug->status?->value,
            'details' => $bug->details,
            'testing_notes' => $bug->testing_notes,
            'has_screenshot' => (bool) $bug->screenshot_path,
            'reporter' => $bug->displayTesterName(),
            'created_at' => $bug->created_at?->toIso8601String(),
            'type' => 'bug',
        ])->values()->concat(
            $flaggedModules->map(fn (array $mod): array => [
                'id' => "mod-{$mod['build_id']}-{$mod['module']}",
                'bug_id' => "{$mod['version']}",
                'project' => $mod['project'],
                'module' => $mod['module'],
                'title' => "Module {$mod['status']}: {$mod['module']}",
                'priority' => $mod['status'] === 'failed' ? 'high' : 'medium',
                'status' => $mod['status'],
                'details' => $mod['notes'],
                'testing_notes' => null,
                'has_screenshot' => false,
                'reporter' => null,
                'created_at' => $mod['tested_at'] ?? null,
                'type' => 'module',
            ])
        )->values();

        $baselinePrompt = $this->buildStructuredPrompt(
            $project,
            $build,
            $bugs,
            $flaggedModules,
            $extraContext,
            $tone,
            $summary,
            $bugDate,
            $timezone,
            $includeDateModules
        );

        $engine = 'structured_local';
        $aiEnhanced = false;
        $finalPrompt = $baselinePrompt;

        if ($useAi && ($bugs->isNotEmpty() || $flaggedModules->isNotEmpty() || $extraContext !== '')) {
            $aiResult = $this->enhanceWithAi($baselinePrompt, $tone);
            if ($aiResult !== null) {
                $finalPrompt = $aiResult['prompt'];
                $engine = $aiResult['engine'];
                $aiEnhanced = true;
            }
        }

        return response()->json([
            'data' => [
                'prompt' => $finalPrompt,
                'engine' => $engine,
                'ai_enhanced' => $aiEnhanced,
                'tone' => $tone,
                'bug_date' => $bugDate,
                'timezone' => $timezone,
                'include_date_modules' => $includeDateModules,
                'project' => $project ? ['id' => $project->id, 'name' => $project->name] : null,
                'build' => $build ? [
                    'id' => $build->id,
                    'version' => $build->version,
                    'environment' => $build->environment,
                    'status' => $build->status,
                ] : null,
                'summary' => $summary,
                'issues' => $structuredIssues,
                'generated_at' => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * Never leaks credentials or secrets; builds an executive-grade engineering prompt deterministically.
     *
     * @param  Collection<int, Bug>  $bugs
     * @param  Collection<int, array<string, mixed>>  $flaggedModules
     * @param  array<string, int>  $summary
     */
    private function buildStructuredPrompt(
        ?Project $project,
        ?TestBuild $build,
        Collection $bugs,
        Collection $flaggedModules,
        string $extraContext,
        string $tone,
        array $summary,
        ?string $bugDate = null,
        string $timezone = 'UTC',
        bool $includeDateModules = false
    ): string {
        $scopeParts = [];
        if ($project) {
            $scopeParts[] = "Project: {$project->name}";
        } else {
            $scopeParts[] = 'Scope: All Authorized Projects in Active Workspace';
        }
        if ($build) {
            $scopeParts[] = "Build: {$build->version} ({$build->environment}, status: {$build->status})";
        }
        if ($bugDate !== null) {
            $dateMode = $includeDateModules ? 'bugs added & modules tested on this date' : 'bugs added on this date only';
            $scopeParts[] = "Date: {$bugDate} ({$dateMode}, {$timezone})";
        }
        $scopeLine = implode(' | ', $scopeParts);

        $styleDirective = match ($tone) {
            'concise' => 'Keep the remediation plan concise and action-first. Prioritize minimal, surgical diffs that directly resolve each defect.',
            'step_by_step' => 'Execute one defect at a time in strict priority order, running focused verification tests after each fix before moving to the next.',
            default => 'Operate as a Principal Full-Stack Systems Engineer and QA Remediation Lead. Trace every reported defect to its true root cause across frontend, backend, database, and design tokens, then deliver clean, production-grade fixes with regression tests.',
        };

        $lines = [
            '# QA Remediation & Engineering Fix Prompt',
            '',
            "> **{$scopeLine}**",
            "> **Summary:** {$summary['bug_count']} bug(s) ({$summary['critical_count']} critical, {$summary['high_count']} high), {$summary['failed_modules']} failed module(s), {$summary['blocked_modules']} blocked module(s).",
            '',
            '## Mandate',
            '',
            $styleDirective,
            '',
            'Rules:',
            '- Fix root causes rather than hiding symptoms with silent fallbacks or swallowed errors.',
            '- Address bugs, functional logic flaws, UI/UX & responsive design defects, accessibility/contrast issues, and conversational AI quality gaps together.',
            '- Preserve existing user data, authorization boundaries, and working API contracts.',
            '- Add or update automated regression tests for every resolved defect.',
            '- Do **not** include secrets or hardcoded credentials in code, logs, or responses.',
            '',
        ];

        if ($build) {
            $contextMeta = [];
            if ($build->changes) {
                $contextMeta[] = '- **Recent Changes:** '.$this->compactText($build->changes, 600);
            }
            if ($build->instructions) {
                $contextMeta[] = '- **QA Instructions:** '.$this->compactText($build->instructions, 600);
            }
            if ($build->known_issues) {
                $contextMeta[] = '- **Known Limitations:** '.$this->compactText($build->known_issues, 600);
            }
            if ($contextMeta !== []) {
                $lines[] = '## Build Context';
                $lines[] = '';
                array_push($lines, ...$contextMeta);
                $lines[] = '';
            }
        }

        if ($bugs->isNotEmpty()) {
            $lines[] = '## Reported Defects (Ordered by Severity)';
            $lines[] = '';

            foreach ($bugs as $idx => $bug) {
                $num = $idx + 1;
                $priority = strtoupper($bug->priority?->value ?? 'medium');
                $status = strtoupper(str_replace('_', ' ', $bug->status?->value ?? 'open'));
                $modLabel = $bug->module ? " · Module: `{$bug->module}`" : '';
                $projLabel = $bug->project?->name ? " · Project: {$bug->project->name}" : '';
                $addedLabel = $bug->created_at
                    ? ' · Added: '.$bug->created_at->copy()->setTimezone($timezone)->format('Y-m-d H:i')
                    : '';
                $shotLabel = $bug->screenshot_path ? ' · Screenshot attached in WorkOS' : '';

                $lines[] = "### {$num}. {$bug->reference()} — {$bug->title}";
                $lines[] = "- **Priority:** {$priority} · **Status:** {$status}{$projLabel}{$modLabel}{$addedLabel}{$shotLabel}";
                if ($bug->details) {
                    $lines[] = '- **Reported Details / Steps:** '.$this->compactText($bug->details, 900);
                }
                if ($bug->testing_notes) {
                    $lines[] = '- **Tester Notes:** '.$this->compactText($bug->testing_notes, 600);
                }
                $lines[] = '- **Required Action:** Reproduce, isolate the root cause (UI state, validation, backend logic, or persistence), implement a clean fix, and add a regression check.';
                $lines[] = '';
            }
        }

        if ($flaggedModules->isNotEmpty()) {
            $lines[] = '## Flagged Test Build Modules';
            $lines[] = '';
            foreach ($flaggedModules as $mod) {
                $status = strtoupper($mod['status']);
                $lines[] = "- **[{$status}] {$mod['module']}** ({$mod['project']} · {$mod['version']} / {$mod['environment']})";
                if (! empty($mod['notes'])) {
                    $lines[] = '  - Tester Notes: '.$this->compactText((string) $mod['notes'], 600);
                }
            }
            $lines[] = '';
        }

        if ($extraContext !== '') {
            $lines[] = '## Additional Tester Notes / Raw Report Input';
            $lines[] = '';
            $lines[] = $this->compactText($extraContext, 4000);
            $lines[] = '';
        }

        if ($bugs->isEmpty() && $flaggedModules->isEmpty() && $extraContext === '') {
            $lines[] = '## Current QA Findings';
            $lines[] = '';
            $lines[] = $bugDate !== null
                ? "No matching bugs were added on {$bugDate} ({$timezone}) for the selected filter."
                : 'No open bugs or failed/blocked test modules were found for the selected filter. Perform a proactive quality pass covering authorization boundaries, validation edge cases, error handling, responsive layout/contrast (Light & Dark mode), and end-to-end test coverage.';
            $lines[] = '';
        }

        $lines = array_merge($lines, [
            '## Cross-Cutting Quality Expectations',
            '',
            '- **Logic & Data Integrity:** Verify state transitions, strict input validation, workspace/project authorization scoping, and transactional updates where multi-record changes occur.',
            '- **UI/UX & Responsive Design:** Ensure zero overflow on mobile (`375px`) and desktop (`1280px+`), clear loading/empty/error states, WCAG AA text contrast in both Light and Dark themes, and keyboard-accessible modals.',
            '- **AI / Voice Response Quality (if touched):** Keep responses crisp, calm, respectful, and natural in English, Malayalam, or Manglish — zero robotic filler, zero forced slang, and clean markdown-free prose in spoken outputs.',
            '',
            '## Verification & Deliverables',
            '',
            '1. Run the relevant backend test suite and linter (`composer test`, `./vendor/bin/pint --test`).',
            '2. Run the frontend production build (`npm run build`) and verify zero console/runtime errors.',
            '3. Re-verify every defect above and present a concise summary mapping each Issue ID to `File:Line`, Root Cause, Fix, and Verification Proof.',
        ]);

        return implode("\n", $lines);
    }

    /**
     * Optional AI synthesis pass turning the structured QA ledger into a sharper engineering prompt.
     *
     * @return array{prompt: string, engine: string}|null
     */
    private function enhanceWithAi(string $baselinePrompt, string $tone): ?array
    {
        $instruction = "Rewrite and elevate the following QA remediation dossier into an advanced, crystal-clear, copy-paste-ready English engineering fix prompt for a senior AI coding agent.\n"
            ."Requirements:\n"
            ."- Preserve EVERY single Bug ID, project name, module name, priority, status, reproduction detail, and tester note verbatim — never drop or invent any fact.\n"
            ."- Synthesize related issues into prioritized execution phases (P0 Blockers -> P1 Logic/Backend -> P2 UI/UX/Design -> Verification).\n"
            ."- Write authoritative, concise, technically precise English (tone: {$tone}).\n"
            .'- Return clean Markdown ONLY — no introductory chatter, no closing remarks, just the ready-to-use prompt itself.';

        $gemini = app(GeminiService::class);
        if ($gemini->isConfigured()) {
            $out = $gemini->ask($baselinePrompt, $instruction, true);
            if ($this->isValidPromptOutput($out)) {
                return ['prompt' => trim((string) $out), 'engine' => 'gemini'];
            }
        }

        $groq = app(GroqService::class);
        if ($groq->isConfigured()) {
            $out = $groq->ask($baselinePrompt, $instruction, true);
            if ($this->isValidPromptOutput($out)) {
                return ['prompt' => trim((string) $out), 'engine' => 'groq'];
            }
        }

        $ollama = app(OllamaService::class);
        if ($ollama->isConfigured()) {
            $out = $ollama->ask($baselinePrompt, $instruction, true);
            if ($this->isValidPromptOutput($out)) {
                return ['prompt' => trim((string) $out), 'engine' => 'ollama'];
            }
        }

        return null;
    }

    private function isValidPromptOutput(?string $text): bool
    {
        return is_string($text) && mb_strlen(trim($text)) >= 120;
    }

    private function compactText(string $text, int $limit): string
    {
        $normalized = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($normalized) > $limit ? mb_substr($normalized, 0, $limit).'…' : $normalized;
    }

    private function resolveWorkspaceFilter(Request $request): ?int
    {
        $raw = $request->header('X-Workspace-Id');
        if (! $raw || $raw === 'all' || ! ctype_digit((string) $raw)) {
            return null;
        }

        return (int) $raw;
    }
}
