<?php

namespace App\Models;

use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class Program extends Model
{
    use LogsActivity;

    protected $fillable = [
        'title',
        'slug',
        'institution',
        'school_id',
        'location',
        'level',
        'category',
        'industry',
        'status',
        'price_text',
        'image',
        'description',
        'intake_months',
        'duration_months',
        'credits',
        'residency_points',
        'hours_per_week',
        'entry_requirements',
        'english_requirements',
        'specialization',
        'employment_outcomes',
        'post_study',
        'other_benefits',
        'fee_guide',
        'tuition_fee',
        'tuition_fee_notes',
        'tuition_fees',
        'insurance_fee',
        'visa_processing_fee',
        'living_expense',
        'accommodation',
    ];

    protected $casts = [
        'fee_guide' => 'array',
        'tuition_fees' => 'array',
        'entry_requirements' => 'array',
        'employment_outcomes' => 'array',
        'other_benefits' => 'array',
    ];

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public static function schoolOfferingsInstalled(): bool
    {
        return Schema::hasTable('program_school_offerings');
    }

    public function scopeWithAdditionalSchools(Builder $query, string $columns = 'id,name'): Builder
    {
        // Deployment can serve the new code before its additive migration has run.
        return $query->when(self::schoolOfferingsInstalled(), fn (Builder $query) => $query->with('additionalSchools:'.$columns));
    }

    public function additionalSchools(): BelongsToMany
    {
        $fields = ['tuition_fee', 'intake_months', 'position'];
        if (self::schoolOfferingDetailsInstalled()) {
            $fields = [...$fields, 'location', 'specialization'];
        }

        return $this->belongsToMany(School::class, 'program_school_offerings')
            ->withPivot($fields)
            ->orderByPivot('position');
    }

    public static function schoolOfferingDetailsInstalled(): bool
    {
        return Schema::hasColumns('program_school_offerings', ['location', 'specialization']);
    }

    public function schoolOptions(?string $name = null, ?int $schoolId = null): Collection
    {
        // The first offering still uses the legacy columns for existing school
        // management integrations. Every consumer receives the same public shape.
        $name ??= $this->school?->name ?: $this->institution;
        $schoolId ??= $this->school_id;
        $additional = $this->relationLoaded('additionalSchools')
            ? $this->additionalSchools
            : (self::schoolOfferingsInstalled() ? $this->additionalSchools : collect());
        $options = $additional->reject(fn (School $school) => $school->id === $schoolId)
            ->map(fn (School $school) => [
                'id' => $school->id,
                'name' => $school->name,
                'tuition_fee' => $school->pivot->tuition_fee,
                'intake_months' => $school->pivot->intake_months,
                'location' => $school->pivot->location,
                'specialization' => $school->pivot->specialization,
            ]);
        if (filled($name)) {
            $options->prepend([
                'id' => $schoolId,
                'name' => $name,
                'tuition_fee' => $this->tuition_fee,
                'tuition_fees' => $this->tuition_fees,
                'tuition_fee_notes' => $this->tuition_fee_notes,
                'intake_months' => $this->intake_months,
                'location' => $this->location,
                'specialization' => $this->specialization,
            ]);
        }

        return $options->values();
    }

    public function proposalSchoolOptions(array $overrides = []): Collection
    {
        $options = $this->schoolOptions();
        if ($options->count() > 1) {
            return $options;
        }

        $name = $overrides['school'] ?? $options->first()['name'] ?? null;
        if (blank($name)) {
            return $options;
        }

        $school = $options->first() ?? ['id' => null, 'location' => $this->location, 'specialization' => $this->specialization];
        $school['name'] = $name;
        $school['tuition_fee'] = $overrides['fee'] ?? $school['tuition_fee'] ?? $this->tuition_fee;
        $school['intake_months'] = $overrides['intake'] ?? $school['intake_months'] ?? $this->intake_months;
        if (isset($overrides['fee'])) {
            $school['tuition_fees'] = [];
            $school['tuition_fee_notes'] = null;
        }

        return collect([$school]);
    }

    /**
     * The full program payload the ProgramDetailsModal renders (tracker + staff
     * lead profile share this so the modal shows identical info everywhere).
     */
    public function detailPayload(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'school_offerings' => $this->schoolOptions()->all(),
            'institution' => $this->institution ?: optional($this->school)->name,
            'location' => $this->location,
            'level' => $this->level,
            'category' => $this->category,
            'industry' => $this->industry,
            'price_text' => $this->price_text,
            'image_url' => $this->image ? \Illuminate\Support\Facades\Storage::disk('public')->url($this->image) : null,
            'description' => $this->description,
            'intake_months' => $this->intake_months,
            'duration_months' => $this->duration_months,
            'credits' => $this->credits,
            'residency_points' => $this->residency_points,
            'hours_per_week' => $this->hours_per_week,
            'entry_requirements' => $this->entry_requirements,
            'english_requirements' => $this->english_requirements,
            'specialization' => $this->specialization,
            'employment_outcomes' => $this->employment_outcomes,
            'post_study' => $this->post_study,
            'other_benefits' => $this->other_benefits,
            'tuition_fee' => $this->tuition_fee,
            'tuition_fee_notes' => $this->tuition_fee_notes,
            'tuition_fees' => $this->tuition_fees,
            'insurance_fee' => $this->insurance_fee,
            'visa_processing_fee' => $this->visa_processing_fee,
            'living_expense' => $this->living_expense,
            'accommodation' => $this->accommodation,
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Program $program) {
            if (empty($program->slug) && ! empty($program->title)) {
                $program->slug = static::generateUniqueSlug($program->title, $program->id);
            }
        });
    }

    public static function generateUniqueSlug(string $title, ?int $ignoreId = null): string
    {
        $base = Str::slug($title) ?: 'program';
        $slug = $base;
        $i = 2;
        while (
            static::where('slug', $slug)
                ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
                ->exists()
        ) {
            $slug = $base.'-'.$i;
            $i++;
        }

        return $slug;
    }
}
