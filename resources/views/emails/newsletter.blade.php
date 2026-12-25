{{-- A newsletter (App\Mail\NewsletterIssueMail). Inline styles: mail apps drop style sheets. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $siteName }}</title>
</head>
<body style="margin:0;padding:0;background:#f4f4f5;color:#18181b;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;">
    @if (filled($preheader))
        <div style="display:none;max-height:0;overflow:hidden;opacity:0;">{{ $preheader }}</div>
    @endif
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f5;">
        <tr>
            <td align="center" style="padding:32px 16px;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#ffffff;border-radius:8px;">
                    <tr>
                        <td style="padding:24px 32px 0;font-size:14px;font-weight:600;color:#52525b;">
                            <a href="{{ $siteUrl }}" style="color:#52525b;text-decoration:none;">{{ $siteName }}</a>
                        </td>
                    </tr>
                    @if ((string) $bodyHtml !== '')
                        <tr>
                            <td style="padding:16px 32px 0;font-size:16px;line-height:1.6;">{{ $bodyHtml }}</td>
                        </tr>
                    @endif
                    @if ($post !== null)
                        <tr>
                            <td style="padding:24px 32px 0;">
                                @if (filled($post['featured_image']['url'] ?? null))
                                    <a href="{{ $post['url'] }}"><img src="{{ url($post['featured_image']['url']) }}" alt="{{ $post['featured_image']['alt'] ?? '' }}" width="536" style="display:block;width:100%;height:auto;border-radius:6px;"></a>
                                @endif
                                <h1 style="margin:16px 0 8px;font-size:24px;line-height:1.3;"><a href="{{ $post['url'] }}" style="color:#18181b;text-decoration:none;">{{ $post['title'] }}</a></h1>
                                @if (filled($post['excerpt']))
                                    <p style="margin:0 0 16px;font-size:16px;line-height:1.6;color:#3f3f46;">{{ $post['excerpt'] }}</p>
                                @endif
                                <a href="{{ $post['url'] }}" style="display:inline-block;padding:10px 18px;background:#18181b;color:#ffffff;border-radius:6px;text-decoration:none;font-weight:600;font-size:15px;">{{ __('Read it on the website') }}</a>
                            </td>
                        </tr>
                    @endif
                    <tr>
                        <td style="padding:32px;font-size:13px;line-height:1.5;color:#71717a;">
                            @if ($unsubscribeUrl !== null)
                                {{ __('You get this because you subscribed to :site.', ['site' => $siteName]) }}
                                <a href="{{ $unsubscribeUrl }}" style="color:#71717a;">{{ __('Unsubscribe') }}</a>
                            @else
                                {{ __('This is a test. Subscribers see their own unsubscribe link here.') }}
                            @endif
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
