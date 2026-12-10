<?php

namespace App\Services;

use App\Models\Program;
use App\Models\Setting;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class FeaturedEducationPrograms
{
    public const SETTING = 'education_featured.program_ids';

    public const COUNT = 10;

    private const FIRST_LINEUP = [
        'graduate-diploma-in-teaching-primary',
        'graduate-diploma-in-teaching-secondary-2',
        'bachelor-of-culinary-arts',
        'postgraduate-diploma-in-software-testing-2',
        'bachelor-of-construction-quantity-surveying-3',
        'bachelor-of-teaching-primary',
        'graduate-diploma-in-health-and-rehabilitation-studies',
        'graduate-diploma-in-supply-chain-logistics',
        'bachelor-of-engineering-technology',
        'health-wellbeing-applied-practice',
    ];

    private const SCHOOL_LOGOS = [
        'aka-education-group',
        'new-zealand-skills-and-education-college',
        'otago-polytechnic',
        'skills-institute',
        'southern-institute-of-technology-sit',
        'te-rito-maioha',
        'toi-ohomai-institute-of-technology',
        'wintec',
    ];

    public static function qualification(Program $program): string
    {
        return Str::slug($program->title).'|'.$program->level;
    }

    public function catalog(): array
    {
        $programs = Program::query()
            ->where('status', 'published')
            ->with('school:id,name,slug,logo_path')
            ->withAdditionalSchools('id,name,slug,logo_path')
            ->orderBy('title')
            ->orderBy('id')
            ->get(['id', 'school_id', 'title', 'slug', 'level', 'image', 'description', 'institution']);

        $providers = $programs->groupBy(fn (Program $program) => self::qualification($program))
            ->map(fn ($entries) => $entries->flatMap(fn (Program $entry) => [$entry->school, ...($entry->getRelations()['additionalSchools'] ?? [])])->filter()->unique('id')->values());

        $cards = $programs->map(function (Program $program) use ($providers) {
            $additional = $program->getRelations()['additionalSchools'] ?? collect();
            $schools = $additional->isNotEmpty()
                ? collect([$program->school, ...$additional])->filter()->values()
                : $providers->get(self::qualification($program));

            $branding = $schools->map(fn ($school) => [
                'id' => $school->id,
                'name' => $school->name,
                'logo_url' => $school->logo_url ?? (in_array($school->slug, self::SCHOOL_LOGOS, true)
                    ? asset('images/featured-school-logos/'.$school->slug.'.webp')
                    : ProgramSchoolBranding::logoUrl($school)),
            ])->all();
            if (! $branding && $program->institution) {
                $branding[] = ['id' => null, 'name' => $program->institution, 'logo_url' => null];
            }

            return [
                'id' => $program->id,
                'slug' => $program->slug,
                'title' => $program->title,
                'level' => $program->level,
                'school' => $program->school?->name ?? $program->institution,
                'qualification' => self::qualification($program),
                'image' => $program->image ? Storage::disk('public')->url($program->image) : null,
                'condition' => Str::limit(strip_tags((string) $program->description), 170),
                'href' => '/program-details/'.$program->slug,
                'schools' => $branding,
            ];
        });

        $saved = Setting::get(self::SETTING);
        $ids = is_array($saved) ? $saved : collect(self::FIRST_LINEUP)
            ->map(fn (string $slug) => $cards->firstWhere('slug', $slug)['id'] ?? null)
            ->filter()->values()->all();

        return [
            'cards' => $cards->all(),
            'ids' => $ids,
            'published' => is_array($saved),
        ];
    }

    public function publicLineup(): ?array
    {
        $ids = Setting::get(self::SETTING);
        if (! is_array($ids)) {
            return null;
        }

        $cards = collect($this->catalog()['cards'])->keyBy('id');
        $selected = collect($ids)->map(fn ($id) => $cards->get($id))->filter()->values();

        return $selected->map(fn (array $card) => [
            'title' => $card['title'],
            'level' => $card['level'],
            'image' => $card['image'],
            'condition' => $card['condition'],
            'href' => $card['href'],
            'schools' => $card['schools'],
        ])->all();
    }
}
