<x-guest-layout>
    <h1 class="h4 fw-semibold text-center mb-3 font-heading">{{ __('Connect Claude to this website?') }}</h1>
    <p class="small"><strong>{{ $client->name }}</strong> {{ __('wants to edit the ACCO Pakistan website as') }} <strong>{{ $user->email }}</strong>.</p>
    <p class="small text-muted mb-2">{{ __('After you allow it, you will be sent to:') }}<br><code>{{ parse_url($request->query('redirect_uri', ''), PHP_URL_HOST) }}</code></p>
    <ul class="small text-muted">
        <li>{{ __('Text, SEO, settings and image edits go live immediately.') }}</li>
        <li>{{ __('Publishing, deleting and design changes wait for your approval.') }}</li>
        <li>{{ __('Only allow this if you started it yourself from Claude.') }}</li>
    </ul>
    <div class="d-flex gap-2 justify-content-end">
        <form method="POST" action="{{ route('passport.authorizations.deny') }}">
            @csrf @method('DELETE')
            <input type="hidden" name="state" value="{{ $request->state }}">
            <input type="hidden" name="client_id" value="{{ $client->getKey() }}">
            <input type="hidden" name="auth_token" value="{{ $authToken }}">
            <button type="submit" class="btn btn-outline-secondary">{{ __('Cancel') }}</button>
        </form>
        <form method="POST" action="{{ route('passport.authorizations.approve') }}">
            @csrf
            <input type="hidden" name="state" value="{{ $request->state }}">
            <input type="hidden" name="client_id" value="{{ $client->getKey() }}">
            <input type="hidden" name="auth_token" value="{{ $authToken }}">
            <button type="submit" class="btn btn-primary">{{ __('Allow') }}</button>
        </form>
    </div>
</x-guest-layout>
