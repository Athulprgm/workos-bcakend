<?php

namespace Tests\Feature\Api;

use App\Enums\BugSource;
use App\Models\Bug;
use App\Models\MailThread;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MailboxTest extends TestCase
{
    use RefreshDatabase;

    public function test_mailbox_requires_authentication_and_blocks_testers(): void
    {
        $this->getJson('/api/mailbox/threads')->assertUnauthorized();

        $tester = User::factory()->create(['role' => 'tester']);
        Sanctum::actingAs($tester, ['tester']);

        $this->getJson('/api/mailbox/threads')->assertForbidden();
        $this->getJson('/api/mailbox/recipients')->assertForbidden();
        $this->postJson('/api/mailbox/threads', [
            'to' => ['someone@example.com'],
            'subject' => 'Blocked',
            'body' => 'Testers cannot access mailbox',
        ])->assertForbidden();
    }

    public function test_recipients_endpoint_returns_suggestions_with_current_user_first(): void
    {
        $current = User::factory()->create(['name' => 'Charlie Self', 'email' => 'charlie@workos.local']);
        $alice = User::factory()->create(['name' => 'Alice Admin', 'email' => 'alice@workos.local']);
        $bob = User::factory()->create(['name' => 'Bob Dev', 'email' => 'bob@workos.local']);

        Sanctum::actingAs($current);

        $response = $this->getJson('/api/mailbox/recipients')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    '*' => ['id', 'name', 'email', 'role_label', 'is_self'],
                ],
            ]);

        $data = $response->json('data');
        $this->assertNotEmpty($data);
        $this->assertTrue($data[0]['is_self']);
        $this->assertSame($current->id, $data[0]['id']);

        // Search filtering by name or email
        $filterRes = $this->getJson('/api/mailbox/recipients?q=alice')
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $filterRes);
        $this->assertSame('alice@workos.local', $filterRes[0]['email']);
    }

    public function test_user_can_send_internal_email_and_recipient_receives_unread_thread(): void
    {
        $sender = User::factory()->create(['name' => 'Athul', 'email' => 'athul@workos.local']);
        $recipient = User::factory()->create(['name' => 'Dev', 'email' => 'dev@workos.local']);

        Sanctum::actingAs($sender);

        $createRes = $this->postJson('/api/mailbox/threads', [
            'to' => ['dev@workos.local'],
            'subject' => 'Release v2 checklist',
            'body' => 'Please verify migrations and queue workers before 5 PM.',
        ])->assertCreated()
            ->assertJsonPath('data.subject', 'Release v2 checklist')
            ->assertJsonPath('data.in_sent', true)
            ->assertJsonPath('data.is_read', true)
            ->assertJsonPath('data.messages.0.delivery_status', 'internal');

        $threadId = $createRes->json('data.id');

        // Sender sees it in Sent, not Inbox.
        $this->getJson('/api/mailbox/threads?folder=sent')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $threadId);

        $this->getJson('/api/mailbox/threads?folder=inbox')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // Recipient sees unread thread in Inbox.
        Sanctum::actingAs($recipient);

        $this->getJson('/api/mailbox/status')
            ->assertOk()
            ->assertJsonPath('data.counts.inbox', 1)
            ->assertJsonPath('data.counts.unread', 1);

        $this->getJson('/api/mailbox/threads?folder=inbox')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $threadId)
            ->assertJsonPath('data.0.is_read', false);

        // Opening the thread marks it as read for recipient.
        $this->getJson("/api/mailbox/threads/{$threadId}")
            ->assertOk()
            ->assertJsonPath('data.is_read', true)
            ->assertJsonCount(1, 'data.messages');

        $this->getJson('/api/mailbox/status')
            ->assertOk()
            ->assertJsonPath('data.counts.unread', 0);

        // Recipient replies; sender gets unread notification in Inbox.
        $this->postJson("/api/mailbox/threads/{$threadId}/reply", [
            'body' => 'All migrations look good!',
        ])->assertCreated();

        Sanctum::actingAs($sender);

        $this->getJson('/api/mailbox/status')
            ->assertOk()
            ->assertJsonPath('data.counts.inbox', 1)
            ->assertJsonPath('data.counts.unread', 1);

        $this->getJson("/api/mailbox/threads/{$threadId}")
            ->assertOk()
            ->assertJsonPath('data.message_count', 2)
            ->assertJsonCount(2, 'data.messages');
    }

    public function test_external_outbound_email_sends_through_laravel_mailer(): void
    {
        Mail::fake();

        $sender = User::factory()->create(['name' => 'Athul', 'email' => 'athul@workos.local']);
        Sanctum::actingAs($sender);

        $response = $this->postJson('/api/mailbox/threads', [
            'to' => ['client@acme.example'],
            'cc' => ['lead@acme.example'],
            'subject' => 'Weekly deployment summary',
            'body' => 'Everything shipped smoothly.',
            'send_external' => true,
        ])->assertCreated()
            ->assertJsonPath('data.messages.0.is_external_outbound', true)
            ->assertJsonPath('data.messages.0.delivery_status', 'sent');

        $this->assertNotNull($response->json('data.id'));
    }

    public function test_draft_lifecycle_isolates_drafts_from_recipients_until_sent(): void
    {
        $sender = User::factory()->create(['email' => 'sender@workos.local']);
        $recipient = User::factory()->create(['email' => 'receiver@workos.local']);

        Sanctum::actingAs($sender);

        $draftThread = $this->postJson('/api/mailbox/threads', [
            'to' => ['receiver@workos.local'],
            'subject' => 'Q4 Roadmap',
            'body' => 'Work in progress notes...',
            'is_draft' => true,
        ])->assertCreated()
            ->assertJsonPath('data.has_draft', true)
            ->assertJsonPath('data.message_count', 0);

        $threadId = $draftThread->json('data.id');
        $messageId = $draftThread->json('data.messages.0.id');

        // Recipient cannot access sender's draft thread.
        Sanctum::actingAs($recipient);
        $this->getJson("/api/mailbox/threads/{$threadId}")->assertForbidden();

        // Sender updates and sends the draft.
        Sanctum::actingAs($sender);
        $this->patchJson("/api/mailbox/messages/{$messageId}", [
            'body' => 'Finalized Q4 roadmap attached.',
            'send' => true,
        ])->assertOk()
            ->assertJsonPath('data.is_draft', false)
            ->assertJsonPath('data.delivery_status', 'internal');

        $this->getJson('/api/mailbox/status')
            ->assertOk()
            ->assertJsonPath('data.counts.drafts', 0)
            ->assertJsonPath('data.counts.sent', 1);

        // Recipient now sees it in Inbox.
        Sanctum::actingAs($recipient);
        $this->getJson('/api/mailbox/threads?folder=inbox')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $threadId);
    }

    public function test_deleting_draft_cleans_up_empty_thread(): void
    {
        $sender = User::factory()->create();
        Sanctum::actingAs($sender);

        $res = $this->postJson('/api/mailbox/threads', [
            'subject' => 'Scratch draft',
            'body' => 'Temp',
            'is_draft' => true,
        ])->assertCreated();

        $threadId = $res->json('data.id');
        $messageId = $res->json('data.messages.0.id');

        $this->deleteJson("/api/mailbox/messages/{$messageId}")->assertNoContent();
        $this->assertDatabaseMissing('mail_threads', ['id' => $threadId]);
    }

    public function test_folder_actions_star_archive_trash_restore_and_permanent_delete(): void
    {
        $sender = User::factory()->create(['email' => 'a@workos.local']);
        $recipient = User::factory()->create(['email' => 'b@workos.local']);

        Sanctum::actingAs($sender);
        $threadId = $this->postJson('/api/mailbox/threads', [
            'to' => ['b@workos.local'],
            'subject' => 'Sync call',
            'body' => 'Tomorrow at 10 AM',
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($recipient);

        // Star & Archive
        $this->patchJson("/api/mailbox/threads/{$threadId}", [
            'is_starred' => true,
            'folder' => 'archive',
        ])->assertOk()
            ->assertJsonPath('data.is_starred', true)
            ->assertJsonPath('data.is_archived', true)
            ->assertJsonPath('data.in_inbox', false);

        $this->getJson('/api/mailbox/threads?folder=starred')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/mailbox/threads?folder=archive')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/mailbox/threads?folder=inbox')->assertOk()->assertJsonCount(0, 'data');

        // Move to Trash, then Restore
        $this->deleteJson("/api/mailbox/threads/{$threadId}")->assertOk();
        $this->getJson('/api/mailbox/threads?folder=trash')->assertOk()->assertJsonCount(1, 'data');

        $this->patchJson("/api/mailbox/threads/{$threadId}", ['folder' => 'restore'])
            ->assertOk()
            ->assertJsonPath('data.in_inbox', true)
            ->assertJsonPath('data.is_trashed', false);

        // Trash & permanently delete for recipient; sender still keeps their Sent copy.
        $this->deleteJson("/api/mailbox/threads/{$threadId}")->assertOk();
        $this->deleteJson("/api/mailbox/threads/{$threadId}")->assertNoContent();

        $this->assertNotNull(MailThread::find($threadId));

        Sanctum::actingAs($sender);
        $this->getJson('/api/mailbox/threads?folder=sent')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_email_can_be_converted_to_task_and_bug_report(): void
    {
        $owner = User::factory()->create(['email' => 'owner@workos.local']);
        $otherUser = User::factory()->create(['email' => 'other@workos.local']);

        $workspace = $owner->workspaces()->create([
            'name' => 'Engineering',
            'slug' => 'engineering',
            'company_type' => 'my_company',
            'color' => '#d8f95a',
        ]);
        $project = $owner->projects()->create([
            'workspace_id' => $workspace->id,
            'name' => 'Billing Core',
            'slug' => 'billing-core',
        ]);
        $otherProject = $otherUser->projects()->create([
            'name' => 'Foreign Project',
            'slug' => 'foreign-project',
        ]);

        Sanctum::actingAs($otherUser);
        $threadId = $this->postJson('/api/mailbox/threads', [
            'to' => ['owner@workos.local'],
            'subject' => 'Invoice PDF fails on Safari',
            'body' => 'Clicking Download PDF throws a 500 error for zero-amount invoices.',
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($owner);
        $messageId = $this->getJson("/api/mailbox/threads/{$threadId}")
            ->assertOk()
            ->json('data.messages.0.id');

        // Cannot convert into another user's project.
        $this->postJson("/api/mailbox/messages/{$messageId}/convert-task", [
            'project_id' => $otherProject->id,
        ])->assertNotFound();

        // Convert to Task
        $taskRes = $this->postJson("/api/mailbox/messages/{$messageId}/convert-task", [
            'project_id' => $project->id,
            'priority' => 'high',
            'status' => 'todo',
        ])->assertCreated()
            ->assertJsonPath('data.task.title', 'Invoice PDF fails on Safari')
            ->assertJsonPath('data.task.priority', 'high');

        $taskId = $taskRes->json('data.task.id');
        $this->assertDatabaseHas('tasks', ['id' => $taskId, 'project_id' => $project->id]);

        // Prevent duplicate task conversion on same email.
        $this->postJson("/api/mailbox/messages/{$messageId}/convert-task", [
            'project_id' => $project->id,
        ])->assertStatus(422);

        // Convert to Bug
        $bugRes = $this->postJson("/api/mailbox/messages/{$messageId}/convert-bug", [
            'project_id' => $project->id,
            'module' => 'Billing PDF',
            'priority' => 'critical',
        ])->assertCreated()
            ->assertJsonPath('data.bug.bug_id', 'BUG-0001')
            ->assertJsonPath('data.bug.source', BugSource::Mailbox->value)
            ->assertJsonPath('data.bug.priority', 'critical');

        $bugId = $bugRes->json('data.bug.id');
        $this->assertDatabaseHas('bugs', [
            'id' => $bugId,
            'project_id' => $project->id,
            'source' => BugSource::Mailbox->value,
        ]);

        // Prevent duplicate bug conversion on same email.
        $this->postJson("/api/mailbox/messages/{$messageId}/convert-bug", [
            'project_id' => $project->id,
        ])->assertStatus(422);
    }
}
