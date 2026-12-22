<?php

namespace App\Services;

use App\Models\Lead;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class UnifiedCrmAgreementServices
{
    public function __construct(private UnifiedCrmChecklist $checklist) {}

    public function available(Lead $lead): array
    {
        return [...$this->checklist->linkedServices($lead), 'Shared'];
    }

    public function defaults(Lead $lead, string $type): array
    {
        $suggested = match (true) {
            str_starts_with($type, 'english') => ['English'],
            $type === 'consultancy_english_100' => ['Education', 'English'],
            $type === 'engagement:written_agreement' => ['Immigration'],
            default => ['Education', 'Immigration'],
        };

        return array_values(array_intersect($suggested, $this->available($lead))) ?: ['Shared'];
    }

    public function validate(Lead $lead, array $input, array $previous = []): array
    {
        $allowed = array_unique([...$this->available($lead), ...$previous]);
        $services = validator($input, [
            'services' => 'required|array|list|min:1|max:4',
            'services.*' => ['string', 'distinct', Rule::in($allowed)],
        ])->validate()['services'];
        abort_if(count($services) > 1 && in_array('Shared', $services, true), 422, 'Choose Shared or specific services.');

        return array_values(array_intersect($allowed, $services));
    }

    public function decorate(array $rows): array
    {
        $links = [];
        foreach (['document', 'agreement'] as $type) {
            $ids = [];
            foreach ($rows as $row) {
                if (str_starts_with($row['serviceKey'], $type.'-')) {
                    $ids[] = (int) explode('-', $row['serviceKey'])[1];
                }
            }
            $column = $type.'_id';
            if ($ids) {
                foreach (DB::table('crm_agreement_services')->whereIntegerInRaw($column, $ids)->orderBy('service')->get() as $link) {
                    $links[$type.'-'.$link->$column][] = $link->service;
                }
            }
        }
        foreach ($rows as $index => $row) {
            $rows[$index]['services'] = $links[$row['serviceKey']] ?? $row['services'];
        }

        return $rows;
    }

    public function save(Lead $lead, string $key, array $services): void
    {
        if ($key === 'review') {
            $lead->consultancy_review = [...$lead->consultancy_review, 'crm_services' => $services];
            $lead->saveQuietly();
            return;
        }
        [$type, $id] = explode('-', $key);
        $column = match ($type) {
            'document' => 'document_id',
            'agreement' => 'agreement_id',
        };
        DB::table('crm_agreement_services')->where($column, $id)->delete();
        DB::table('crm_agreement_services')->insert(array_map(
            fn ($service) => [$column => $id, 'service' => $service], $services
        ));
    }
}
