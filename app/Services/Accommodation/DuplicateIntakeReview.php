<?php

namespace App\Services\Accommodation;

use App\Models\AccommodationHomeEnquiry;
use App\Models\EoiSubmission;
use App\Models\Tenant;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;

class DuplicateIntakeReview
{
    private const FIELDS = [
        'name' => 'Same name',
        'email' => 'Same email',
        'phone' => 'Same phone',
    ];

    private function record(string $kind, object $row): array
    {
        return match ($kind) {
            'tenant' => [
                'key' => 'tenant-'.$row->id, 'label' => 'Tenant',
                'name' => $row->display_name, 'email' => $row->email, 'phone' => $row->phone,
                'url' => route('portal.accommodation.tenants.show', $row, false),
            ],
            'application' => [
                'key' => 'application-'.$row->id, 'label' => 'Application',
                'name' => $row->full_legal_name, 'email' => $row->email, 'phone' => $row->mobile,
                'url' => route('portal.accommodation.applications.show', $row, false),
            ],
            'enquiry' => [
                'key' => 'enquiry-'.$row->id, 'label' => 'Home enquiry',
                'name' => $row->full_name, 'email' => $row->email, 'phone' => $row->phone,
                'url' => route('portal.accommodation.leads.home-enquiry', $row, false),
            ],
        };
    }

    private function values(array $record): array
    {
        $phone = preg_replace('/\D+/', '', (string) $record['phone']);
        if (str_starts_with($phone, '0064')) {
            $phone = substr($phone, 2);
        } elseif (str_starts_with($phone, '0')) {
            $phone = '64'.substr($phone, 1);
        }

        return [
            'name' => mb_strtolower(trim(preg_replace('/[\s\p{P}]+/u', ' ', (string) $record['name']))),
            'email' => mb_strtolower(trim((string) $record['email'])),
            'phone' => strlen($phone) >= 8 ? $phone : '',
        ];
    }

    public function reasons(array $first, array $second): array
    {
        $other = $this->values($second);
        $reasons = [];
        foreach ($this->values($first) as $field => $value) {
            if ($value !== '' && $value === $other[$field]) {
                $reasons[] = self::FIELDS[$field];
            }
        }

        return $reasons;
    }

    public function find(string $key): ?array
    {
        [$kind, $id] = explode('-', $key, 2);
        $row = match ($kind) {
            'tenant' => Tenant::find($id),
            'application' => EoiSubmission::find($id),
            'enquiry' => AccommodationHomeEnquiry::find($id),
        };

        return $row ? $this->record($kind, $row) : null;
    }

    private function recordMatches(array $record, string $search): bool
    {
        return $search === '' || mb_stripos(implode(' ', [$record['name'], $record['email'], $record['phone']]), $search) !== false;
    }

    public function reviewPage(int $page, string $search): array
    {
        $records = [];
        $buckets = [];
        $linkedApplications = [];
        $queries = [
            'tenant' => Tenant::select('id', 'first_name', 'family_name', 'display_name_override', 'email', 'phone'),
            'application' => EoiSubmission::select('id', 'full_legal_name', 'email', 'mobile', 'converted_to_tenant_id'),
            'enquiry' => AccommodationHomeEnquiry::select('id', 'full_name', 'email', 'phone'),
        ];
        foreach ($queries as $kind => $query) {
            foreach ($query->lazyById(500) as $row) {
                $record = $this->record($kind, $row);
                $key = $record['key'];
                $records[$key] = $record;
                if ($kind === 'application' && $row->converted_to_tenant_id) {
                    $linkedApplications[$key] = 'tenant-'.$row->converted_to_tenant_id;
                }
                foreach ($this->values($record) as $field => $value) {
                    if ($value !== '') {
                        $buckets[$field.':'.$value][] = $key;
                    }
                }
            }
        }

        $reviews = DB::table('accommodation_duplicate_reviews')->orderByDesc('id')->get();
        $reviewed = $reviews->keyBy(fn ($row) => $row->first_record.'/'.$row->second_record);
        $parents = [];
        $root = function (string $key) use (&$parents): string {
            while (isset($parents[$key])) {
                $key = $parents[$key];
            }

            return $key;
        };
        foreach ($reviews->where('decision', 'merged') as $review) {
            $first = $root($review->first_record);
            $second = $root($review->second_record);
            if ($first !== $second) {
                $parents[$second] = $first;
            }
        }
        $groups = [];
        foreach (array_keys($parents) as $key) {
            $canonical = $root($key);
            $groups[$canonical] = array_filter([$canonical => $records[$canonical] ?? null] + ($groups[$canonical] ?? []) + [$key => $records[$key] ?? null]);
        }

        $candidates = [];
        $skip = ($page - 1) * 20;
        foreach ($records as $key => $record) {
            $possible = [];
            foreach ($this->values($record) as $field => $value) {
                foreach ($buckets[$field.':'.$value] ?? [] as $other) {
                    if (strcmp($key, $other) < 0) {
                        $possible[$other][] = self::FIELDS[$field];
                    }
                }
            }
            foreach ($possible as $other => $reasons) {
                if (isset($reviewed[$key.'/'.$other]) || $root($key) === $root($other)
                    || ($linkedApplications[$key] ?? null) === $other || ($linkedApplications[$other] ?? null) === $key
                    || (! $this->recordMatches($record, $search) && ! $this->recordMatches($records[$other], $search))) {
                    continue;
                }
                if ($skip > 0) {
                    $skip--;

                    continue;
                }
                $candidates[] = [
                    'first' => $record, 'second' => $records[$other], 'reasons' => $reasons,
                    'firstGroup' => array_values($groups[$root($key)] ?? []),
                    'secondGroup' => array_values($groups[$root($other)] ?? []),
                ];
                if (count($candidates) === 21) {
                    break 2;
                }
            }
        }

        return [
            'search' => $search,
            'candidates' => new Paginator($candidates, 20, $page, [
                'path' => route('portal.accommodation.duplicate-review', absolute: false),
                'query' => $search !== '' ? ['search' => $search] : [],
            ]),
            'groups' => array_values(array_map('array_values', array_filter($groups,
                fn ($group) => count($group) > 1 && collect($group)->contains(fn ($record) => $this->recordMatches($record, $search))))),
            'recentReviews' => $reviews->take(20)->map(fn ($review) => [
                'id' => $review->id, 'first' => $records[$review->first_record] ?? null,
                'second' => $records[$review->second_record] ?? null, 'decision' => $review->decision,
                'reviewer' => $review->reviewer, 'reviewedAt' => $review->created_at,
            ])->values(),
        ];
    }
}
