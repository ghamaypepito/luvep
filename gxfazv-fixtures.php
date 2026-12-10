<?php

use App\Models\Program;
use App\Models\School;
use App\Models\Setting;
use App\Models\User;
use App\Services\FeaturedEducationPrograms;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (getcwd() !== '/var/www/epathways-staging' || parse_url(config('app.url'), PHP_URL_HOST) !== 'staging.epathways.co.nz') {
    throw new RuntimeException('This check requires staging.');
}

$run = getenv('GX_RUN');
if (! preg_match('/^[0-9]+-[0-9]+$/', $run ?: '')) {
    throw new RuntimeException('Missing fixture run identifier.');
}

$email = "gxfazv-{$run}@example.test";
$marker = "GXFAZV staging test {$run}";
$prefix = "gxfazv-qa-{$run}-";
$cleanup = ($argv[1] ?? '') === 'cleanup';

DB::transaction(function () use ($email, $marker, $prefix, $cleanup): void {
    Program::withoutEvents(function () use ($email, $marker, $prefix, $cleanup): void {
        $setting = Setting::where('key', FeaturedEducationPrograms::SETTING);
        if ($cleanup) {
            $programs = Program::where('slug', 'like', $prefix.'%')->where('description', $marker);
            $ids = $programs->pluck('id')->map(fn ($id) => (int) $id)->all();
            $active = $setting->lockForUpdate()->first();
            $current = $active ? json_decode($active->value, true) : [];
            if ($active && is_array($current) && $current && ! array_diff($current, $ids)) {
                $active->delete();
            }
            $programs->delete();
            User::where('email', $email)->where('name', $marker)->delete();
            School::whereIn('slug', ['wintec', 'otago-polytechnic', 'skills-institute'])->where('description', $marker)->delete();

            return;
        }

        if ($setting->exists()) {
            throw new RuntimeException('Staging already has a saved lineup. Existing data was preserved.');
        }

        User::create([
            'name' => $marker,
            'email' => $email,
            'password' => Hash::make(getenv('GX_PASSWORD')),
            'role' => 'education',
            'is_active' => true,
        ])->forceFill(['email_verified_at' => now()])->save();

        $schools = collect([
            'wintec' => 'Wintec',
            'otago-polytechnic' => 'Otago Polytechnic',
            'skills-institute' => 'Skills Institute',
        ])->map(fn ($name, $slug) => School::firstOrCreate(['slug' => $slug], ['name' => $name, 'description' => $marker]));

        foreach (range(1, 11) as $number) {
            $title = 'GXFAZV QA Programme '.str_pad((string) $number, 2, '0', STR_PAD_LEFT);
            $providers = $number === 2 ? $schools->keys() : collect(['wintec']);

            foreach ($providers as $schoolSlug) {
                Program::create([
                    'title' => $title,
                    'slug' => $prefix.$number.'-'.$schoolSlug,
                    'school_id' => $schools[$schoolSlug]->id,
                    'level' => 7,
                    'category' => 'bachelors',
                    'description' => $marker,
                    'status' => 'published',
                ]);
            }
        }
    });
});
