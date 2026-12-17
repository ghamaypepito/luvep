<?php

use App\Models\Assessment;
use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\User;
use App\Models\VisaType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$run = getenv('QA_RUN');
$origin = 'https://staging.epathways.co.nz';
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')
    || ! hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'app/Http/Controllers/LeadPortalController.php'))) {
    fwrite(STDERR, "Unexpected staging application, database, or revision.\n");
    exit(1);
}

$staffEmail = "wdd8rr-admin-{$run}@example.test";
$visaCode = 'qa-wdd8rr-'.$run;
$emails = [2 => "wdd8rr-two-{$run}@example.test", 3 => "wdd8rr-three-{$run}@example.test"];
$members = [2 => ['Aster', 'Birch'], 3 => ['Cedar', 'Dahlia', 'Elm']];
$countries = ['Aster' => 'Japan', 'Birch' => 'Canada', 'Cedar' => 'France', 'Dahlia' => 'Singapore', 'Elm' => 'Brazil'];

try {
    switch (getenv('QA_MODE')) {
        case 'setup':
            $result = DB::transaction(function () use ($staffEmail, $emails, $members, $countries, $origin, $visaCode) {
                $visa = VisaType::whereRaw('LOWER(category) = ?', ['visitor'])->where('name', 'like', 'General Visitor Visa%')->first()
                    ?? VisaType::create([
                        'code' => $visaCode, 'name' => 'General Visitor Visa (Staging QA)',
                        'category' => 'Visitor', 'active' => false,
                    ]);
                $staffPassword = Str::random(48);
                User::withoutEvents(fn () => User::create([
                    'name' => 'Family Assessment Staging QA', 'email' => $staffEmail, 'password' => $staffPassword,
                    'role' => 'admin', 'is_active' => true,
                ]));
                $groups = [];
                foreach ($emails as $size => $email) {
                    $all = [...$members[$size], 'Unapproved'];
                    $cases = [];
                    $password = Str::random(48);
                    foreach ($all as $index => $name) {
                        $lead = Lead::withoutEvents(fn () => Lead::create([
                            'lead_id' => 'QA-WDD8RR-'.Str::upper(Str::random(12)),
                            'first_name' => $name, 'last_name' => 'QA Family', 'email' => $email,
                            'dob' => '199'.($index + 1).'-02-08',
                            'source' => 'manual', 'is_immigration_case' => true, 'inz_visa_type' => $visa->name,
                            'portal_invitation_status' => $index === 0 ? 'accepted' : 'pending',
                            'portal_invitation_requested_at' => now(),
                        ]));
                        if ($index === 0) {
                            User::withoutEvents(fn () => User::create([
                                'name' => "{$name} QA Family", 'email' => $email, 'password' => $password,
                                'role' => User::ROLE_LEAD, 'lead_id' => $lead->id, 'is_active' => true,
                            ]));
                        }
                        $cases[] = ['id' => $lead->id, 'name' => "{$name} QA Family", 'country' => $countries[$name] ?? null];
                    }
                    $groups[] = compact('size', 'email', 'password', 'cases');
                }

                return ['origin' => $origin, 'visa' => $visa->name, 'staff' => ['email' => $staffEmail, 'password' => $staffPassword], 'groups' => $groups];
            });
            break;

        case 'check':
            foreach (Lead::whereIn('email', $emails)->get() as $lead) {
                $documents = LeadDocument::where('lead_id', $lead->id)->where('source_variant', 'vif')->get();
                if ($lead->first_name === 'Unapproved') {
                    if ($documents->isNotEmpty() || $lead->assessment_id || $lead->family_assessment_user_id) {
                        throw new RuntimeException('Unapproved case was linked.');
                    }
                    continue;
                }
                $intake = Assessment::findOrFail($lead->assessment_id)->intakeable;
                $document = $documents->sole();
                if ($intake->current_country !== $countries[$lead->first_name] || $intake->first_name !== $lead->first_name) {
                    throw new RuntimeException('A staged assessment has the wrong applicant or answer.');
                }
                if (strcasecmp((string) $intake->status, 'submitted') !== 0) {
                    throw new RuntimeException('A staged assessment is not marked submitted.');
                }
                if ($document->original_name !== "{$lead->first_name} QA Family VIF.pdf" || $document->mime !== 'application/pdf') {
                    throw new RuntimeException('A staged case has the wrong VIF file metadata.');
                }
            }
            $result = ['verified' => true];
            break;

        case 'cleanup':
            $leads = Lead::whereIn('email', $emails)->where('lead_id', 'like', 'QA-WDD8RR-%')->get();
            $ids = $leads->pluck('id');
            $codes = $leads->pluck('lead_id');
            DB::table('notifications')->where('type', App\Notifications\ClientUpdatedAssessment::class)
                ->whereIn('data->lead_id', $codes)->delete();
            $documents = LeadDocument::whereIn('lead_id', $ids)->where('source_variant', 'vif')->get();
            foreach ($documents as $doc) {
                Storage::disk('local')->delete($doc->file_path);
                $doc->delete();
            }
            $assessments = Assessment::whereIn('id', $leads->pluck('assessment_id')->filter())->get();
            Lead::whereIn('id', $ids)->update(['assessment_id' => null, 'family_assessment_user_id' => null]);
            foreach ($assessments as $assessment) {
                $intake = $assessment->intakeable;
                $assessment->delete();
                $intake?->delete();
            }
            User::whereIn('email', [$staffEmail, ...array_values($emails)])
                ->update(['is_active' => false, 'remember_token' => null, 'password' => bcrypt(Str::random(48))]);
            Lead::whereIn('id', $ids)->delete();
            VisaType::where('code', $visaCode)->delete();
            $result = [];
            break;

        default:
            throw new RuntimeException('Unknown QA mode.');
    }
    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Staging fixture failed at line '.$error->getLine().': '.get_class($error)."\n");
    exit(1);
}
