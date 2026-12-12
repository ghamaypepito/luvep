<?php

use App\Models\Program;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$origin = 'https://staging.epathways.co.nz';
$run = getenv('QA_RUN');
$mode = getenv('QA_MODE');
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || !preg_match('/^\d+-\d+$/D', $run ?: '')) exit(1);

$prefix = 'QA EA6WLR '.$run;
$longTitle = 'Bachelor of Engineering Technology – Mechanical and Advanced Manufacturing Engineering';
$titles = [
    $longTitle,
    'Bachelor of Engineering Technology – Civil Infrastructure and Structural Engineering',
    'Bachelor of Engineering Technology – Electrical Power and Renewable Energy Systems',
    'Graduate Diploma in Applied Management – Supply Chain and Logistics Management',
    'Postgraduate Diploma in Information Technology – Cybersecurity and Digital Forensics',
    'Graduate Diploma in Teaching – Early Childhood Education and Professional Practice',
    'Bachelor of Construction – Quantity Surveying and Construction Cost Management',
];
$overview = "First paragraph of the synthetic programme overview.\n\nSecond paragraph with the final programme description.";
$email = 'qa-ea6wlr-education-'.$run.'@example.test';

try {
    if ($mode === 'cleanup') {
        if ($user = User::where('email', $email)->first()) {
            $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }
        Program::withoutEvents(fn () => Program::where('institution', $prefix)->where('status', 'draft')->delete());
        echo "Synthetic programmes removed and staging login disabled.\n";
        exit(0);
    }
    if ($mode !== 'setup' || !hash_equals((string) getenv('PROGRAM_HASH'), hash_file('sha256', 'resources/js/pages/admin/Programs.jsx'))) {
        fwrite(STDERR, "The expected Programs build was not staged.\n");
        exit(1);
    }

    $password = Str::random(48);
    DB::transaction(function () use ($email, $password, $titles, $overview, $prefix) {
        User::withoutEvents(fn () => User::create([
            'name' => 'Education Programs QA', 'email' => $email, 'password' => $password,
            'role' => 'education', 'is_active' => true,
        ]));
        for ($index = 1; $index <= 21; $index++) {
            $program = Program::create([
                'title' => $index <= count($titles) ? $titles[$index - 1] : sprintf('%s – pathway %02d', $titles[($index - 1) % count($titles)], $index),
                'slug' => Str::slug($prefix).'-'.$index,
                'institution' => $prefix,
                'location' => 'Auckland',
                'description' => $index === 1 ? $overview : null,
                'level' => 7, 'category' => 'bachelors', 'status' => 'draft',
            ]);
            $program->forceFill(['created_at' => now()->subSeconds($index)])->saveQuietly();
        }
    });

    echo json_encode(compact('origin', 'email', 'password', 'prefix', 'longTitle', 'overview'), JSON_THROW_ON_ERROR);
    exit(0);
} catch (Throwable $error) {
    fwrite(STDERR, 'Programs staging fixture failed ('.$error::class.') in '.$mode.".\n");
    exit(1);
}
