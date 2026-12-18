<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\LiveEditor\DesignStore;
use App\LiveEditor\LiveEditor;
use App\LiveEditor\LiveEditorException;
use App\Models\LiveChange;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

class LiveChangeController extends Controller
{
    public function __construct(private LiveEditor $editor, private DesignStore $design) {}

    public function index(Request $request): View
    {
        return view('admin.live-changes.index', [
            'pending' => LiveChange::with('user')->where('status', LiveChange::PENDING)->latest('id')->get(),
            'changes' => LiveChange::with('user', 'reviewer')->where('status', '!=', LiveChange::PENDING)->latest('id')->paginate(25),
            'connections' => $request->user()->tokens()->with('client')->where('revoked', false)->where('expires_at', '>', now())->get(),
            'endpoint' => url('/mcp'),
        ]);
    }

    public function show(LiveChange $change): View
    {
        return view('admin.live-changes.show', ['change' => $change->load('user', 'reviewer'), 'rows' => $this->rows($change)]);
    }

    /** Render the real page with a proposed design, without publishing it. */
    public function preview(LiveChange $change): Response
    {
        abort_unless(in_array($change->action, ['css', 'template'], true), 404);

        try {
            $html = $change->action === 'css'
                ? $this->design->preview(null, null, $change->payload['css'])
                : $this->design->preview($change->payload['template'], $change->payload['source']);
        } catch (LiveEditorException $e) {
            return response(e($e->getMessage()), 422);
        }

        return response($html)->header('X-Robots-Tag', 'noindex')->header('Cache-Control', 'no-store');
    }

    public function approve(Request $request, LiveChange $change): RedirectResponse
    {
        return $this->run(fn () => $this->editor->approve($change, $request->user()), __('Approved. The change is live.'), $change);
    }

    public function reject(Request $request, LiveChange $change): RedirectResponse
    {
        return $this->run(fn () => $this->editor->reject($change, $request->user()), __('Rejected. Nothing was changed.'), $change);
    }

    public function undo(LiveChange $change): RedirectResponse
    {
        return $this->run(fn () => $this->editor->undo($change), __('Undone.'), $change);
    }

    /** Cut off every Claude connection of this account. */
    public function disconnect(Request $request): RedirectResponse
    {
        $request->user()->tokens()->with('refreshToken')->where('revoked', false)->get()->each(function ($token) {
            $token->refreshToken?->revoke();
            $token->revoke();
        });

        return redirect()->route('admin.live-changes.index')->with('status', __('Claude has been disconnected from your account.'));
    }

    private function run(\Closure $action, string $message, LiveChange $change): RedirectResponse
    {
        try {
            $action();
        } catch (LiveEditorException $e) {
            return redirect()->route('admin.live-changes.show', $change)->withErrors(['change' => $e->getMessage()]);
        }

        return redirect()->route('admin.live-changes.show', $change)->with('status', $message);
    }

    /** Before and after values, as plain text, for the review screen. */
    private function rows(LiveChange $change): array
    {
        $text = fn ($value) => match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'yes' : 'no',
            is_array($value) => json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            default => (string) $value,
        };
        $p = $change->payload;
        $new = match ($change->action) {
            'create', 'update', 'seo' => $p['fields'],
            'setting' => ['value' => $p['value']],
            'css' => ['css' => $p['css']],
            'template' => ['source' => $p['source']],
            'image' => ['image' => $change->after['url'] ?? $p['prompt'] ?? 'Media #'.($p['media_id'] ?? '')],
            default => [],
        };
        $old = $change->before ?? [];
        if ($change->action === 'template' && ($old['source'] ?? null) === null) {
            $old['source'] = $this->design->gitTemplate($p['template']);
        }

        return collect($new)->map(fn ($value, $field) => [
            'field' => $field, 'before' => $text($old[$field] ?? null), 'after' => $text($value),
        ])->values()->all();
    }
}
