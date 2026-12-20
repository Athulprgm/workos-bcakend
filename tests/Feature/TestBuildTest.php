<?php

namespace Tests\Feature;

use App\Enums\ProjectStatus;
use App\Models\Project;
use App\Models\TestBuild;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TestBuildTest extends TestCase
{
    use RefreshDatabase;

    private function payload(): array
    {
        return [
            'version' => 'v1.0', 'environment' => 'staging', 'priority' => 'high',
            'links' => [['name' => 'Website', 'type' => 'website', 'url' => 'https://staging.example.com']],
            'credentials' => [['label' => 'Admin', 'module' => 'Login', 'role' => 'Admin', 'login_url' => 'https://staging.example.com/login', 'username' => 'qa@example.com', 'password' => 'super-secret', 'notes' => null]],
            'modules' => ['Login', 'Dashboard'], 'instructions' => 'Verify login and dashboard.',
            'readiness_checklist' => ['deployment' => true, 'login' => true],
        ];
    }

    public function test_owner_can_create_build_and_credentials_are_separate_from_normal_responses(): void
    {
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner)->create(['status' => ProjectStatus::Completed]);
        Sanctum::actingAs($owner);

        $response = $this->postJson("/api/projects/{$project->id}/test-builds", $this->payload())->assertCreated()
            ->assertJsonPath('data.status', 'ready_for_qa')->assertJsonPath('data.total', 2)
            ->assertJsonMissing(['password' => 'super-secret']);
        $build = TestBuild::findOrFail($response->json('data.id'));
        $this->assertSame('super-secret', $build->credentials[0]['password']);
        $this->assertStringNotContainsString('super-secret', $build->getRawOriginal('credentials'));
        $this->getJson('/api/projects/'.$project->id)->assertOk()->assertJsonMissing(['password' => 'super-secret']);
        $this->getJson('/api/testing/builds')->assertOk()->assertJsonMissing(['password' => 'super-secret']);
        $this->getJson('/api/test-builds/'.$build->id)->assertOk()->assertJsonPath('data.activity.0.event', 'build_sent')->assertJsonMissing(['password' => 'super-secret']);
        $this->getJson('/api/test-builds/'.$build->id.'/credentials')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('data.0.password', 'super-secret');
    }

    public function test_project_status_and_readiness_are_validated_before_sending(): void
    {
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner)->create(['status' => ProjectStatus::InProgress]);
        Sanctum::actingAs($owner);
        $this->postJson("/api/projects/{$project->id}/test-builds", $this->payload())->assertUnprocessable();
        $project->update(['status' => ProjectStatus::Completed]);
        $payload = $this->payload();
        $payload['readiness_checklist']['login'] = false;
        $this->postJson("/api/projects/{$project->id}/test-builds", $payload)->assertUnprocessable()->assertJsonValidationErrors('readiness_checklist');
    }

    public function test_module_results_are_fresh_and_qa_pass_requires_every_module(): void
    {
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner)->create(['status' => ProjectStatus::Completed]);
        Sanctum::actingAs($owner);
        $buildId = $this->postJson("/api/projects/{$project->id}/test-builds", $this->payload())->assertCreated()->json('data.id');
        $this->postJson("/api/test-builds/{$buildId}/pass", [])->assertUnprocessable();
        $this->patchJson("/api/test-builds/{$buildId}/modules/Login", ['status' => 'testing', 'notes' => 'Checking login'])->assertOk()
            ->assertJsonPath('data.modules.0.module', 'Login')
            ->assertJsonPath('data.modules.0.notes', 'Checking login');
        $this->patchJson("/api/test-builds/{$buildId}/modules/Login", ['status' => 'passed', 'notes' => ''])->assertOk()
            ->assertJsonPath('data.modules.0.module', 'Login')
            ->assertJsonPath('data.modules.0.notes', null);
        $this->patchJson("/api/test-builds/{$buildId}/modules/Dashboard", ['status' => 'passed'])->assertOk();
        $this->postJson("/api/test-builds/{$buildId}/pass", ['qa_notes' => 'Verified'])->assertOk()->assertJsonPath('data.status', 'qa_passed');
        $this->assertSame(ProjectStatus::ReadyForDelivery, $project->fresh()->status);

        $payload = $this->payload();
        $payload['version'] = 'v1.1';
        $newBuild = $this->postJson("/api/projects/{$project->id}/test-builds", $payload)->assertCreated();
        $this->assertSame('not_tested', $newBuild->json('data.modules.0.status'));
    }

    public function test_non_owner_cannot_read_build_or_credentials(): void
    {
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner)->create(['status' => ProjectStatus::Completed]);
        Sanctum::actingAs($owner);
        $buildId = $this->postJson("/api/projects/{$project->id}/test-builds", $this->payload())->assertCreated()->json('data.id');
        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/test-builds/{$buildId}")->assertForbidden();
        $this->getJson("/api/test-builds/{$buildId}/credentials")->assertForbidden();
    }
}
