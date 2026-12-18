<x-admin-layout>
    <x-slot name="title">{{ __('Change') }} #{{ $change->id }}</x-slot>
    <x-slot name="header">
        <div class="d-flex align-items-center justify-content-between">
            <h1 class="h4 fw-semibold mb-0 font-heading">{{ __('Change') }} #{{ $change->id }}</h1>
            <a href="{{ route('admin.live-changes.index') }}" class="btn btn-sm btn-outline-secondary">{{ __('All changes') }}</a>
        </div>
    </x-slot>

    @error('change') <div class="alert alert-danger">{{ $message }}</div> @enderror

    <div class="card border-0 shadow-sm mb-3">
        <div class="card-body">
            <p class="fs-5 mb-1">{{ $change->summary }}</p>
            <p class="small text-muted mb-3">
                {{ __('Requested through Claude by') }} {{ $change->user?->name ?? '—' }}, {{ $change->created_at->format('M j, Y H:i') }} UTC
                &middot; {{ __('Status') }}: <strong>{{ ucfirst($change->status) }}</strong>
                @if ($change->reviewer) &middot; {{ __('Reviewed by') }} {{ $change->reviewer->name }} @endif
            </p>
            @if ($change->error) <div class="alert alert-warning small">{{ $change->error }}</div> @endif

            <div class="d-flex flex-wrap gap-2">
                @if (in_array($change->action, ['css', 'template'], true) && $change->status === 'pending')
                    <a href="{{ route('admin.live-changes.preview', $change) }}" target="_blank" rel="noopener" class="btn btn-outline-primary">{{ __('Preview the page') }}</a>
                @endif
                @if ($change->status === 'pending')
                    <form method="POST" action="{{ route('admin.live-changes.approve', $change) }}">@csrf<button class="btn btn-success">{{ __('Approve and make live') }}</button></form>
                    <form method="POST" action="{{ route('admin.live-changes.reject', $change) }}">@csrf<button class="btn btn-outline-danger">{{ __('Reject') }}</button></form>
                @elseif ($change->status === 'applied')
                    <form method="POST" action="{{ route('admin.live-changes.undo', $change) }}" onsubmit="return confirm('{{ __('Undo this change on the live site?') }}')">@csrf<button class="btn btn-outline-danger">{{ __('Undo') }}</button></form>
                @endif
            </div>
        </div>
    </div>

    @foreach ($rows as $row)
        <div class="card border-0 shadow-sm mb-3">
            <div class="card-header bg-transparent fw-semibold">{{ $row['field'] }}</div>
            <div class="card-body row g-3">
                <div class="col-lg-6">
                    <div class="small text-muted mb-1">{{ __('Before') }}</div>
                    <pre class="border rounded p-2 mb-0 small bg-body-tertiary" style="white-space:pre-wrap;max-height:32rem;overflow:auto;">{{ $row['before'] }}</pre>
                </div>
                <div class="col-lg-6">
                    <div class="small text-muted mb-1">{{ __('After') }}</div>
                    <pre class="border rounded p-2 mb-0 small bg-body-tertiary" style="white-space:pre-wrap;max-height:32rem;overflow:auto;">{{ $row['after'] }}</pre>
                </div>
            </div>
        </div>
    @endforeach
</x-admin-layout>
