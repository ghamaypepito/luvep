<?php

namespace App\Services\Immigration;

use App\Models\Lead;
use App\Models\LeadDocument;
use App\Support\IntakeUploadTypes;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Maps typed uploads to this case's actual checklist, without guessing from filenames. */
class IntakeUploadChecklist
{
    private const EQUIVALENTS = [
        'passport' => ['passport', 'passport_pdf', 'identity.passport', 'identity.passport_pdf'],
        'cv' => ['cv', 'resume', 'employment.cv', 'qualifications.cv'],
        'contracts' => ['contracts', 'employment_agreement'],
        'education_certs' => ['education_certs', 'education_certificates', 'qualifications.education_certificates'],
        'visa_copies' => ['visa_copies', 'nz_visa_copies', 'identity.nz_visa_copies'],
    ];

    private const APPLICANT_TYPES = [
        'passport_pdf' => ['passport', 'passport_pdf', 'identity.passport', 'identity.passport_pdf'],
        'passport_bio_page' => ['passport_bio_page', 'identity.passport_bio_page'],
        'face_image' => ['face_image', 'face_image_jpg', 'identity.face_image', 'identity.face_image_jpg'],
        'current_nz_visa' => ['current_nz_visa', 'applicant_nz_visa', 'current_visa'],
        'police_certificate' => ['police_certificate', 'police_clearance', 'police_nbi_clearance'],
    ];

    private const SPONSOR_TYPES = [
        'passport_pdf' => ['sponsor_passport'],
        'current_nz_visa' => ['sponsor_visa', 'sponsor_nz_visa', 'sponsor_sv_visa'],
        'birth_certificate' => ['sponsor_birth_certificate'],
    ];

    private array $items;

    private array $hidden;

    public function __construct(Lead $lead)
    {
        $resolver = new CaseChecklistService;
        $this->items = array_map($resolver->itemKeys(...), $resolver->forCase($lead));
        $this->hidden = (array) $lead->hidden_track_documents;
    }

    public function contains(?string $key): bool
    {
        foreach ($this->items as $keys) {
            if (in_array($key, $keys, true)) {
                return true;
            }
        }

        return false;
    }

    /** First value is the canonical key, remaining values are its aliases. */
    public function target(string|int $key, string $path, int $filesInCategory): ?array
    {
        if ($group = IntakeUploadTypes::groups()[$key] ?? null) {
            return $this->typedTarget($group, $filesInCategory);
        }
        if (! is_string($key) || in_array($key, ['other', 'svf', 'rfi', 'recent_visa'], true)
            || ($key === 'passport' && ($filesInCategory !== 1 || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'pdf'))) {
            return null;
        }

        $equivalents = self::EQUIVALENTS[$key] ?? [$key];
        $matches = array_values(array_filter($this->items, fn (array $keys) =>
            array_intersect($keys, $equivalents) && ! array_intersect($keys, $this->hidden)));

        return count($matches) === 1 ? $matches[0] : null;
    }

    private function typedTarget(array $group, int $filesInCategory): ?array
    {
        ['owner' => $owner, 'type' => $type] = $group;
        if ($type === 'other' || ($filesInCategory !== 1
                && in_array($type, ['passport_pdf', 'passport_bio_page', 'face_image', 'current_nz_visa'], true))) {
            return null;
        }

        $candidates = match ($owner) {
            'applicant' => self::APPLICANT_TYPES[$type] ?? self::EQUIVALENTS[$type] ?? [$type],
            'sponsor' => self::SPONSOR_TYPES[$type] ?? [],
            default => [],
        };
        $matches = array_values(array_filter($this->items, fn (array $keys) =>
            in_array($keys[0], $candidates, true) && ! array_intersect($keys, $this->hidden)));

        return count($matches) === 1 ? $matches[0] : null;
    }

    public function canClassify(LeadDocument $document): bool
    {
        return ! $document->dependent_id && ! $document->request_id
            && $document->source === LeadDocument::SOURCE_UPLOAD && blank($document->source_variant)
            && ! in_array($document->checklist_key, [...$this->hidden, 'svf', 'rfi', 'recent_visa'], true);
    }

    public static function assign(Lead $case, int $documentId, string $key): void
    {
        DB::transaction(function () use ($case, $documentId, $key) {
            $lead = Lead::whereKey($case->id)->lockForUpdate()->firstOrFail();
            abort_unless($lead->is_immigration_case, 404);
            if ($lead->assessment_id) {
                $assessment = $lead->assessment;
                $intake = $assessment?->intakeable;
                if (! $intake || (new AssessmentCaseLink)->resolve($intake, $assessment)['case_id'] !== $lead->id) {
                    throw ValidationException::withMessages(['document' => 'Support must verify the linked assessment before assigning this document.']);
                }
            }

            $document = $lead->documents()->whereKey($documentId)->lockForUpdate()->firstOrFail();
            $checklist = new self($lead);
            if (! $checklist->canClassify($document)) {
                throw ValidationException::withMessages(['document' => 'This upload cannot be reassigned.']);
            }

            foreach ($checklist->items as $keys) {
                if ($keys[0] !== $key || array_intersect($keys, [...$checklist->hidden, 'svf', 'rfi', 'recent_visa'])) {
                    continue;
                }
                if (in_array($document->checklist_key, $keys, true)) {
                    throw ValidationException::withMessages(['checklist_key' => 'Choose a different checklist item.']);
                }
                if ($lead->documents()->whereNull('dependent_id')->whereIn('checklist_key', $keys)->exists()) {
                    throw ValidationException::withMessages(['checklist_key' => 'This item already has a file. Review the existing upload first.']);
                }
                $document->update(['checklist_key' => $key]);

                return;
            }

            throw ValidationException::withMessages(['checklist_key' => 'Choose an available checklist item for this case.']);
        });
    }
}
