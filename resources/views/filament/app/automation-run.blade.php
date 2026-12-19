{{-- What one run of an automation did, step by step. --}}
@php
    /** @var \App\Models\AutomationRun $run */
    $actions = ['email' => 'Email', 'notify' => 'Message in their account', 'status' => 'Change the status', 'set_field' => 'Fill in a field', 'create' => 'Add a record'];
    $states = [
        'done' => ['Done', 'success'], 'skipped' => ['Left out', 'gray'], 'failed' => ['Failed', 'danger'],
        'sending' => ['Sending', 'info'], 'unsure' => ['May not have arrived', 'warning'],
    ];
@endphp
<div style="display:grid;gap:.75rem;">
    @if ($run->error)
        <p style="font-size:.875rem;">{{ $run->error }}</p>
    @endif

    @forelse ($run->steps->sortBy([['position', 'asc'], ['user_id', 'asc']]) as $step)
        <div style="display:flex;align-items:center;justify-content:space-between;gap:1rem;font-size:.875rem;">
            <div style="min-width:0;overflow-wrap:anywhere;">
                <span style="font-weight:600;">{{ $step->position + 1 }}. {{ $actions[$step->action] ?? $step->action }}</span>
                @if ($step->user_id > 0)
                    <span>to {{ $step->person->email ?? 'an account that is gone' }}</span>
                @endif
                @if ($step->note)
                    <div style="opacity:.7;">{{ $step->note }}</div>
                @endif
            </div>
            <x-filament::badge :color="$states[$step->status][1] ?? 'gray'">{{ $states[$step->status][0] ?? $step->status }}</x-filament::badge>
        </div>
    @empty
        <p style="font-size:.875rem;opacity:.7;">It has not done anything yet.</p>
    @endforelse
</div>
