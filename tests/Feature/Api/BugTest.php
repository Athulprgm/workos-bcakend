<?php

namespace Tests\Feature\Api;

use App\Models\Bug;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BugTest extends TestCase
{
    use RefreshDatabase;

    private function projectFor(User $user, string $name = 'Alpha'): Project
    {
        $workspace = $user->workspaces()->firstOrCreate(
            ['slug' => 'test-workspace'],
            ['name' => 'Test Workspace'],
        );

        return $user->projects()->create([
            'workspace_id' => $workspace->id,
            'name' => $name,
            'slug' => strtolower($name).'-'.uniqid(),
        ]);
    }

    public function test_user_can_create_list_search_and_filter_bugs(): void
    {
        $user = User::factory()->create();
        $project = $this->projectFor($user);
        Sanctum::actingAs($user);

        $first = $this->postJson('/api/testing/bugs', [
            'project_id' => $project->id,
            'title' => 'Checkout crashes on mobile',
            'details' => 'Crash after tapping pay.',
            'priority' => 'critical',
            'status' => 'open',
            'testing_notes' => 'Reproduced on iOS.',
        ])->assertCreated()
            ->assertJsonPath('data.bug_id', 'BUG-0001')
            ->assertJsonPath('data.priority', 'critical')
            ->json('data');

        $this->postJson('/api/testing/bugs', [
            'project_id' => $project->id,
            'title' => 'Typo in footer',
            'priority' => 'low',
            'status' => 'fixed',
        ])->assertCreated()
            ->assertJsonPath('data.bug_id', 'BUG-0002');

        $this->assertSame($project->id, $first['project_id']);

        $this->getJson('/api/testing/bugs?search=checkout')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Checkout crashes on mobile');

        $this->getJson('/api/testing/bugs?search=BUG-0001')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.bug_id', 'BUG-0001');

        $this->getJson('/api/testing/bugs?search=%232')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.bug_id', 'BUG-0002');

        $this->getJson('/api/testing/bugs?status=fixed&priority=low')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Typo in footer');

        $this->getJson('/api/testing/bugs?sort=priority&direction=desc')
            ->assertOk()
            ->assertJsonPath('data.0.priority', 'critical');

        $this->getJson('/api/testing/bugs?per_page=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.per_page', 1);
    }

    public function test_bug_statistics_are_computed_from_visible_records(): void
    {
        $user = User::factory()->create();
        $project = $this->projectFor($user);
        Sanctum::actingAs($user);

        Bug::create([
            'project_id' => $project->id,
            'number' => 1,
            'title' => 'One',
            'priority' => 'critical',
            'status' => 'open',
            'created_by' => $user->id,
        ]);
        Bug::create([
            'project_id' => $project->id,
            'number' => 2,
            'title' => 'Two',
            'priority' => 'medium',
            'status' => 'fixed',
            'validated' => true,
            'created_by' => $user->id,
        ]);

        $this->getJson('/api/testing/bugs/stats')
            ->assertOk()
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.by_status.open', 1)
            ->assertJsonPath('data.by_status.fixed', 1)
            ->assertJsonPath('data.by_priority.critical', 1)
            ->assertJsonPath('data.validated', 1)
            ->assertJsonPath('data.unvalidated', 1);
    }

    public function test_bug_update_validation_and_delete(): void
    {
        $user = User::factory()->create();
        $project = $this->projectFor($user);
        Sanctum::actingAs($user);

        $bugId = $this->postJson('/api/testing/bugs', [
            'project_id' => $project->id,
            'title' => 'Original',
        ])->json('data.id');

        $this->patchJson('/api/testing/bugs/'.$bugId, [
            'status' => 'retesting',
            'validated' => true,
            'testing_notes' => 'Retest scheduled.',
        ])->assertOk()
            ->assertJsonPath('data.status', 'retesting')
            ->assertJsonPath('data.validated', true);

        $this->patchJson('/api/testing/bugs/'.$bugId, ['priority' => 'not-a-priority'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('priority');

        $this->deleteJson('/api/testing/bugs/'.$bugId)->assertNoContent();
        $this->assertDatabaseMissing('bugs', ['id' => $bugId]);
    }

    public function test_users_cannot_read_or_modify_other_users_bugs(): void
    {
        $owner = User::factory()->create();
        $outsider = User::factory()->create();
        $project = $this->projectFor($owner);
        $bug = Bug::create([
            'project_id' => $project->id,
            'number' => 1,
            'title' => 'Private',
            'created_by' => $owner->id,
        ]);

        Sanctum::actingAs($outsider);

        $this->getJson('/api/testing/bugs')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/testing/bugs/'.$bug->id)->assertForbidden();
        $this->patchJson('/api/testing/bugs/'.$bug->id, ['title' => 'Hijack'])->assertForbidden();
        $this->postJson('/api/testing/bugs', [
            'project_id' => $project->id,
            'title' => 'Not mine',
        ])->assertForbidden();
    }

    public function test_bug_supports_optional_module_screenshot_and_new_statuses(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        $project = $this->projectFor($user);
        Sanctum::actingAs($user);

        // Both module and screenshot are optional.
        $optionalBug = $this->postJson('/api/testing/bugs', [
            'project_id' => $project->id,
            'title' => 'Minimal bug report',
            'status' => 'not_fixed',
        ])->assertCreated()
            ->assertJsonPath('data.module', null)
            ->assertJsonPath('data.screenshot_url', null)
            ->assertJsonPath('data.has_screenshot', false)
            ->assertJsonPath('data.status', 'not_fixed')
            ->json('data');

        // Creating with module and screenshot via multipart upload.
        $firstShot = UploadedFile::fake()->image('checkout-crash.png', 640, 480);

        $created = $this->post('/api/testing/bugs', [
            'project_id' => $project->id,
            'title' => 'Payment button unresponsive',
            'module' => 'Checkout',
            'status' => 'reopen',
            'priority' => 'high',
            'validated' => '0',
            'screenshot' => $firstShot,
        ], ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.module', 'Checkout')
            ->assertJsonPath('data.status', 'reopen')
            ->assertJsonPath('data.has_screenshot', true)
            ->json('data');

        $this->assertNotNull($created['screenshot_url']);

        $bugModel = Bug::findOrFail($created['id']);
        $firstPath = $bugModel->screenshot_path;
        $this->assertNotNull($firstPath);
        Storage::disk('local')->assertExists($firstPath);

        // Signed screenshot URL serves the image, while unsigned access is denied.
        $this->get($created['screenshot_url'])->assertOk();
        $this->get('/api/testing/bugs/'.$created['id'].'/screenshot')->assertForbidden();

        // Searching matches the optional module field too.
        $this->getJson('/api/testing/bugs?search=Checkout')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $created['id']);

        // Stats track not_fixed and reopen cleanly.
        $this->getJson('/api/testing/bugs/stats')
            ->assertOk()
            ->assertJsonPath('data.by_status.not_fixed', 1)
            ->assertJsonPath('data.by_status.reopen', 1)
            ->assertJsonPath('data.active', 2);

        // Replacing screenshot via POST + _method=PATCH removes old file.
        $replacementShot = UploadedFile::fake()->image('checkout-retry.webp', 800, 600);

        $this->post('/api/testing/bugs/'.$created['id'], [
            '_method' => 'PATCH',
            'module' => 'Payments',
            'status' => 'fixed',
            'screenshot' => $replacementShot,
        ], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('data.module', 'Payments')
            ->assertJsonPath('data.status', 'fixed')
            ->assertJsonPath('data.has_screenshot', true);

        $secondPath = $bugModel->fresh()->screenshot_path;
        $this->assertNotSame($firstPath, $secondPath);
        Storage::disk('local')->assertMissing($firstPath);
        Storage::disk('local')->assertExists($secondPath);

        // Removing screenshot explicitly clears the path and deletes the file.
        $this->patchJson('/api/testing/bugs/'.$created['id'], [
            'status' => 'closed',
            'remove_screenshot' => true,
        ])->assertOk()
            ->assertJsonPath('data.status', 'closed')
            ->assertJsonPath('data.has_screenshot', false)
            ->assertJsonPath('data.screenshot_url', null);

        Storage::disk('local')->assertMissing($secondPath);

        // Deleting a bug with a screenshot also removes the stored file.
        $thirdShot = UploadedFile::fake()->image('final-shot.jpg', 320, 240);
        $this->post('/api/testing/bugs/'.$optionalBug['id'], [
            '_method' => 'PATCH',
            'screenshot' => $thirdShot,
        ], ['Accept' => 'application/json'])->assertOk();

        $thirdPath = Bug::findOrFail($optionalBug['id'])->screenshot_path;
        Storage::disk('local')->assertExists($thirdPath);

        $this->deleteJson('/api/testing/bugs/'.$optionalBug['id'])->assertNoContent();
        Storage::disk('local')->assertMissing($thirdPath);
    }

    public function test_invalid_screenshot_file_is_rejected(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        $project = $this->projectFor($user);
        Sanctum::actingAs($user);

        $nonImage = UploadedFile::fake()->create('document.pdf', 100, 'application/pdf');

        $this->post('/api/testing/bugs', [
            'project_id' => $project->id,
            'title' => 'Bad attachment',
            'screenshot' => $nonImage,
        ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('screenshot');
    }
}
