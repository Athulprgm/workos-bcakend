<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head>
<body style="margin:0;background:#f4f6f8;color:#17202b;font-family:Arial,sans-serif">
    <div style="max-width:560px;margin:32px auto;padding:32px;background:#fff;border:1px solid #e2e7ed;border-radius:16px">
        <p style="margin:0 0 8px;color:#667085;font-size:12px;font-weight:bold;letter-spacing:.08em;text-transform:uppercase">WorkOS · Testing</p>
        <h1 style="margin:0 0 16px;font-size:24px">You’ve been invited to test</h1>
        <p style="line-height:1.6">Hi {{ $testerName }},</p>
        <p style="line-height:1.6">Use the secure tester access below to sign in to WorkOS.</p>
        <p style="margin:24px 0"><a href="{{ $loginUrl }}" style="display:inline-block;padding:12px 18px;border-radius:8px;background:#d7ff52;color:#17202b;font-weight:bold;text-decoration:none">Open tester login</a></p>
        <p style="margin-top:-12px;font-size:12px;line-height:1.6">If the button does not open, use <a href="{{ $loginUrl }}" style="color:#365314;word-break:break-all">{{ $loginUrl }}</a>.</p>
        <p style="margin-bottom:6px;font-size:13px;font-weight:bold">Tester access key</p>
        <p style="padding:14px;background:#f4f6f8;border-radius:8px;font-family:monospace;word-break:break-all">{{ $accessKey }}</p>
        @if (count($projectNames))
            <p style="margin:20px 0 6px;font-size:13px;font-weight:bold">Assigned projects</p>
            <ul style="padding-left:20px;line-height:1.7">@foreach ($projectNames as $projectName)<li>{{ $projectName }}</li>@endforeach</ul>
        @endif
        @if ($expiresAt)
            <p style="color:#667085;font-size:12px">This access expires {{ $expiresAt->toDayDateTimeString() }}.</p>
        @endif
        <p style="margin-top:24px;color:#667085;font-size:12px;line-height:1.6">Keep this key private. If you weren’t expecting this invitation, contact the person who invited you.</p>
    </div>
</body>
</html>
