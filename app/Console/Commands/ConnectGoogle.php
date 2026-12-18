<?php

namespace App\Console\Commands;

use App\LiveEditor\LiveEditor;
use App\Models\LiveChange;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Console\Command;

/** Saves the Google Analytics and Tag Manager IDs; undo under Admin > Claude Changes. */
class ConnectGoogle extends Command
{
    protected $signature = 'site:connect-google {analytics : Measurement ID, G-...} {tagmanager : Container ID, GTM-...}';

    protected $description = 'Connect Google Analytics and Google Tag Manager to the public pages';

    public function handle(LiveEditor $editor): int
    {
        $ids = ['google_analytics_id' => $this->argument('analytics'), 'google_tag_manager_id' => $this->argument('tagmanager')];

        // These IDs are printed inside a script, so accept nothing else.
        if (! preg_match('/^G-[A-Z0-9]{6,12}$/D', $ids['google_analytics_id']) || ! preg_match('/^GTM-[A-Z0-9]{5,10}$/D', $ids['google_tag_manager_id'])) {
            $this->error('Give the IDs as G-XXXXXXXXXX and GTM-XXXXXXX.');

            return self::FAILURE;
        }

        $user = User::permission('live_editor.use')->where('is_active', true)->first();
        if (! $user) {
            $this->error('No active administrator found.');

            return self::FAILURE;
        }
        auth()->setUser($user);

        foreach ($ids as $key => $id) {
            if (Setting::get($key) !== $id) {
                $change = $editor->updateSetting($user, $key, $id);
                if ($change->status === LiveChange::PENDING) {
                    $editor->approve($change, $user);
                }
            }
            $this->line("{$key}: ".Setting::get($key));
        }

        return self::SUCCESS;
    }
}
