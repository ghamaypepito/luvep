<?php
use App\Models\Program;
use App\Models\School;
use App\Services\FeaturedEducationPrograms;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

if (realpath(getcwd()) !== '/var/www/epathways-staging') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$origin = 'https://staging.epathways.co.nz';
$run = getenv('PROGRAMME_QA_RUN');
$mode = getenv('PROGRAMME_QA_MODE');
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || !Program::schoolOfferingsInstalled() || !preg_match('/^\d+-\d+$/D', $run ?: '')) exit(1);

$prefix = 'qa-pr297-'.$run;
$disk = Storage::disk('public');
$slugs = [$prefix.'-teaching', $prefix.'-nursing', $prefix.'-no-photo'];
$schoolSlugs = [$prefix.'-wintec', $prefix.'-yoobee', $prefix.'-no-logo'];

if ($mode === 'cleanup') {
    DB::transaction(function () use ($slugs, $schoolSlugs) {
        Program::whereIn('slug', $slugs)->delete();
        School::whereIn('slug', $schoolSlugs)->delete();
    });
    if ($disk->directoryExists($prefix) && ! $disk->deleteDirectory($prefix)) exit(1);
    echo "Removed only this run's staging fixtures.\n";
    exit;
}
if ($mode !== 'setup' || Program::whereIn('slug', $slugs)->exists()
    || School::whereIn('slug', $schoolSlugs)->exists() || $disk->directoryExists($prefix)) exit(1);

$photos = ['resources/assets/Services/education.png', 'resources/assets/Services/settlement.png'];
$logos = ['public/images/school-logos/wintec.webp', 'public/images/school-logos/yoobee-colleges.webp'];
foreach (array_merge($photos, $logos) as $asset) {
    if (!is_readable($asset) || !$disk->put($prefix.'/'.basename($asset), file_get_contents($asset))) exit(1);
}
DB::transaction(function () use ($slugs, $schoolSlugs, $prefix, $photos, $logos) {
    $schools = [];
    foreach (['Wintec', 'Yoobee Colleges', 'Example School'] as $index => $name) {
        $schools[] = School::withoutEvents(fn () => School::create([
            'slug' => $schoolSlugs[$index], 'name' => $name,
            'logo_path' => isset($logos[$index]) ? $prefix.'/'.basename($logos[$index]) : null,
        ]));
    }
    $titles = ['Master of Teaching and Learning · QA', 'Master of Nursing Practice · QA', 'Programme without a photo · QA'];
    foreach ($titles as $index => $title) {
        $programme = Program::withoutEvents(fn () => Program::create([
            'title' => $title, 'slug' => $slugs[$index], 'school_id' => $schools[$index === 2 ? 2 : 0]->id,
            'level' => 9, 'status' => 'published', 'category' => 'masters',
            'image' => isset($photos[$index]) ? $prefix.'/'.basename($photos[$index]) : null,
            'duration_months' => 12, 'intake_months' => 'February, July',
            'description' => 'Temporary staging programme for checking photos and school logos.',
        ]));
        if ($index === 0) {
            $programme->additionalSchools()->attach($schools[1]->id, ['position' => 1, 'tuition_fee' => 22000]);
        }
    }
});
echo json_encode(['origin' => $origin, 'prefix' => $prefix, 'slugs' => $slugs,
    'fallbackLineup' => app(FeaturedEducationPrograms::class)->publicLineup() === null], JSON_THROW_ON_ERROR);
