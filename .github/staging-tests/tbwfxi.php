<?php

use App\Models\AffiliateApplication;
use App\Models\Lead;
use App\Models\Program;
use App\Models\User;
use App\Services\ArpOffshoreDocuments as Arp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$origin = 'https://staging.epathways.co.nz';
$run = getenv('QA_RUN');
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) exit(1);

$adminEmail = "qa-arp-admin-{$run}@example.test";
$companyEmail = "qa-arp-company-{$run}@example.test";
$leadEmail = "qa-arp-lead-{$run}@example.test";
$leadName = "ARP QA {$run}";
$programName = "QA Offshore Programme {$run}";
Mail::fake();
try {
    if (getenv('QA_MODE') === 'cleanup') {
        AffiliateApplication::where('email', $companyEmail)->delete();
        Lead::where('email', $leadEmail)->where('first_name', $leadName)->get()->each->forceDelete();
        Program::where('title', $programName)->get()->each->delete();
        foreach (User::withTrashed()->whereIn('email', [$adminEmail, $companyEmail])->get() as $user) {
            $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(64)])->saveQuietly();
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }
        echo '{}';
        exit;
    }
    if (getenv('QA_MODE') !== 'setup' || ! hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'app/Services/ArpOffshoreDocuments.php'))) {
        throw new RuntimeException('Wrong staging revision.');
    }
    $password = Str::random(48);
    $result = DB::transaction(function () use ($origin, $adminEmail, $companyEmail, $leadEmail, $leadName, $programName, $password) {
        if (AffiliateApplication::where('applicant_type', 'company')->where('name', Arp::COMPANY)->where('decision', 'approved')->whereNull('archived_at')->exists()) {
            throw new RuntimeException('An approved ARP company already exists on staging.');
        }
        User::withoutEvents(fn () => User::create([
            'name' => 'ARP QA Staff', 'email' => $adminEmail, 'password' => $password, 'role' => 'admin', 'is_active' => true,
        ]));
        $company = User::withoutEvents(fn () => User::create([
            'name' => Arp::COMPANY, 'email' => $companyEmail, 'password' => Str::random(48), 'role' => 'agent', 'is_active' => false,
        ]));
        $application = AffiliateApplication::create([
            'uuid' => (string) Str::uuid(), 'name' => Arp::COMPANY, 'email' => $companyEmail, 'company' => Arp::COMPANY,
            'applicant_type' => 'company', 'decision' => 'approved', 'user_id' => $company->id,
            'phone' => '+971 500 000 000', 'location' => 'Dubai', 'consented_at' => now(),
            'verified_at' => now(), 'submitted_at' => now(),
        ]);
        $application->forceFill([
            'representative_name' => 'Alan Palma', 'representative_email' => 'alan-arp-qa@example.test',
            'representative_phone' => '+971 500 000 000',
        ])->save();
        Lead::withoutEvents(fn () => Lead::create([
            'first_name' => $leadName, 'last_name' => 'Lead', 'email' => $leadEmail,
            'lead_id' => Lead::generateLeadId(), 'tracking_code' => Lead::generateTrackingCode(),
        ]));
        Program::withoutEvents(fn () => Program::create([
            'title' => $programName, 'slug' => Str::slug($programName), 'status' => 'published', 'category' => 'bachelors', 'level' => '7',
        ]));
        if ((Arp::contact()['representative_name'] ?? null) !== 'Alan Palma') {
            throw new RuntimeException('Could not resolve the staging company representative.');
        }
        return compact('origin', 'adminEmail', 'password', 'leadName', 'programName');
    });
    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'ARP staging fixture failed ('.$error::class.').'.PHP_EOL);
    exit(1);
}
