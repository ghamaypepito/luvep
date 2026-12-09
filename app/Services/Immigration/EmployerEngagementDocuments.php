<?php

namespace App\Services\Immigration;

use App\Models\ActivityLog;
use App\Models\ImmigrationEmployer;
use App\Models\ImmigrationEmployerDocument;
use App\Models\ImmigrationEmployerDocumentDraft;
use App\Models\ImmigrationEmployerEngagement;
use App\Models\ImmigrationJobCheck;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\StreamReader;

final class EmployerEngagementDocuments
{
    public const DISK = 'employer_private';

    public function snapshot(ImmigrationJobCheck|ImmigrationEmployer $target, array $settings, ?array $pricing = null): array
    {
        $adviser = User::findOrFail($settings['adviser_id']);
        if (! $adviser->is_active || ! $adviser->holdsCurrentLicence()
            || ! ($adviser->isAdmin() || $adviser->hasAnyRole(['immigration', ...User::IMMIGRATION_ROLES]))) {
            throw ValidationException::withMessages(['adviser_id' => 'Choose an active adviser with a current IAA licence.']);
        }
        $job = $target instanceof ImmigrationJobCheck ? $target : null;
        $pricing ??= $job?->engagement_pricing;
        if (! $pricing) {
            throw ValidationException::withMessages(['engagement' => 'Save the fee draft before preparing the documents.']);
        }

        return [
            'employer_name' => ($job?->employer ?? $target)->legal_name,
            'role_title' => $job?->role_title,
            'adviser_name' => $adviser->name,
            'adviser_licence' => $adviser->iaa_licence_number,
            'issued_date' => $settings['issued_date'],
            'due_date' => $settings['due_date'],
            'pricing' => $pricing,
            'totals' => ImmigrationJobCheck::calculateEngagementTotals($pricing),
            'company' => InvoiceGenerator::COMPANY,
            'bank' => InvoiceGenerator::BANK,
        ];
    }

    public function render(string $document, array $snapshot, string $number): string
    {
        $logo = resource_path('assets/Immigration/dimmigration-logo-pdf.png');

        return Pdf::loadView('employer-engagement.'.$document, [
            'record' => $snapshot,
            'number' => $number,
            'logo' => is_file($logo) ? 'data:image/png;base64,'.base64_encode(file_get_contents($logo)) : null,
        ])->setPaper('a4')->output();
    }

    public function issue(Builder $writableJobs, int $id, array $settings, User $staff, ?array $reviewedSnapshot = null, bool $withInvoice = true): ImmigrationEmployerEngagement
    {
        $written = [];
        try {
            return DB::transaction(function () use ($writableJobs, $id, $settings, $staff, $reviewedSnapshot, $withInvoice, &$written) {
                $target = $writableJobs->lockForUpdate()->findOrFail($id);
                $current = $target->engagements()->first();
                $snapshot = $reviewedSnapshot ?? $this->snapshot($target, $settings);
                $job = $target instanceof ImmigrationJobCheck ? $target : null;
                // A double submission of the same data must not issue a new invoice.
                if ($current && $current->snapshot == $snapshot && (bool) $current->invoice_document_id === $withInvoice) {
                    return $current;
                }
                if ($current) {
                    throw ValidationException::withMessages(['engagement' => $job
                        ? 'Documents have already been issued for this Job Check.'
                        : 'Documents have already been issued for this employer.']);
                }
                $pack = $target->engagements()->create(['snapshot' => $snapshot, 'issued_by' => $staff->id]);
                $agreement = $this->render('agreement', $snapshot, $pack->invoiceNumber());
                $invoice = $withInvoice ? $this->render('invoice', $snapshot, $pack->invoiceNumber()) : null;
                $pack->update([
                    'agreement_sha256' => hash('sha256', $agreement),
                    'agreement_document_id' => $this->storePdf($target, $staff, 'engagement', $pack->invoiceNumber().'-engagement.pdf', $agreement, $written),
                    'invoice_document_id' => $invoice === null ? null : $this->storePdf($target, $staff, 'invoice', $pack->invoiceNumber().'-invoice.pdf', $invoice, $written),
                ]);
                $job?->update([
                    'details' => array_replace($job->details ?? [], ['engagement_status' => 'sent']),
                    'engagement_pricing' => $snapshot['pricing'],
                ]);
                ActivityLog::record('immigration_employer.engagement_issued', ['properties' => [
                    'employer_id' => $job?->employer_id ?? $target->id, 'job_check_id' => $job?->id, 'engagement_id' => $pack->id,
                ]]);

                return $pack;
            });
        } catch (\Throwable $error) {
            Storage::disk(self::DISK)->delete($written);
            throw $error;
        }
    }

    public function sign(ImmigrationEmployerEngagement $pack, User $employerUser, ?string $reviewedHash, array $signature): void
    {
        $data = $signature['signature_data'];
        $image = preg_match('~^data:image/(png|jpeg);base64,([A-Za-z0-9+/=]+)$~D', $data, $matches)
            ? base64_decode($matches[2], true) : false;
        $info = $image ? @getimagesizefromstring($image) : false;
        if (! $info || max($info[0], $info[1]) > 2048 || $info['mime'] !== 'image/'.$matches[1]
            || ! @imagecreatefromstring($image)) {
            throw ValidationException::withMessages(['signature_data' => 'Use a valid PNG or JPEG signature up to 2048 pixels.']);
        }

        $written = [];
        try {
            DB::transaction(function () use ($pack, $employerUser, $reviewedHash, $signature, &$written) {
                $target = $pack->job_check_id
                    ? ImmigrationJobCheck::where('employer_id', $employerUser->immigration_employer_id)->lockForUpdate()->findOrFail($pack->job_check_id)
                    : ImmigrationEmployer::lockForUpdate()->findOrFail($employerUser->immigration_employer_id);
                $job = $target instanceof ImmigrationJobCheck ? $target : null;
                $current = $target->engagements()->findOrFail($pack->id);
                if ($current->signed_at) {
                    throw ValidationException::withMessages(['engagement' => 'This engagement has already been signed.']);
                }
                $issued = $this->bytes($current->agreement_document_id);
                if (! $reviewedHash || ! $current->agreement_sha256 || ! hash_equals($current->agreement_sha256, $reviewedHash)
                    || ! hash_equals(hash('sha256', $issued), $reviewedHash)) {
                    throw ValidationException::withMessages(['engagement' => 'Open the issued agreement and review it before signing.']);
                }
                $signedAt = now();
                $confirmation = Pdf::loadView('employer-engagement.signature', [
                    'name' => $signature['signer_name'],
                    'title' => $signature['signer_title'],
                    'company' => $current->snapshot['employer_name'],
                    'number' => $current->invoiceNumber(),
                    'signedAt' => $signedAt->copy()->tz('Pacific/Auckland')->format('j M Y, H:i T'),
                    'signature' => $signature['signature_data'],
                    'hash' => $reviewedHash,
                ])->setPaper('a4')->output();

                $pdf = new Fpdi;
                $pdf->SetAutoPageBreak(false);
                foreach ([$issued, $confirmation] as $source) {
                    $pages = $pdf->setSourceFile(StreamReader::createByString($source));
                    for ($page = 1; $page <= $pages; $page++) {
                        $template = $pdf->importPage($page);
                        $size = $pdf->getTemplateSize($template);
                        $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
                        $pdf->useTemplate($template);
                    }
                }
                $current->update([
                    'signed_at' => $signedAt,
                    'signed_by' => $employerUser->id,
                    'signed_document_id' => $this->storePdf($target, $employerUser, 'engagement', $current->invoiceNumber().'-engagement-signed.pdf', $pdf->Output('S'), $written),
                ]);
                $job?->update(['details' => array_replace($job->details ?? [], ['engagement_status' => 'signed'])]);
                ActivityLog::record('immigration_employer.engagement_signed', ['properties' => [
                    'employer_id' => $job?->employer_id ?? $target->id, 'engagement_id' => $current->id,
                    'signer_name' => $signature['signer_name'], 'signer_title' => $signature['signer_title'], 'agreement_sha256' => $reviewedHash,
                ]]);
            });
        } catch (\Throwable $error) {
            Storage::disk(self::DISK)->delete($written);
            throw $error;
        }
    }

    public function issueStandaloneInvoice(ImmigrationJobCheck|ImmigrationEmployer $target, ImmigrationEmployerDocumentDraft $draft, User $staff): void
    {
        $written = [];
        try {
            DB::transaction(function () use ($target, $draft, $staff, &$written) {
                $number = $draft->invoiceNumber();
                $bytes = $this->render('invoice', $draft->snapshot, $number);
                $draft->update(['invoice_document_id' => $this->storePdf($target, $staff, 'invoice', $number.'-invoice.pdf', $bytes, $written)]);
            });
        } catch (\Throwable $error) {
            Storage::disk(self::DISK)->delete($written);
            throw $error;
        }
    }

    public function bytes(?int $documentId): string
    {
        $document = ImmigrationEmployerDocument::findOrFail($documentId);
        $disk = Storage::disk(self::DISK);
        abort_unless($disk->exists($document->storage_path), 404);

        return $disk->get($document->storage_path);
    }

    private function storePdf(ImmigrationJobCheck|ImmigrationEmployer $target, User $actor, string $category, string $name, string $bytes, array &$written): int
    {
        $job = $target instanceof ImmigrationJobCheck ? $target : null;
        $employerId = $job?->employer_id ?? $target->id;
        $path = $employerId.'/engagement/'.Str::uuid().'.pdf';
        $written[] = $path;
        if (! Storage::disk(self::DISK)->put($path, $bytes)) {
            throw new \RuntimeException('Could not store the employer PDF.');
        }

        return ImmigrationEmployerDocument::create([
            'employer_id' => $employerId, 'job_check_id' => $job?->id, 'uploaded_by' => $actor->id,
            'category' => $category, 'original_name' => $name, 'storage_path' => $path,
        ])->id;
    }
}
