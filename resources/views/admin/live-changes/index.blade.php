<x-admin-layout>
    <x-slot name="title">{{ __('Claude Changes') }}</x-slot>
    <x-slot name="header">
        <h1 class="h4 fw-semibold mb-0 font-heading">{{ __('Claude Changes') }}</h1>
    </x-slot>

    <div class="card border-0 shadow-sm mb-4">
        <div class="card-header bg-transparent fw-semibold">{{ __('Waiting for your approval') }} ({{ $pending->count() }})</div>
        <ul class="list-group list-group-flush">
            @forelse ($pending as $change)
                <li class="list-group-item d-flex justify-content-between align-items-center gap-3">
                    <div>
                        <div class="fw-medium">{{ $change->summary }}</div>
                        <div class="small text-muted">{{ $change->reason }} &middot; {{ $change->created_at->diffForHumans() }}</div>
                    </div>
                    <a href="{{ route('admin.live-changes.show', $change) }}" class="btn btn-sm btn-primary flex-shrink-0">{{ __('Review') }}</a>
                </li>
            @empty
                <li class="list-group-item text-muted small">{{ __('Nothing is waiting.') }}</li>
            @endforelse
        </ul>
    </div>

    <div class="card border-0 shadow-sm mb-4">
        <div class="card-header bg-transparent fw-semibold">{{ __('Connection') }}</div>
        <div class="card-body">
            <p class="small mb-2">{{ __('Connector address for Claude:') }} <code>{{ $endpoint }}</code></p>
            @if ($connections->isEmpty())
                <p class="small text-muted mb-0">{{ __('Claude is not connected to your account.') }}</p>
            @else
                <p class="small mb-2">{{ __('Connected:') }} {{ $connections->map(fn ($t) => $t->client?->name)->filter()->unique()->join(', ') }}</p>
                <form method="POST" action="{{ route('admin.live-changes.disconnect') }}" onsubmit="return confirm('{{ __('Disconnect Claude from the website?') }}')">
                    @csrf
                    <button type="submit" class="btn btn-sm btn-outline-danger">{{ __('Disconnect Claude') }}</button>
                </form>
            @endif
        </div>
    </div>

    <div class="card border-0 shadow-sm">
        <div class="card-header bg-transparent fw-semibold">{{ __('History') }}</div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr><th>#</th><th>{{ __('Change') }}</th><th>{{ __('By') }}</th><th>{{ __('Status') }}</th><th>{{ __('When') }}</th><th></th></tr>
                </thead>
                <tbody>
                    @forelse ($changes as $change)
                        <tr>
                            <td>{{ $change->id }}</td>
                            <td>{{ $change->summary }}</td>
                            <td class="small">{{ $change->user?->name ?? '—' }}</td>
                            <td><span class="badge {{ ['applied' => 'text-bg-success', 'failed' => 'text-bg-danger'][$change->status] ?? 'text-bg-secondary' }}">{{ ucfirst($change->status) }}</span></td>
                            <td class="small">{{ $change->created_at->diffForHumans() }}</td>
                            <td class="text-end"><a href="{{ route('admin.live-changes.show', $change) }}" class="btn btn-sm btn-outline-secondary">{{ __('View') }}</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="text-center text-muted py-4">{{ __('No changes yet.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
    <div class="mt-3">{{ $changes->links() }}</div>
</x-admin-layout>
