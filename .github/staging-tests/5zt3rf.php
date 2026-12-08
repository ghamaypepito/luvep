<?php

use App\Http\Controllers\ConsultancyVerificationController;
use App\Http\Controllers\LeadDocumentController;
use App\Models\{EmailAutomationMessage, Lead, MessageTemplate, User};
use App\Services\{AgreementGenerator, ConsultancyReviewService};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, DB, Mail, Schema, Storage};
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$origin = 'https://staging.epathways.co.nz';
$run = getenv('PROFILE_QA_RUN');
$mode = getenv('PROFILE_QA_MODE');
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}

$email = "qa-5zt3rf-staff-{$run}@example.test";
$clientEmail = "qa-5zt3rf-client-{$run}@example.test";
$first = 'Taylor';
$last = 'Agreement QA '.$run;
$name = $first.' '.$last;
$staff = fn () => User::where('email', $email)->where('role', 'super_admin');
$student = fn () => Lead::where('email', $clientEmail)->where('first_name', $first)->where('last_name', $last);

function check(bool $ok, string $message): void
{
    if (! $ok) {
        throw new RuntimeException($message);
    }
}

try {
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($staff, $student) {
            if ($lead = $student()->first()) {
                foreach ($lead->documents()->get() as $document) {
                    if ($document->file_path && str_starts_with($document->file_path, "lead-documents/{$lead->id}/")) {
                        Storage::disk('local')->delete($document->file_path);
                    }
                    $document->delete();
                }
                $lead->additionalConsultancyReviews()->delete();
                $lead->forceFill(['consultancy_review' => null])->saveQuietly();
                Lead::withoutEvents(fn () => $lead->delete());
            }
            if ($user = $staff()->first()) {
                $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }
        });
        echo "Synthetic PDFs and reviews removed; test lead archived and temporary access disabled.\n";
        exit;
    }

    check(Schema::hasTable('additional_consultancy_reviews')
        && DB::table('migrations')->where('migration', '2026_12_08_110000_create_additional_consultancy_reviews')->exists()
        && hash_equals(getenv('PROFILE_QA_HASH') ?: '', hash_file('sha256', 'app/Http/Controllers/ConsultancyVerificationController.php')),
        'Expected staging deployment and migration are required');

    config([
        'queue.default' => 'sync',
        'mail.default' => 'agreement_qa',
        'mail.mailers.agreement_qa' => ['transport' => 'array'],
        'mail.from' => ['name' => 'Agreement Staging QA', 'address' => 'agreements.qa@example.test'],
    ]);
    // Keep all staging mail in this process and use application fallback mail, without active staff templates.
    EmailAutomationMessage::addGlobalScope('qa-fixture', fn ($query) => $query->whereRaw('1 = 0'));
    MessageTemplate::addGlobalScope('qa-fixture', fn ($query) => $query->whereRaw('1 = 0'));
    $transport = Mail::mailer('agreement_qa')->getSymfonyTransport();

    if ($mode === 'setup') {
        check(! User::withTrashed()->where('email', $email)->exists() && ! Lead::withTrashed()->where('email', $clientEmail)->exists(), 'Fixture already exists');
        $password = Str::random(56);
        DB::transaction(function () use ($email, $password, $clientEmail, $first, $last) {
            User::withoutEvents(fn () => User::create([
                'name' => 'Agreement Staging QA', 'email' => $email, 'password' => $password,
                'role' => 'super_admin', 'is_active' => true,
            ]));
            Lead::withoutEvents(fn () => Lead::create([
                'first_name' => $first, 'last_name' => $last, 'email' => $clientEmail, 'tracking_code' => Str::upper(Str::random(10)),
                'stage' => 'Proposal Sent', 'status' => 'Proposal Sent',
            ]));
        });
    }
    $user = $staff()->sole();
    $lead = $student()->sole();
    $leadId = $lead->id;
    Auth::guard('web')->setUser($user);

    $makeRequest = function (string $path, array $data = []) use ($app, $origin, $user) {
        $request = Request::create($origin.$path, 'POST', $data, [], [], ['HTTP_REFERER' => $origin.'/admin/leads/proposals-agreements']);
        $request->setUserResolver(fn () => $user);
        $app->instance('request', $request);
        $session = $app->make('session')->driver('array');
        $session->start();
        $request->setLaravelSession($session);
        $app->make('redirect')->setSession($session);
        $app->make('url')->setRequest($request);
        return $request;
    };

    if ($mode === 'setup') {
        $generator = app(AgreementGenerator::class);
        $controller = app(LeadDocumentController::class);
        $base = "/admin/leads/{$lead->id}/generate";
        foreach (['consultancy_std_100' => ['school_enrolment_fee' => 125000, 'currency' => 'php'], 'english_onshore_1000' => ['currency' => 'nzd']] as $type => $data) {
            $request = $makeRequest($base.'/'.$type, $data);
            $response = $controller->generateDocument($request, $generator, $lead->id, $type);
            check($response->isRedirect() && ! $request->session()->has('errors'), 'Agreement submission failed');
        }
        $reviews = ConsultancyReviewService::reviews($lead->fresh())->keyBy('scenario');
        check($reviews->count() === 2 && $reviews->every(fn ($review) => $review['status'] === 'pending'), 'Expected two independent pending reviews');
        check(ConsultancyReviewService::totalAmount($reviews['consultancy_std_100']) === 125000
            && ConsultancyReviewService::totalAmount($reviews['english_onshore_1000']) === 1000, 'Review submission fees were incorrect');
        check($transport->messages()->count() === 0 && $lead->documents()->count() === 0, 'Submission produced a client email or an issued PDF');
        $standardKey = ConsultancyReviewService::key($reviews['consultancy_std_100']);
        $englishKey = ConsultancyReviewService::key($reviews['english_onshore_1000']);
        echo json_encode(compact('origin', 'email', 'password', 'clientEmail', 'leadId', 'name', 'standardKey', 'englishKey'), JSON_THROW_ON_ERROR);
        exit;
    }

    check(in_array($mode, ['standard', 'english'], true), 'Unknown staging check');
    $reviews = ConsultancyReviewService::reviews($lead)->keyBy('scenario');
    $standard = $reviews['consultancy_std_100'];
    $english = $reviews['english_onshore_1000'];
    $selected = $mode === 'standard' ? $standard : $english;
    check($selected['status'] === 'pending', 'Selected review is not pending');
    check($mode === 'standard' ? $english['status'] === 'pending' : $standard['status'] === 'approved', 'Unexpected sibling status');

    $standardDocBefore = $mode === 'english' ? $lead->documents()->findOrFail($standard['document_id']) : null;
    $standardHash = $standardDocBefore ? hash('sha256', Storage::disk('local')->get($standardDocBefore->file_path)) : null;
    $url = "/consultancy-verification/{$lead->id}/approve?review={$selected['review_key']}";
    $request = $makeRequest($url, ['verify_all' => 1, 'send_email' => 1]);
    $controller = app(ConsultancyVerificationController::class);
    $response = $controller->approve($request, $lead);
    check($response->isRedirect() && ! $request->session()->has('errors'), 'Approval failed');

    $after = ConsultancyReviewService::reviews($lead->fresh())->keyBy('scenario');
    $approved = $after[$selected['scenario']];
    check($approved['status'] === 'approved', 'Selected agreement did not become approved');
    check($mode === 'standard' ? $after['english_onshore_1000'] === $english : $after['consultancy_std_100'] === $standard, 'The other agreement was changed');
    $issued = $lead->documents()->findOrFail($approved['document_id']);
    // The proof invokes approval as the deployment user. Grant the inherited web-server
    // group access only to PDFs and the directory created for this synthetic lead.
    $pdfPath = Storage::disk('local')->path($issued->file_path);
    check(str_starts_with($issued->file_path, "lead-documents/{$lead->id}/")
        && chmod(dirname($pdfPath), 02750) && chmod($pdfPath, 0640), 'Could not make the synthetic PDF readable by the web group');
    $pdf = Storage::disk('local')->get($issued->file_path);
    check(str_starts_with($pdf, '%PDF-') && $issued->size === strlen($pdf), 'Issued PDF was invalid');
    if ($mode === 'english') {
        check($issued->source_variant === 'engagement-english-onshore-1000' && $issued->id !== $standardDocBefore->id, 'Wrong English PDF issued');
        check(hash('sha256', Storage::disk('local')->get($standardDocBefore->file_path)) === $standardHash, 'Earlier Standard PDF changed');
    } else {
        check($issued->checklist_key === 'agree.consultancy' && $lead->documents()->count() === 1, 'First approval issued an unexpected PDF');
    }

    $messages = $transport->messages();
    check($messages->count() === 1, 'Expected one client email for this approval');
    $message = $messages->first()->getOriginalMessage();
    check(count($message->getTo()) === 1 && $message->getTo()[0]->getAddress() === $clientEmail, 'Unexpected client recipient');
    if ($mode === 'standard') {
        $attachments = $message->getAttachments();
        check(count($attachments) === 1 && $attachments[0]->getFilename() === $issued->original_name
            && hash('sha256', $attachments[0]->getBody()) === hash('sha256', $pdf), 'Standard email did not attach the approved file');
    } else {
        check(str_contains((string) $message->getHtmlBody(), '/english-agreements/'.$issued->id.'?')
            && count($message->getAttachments()) === 0, 'English email did not link only to the approved file');
    }

    try {
        $controller->approve($makeRequest($url, ['verify_all' => 1, 'send_email' => 1]), $lead->fresh());
        throw new RuntimeException('Duplicate approval was accepted');
    } catch (HttpExceptionInterface $error) {
        check($error->getStatusCode() === 422 && $messages->count() === 1, 'Duplicate approval did not fail safely');
    }

    echo json_encode(['raw' => $message->toString(), 'document_id' => $issued->id, 'filename' => $issued->original_name], JSON_THROW_ON_ERROR);
    fwrite(STDERR, "Verified one {$mode} approval, exact PDF and client email, and rejection of duplicate approval.\n");
} catch (Throwable $error) {
    fwrite(STDERR, "Staging agreement check failed ($mode): ".$error::class.' '.$error->getMessage()."\n");
    exit(1);
}