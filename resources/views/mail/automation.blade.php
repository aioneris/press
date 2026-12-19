{{-- Email of an automation. What members typed is in it, so everything is escaped and nothing is turned into links. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<body style="margin:0;padding:24px;background:#f8fafc;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;color:#0f172a;">
    <div style="max-width:600px;margin:0 auto;background:#ffffff;border:1px solid #e2e8f0;border-radius:12px;padding:24px;">
        <p style="margin:0 0 4px;font-size:13px;color:#475569;">{{ $site }}</p>
        <h1 style="margin:0 0 16px;font-size:20px;">{{ $heading }}</h1>
        <p style="margin:0;font-size:15px;line-height:1.6;white-space:pre-wrap;">{{ $body }}</p>

        @if ($url)
            <p style="margin:20px 0 0;">
                <a href="{{ $url }}" style="display:inline-block;background:#0f172a;color:#ffffff;text-decoration:none;padding:10px 16px;border-radius:8px;font-weight:600;font-size:14px;">{{ __('Open it') }}</a>
            </p>
        @endif
    </div>
</body>
</html>
