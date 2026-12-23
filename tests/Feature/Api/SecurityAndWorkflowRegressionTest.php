<?php

namespace Tests\Feature\Api;

use App\Enums\BugStatus;
use App\Enums\ProjectStatus;
use App\Enums\UserRole;
use App\Models\Bug;
use App\Models\Project;
use App\Models\TestBuild;
use App\Models\TestModuleResult;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SecurityAndWorkflowRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_tts_requires_authentication_and_allowlisted_voice(): void
    {
        $this->postJson('/api/ai/tts', ['text' => 'Hello'])->assertUnauthorized();

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/ai/tts', [
            'text' => 'Hello',
            'voice' => 'NotARealVoice',
        ])->assertUnprocessable()->assertJsonValidationErrors('voice');
    }

    public function test_ai_config_is_super_admin_only_and_never_mutates_env(): void
    {
        $tester = User::factory()->create(['role' => UserRole::Tester->value]);
        Sanctum::actingAs($tester);

        $this->postJson('/api/ai/config', [
            'api_key' => 'test-key-123456',
            'provider' => 'gemini',
        ])->assertForbidden();

        $admin = User::factory()->create(['role' => UserRole::SuperAdmin->value]);
        Sanctum::actingAs($admin);

        $this->postJson('/api/ai/config', [
            'api_key' => "bad-key\nAPP_KEY=evil",
            'provider' => 'gemini',
        ])->assertUnprocessable()->assertJsonValidationErrors('api_key');

        $this->postJson('/api/ai/config', [
            'api_key' => 'valid-format-key-123',
            'provider' => 'gemini',
        ])->assertUnprocessable();
    }

    public function test_live_token_never_returns_raw_master_api_key(): void
    {
        config(['services.gemini.api_key' => 'MASTER_SECRET_KEY_12345']);
        config(['services.gemini.live_model' => 'gemini-3.8-live']);
        Cache::flush();

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        Http::fake([
            'generativelanguage.googleapis.com/v1alpha/auth_tokens' => Http::sequence()
                ->push(['error' => 'denied'], 403)
                ->push(['name' => 'auth_tokens/ephemeral-xyz'], 200),
        ]);

        $failRes = $this->getJson('/api/ai/live-token')->assertStatus(503);
        $this->assertStringNotContainsString('MASTER_SECRET_KEY_12345', $failRes->getContent());

        Cache::flush();

        $okRes = $this->getJson('/api/ai/live-token')->assertOk();
        $okRes->assertJsonPath('token', 'auth_tokens/ephemeral-xyz');
        $okRes->assertJsonPath('mode', 'ephemeral');
    }

    public function test_juju_does_not_hijack_action_commands_or_persona_questions(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $workspace = $user->workspaces()->create([
            'name' => 'Core Engineering',
            'slug' => 'core-engineering',
            'company_type' => 'my_company',
        ]);

        $taskRes = $this->postJson('/api/juju/chat', [
            'message' => 'bro, create a task Review API security',
            'workspace_id' => $workspace->id,
        ])->assertOk();
        $taskRes->assertJsonPath('action_performed', 'create_task');
        $this->assertDatabaseHas('tasks', ['title' => 'Review API security']);

        $oauthRes = $this->postJson('/api/juju/chat', [
            'message' => 'How do I switch to Google OAuth?',
            'workspace_id' => $workspace->id,
        ])->assertOk();
        $this->assertNotSame('persona_switched', $oauthRes->json('action_performed'));
    }

    public function test_confirmed_action_returns_404_when_target_missing(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/juju/chat', [
            'message' => 'confirm',
            'confirmed_action' => ['action' => 'delete_task', 'task_id' => 999999],
        ])->assertNotFound();
    }

    public function test_bug_and_test_build_status_recalculates_holistically_and_locks_qa_passed(): void
    {
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner)->create(['status' => ProjectStatus::Completed]);
        Sanctum::actingAs($owner);

        $buildRes = $this->postJson("/api/projects/{$project->id}/test-builds", [
            'version' => 'v2.0',
            'environment' => 'staging',
            'priority' => 'high',
            'links' => [['name' => 'Web', 'type' => 'website', 'url' => 'https://staging.example.com']],
            'credentials' => [['label' => 'Admin', 'module' => 'Auth', 'role' => 'Admin', 'login_url' => null, 'username' => 'qa', 'password' => 'secret', 'notes' => null]],
            'modules' => ['Auth', 'Billing'],
            'instructions' => 'Test auth and billing.',
            'readiness_checklist' => ['deployment' => true, 'login' => true],
        ])->assertCreated();

        $buildId = $buildRes->json('data.id');

        // Reject case-insensitive duplicate module names
        $this->postJson("/api/projects/{$project->id}/test-builds", [
            'version' => 'v2.1',
            'environment' => 'staging',
            'priority' => 'high',
            'links' => [['name' => 'Web', 'type' => 'website', 'url' => 'https://staging.example.com']],
            'modules' => ['Auth', 'auth'],
            'instructions' => 'Test.',
            'readiness_checklist' => ['deployment' => true, 'login' => true],
        ])->assertUnprocessable()->assertJsonValidationErrors('modules');

        // Reject credential module that does not match declared modules
        $this->postJson("/api/projects/{$project->id}/test-builds", [
            'version' => 'v2.2',
            'environment' => 'staging',
            'priority' => 'high',
            'links' => [['name' => 'Web', 'type' => 'website', 'url' => 'https://staging.example.com']],
            'credentials' => [['label' => 'Admin', 'module' => 'UnknownModule', 'role' => null, 'login_url' => null, 'username' => null, 'password' => null, 'notes' => null]],
            'modules' => ['Auth'],
            'instructions' => 'Test.',
            'readiness_checklist' => ['deployment' => true, 'login' => true],
        ])->assertUnprocessable()->assertJsonValidationErrors('credentials.0.module');

        $bug1 = $this->postJson('/api/testing/bugs', [
            'project_id' => $project->id,
            'test_build_id' => $buildId,
            'title' => '100% crash on auth_login',
            'module' => 'Auth',
        ])->assertCreated()->json('data.id');

        $bug2 = $this->postJson('/api/testing/bugs', [
            'project_id' => $project->id,
            'test_build_id' => $buildId,
            'title' => 'Other billing bug',
            'module' => 'Billing',
        ])->assertCreated()->json('data.id');

        $this->assertSame('changes_required', TestBuild::findOrFail($buildId)->status);

        // Fixing only one bug MUST keep the build in changes_required while bug2 is open
        $this->patchJson("/api/testing/bugs/{$bug1}", ['status' => BugStatus::Fixed->value])->assertOk();
        $this->assertSame('changes_required', TestBuild::findOrFail($buildId)->status);

        // Fixing the second bug moves build to ready_for_retest
        $this->patchJson("/api/testing/bugs/{$bug2}", ['status' => BugStatus::Fixed->value])->assertOk();
        $this->assertSame('ready_for_retest', TestBuild::findOrFail($buildId)->status);

        // Wildcard escaping: searching "100%" matches literal "100% crash on auth_login" and not "Other billing bug"
        $this->getJson('/api/testing/bugs?search='.urlencode('100%'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $bug1);

        // Close bugs, pass modules, pass QA, then verify module edits are locked
        $this->patchJson("/api/testing/bugs/{$bug1}", ['status' => BugStatus::Closed->value])->assertOk();
        $this->patchJson("/api/testing/bugs/{$bug2}", ['status' => BugStatus::Closed->value])->assertOk();
        $this->patchJson("/api/test-builds/{$buildId}/modules/Auth", ['status' => 'passed'])->assertOk();
        $this->patchJson("/api/test-builds/{$buildId}/modules/Billing", ['status' => 'passed'])->assertOk();
        $this->postJson("/api/test-builds/{$buildId}/pass", ['qa_notes' => 'Looks good'])->assertOk();

        $this->patchJson("/api/test-builds/{$buildId}/modules/Auth", ['status' => 'failed'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $this->assertSame(ProjectStatus::ReadyForDelivery, $project->fresh()->status);
    }

    public function test_tts_chunks_long_text_across_requests(): void
    {
        config(['services.gemini.api_key' => 'FAKE_KEY']);
        config(['services.gemini.tts_model' => 'gemini-3.8-flash-tts']);
        Cache::flush();
        Cache::store('file')->flush();

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['inlineData' => ['data' => base64_encode('wav'), 'mimeType' => 'audio/wav']]]],
                ]],
            ], 200),
        ]);

        $longText = str_repeat('This is a clean spoken sentence for verification. ', 14);
        $res = $this->postJson('/api/ai/tts', ['text' => $longText, 'voice' => 'Aoede'])->assertOk();

        $this->assertIsArray($res->json('audio'));
        $this->assertGreaterThanOrEqual(2, count($res->json('audio')));
        Http::assertSentCount(count($res->json('audio')));
    }

    public function test_fix_prompt_endpoint_analyzes_bugs_and_modules_without_leaking_credentials(): void
    {
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner)->create([
            'name' => 'Portal App',
            'status' => ProjectStatus::Completed,
            'testing_credentials' => [['label' => 'Admin', 'username' => 'qa', 'password' => 'TOP_SECRET_PW']],
        ]);

        Sanctum::actingAs($owner);
        $buildId = $this->postJson("/api/projects/{$project->id}/test-builds", [
            'version' => 'v3.0',
            'environment' => 'staging',
            'priority' => 'high',
            'links' => [['name' => 'App', 'type' => 'website', 'url' => 'https://staging.example.com']],
            'credentials' => [['label' => 'Admin', 'module' => 'Payments', 'role' => 'Admin', 'login_url' => null, 'username' => 'qa', 'password' => 'BUILD_SECRET_PW', 'notes' => null]],
            'modules' => ['Payments', 'Reports'],
            'instructions' => 'Verify checkout and report export.',
            'readiness_checklist' => ['deployment' => true, 'login' => true],
        ])->assertCreated()->json('data.id');

        $this->patchJson("/api/test-builds/{$buildId}/modules/Payments", [
            'status' => 'failed',
            'notes' => 'Checkout button freezes on mobile viewport.',
        ])->assertOk();

        $this->postJson('/api/testing/bugs', [
            'project_id' => $project->id,
            'test_build_id' => $buildId,
            'title' => 'Total miscalculates discount percentage',
            'module' => 'Payments',
            'details' => 'Applying 10% coupon deducts flat 10 instead.',
            'priority' => 'critical',
        ])->assertCreated();

        $res = $this->postJson('/api/testing/fix-prompt', [
            'project_id' => $project->id,
            'test_build_id' => $buildId,
            'use_ai' => false,
            'extra_context' => 'Tester also noted slow loading on Safari.',
        ])->assertOk();

        $res->assertJsonPath('data.engine', 'structured_local');
        $res->assertJsonPath('data.summary.bug_count', 1);
        $res->assertJsonPath('data.summary.critical_count', 1);
        $res->assertJsonPath('data.summary.failed_modules', 1);
        $prompt = (string) $res->json('data.prompt');
        $this->assertStringContainsString('Total miscalculates discount percentage', $prompt);
        $this->assertStringContainsString('Checkout button freezes on mobile viewport.', $prompt);
        $this->assertStringContainsString('Safari', $prompt);
        $this->assertStringNotContainsString('TOP_SECRET_PW', $prompt);
        $this->assertStringNotContainsString('BUILD_SECRET_PW', $prompt);

        // Testers must be blocked from generating developer fix prompts.
        $tester = User::factory()->create(['role' => UserRole::Tester->value]);
        Sanctum::actingAs($tester);
        $this->postJson('/api/testing/fix-prompt', [])->assertForbidden();
    }

    public function test_fix_prompt_filters_bugs_by_selected_date_and_timezone(): void
    {
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner)->create([
            'name' => 'Timezone QA',
            'status' => ProjectStatus::Completed,
        ]);

        Sanctum::actingAs($owner);
        $buildId = $this->postJson("/api/projects/{$project->id}/test-builds", [
            'version' => 'v4.0',
            'environment' => 'staging',
            'priority' => 'high',
            'links' => [['name' => 'App', 'type' => 'website', 'url' => 'https://staging.example.com']],
            'modules' => ['Checkout', 'Auth'],
            'instructions' => 'Verify checkout and auth.',
            'readiness_checklist' => ['deployment' => true, 'login' => true],
        ])->assertCreated()->json('data.id');

        // Mark Checkout failed on 2026-12-20, Auth failed on 2026-12-23 IST.
        $this->patchJson("/api/test-builds/{$buildId}/modules/Checkout", [
            'status' => 'failed',
            'notes' => 'Old module failure from Dec 20.',
        ])->assertOk();
        TestModuleResult::query()
            ->where('test_build_id', $buildId)
            ->where('module', 'Checkout')
            ->update(['tested_at' => '2026-12-20 10:00:00']);

        $this->patchJson("/api/test-builds/{$buildId}/modules/Auth", [
            'status' => 'failed',
            'notes' => 'Auth failure tested on Dec 23 IST.',
        ])->assertOk();
        TestModuleResult::query()
            ->where('test_build_id', $buildId)
            ->where('module', 'Auth')
            ->update(['tested_at' => '2026-12-22 21:00:00']); // 2026-12-23 02:30 IST

        $oldBug = Bug::create([
            'workspace_id' => $project->workspace_id,
            'project_id' => $project->id,
            'test_build_id' => $buildId,
            'number' => 1,
            'title' => 'Old bug from Dec 21',
            'priority' => 'high',
            'status' => BugStatus::Open->value,
            'created_by' => $owner->id,
        ]);
        $oldBug->forceFill(['created_at' => '2026-12-21 12:00:00'])->saveQuietly();

        $istMidnightBug = Bug::create([
            'workspace_id' => $project->workspace_id,
            'project_id' => $project->id,
            'test_build_id' => $buildId,
            'number' => 2,
            'title' => 'Early morning IST bug on Dec 23',
            'priority' => 'critical',
            'status' => BugStatus::Open->value,
            'created_by' => $owner->id,
        ]);
        // 2026-12-22 20:30:00 UTC === 2026-12-23 02:00:00 Asia/Kolkata
        $istMidnightBug->forceFill(['created_at' => '2026-12-22 20:30:00'])->saveQuietly();

        // Validation guards
        $this->postJson('/api/testing/fix-prompt', [
            'bug_date' => '23-12-2026',
            'timezone' => 'Asia/Kolkata',
            'use_ai' => false,
        ])->assertUnprocessable()->assertJsonValidationErrors('bug_date');

        $this->postJson('/api/testing/fix-prompt', [
            'bug_date' => '2026-12-23',
            'timezone' => 'Not/A_Zone',
            'use_ai' => false,
        ])->assertUnprocessable()->assertJsonValidationErrors('timezone');

        // Legacy browser IANA alias (e.g. Chrome/Node on Windows reporting Asia/Calcutta) must be accepted.
        $legacyTzRes = $this->postJson('/api/testing/fix-prompt', [
            'project_id' => $project->id,
            'bug_date' => '2026-12-23',
            'timezone' => 'Asia/Calcutta',
            'use_ai' => false,
        ])->assertOk();
        $legacyTzRes->assertJsonPath('data.summary.bug_count', 1);

        // Default date filter: ONLY bugs added on 2026-12-23 IST, no build modules.
        $res = $this->postJson('/api/testing/fix-prompt', [
            'project_id' => $project->id,
            'bug_date' => '2026-12-23',
            'timezone' => 'Asia/Kolkata',
            'use_ai' => false,
        ])->assertOk();

        $res->assertJsonPath('data.bug_date', '2026-12-23');
        $res->assertJsonPath('data.timezone', 'Asia/Kolkata');
        $res->assertJsonPath('data.summary.bug_count', 1);
        $res->assertJsonPath('data.summary.failed_modules', 0);
        $prompt = (string) $res->json('data.prompt');
        $this->assertStringContainsString('Early morning IST bug on Dec 23', $prompt);
        $this->assertStringNotContainsString('Old bug from Dec 21', $prompt);
        $this->assertStringNotContainsString('Old module failure from Dec 20.', $prompt);
        $this->assertStringNotContainsString('Auth failure tested on Dec 23 IST.', $prompt);

        // Opt-in include_date_modules: includes ONLY Auth tested on Dec 23 IST, NOT Checkout from Dec 20.
        $withModules = $this->postJson('/api/testing/fix-prompt', [
            'project_id' => $project->id,
            'bug_date' => '2026-12-23',
            'timezone' => 'Asia/Kolkata',
            'include_date_modules' => true,
            'use_ai' => false,
        ])->assertOk();

        $withModules->assertJsonPath('data.summary.bug_count', 1);
        $withModules->assertJsonPath('data.summary.failed_modules', 1);
        $modPrompt = (string) $withModules->json('data.prompt');
        $this->assertStringContainsString('Auth failure tested on Dec 23 IST.', $modPrompt);
        $this->assertStringNotContainsString('Old module failure from Dec 20.', $modPrompt);

        // Empty date gives a clean no-bugs message.
        $empty = $this->postJson('/api/testing/fix-prompt', [
            'project_id' => $project->id,
            'bug_date' => '2026-12-25',
            'timezone' => 'Asia/Kolkata',
            'use_ai' => false,
        ])->assertOk();

        $empty->assertJsonPath('data.summary.bug_count', 0);
        $this->assertStringContainsString('No matching bugs were added on 2026-12-25', (string) $empty->json('data.prompt'));
    }
}
