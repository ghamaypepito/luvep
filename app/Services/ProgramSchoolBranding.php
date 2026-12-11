<?php

namespace App\Services;

use App\Models\Program;
use App\Models\School;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

class ProgramSchoolBranding
{
    public static function apply(Collection $programs): Collection
    {
        if (Program::schoolOfferingsInstalled()) {
            $programs->loadMissing('additionalSchools:id,name,slug,logo_path');
        }
        $logos = config('program-school-branding.logos', []);
        $legacyPrograms = config('program-school-branding.legacy_programs', []);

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

            $brandingSlug = $school?->slug ?? ($institution === '' ? $legacySlug : null);
            $name = $school?->name ?? ($institution !== '' ? $institution : ($logos[$brandingSlug]['name'] ?? null));
            $logoUrl = self::logoUrl($school, $brandingSlug);
            $program->setRelation('school', $school);
            $offerings = $program->schoolOptions($name, $school?->id)->map(fn (array $offering) => [
                ...$offering,
                'logo_url' => $offering['id'] === $school?->id
                    ? $logoUrl : self::logoUrl($schoolsById->get($offering['id'])),
            ]);
            $program->unsetRelation('school');

            $program->setAttribute('school_name', $name);
            $program->setAttribute('school_logo_url', $logoUrl);
            $program->setAttribute('school_offerings', $offerings->values()->all());
            $program->unsetRelation('additionalSchools');
        }

        return $programs;
    }

    public static function logoUrl(?School $school, ?string $slug = null): ?string
    {
        $logos = config('program-school-branding.logos');
        $logo = $logos[$school?->slug ?? $slug] ?? null;

        return $school?->logo_url ?? ($logo ? asset('images/school-logos/'.$logo['file']) : null);
    }
}
