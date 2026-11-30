WorkOS tester access

Hi {{ $testerName }},

You have been invited to test in WorkOS.

Open the live tester login:
{{ $loginUrl }}

Tester access key:
{{ $accessKey }}

@if (count($projectNames))
Assigned projects:
@foreach ($projectNames as $projectName)
- {{ $projectName }}
@endforeach
@endif
@if ($expiresAt)
This access expires {{ $expiresAt->toDayDateTimeString() }}.
@endif

Keep this key private. If you weren’t expecting this invitation, contact the person who invited you.
