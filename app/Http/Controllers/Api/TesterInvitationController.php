<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\TesterInvitationMail;
use App\Http\Resources\TesterInvitationResource;
use App\Models\Project;
use App\Models\TesterInvitation;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class TesterInvitationController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->ensureOwner($request);

        $invitations = $request->user()->testerInvitations()
            ->with('projects')
            ->orderByDesc('id')
            ->get();

        return TesterInvitationResource::collection($invitations);
    }

    public function store(Request $request): JsonResponse
    {
        $this->ensureOwner($request);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required', 'email', 'max:255',
                Rule::unique('tester_invitations', 'email')->where('owner_id', $request->user()->id),
            ],
            'project_ids' => ['sometimes', 'array'],
            'project_ids.*' => ['integer', 'distinct'],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ]);

        $projects = $this->authorizedProjects($request->user(), $data['project_ids'] ?? []);
        $accessKey = $this->generateAccessKey();
        $email = strtolower(trim($data['email']));
        $existingTester = User::query()->where('email', $email)->first();

        if ($existingTester && ! $existingTester->isTester()) {
            throw ValidationException::withMessages([
                'email' => 'A team account already uses this email address.',
            ]);
        }

        if ($existingTester && ! $existingTester->isActive()) {
            throw ValidationException::withMessages([
                'email' => 'This tester account is inactive. Reactivate it before sending a new invitation.',
            ]);
        }

        $invitation = DB::transaction(function () use ($data, $projects, $accessKey, $request, $email, $existingTester): TesterInvitation {
            $tester = $existingTester ?? User::create([
                'name' => $data['name'],
                'email' => $email,
                'password' => Hash::make(Str::random(48)),
                'role' => 'tester',
                'email_verified_at' => now(),
            ]);

            $invitation = TesterInvitation::create([
                'owner_id' => $request->user()->id,
                'tester_user_id' => $tester->id,
                'name' => $data['name'],
                'email' => $email,
                'key_hash' => Hash::make($accessKey),
                'key_hint' => substr($accessKey, -4),
                'status' => 'active',
                'expires_at' => $data['expires_at'] ?? null,
            ]);

            $invitation->projects()->sync($projects->pluck('id')->all());

            return $invitation;
        });

        $mail = $this->sendInvitationEmail($invitation->load('projects'), $accessKey);

        return TesterInvitationResource::make($invitation)
            ->additional(['access_key' => $accessKey, ...$mail])
            ->response()
            ->setStatusCode(201);
    }

    public function update(Request $request, TesterInvitation $invitation): TesterInvitationResource
    {
        $this->ensureInvitationOwner($request, $invitation);

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'project_ids' => ['sometimes', 'array'],
            'project_ids.*' => ['integer', 'distinct'],
            'expires_at' => ['sometimes', 'nullable', 'date'],
        ]);

        if (array_key_exists('project_ids', $data)) {
            $projects = $this->authorizedProjects($request->user(), $data['project_ids']);
            $invitation->projects()->sync($projects->pluck('id')->all());
            unset($data['project_ids']);
        }

        if (array_key_exists('expires_at', $data) && $data['expires_at'] !== null) {
            $request->validate(['expires_at' => ['after:now']]);
        }

        $invitation->update($data);

        return new TesterInvitationResource($invitation->load('projects'));
    }

    /**
     * Revoke access immediately. Existing records are preserved for audit.
     */
    public function revoke(Request $request, TesterInvitation $invitation): Response
    {
        $this->ensureInvitationOwner($request, $invitation);

        $this->revokeInvitation($invitation);

        return response()->noContent();
    }

    /**
     * Rotate the access key, invalidating every existing tester session.
     */
    public function rotateKey(Request $request, TesterInvitation $invitation): JsonResponse
    {
        $this->ensureInvitationOwner($request, $invitation);

        if ($invitation->status === 'revoked') {
            throw ValidationException::withMessages([
                'status' => 'Revoked invitations cannot be reactivated. Create a new tester invitation instead.',
            ]);
        }

        $accessKey = $this->generateAccessKey();

        $invitation->update([
            'key_hash' => Hash::make($accessKey),
            'key_hint' => substr($accessKey, -4),
            'status' => $invitation->tester_user_id ? 'active' : 'pending',
        ]);

        $this->revokeTesterTokens($invitation);

        $mail = $this->sendInvitationEmail($invitation->load('projects'), $accessKey);

        return response()->json([
            'data' => new TesterInvitationResource($invitation->load('projects')),
            'access_key' => $accessKey,
            ...$mail,
        ]);
    }

    public function destroy(Request $request, TesterInvitation $invitation): Response
    {
        $this->ensureInvitationOwner($request, $invitation);

        $this->revokeTesterTokens($invitation);
        $invitation->delete();

        return response()->noContent();
    }

    private function revokeInvitation(TesterInvitation $invitation): void
    {
        $invitation->update([
            'status' => 'revoked',
            'revoked_at' => now(),
        ]);

        $this->revokeTesterTokens($invitation);
    }

    private function revokeTesterTokens(TesterInvitation $invitation): void
    {
        if (! $invitation->tester_user_id) {
            return;
        }

        $hasOtherAccess = TesterInvitation::query()
            ->where('tester_user_id', $invitation->tester_user_id)
            ->whereKeyNot($invitation->id)
            ->active()
            ->exists();

        if (! $hasOtherAccess) {
            $invitation->tester?->tokens()->delete();
        }
    }

    private function ensureOwner(Request $request): void
    {
        if ($request->user()->isTester()) {
            abort(403, 'Tester accounts cannot manage tester invitations.');
        }
    }

    private function ensureInvitationOwner(Request $request, TesterInvitation $invitation): void
    {
        $this->ensureOwner($request);

        if ((int) $invitation->owner_id !== (int) $request->user()->id) {
            abort(403, 'You do not own this tester invitation.');
        }
    }

    /**
     * @param  array<int, int>  $projectIds
     * @return Collection<int, Project>
     */
    private function authorizedProjects(User $owner, array $projectIds)
    {
        $projects = $owner->projects()->whereIn('id', $projectIds)->get();

        if ($projects->count() !== count(array_unique($projectIds))) {
            throw ValidationException::withMessages([
                'project_ids' => 'Every selected project must belong to your workspace.',
            ]);
        }

        return $projects;
    }

    private function generateAccessKey(): string
    {
        return 'tst_'.Str::lower(Str::random(10)).'-'.Str::lower(Str::random(10)).'-'.Str::lower(Str::random(10));
    }

    /** @return array{email_status: string, login_url: string} */
    private function sendInvitationEmail(TesterInvitation $invitation, string $accessKey): array
    {
        $frontendUrl = trim((string) config('services.workos.frontend_url'));
        $frontendHost = parse_url($frontendUrl, PHP_URL_HOST);
        if (app()->environment('production') && in_array($frontendHost, ['localhost', '127.0.0.1', '0.0.0.0'], true)) {
            $frontendUrl = 'https://workos-frontend-brown.vercel.app';
        }
        $loginUrl = rtrim($frontendUrl, '/').'/login?portal=tester';
        $mailer = (string) config('mail.default', 'log');

        if ($mailer === 'log') {
            return ['email_status' => 'not_configured', 'login_url' => $loginUrl];
        }

        try {
            Mail::to($invitation->email)->send(new TesterInvitationMail(
                testerName: $invitation->name,
                accessKey: $accessKey,
                loginUrl: $loginUrl,
                projectNames: $invitation->projects->pluck('name')->all(),
                expiresAt: $invitation->expires_at,
            ));

            return ['email_status' => 'sent', 'login_url' => $loginUrl];
        } catch (Throwable $exception) {
            Log::warning('Tester invitation email delivery failed', [
                'invitation_id' => $invitation->id,
                'mailer' => $mailer,
                'error' => $exception->getMessage(),
            ]);

            return ['email_status' => 'failed', 'login_url' => $loginUrl];
        }
    }
}
