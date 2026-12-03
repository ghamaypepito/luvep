<?php

use App\Models\CaseInvoiceDraft;
use App\Models\FinanceReceivable;
use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\MessageLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$origin = 'https://staging.epathways.co.nz';
$run = getenv('INVOICE_QA_RUN');
$mode = getenv('INVOICE_QA_MODE');
if (rtrim((string) config('app.url'), '/') !== $origin
    || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')
    || ! Schema::hasColumns('case_invoice_drafts', ['client_name', 'pdf', 'sent_at'])
    || ! DB::table('migrations')->where('migration', '2026_12_03_120000_create_case_invoice_drafts')->exists()) {
    fwrite(STDERR, "Could not verify staging database and invoice migration.\n");
    exit(1);
}

$recipient = 'xyrken@gmail.com';
$first = 'STAGING QA Invoice';
$last = "NTGWXN {$run}";
$staffEmail = "qa-invoice-staff-{$run}@example.test";
$number = 'INV-QA-NTGWXN-'.strtr($run, '0123456789', 'ABCDEFGHIJ');
$leadQuery = fn () => Lead::where('first_name', $first)->where('last_name', $last)->where('email', $recipient);
$lead = $leadQuery()->first();

try {
    if ($mode === 'setup') {
        if ($lead || User::withTrashed()->where('email', $staffEmail)->exists()) {
            throw new RuntimeException('Fixture already exists.');
        }

        $password = Str::random(48);
        $lead = DB::transaction(function () use ($first, $last, $recipient, $staffEmail, $password) {
            User::withoutEvents(fn () => User::create([
                'name' => 'Staging Invoice QA', 'email' => $staffEmail, 'password' => $password,
                'role' => 'immigration_manager', 'is_active' => true,
            ]));

            return Lead::withoutEvents(fn () => Lead::create([
                'first_name' => $first, 'last_name' => $last, 'email' => $recipient,
                'is_immigration_case' => true, 'tracking_code' => 'QA-'.Str::upper(Str::random(10)),
            ]));
        });
        echo json_encode([
            'origin' => $origin, 'leadId' => $lead->id, 'name' => $first.' '.$last,
            'email' => $staffEmail, 'password' => $password, 'recipient' => $recipient, 'number' => $number,
        ], JSON_THROW_ON_ERROR);
        exit;
    }

    if ($mode === 'cleanup') {
        User::where('email', $staffEmail)->first()?->forceFill([
            'is_active' => false, 'remember_token' => null, 'password' => Str::random(56),
        ])->saveQuietly();
        if ($lead) {
            $pending = MessageLog::where('recipient_id', $lead->id)->where('recipient_address', $recipient)
                ->where('status', MessageLog::STATUS_QUEUED)->exists();
            if ($pending) {
                fwrite(STDERR, "A test email is still queued. Kept its invoice attachment available for the worker.\n");
                exit(1);
            }
            $documents = LeadDocument::where('lead_id', $lead->id)->where('invoice_number', $number)->get();
            DB::transaction(function () use ($lead, $documents) {
                FinanceReceivable::where('lead_id', $lead->id)->whereIn('invoice_document_id', $documents->modelKeys())->delete();
                foreach ($documents as $document) {
                    $document->deleteQuietly();
                }
                $lead->forceDeleteQuietly();
            });
            foreach ($documents as $document) {
                $path = $document->file_path;
                if (str_starts_with($path, "lead-documents/{$lead->id}/")) {
                    Storage::disk('local')->delete($path);
                }
            }
        }
        echo "Synthetic case removed and temporary staff credentials disabled.\n";
        exit;
    }

    if ($mode === 'resume' && $lead) {
        $password = Str::random(48);
        $staff = User::where('email', $staffEmail)->firstOrFail();
        $staff->forceFill(['is_active' => true, 'password' => $password])->saveQuietly();
        $draft = CaseInvoiceDraft::where('lead_id', $lead->id)->firstOrFail();
        $invoice = LeadDocument::where('lead_id', $lead->id)->where('invoice_number', $number)->firstOrFail();
        echo json_encode([
            'origin' => $origin, 'leadId' => $lead->id, 'email' => $staffEmail, 'password' => $password,
            'draftKey' => $draft->draft_key, 'documentId' => $invoice->id,
        ], JSON_THROW_ON_ERROR);
        exit;
    }

    if (in_array($mode, ['diagnose', 'retire-failed'], true) && $lead) {
        $doc = LeadDocument::where('lead_id', $lead->id)->where('invoice_number', $number)->firstOrFail();
        $attachment = basename($doc->file_path);
        $queue = config('queue.connections.redis.queue', 'default');
        $redis = app('redis')->connection(config('queue.connections.redis.connection', 'default'));
        $counts = [];
        foreach (['ready' => '', 'delayed' => ':delayed', 'reserved' => ':reserved'] as $state => $suffix) {
            $key = "queues:{$queue}{$suffix}";
            $values = $suffix === '' ? $redis->lrange($key, 0, 499) : $redis->zrange($key, 0, 499);
            $counts[$state] = count(array_filter($values, fn ($v) => str_contains($v, $attachment)));
        }
        $failures = DB::table('failed_jobs')->where('payload', 'like', '%'.$attachment.'%')->get(['id', 'exception']);
        $errors = $failures->map(function ($row) {
            $error = strtolower($row->exception);
            return match (true) {
                str_contains($error, 'unable to read') || str_contains($error, 'file') && str_contains($error, 'permission denied') => 'worker cannot read invoice attachment',
                str_contains($error, 'unable to open path') || str_contains($error, 'unable to find') => 'worker cannot open invoice attachment',
                str_contains($error, 'smtp') || str_contains($error, 'transportexception') => 'SMTP transport rejected the email',
                default => strtok($row->exception, ':'),
            };
        });
        if ($mode === 'retire-failed') {
            if ($failures->count() !== 1 || array_sum($counts) !== 0 || is_readable(Storage::disk('local')->path($doc->file_path))) {
                throw new RuntimeException('Could not isolate the single failed test job.');
            }
            DB::transaction(function () use ($failures, $lead) {
                DB::table('failed_jobs')->where('id', $failures->sole()->id)->delete();
                MessageLog::where('recipient_type', 'lead')->where('recipient_id', $lead->id)
                    ->where('status', MessageLog::STATUS_QUEUED)
                    ->update(['status' => MessageLog::STATUS_FAILED, 'failed_at' => now(), 'error_message' => 'Staging QA attachment access failure.']);
            });
            echo "Retired the failed synthetic email job so it cannot be retried.\n";
            exit;
        }
        $path = Storage::disk('local')->path($doc->file_path);
        echo json_encode(['queue' => $queue, 'scoped_jobs' => $counts, 'scoped_failures' => $errors,
            'local_php_can_read' => is_readable($path),
            'directory_mode' => is_dir(dirname($path)) ? decoct(fileperms(dirname($path)) & 0777) : null,
            'mail_status' => MessageLog::where('recipient_type','lead')->where('recipient_id',$lead->id)->pluck('status'),
        ], JSON_THROW_ON_ERROR)."\n";
        exit;
    }
    if ($mode !== 'audit' || ! $lead) {
        throw new RuntimeException('Invalid audit or missing synthetic fixture.');
    }
    $docs = LeadDocument::where('lead_id', $lead->id)->where('invoice_number', $number)->get();
    $drafts = CaseInvoiceDraft::where('lead_id', $lead->id)->get();
    $logs = MessageLog::where('recipient_type', 'lead')->where('recipient_id', $lead->id)->get();
    $invoice = $docs->first();

    echo json_encode([
        'migrated' => true,
        'queueDriver' => config('queue.default'),
        'mailTransport' => config('mail.default'),
        'errorCategory' => $logs->map(function ($log) {
            $message = strtolower((string) $log->error_message);
            return match (true) {
                str_contains($message, 'permission denied') => 'permission denied',
                str_contains($message, 'file') || str_contains($message, 'attachment') => 'attachment file error',
                str_contains($message, 'smtp') => 'smtp error',
                $message === '' => null,
                default => 'other mail error',
            };
        }),
        'number' => $number,
        'drafts' => $drafts->whereNull('sent_at')->count(),
        'issued' => $docs->count(),
        'documentId' => $invoice?->id,
        'receivables' => FinanceReceivable::where('lead_id', $lead->id)->count(),
        'emails' => $logs->where('channel', MessageLog::CHANNEL_EMAIL)->count(),
        'statuses' => $logs->where('channel', MessageLog::CHANNEL_EMAIL)->pluck('status')->values(),
        'recipients' => $logs->where('channel', MessageLog::CHANNEL_EMAIL)->pluck('recipient_address')->values(),
        'total' => $invoice?->invoice_total,
        'pdfHash' => $invoice && Storage::disk('local')->exists($invoice->file_path)
            ? hash('sha256', Storage::disk('local')->get($invoice->file_path)) : null,
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR, 'Invoice staging fixture failed in '.$mode.' ('.$exception::class.").\n");
    exit(1);
}
