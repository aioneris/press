@if (\App\Support\ImpersonationSession::isImpersonating())
    <style>
        body { padding-bottom: calc(3.5rem + env(safe-area-inset-bottom)); }
        .press-impersonation {
            position: fixed;
            inset: auto 0 0;
            z-index: 9999;
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 1rem;
            padding: .375rem .75rem calc(.375rem + env(safe-area-inset-bottom));
            background: #fef3c7;
            color: #78350f;
            border-top: 1px solid #fcd34d;
            font: 500 .875rem/1.4 system-ui, sans-serif;
        }
        .press-impersonation a {
            display: inline-flex;
            align-items: center;
            min-height: 2.75rem;
            color: inherit;
            text-decoration: underline;
            font-weight: 700;
            white-space: nowrap;
        }
        @media (max-width: 30rem) {
            .press-impersonation span { display: none; }
        }
    </style>
    <aside class="press-impersonation" aria-label="Impersonation">
        <span>You’re signed in as another user.</span>
        <a href="{{ route('impersonate.leave', [], false) }}">Return to admin</a>
    </aside>
@endif
