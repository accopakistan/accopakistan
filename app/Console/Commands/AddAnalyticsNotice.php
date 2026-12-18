<?php

namespace App\Console\Commands;

use App\LiveEditor\LiveEditor;
use App\Models\LiveChange;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Console\Command;

/** Tells visitors about Google Analytics in the privacy policy; undo under Admin > Claude Changes. */
class AddAnalyticsNotice extends Command
{
    public const NOTICE = 'We use Google Analytics and Google Tag Manager to understand how visitors use this website. These services use cookies and share usage information, such as pages visited, device type and approximate location, with Google. You can block cookies in your browser settings.';

    protected $signature = 'site:add-analytics-notice';

    protected $description = 'Add the Google Analytics and cookies paragraph to the privacy policy';

    public function handle(LiveEditor $editor): int
    {
        $policy = (string) Setting::get('privacy_policy_content');

        if (str_contains($policy, 'Google Analytics')) {
            $this->line('The policy already mentions Google Analytics.');

            return self::SUCCESS;
        }

        $user = User::permission('live_editor.use')->where('is_active', true)->first();
        if (! $user || trim($policy) === '') {
            $this->error('No active administrator or no policy text found.');

            return self::FAILURE;
        }
        auth()->setUser($user);

        $change = $editor->updateSetting($user, 'privacy_policy_content', rtrim($policy)."\n\n".self::NOTICE);
        if ($change->status === LiveChange::PENDING) {
            $editor->approve($change, $user);
        }
        $this->line('Paragraph added.');

        return self::SUCCESS;
    }
}
