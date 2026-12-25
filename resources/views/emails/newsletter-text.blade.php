{{ $siteName }}

@if ($bodyText !== '')
{!! $bodyText !!}

@endif
@if ($post !== null)
{!! $post['title'] !!}
@if (filled($post['excerpt']))

{!! $post['excerpt'] !!}
@endif

{{ __('Read it on the website') }}: {{ $post['url'] }}

@endif
@if ($unsubscribeUrl !== null)
{{ __('You get this because you subscribed to :site.', ['site' => $siteName]) }}
{{ __('Unsubscribe') }}: {{ $unsubscribeUrl }}
@else
{{ __('This is a test. Subscribers see their own unsubscribe link here.') }}
@endif
