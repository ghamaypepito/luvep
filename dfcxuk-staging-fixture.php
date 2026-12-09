<?php

use App\Models\Program;
use App\Models\School;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (getcwd() !== '/var/www/epathways-staging' || parse_url(config('app.url'), PHP_URL_HOST) !== 'staging.epathways.co.nz') {
    throw new RuntimeException('This fixture requires the staging application.');
}

$records = [
    ['dfcxuk-qa-animation', 'DFCXUK QA — Animation', 'yoobee-colleges', 'Yoobee Colleges', null],
    ['dfcxuk-qa-software', 'DFCXUK QA — Software Engineering', 'yoobee-colleges', 'Yoobee Colleges', null],
    ['dfcxuk-qa-nursing', 'DFCXUK QA — Nursing', 'wintec', 'Wintec', null],
    ['dfcxuk-qa-fallback', 'DFCXUK QA — Business', null, null, 'DFCXUK QA Provider'],
];
$cleanup = ($argv[1] ?? '') === 'cleanup';

DB::transaction(function () use ($records, $cleanup): void {
    Program::withoutEvents(function () use ($records, $cleanup): void {
        foreach ($records as [$slug, $title, $schoolSlug, $name, $institution]) {
            if ($cleanup) {
                Program::where('slug', $slug)->where('title', $title)->delete();
                continue;
            }
            $school = $schoolSlug ? School::firstOrCreate(
                ['slug' => $schoolSlug],
                ['name' => $name, 'description' => 'DFCXUK staging fixture only'],
            ) : null;
            Program::updateOrCreate([
                'slug' => $slug,
                'title' => $title,
            ], [
                'school_id' => $school?->id,
                'institution' => $institution,
                'category' => 'bachelors',
                'level' => 7,
                'location' => 'Auckland',
                'status' => 'published',
                'description' => 'Temporary staging record for testing school logos on program cards.',
            ]);
        }
        if ($cleanup) {
            School::whereIn('slug', ['yoobee-colleges', 'wintec'])
                ->where('description', 'DFCXUK staging fixture only')->delete();
        }
    });
});
