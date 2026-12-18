<?php

namespace App\Console\Commands;

use App\LiveEditor\LiveEditor;
use App\Models\Client;
use App\Models\Faq;
use App\Models\LiveChange;
use App\Models\Service;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Corrects the company's year to 2004 and adds the details of acco.com.pk that
 * this site lacked: clients with logos, PEC registration, WhatsApp, Facebook
 * and FAQs. Safe to run again; undo under Admin > Claude Changes.
 */
class UpdateCompanyDetails extends Command
{
    /** Only these phrases are about the company itself. */
    private const WORDING = [
        'Founded in 2009' => 'Registered in 2004',
        'was founded in 2009' => 'was registered in 2004',
        'Since 2009, we have' => 'Registered in 2004, we have',
        'since 2009' => 'since 2004',
        'ACCO Private Limited is founded in' => 'ACCO Private Limited is registered, starting in',
    ];

    protected $signature = 'site:update-company {--apply : Really change the site; without this it only counts}';

    protected $description = 'Correct the company year and add the missing details of acco.com.pk';

    private array $count = ['year' => 0, 'settings' => 0, 'clients' => 0, 'faqs' => 0, 'problems' => 0];

    public function handle(LiveEditor $editor): int
    {
        $user = User::permission('live_editor.use')->where('is_active', true)->first();
        if (! $user) {
            $this->error('No active administrator found.');

            return self::FAILURE;
        }
        auth()->setUser($user);

        foreach (['intro_content', 'office1_text', 'story1_text'] as $key) {
            $text = (string) Setting::get($key);
            if (($new = strtr($text, self::WORDING)) !== $text) {
                $this->change('year', $key, fn () => $editor->updateSetting($user, $key, $new), $editor, $user);
            }
        }
        if (Setting::get('story1_year') === '2009') {
            $this->change('year', 'story1_year', fn () => $editor->updateSetting($user, 'story1_year', '2004'), $editor, $user);
        }
        foreach (['service' => [Service::class, 'content'], 'faq' => [Faq::class, 'answer']] as $type => [$model, $field]) {
            foreach ($model::where($field, 'like', '%2009%')->get() as $record) {
                if (($new = strtr($record->$field, self::WORDING)) !== $record->$field) {
                    $this->change('year', "{$type} {$record->id}", fn () => $editor->updateContent($user, $type, $record->id, [$field => $new]), $editor, $user);
                }
            }
        }

        $data = File::json(database_path('data/company.json'));

        // Never replace something an administrator already entered.
        foreach ($data['settings'] as $key => $value) {
            if (! Setting::get($key)) {
                $this->change('settings', $key, fn () => $editor->updateSetting($user, $key, $value), $editor, $user);
            }
        }
        foreach ($data['faqs'] as $i => $faq) {
            if (! Faq::where('question', $faq['question'])->exists()) {
                $this->change('faqs', $faq['question'], fn () => $editor->createContent($user, 'faq', [...$faq, 'order' => 20 + $i, 'is_active' => true]), $editor, $user);
            }
        }
        foreach ($data['clients'] as $i => $client) {
            $record = Client::firstWhere('name', $client['name']);
            if (! $record) {
                $this->change('clients', $client['name'], fn () => $editor->createContent($user, 'client', ['name' => $client['name'], 'order' => 20 + $i, 'is_active' => true]), $editor, $user);
                $record = Client::firstWhere('name', $client['name']);
            }
            if ($record && ! $record->getFirstMedia('logo') && $this->option('apply')) {
                $record->addMedia(database_path("data/clients/{$client['logo']}"))->preservingOriginal()->toMediaCollection('logo');
            }
        }

        $this->line(collect($this->count)->map(fn ($n, $what) => "{$what}: {$n}")->implode(', '));

        return $this->count['problems'] ? self::FAILURE : self::SUCCESS;
    }

    private function change(string $what, string $label, callable $make, LiveEditor $editor, User $user): void
    {
        $this->count[$what]++;
        if (! $this->option('apply')) {
            return;
        }

        try {
            $change = $make();
            if ($change->status === LiveChange::PENDING) {
                $editor->approve($change, $user);
            }
        } catch (Throwable $e) {
            $this->count[$what]--;
            $this->count['problems']++;
            $this->warn("- problem with {$label}: ".$e->getMessage());
        }
    }
}
