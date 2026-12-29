<?php

namespace App\Services\Immigration;

use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\ResidentIntake;
use App\Support\IntakeUploadTypes;
use App\Support\SmcIntakeDocuments;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;

/**
 * Surfaces applicant uploads that were captured *outside* the LeadDocument
 * table into a case's Documents tab.
 *
 * Two legacy upload paths never created LeadDocument rows, so their files
 * silently missed the case profile:
 *   1. Resident intakes store files on the intake as `document_files`
 *      (local disk, resident-intakes/{id}/…).
 *   2. Free-assessment / education-enrolment uploads land in the Lead's
 *      `education_notes['uploaded_files']` (public disk, enrolment-docs/…),
 *      plus a standalone `passport_pdf`.
 *
 * Each migrate call is idempotent — a file already linked to the lead (same
 * file_path) is skipped — so it is safe to re-run.
 */
class IntakeDocumentMigrator
{
    private const LABELS = [
        'passport' => 'Passport',
        'visa_copies' => 'NZ visa copies',
        'contracts' => 'Employment contracts + JD',
        'payslips' => 'Payslips',
        'ird_summary' => 'IRD summary of earnings',
        'education_certs' => 'Education certificates',
        'cv' => 'CV',
        'diploma' => 'Diploma',
        'transcript' => 'Transcript',
        'other' => 'Other supporting documents',
    ];

    // ── Resident intake uploads (document_files, local disk) ────────────────

    public static function fromResidentIntake(ResidentIntake $intake, Lead $lead): int
    {
        return self::migratePaths($lead, self::normalize($intake->document_files), 'local', SmcIntakeDocuments::labels());
    }

    public static function residentFileCount(ResidentIntake $intake): int
    {
        return self::countPaths(self::normalize($intake->document_files));
    }

    // ── Work intake uploads (document_files, local disk) ────────────────────

    public static function fromWorkIntake(\App\Models\WorkIntake $intake, Lead $lead): int
    {
        return self::migratePaths($lead, self::normalize($intake->document_files), 'local');
    }

    /**
     * Generic private-disk document_files carry-over for any intake that has the
     * shared document tab (Student / Visitor / Family — same shape as Resident).
     */
    public static function fromIntake($intake, Lead $lead): int
    {
        return self::migratePaths($lead, self::normalize($intake->document_files ?? null), 'local');
    }

    // ── Lead-level uploads (education_notes.uploaded_files + passport, public) ─

    public static function fromLeadUploads(Lead $lead): int
    {
        return self::migratePaths($lead, self::leadPaths($lead), 'public');
    }

    public static function leadUploadCount(Lead $lead): int
    {
        return self::countPaths(self::leadPaths($lead));
    }

    public static function fromFreeAssessmentFiles(Lead $lead, array $map): int
    {
        return self::migratePaths($lead, $map, 'local');
    }

    public static function placeFreeAssessmentFiles(Lead $lead): void
    {
        DB::transaction(function () use ($lead) {
            $case = Lead::immigrationCase()->whereKey($lead->id)->lockForUpdate()->firstOrFail();
            if ($case->assessment_id) {
                // This case already belongs to a different assessment context.
                return;
            }
            $map = $case->documents()->whereIn('checklist_key', array_keys(IntakeUploadTypes::groups()))
                ->where('file_path', 'like', "lead-documents/{$case->id}/assessment-uploads/%")
                ->get()->groupBy('checklist_key')->map(fn ($documents) => $documents->pluck('file_path')->all())->all();
            self::repair($case, $map, 'local', true);
        });
    }

    /** Repair only files whose path and original upload category still match the source. */
    public static function repair(Lead $lead, array $files, string $disk, bool $apply): array
    {
        $map = self::normalize($files);
        $checklist = new IntakeUploadChecklist($lead);
        $result = ['matched' => 0, 'review' => 0];
        foreach ($map as $key => $paths) {
            $paths = array_values(array_unique($paths));
            foreach ($paths as $path) {
                $documents = $lead->documents()->where('file_path', $path)->get();
                $document = $documents->count() === 1 ? $documents->first() : null;
                if ($document && $checklist->contains($document->checklist_key)) {
                    continue;
                }
                $target = $checklist->target($key, $path, count($paths));
                if (! $target || ! $document || ! $checklist->canClassify($document)
                    || ($document->checklist_key !== null && $document->checklist_key !== $key)
                    || ! Storage::disk($disk)->exists($path)
                    || $lead->documents()->whereNull('dependent_id')->whereIn('checklist_key', $target)->exists()) {
                    $result['review']++;

                    continue;
                }
                if ($apply) {
                    $document->update(['checklist_key' => $target[0]]);
                }
                $result['matched']++;
            }
        }

        return $result;
    }

    /** [key => [paths...]] of every non-LeadDocument file recorded on the lead. */
    public static function leadPaths(Lead $lead): array
    {
        $notes = $lead->education_notes;
        $out = self::normalize(is_array($notes) ? ($notes['uploaded_files'] ?? []) : []);

        if (! empty($lead->passport_pdf) && is_string($lead->passport_pdf)) {
            $out['passport'] = array_merge($out['passport'] ?? [], [$lead->passport_pdf]);
        }

        return $out;
    }

    // ── Shared helpers ──────────────────────────────────────────────────────

    /** Coerce a stored files value into [key => [paths...]]. */
    private static function normalize($files): array
    {
        if (! is_array($files) || $files === []) {
            return [];
        }
        $out = [];
        foreach ($files as $key => $paths) {
            $out[$key] = array_values(array_filter((array) $paths, fn ($p) => is_string($p) && $p !== ''));
        }

        return $out;
    }

    private static function countPaths(array $map): int
    {
        return collect($map)->reduce(fn ($n, $paths) => $n + count((array) $paths), 0);
    }

    private static function migratePaths(Lead $lead, array $map, string $disk, array $extraLabels = []): int
    {
        if ($map === []) {
            return 0;
        }

        return DB::transaction(function () use ($lead, $map, $disk, $extraLabels) {
            $lockedLead = Lead::whereKey($lead->id)->lockForUpdate()->firstOrFail();

            return self::createDocuments($lockedLead, $map, $disk, $extraLabels);
        });
    }

    private static function createDocuments(Lead $lead, array $map, string $disk, array $extraLabels): int
    {
        $created = 0;
        $extraLabels += IntakeUploadTypes::labels();
        $checklist = new IntakeUploadChecklist($lead);
        foreach ($map as $key => $paths) {
            $paths = array_values(array_unique($paths));
            foreach ($paths as $path) {
                if (LeadDocument::where('lead_id', $lead->id)->where('file_path', $path)->exists()) {
                    continue;
                }
                $onDisk = Storage::disk($disk)->exists($path);
                $ext = pathinfo($path, PATHINFO_EXTENSION) ?: 'pdf';
                $label = $extraLabels[$key] ?? self::LABELS[$key] ?? ucwords(str_replace(['_', '-'], ' ', (string) $key));
                $isFreeAssessmentUpload = str_starts_with($path, "lead-documents/{$lead->id}/assessment-uploads/");
                $pendingCase = $isFreeAssessmentUpload && (! $lead->is_immigration_case || $lead->assessment_id);
                $target = $onDisk && ! $pendingCase ? $checklist->target($key, $path, count($paths)) : null;
                $occupied = $target && $lead->documents()->whereNull('dependent_id')->whereIn('checklist_key', $target)->exists();
                $destination = $target && ! $occupied ? $target[0] : null;
                $unmatchedKey = is_string($key) && ! $checklist->contains($key) ? $key : null;

                LeadDocument::create([
                    'lead_id' => $lead->id,
                    'checklist_key' => $destination ?? $unmatchedKey,
                    'original_name' => $label.'.'.$ext,
                    'file_path' => $path,
                    'mime' => $onDisk ? (Storage::disk($disk)->mimeType($path) ?: 'application/octet-stream') : 'application/octet-stream',
                    'size' => $onDisk ? (int) Storage::disk($disk)->size($path) : 0,
                    'status' => LeadDocument::STATUS_SUBMITTED,
                    'source' => LeadDocument::SOURCE_UPLOAD,
                ]);
                $created++;
            }
        }

        return $created;
    }
}
