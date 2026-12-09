<?php

namespace App\Services;

use App\Models\School;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

class ProgramSchoolBranding
{
    public static function apply(Collection $programs): Collection
    {
        $logos = config('program-school-branding.logos');
        $legacyPrograms = config('program-school-branding.legacy_programs');

        // Keep school records out of the public response. Only expose the name and logo URL.
        $schools = School::query()->get(['id', 'slug', 'name', 'logo_path']);
        $schoolsById = $schools->keyBy('id');
        $schoolsBySlug = $schools->keyBy('slug');
        $schoolsByName = $schools->groupBy(fn (School $school) => Str::slug($school->name));

        foreach ($programs as $program) {
            $school = $schoolsById->get($program->school_id);
            $institution = trim((string) $program->institution);
            $legacySlug = $legacyPrograms[$program->slug] ?? null;

            if (! $school && $institution !== '') {
                $matches = $schoolsByName->get(Str::slug($institution));
                $school = $matches?->count() === 1 ? $matches->first() : null;
            }

            if (! $school && $institution === '' && $legacySlug) {
                $school = $schoolsBySlug->get($legacySlug);
            }

            $logo = $logos[$school?->slug ?? ($institution === '' ? $legacySlug : '')] ?? null;
            $program->setAttribute('school_name', $school?->name ?? ($institution !== '' ? $institution : ($logo['name'] ?? null)));
            $program->setAttribute('school_logo_url', $school?->logo_url ?? ($logo ? asset('images/school-logos/'.$logo['file']) : null));
        }

        return $programs;
    }
}
