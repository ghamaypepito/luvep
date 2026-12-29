<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UnifiedCrmChecklist
{
    public const CRM_FILE_SERVICES = [
        'crm-preview:education' => 'Education', 'crm-preview:immigration' => 'Immigration',
        'crm-preview:shared' => 'Shared contact', 'crm-upload' => 'Shared contact',
    ];

    public const ITEMS = [
        'under_review' => 'Under Review', 'accepted' => 'Accepted', 'needs_attention' => 'Required Attention',
    ];

    public const GROUPS = [
        'pending' => 'Awaiting upload', 'in_review' => 'Submitted',
        'verified' => 'Verified', 'revisions_needed' => 'Revisions needed',
    ];

    public function linkedServices(Lead $lead): array
    {
        return array_keys(array_filter([
            'Education' => $lead->is_student,
            'Immigration' => $lead->is_immigration_case || in_array($lead->education_stage, Lead::EDUCATION_STAGES_IMMIGRATION, true),
            'English' => $lead->is_english_student,
            'Accommodation' => $lead->is_accommodation_client,
        ]));
    }

    // Keep all known attachment keys available for All files and historical previews.
    // Only the active subset below is eligible for new reviews and links.
    public function catalog(Lead $lead): array
    {
        $sections = collect(config('lead_document_checklist.sections'))->keyBy('key')->all();
        foreach ($lead->custom_documents ?? [] as $entry) {
            $name = ($entry['section'] ?? '') ?: 'Additional Documents';
            $key = array_search($name, array_column($sections, 'section', 'key'), true);
            if ($key === false) {
                $key = 'lead_custom_'.strtolower(preg_replace('/\W+/', '_', $name));
                $sections[$key] ??= ['key' => $key, 'section' => $name, 'items' => []];
            }
            $sections[$key]['items'][] = ['id' => $entry['key'], 'name' => $entry['name']];
        }

        $scope = [
            'personal' => 'Shared',
            'academic' => 'Education',
            'immigration_forms' => 'Immigration',
            'employment_applicant' => 'Immigration',
            'employment_sponsor' => 'Immigration',
            'partner' => 'Immigration',
            'partnership_proofs' => 'Immigration',
            'additional' => 'Shared',
            'agreements' => 'Agreements',
        ];
        foreach ($sections as $key => &$section) {
            $group = $section['group'] = $scope[$key] ?? 'Shared';
            foreach ($section['items'] as &$item) {
                // Custom requirements inherit their folder. Free-form folders stay on the contact.
                $item['services'] = match ($item['id']) {
                    'agree.proposal' => ['Education'],
                    'agree.consultancy' => ['Education', 'Immigration'],
                    'agree.engagement_english' => ['English'],
                    'acad.english_test' => ['Education', 'English'],
                    'add.previous_visas' => ['Immigration'],
                    'add.other_certs' => ['Education', 'Immigration'],
                    default => match ($group) {
                        'Shared', 'Agreements' => [],
                        default => [$group],
                    },
                };
            }
            unset($item);
        }
        unset($section);

        return $sections;
    }

    public function sections(Lead $lead): array
    {
        $linked = $this->linkedServices($lead);
        $sections = [];
        $seen = [];
        foreach ($this->catalog($lead) as $key => $section) {
            $group = $section['group'];
            $items = [];
            foreach ($section['items'] as $item) {
                $id = $item['id'];
                $services = $item['services'];
                $applies = array_values(array_intersect($services, $linked));
                if (($services && ! $applies) || isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $item['services'] = $applies;
                $items[] = $item;
            }
            if (! $items) {
                continue;
            }
            if ($key === 'academic' && ! in_array('Education', $linked, true)) {
                $group = 'English';
                $section['section'] = 'English test results';
            }
            if ($key === 'additional' && ! collect($items)->contains(fn ($item) => ! $item['services'])) {
                $group = in_array('Immigration', $linked, true) ? 'Immigration' : 'Education';
            }
            $section['group'] = $group;
            $section['items'] = $items;
            $sections[$key] = $section;
        }

        foreach ($sections as $key => &$section) {
            $review = $lead->section_verifications[$key] ?? [];
            $section['status'] = $review['status'] ?? 'pending';
            $section['reviewer'] = $review['verified_by'] ?? $review['reviewed_by'] ?? null;
            foreach ($section['items'] as &$item) {
                $saved = $lead->document_checklist[$item['id']] ?? [];
                $item['status'] = $saved['status'] ?? null;
                $item['reviewer'] = $saved['reviewed_by'] ?? null;
                $item['notes'] = $saved['notes'] ?? null;
            }
            unset($item);
        }

        return $sections;
    }

    // Keep the original key for legacy Luvep screens. Extra links reuse the same file.
    public function extraKeys(Lead $lead): array
    {
        return DB::table('crm_document_links')
            ->whereIn('document_id', $lead->documents()->select('id'))
            ->get()->mapToGroups(fn ($link) => [$link->document_id => $link->checklist_key])->toArray();
    }

    public function hasAttachment(Lead $lead, string $key): bool
    {
        return $lead->documents()->where(fn ($query) => $query->where('checklist_key', $key)
            ->orWhereIn('id', DB::table('crm_document_links')->select('document_id')->where('checklist_key', $key)))
            ->exists();
    }

    // Caller locks the lead so unrelated reviews in the same JSON column survive.
    public function change(Lead $lead, User $user, array $input, UnifiedCrmLeadActivity $activity): ?array
    {
        $sections = $this->sections($lead);
        $group = $input['kind'] === 'section';
        $key = $input['key'];
        $target = $group ? ($sections[$key] ?? null) : collect($sections)->pluck('items')->flatten(1)->firstWhere('id', $key);
        if (! $target) {
            throw ValidationException::withMessages(['key' => 'This requirement is unavailable. Refresh Documents.']);
        }
        $name = $group ? $target['section'] : $target['name'];
        $current = $target['status'];
        abort_if($current !== $input['previous'], 409, 'The status changed. Reload the contact before saving.');
        $column = $group ? 'section_verifications' : 'document_checklist';
        $records = $lead->$column ?? [];
        $entry = $records[$key] ?? [];
        $labels = $group ? self::GROUPS : self::ITEMS;
        $default = $group ? 'Awaiting upload' : ($this->hasAttachment($lead, $key) ? 'Submitted' : 'Pending');
        $old = $labels[$current] ?? ($current ? ucfirst(str_replace('_', ' ', $current)) : $default);

        if (in_array($input['kind'], ['link', 'unlink'], true)) {
            $file = $lead->documents()->whereKey($input['file'])->whereIn('source_variant', array_keys(self::CRM_FILE_SERVICES))
                ->lockForUpdate()->firstOrFail();
            $link = ['document_id' => $file->id, 'checklist_key' => $key];
            if ($input['kind'] === 'unlink') {
                // Never promote another link into the original client-facing slot.
                if ($file->checklist_key === $key) {
                    $file->checklist_key = null;
                    $file->saveQuietly();
                } elseif (! DB::table('crm_document_links')->where($link)->delete()) {
                    abort(409, 'This file is no longer linked. Refresh Documents.');
                }

                $changes = [['label' => 'Requirement', 'old' => $name, 'new' => 'Unlinked']];
                if (! $this->hasAttachment($lead, $key)) {
                    unset($entry['status'], $entry['reviewed_by'], $entry['reviewed_at']);
                    if ($entry) {
                        $records[$key] = $entry;
                    } else {
                        unset($records[$key]);
                    }
                    $lead->document_checklist = $records;
                    $lead->saveQuietly();
                    $changes[] = ['label' => 'Status', 'old' => $old, 'new' => 'Pending'];
                }

                return $activity->fileChanged($file, 'lead.crm_document_unlinked', $changes);
            }
            if ($file->checklist_key === $key || DB::table('crm_document_links')->where($link)->exists()) {
                throw ValidationException::withMessages(['file' => 'This file is already linked to this requirement.']);
            }
            $additional = $file->checklist_key !== null;
            if ($additional) {
                DB::table('crm_document_links')->insert($link);
            } else {
                $file->checklist_key = $key;
                $file->saveQuietly();
            }
            $changes = [['label' => $additional ? 'Additional requirement' : 'Requirement', 'old' => 'Unlinked', 'new' => $name]];
            if (! $current && $default === 'Pending') {
                $changes[] = ['label' => 'Status', 'old' => 'Pending', 'new' => 'Submitted'];
            }

            return $activity->fileChanged($file, 'lead.crm_document_linked', $changes);
        }

        $status = $input['status'];
        if ($current === $status) {
            return null;
        }
        $entry['status'] = $status;
        $entry['reviewed_by'] = $user->name;
        $entry['reviewed_at'] = now()->toIso8601String();
        if ($group) {
            unset($entry['verified_at'], $entry['verified_by'], $entry['verified_by_id']);
            if ($status === 'verified') {
                $entry['verified_at'] = $entry['reviewed_at'];
                $entry['verified_by'] = $user->name;
                $entry['verified_by_id'] = $user->id;
            }
        }
        $records[$key] = $entry;
        $lead->$column = $records;
        $lead->saveQuietly();

        return $activity->documentReviewed($lead, $group, $key, $name, $old, $labels[$status] ?? $default);
    }
}
