<?php

namespace App\Http\Controllers;

use App\Models\Program;
use App\Models\School;
use App\Models\SchoolWorkspaceRecord;
use App\Services\ProgramSchoolBranding;
use App\Services\PromoFeed;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ProgramController extends Controller
{
    private function rules(): array
    {
        return [
            'title' => 'required|string|max:255',
            'institution' => 'nullable|string|max:255',
            'school_id' => 'nullable|integer|exists:schools,id',
            'school_offerings' => 'sometimes|array|list|max:50',
            'school_offerings.*' => 'required|array:school_id,tuition_fee,intake_months,location,specialization',
            'school_offerings.*.school_id' => 'required|integer|distinct|exists:schools,id',
            'school_offerings.*.tuition_fee' => 'nullable|numeric|min:0|max:9999999999.99|decimal:0,2',
            'school_offerings.*.intake_months' => 'nullable|string|max:255',
            'school_offerings.*.location' => 'nullable|string|max:255',
            'school_offerings.*.specialization' => 'nullable|string|max:3000',
            'location' => 'nullable|string|max:255',
            'level' => 'required|integer|min:1|max:10',
            'category' => 'required|in:certificate,diplomas,bachelors,masters,'.Program::CATEGORY_DOCTORATE,
            'industry' => 'nullable|string|max:255',
            'status' => 'required|in:draft,published,archived',
            'price_text' => 'nullable|string|max:255',
            'image' => 'nullable|image|mimes:jpeg,png,jpg,webp,gif|max:4096',
            'description' => 'nullable|string',
            'intake_months' => 'nullable|string|max:255',
            'duration_months' => 'nullable|integer|min:0',
            'credits' => 'nullable|integer|min:0',
            'residency_points' => 'nullable|integer|min:0',
            // Free text so it can hold a number (e.g. "25") or a word (e.g. "Unlimited").
            'hours_per_week' => 'nullable|string|max:50',
            'entry_requirements' => 'nullable|array',
            'entry_requirements.*' => 'nullable|array',
            'entry_requirements.*.intro' => 'nullable|string',
            'entry_requirements.*.bullets' => 'nullable|array',
            'entry_requirements.*.bullets.*' => 'nullable|string',
            'english_requirements' => 'nullable|string',
            'specialization' => 'nullable|string',
            'employment_outcomes' => 'nullable|array',
            'employment_outcomes.*' => 'nullable|array',
            'employment_outcomes.*.intro' => 'nullable|string',
            'employment_outcomes.*.bullets' => 'nullable|array',
            'employment_outcomes.*.bullets.*' => 'nullable|string',
            'post_study' => 'nullable|string',
            'other_benefits' => 'nullable|array',
            'other_benefits.*' => 'nullable|string',
            'fee_guide' => 'nullable|array',
            'fee_guide.*.region' => 'nullable|string|max:255',
            'fee_guide.*.fee' => 'nullable|numeric|min:0',
            'tuition_fee' => 'nullable|numeric|min:0',
            'tuition_fee_notes' => 'nullable|string|max:255',
            'tuition_fees' => 'nullable|array',
            'tuition_fees.*.label' => 'nullable|string|max:255',
            'tuition_fees.*.amount' => 'nullable|numeric|min:0',
            'tuition_fees.*.notes' => 'nullable|string|max:255',
            'insurance_fee' => 'nullable|numeric|min:0',
            'visa_processing_fee' => 'nullable|numeric|min:0',
            'living_expense' => 'nullable|numeric|min:0',
            'accommodation' => 'nullable|string|max:255',
        ];
    }

    private function validateProgram(Request $request): array
    {
        // Multipart requests need a JSON value to distinguish an empty list from an omitted field.
        if (is_string($request->input('school_offerings'))) {
            try {
                $request->merge(['school_offerings' => json_decode($request->input('school_offerings'), true, 512, JSON_THROW_ON_ERROR)]);
            } catch (\JsonException) {
                throw ValidationException::withMessages(['school_offerings' => 'The additional schools could not be read. Reload and try again.']);
            }
        }

        $validated = $request->validate($this->rules());
        $offerings = $validated['school_offerings'] ?? null;
        unset($validated['school_offerings']);
        if ($offerings !== null && ! Program::schoolOfferingsInstalled()) {
            if ($offerings) {
                throw ValidationException::withMessages(['school_offerings' => 'Additional schools are temporarily unavailable. Try again after the deployment finishes.']);
            }
            $offerings = null;
        }

        return [$validated, $offerings];
    }

    private function offeringPivot(int|string|null $primarySchool, array $offerings): array
    {
        if ($offerings && ! $primarySchool) {
            throw ValidationException::withMessages(['school_id' => 'Choose a school for the first offering.']);
        }

        $pivot = [];
        $hasDetails = Program::schoolOfferingDetailsInstalled();
        foreach ($offerings as $position => $offering) {
            $id = (int) $offering['school_id'];
            if ($id === (int) $primarySchool || isset($pivot[$id])) {
                throw ValidationException::withMessages(['school_offerings' => 'Choose each school only once.']);
            }
            $pivot[$id] = [
                'tuition_fee' => $offering['tuition_fee'] ?? null,
                'intake_months' => $offering['intake_months'] ?? null,
                'position' => $position,
            ];
            foreach (['location', 'specialization'] as $field) {
                if (! array_key_exists($field, $offering)) {
                    continue;
                }
                if ($hasDetails) {
                    $pivot[$id][$field] = $offering[$field];
                } elseif (filled($offering[$field])) {
                    throw ValidationException::withMessages(['school_offerings' => 'School details are temporarily unavailable. Retry after deployment.']);
                }
            }
        }

        return $pivot;
    }

    private function lockSchools(array $ids, array $required): void
    {
        $lockedIds = School::whereIn('id', array_filter($ids))->orderBy('id')->lockForUpdate()->pluck('id');
        if (array_diff(array_filter($required), $lockedIds->all())) {
            throw ValidationException::withMessages(['school_offerings' => 'A selected school is no longer available. Reload before saving.']);
        }
    }

    private function appendImageUrl(Program $program): Program
    {
        $program->image_url = $program->image
            ? Storage::disk('public')->url($program->image)
            : null;

        return $program;
    }

    public function index()
    {
        // Eager-load the school so the table can show its name without an
        // N+1, and expose the picker options for the modal dropdown.
        $programs = Program::with('school:id,name')->withAdditionalSchools()->latest()->get();
        $programs->each(fn ($p) => $this->appendImageUrl($p));

        $schools = School::orderBy('name')->get(['id', 'name']);

        return inertia('admin/Programs', [
            'programs' => $programs,
            'schools' => $schools,
            'featuredCatalog' => app(\App\Services\FeaturedEducationPrograms::class)->catalog(),
        ]);
    }

    public function store(Request $request)
    {
        [$validated, $offerings] = $this->validateProgram($request);
        $primary = $validated['school_id'] ?? null;
        $pivot = $this->offeringPivot($primary, $offerings ?? []);
        $image = $this->uploadImage($request);
        if ($image) {
            $validated['image'] = $image;
        } else {
            unset($validated['image']);
        }

        try {
            DB::transaction(function () use ($validated, $primary, $pivot) {
                $ids = [$primary, ...array_keys($pivot)];
                $this->lockSchools($ids, $ids);
                $program = Program::create($validated);
                if ($pivot) {
                    foreach ($pivot as $schoolId => $fields) {
                        $program->additionalSchools()->attach($schoolId, $fields);
                    }
                }
            });
        } catch (\Throwable $error) {
            if ($image) {
                Storage::disk('public')->delete($image);
            }
            throw $error;
        }

        return redirect()->back()->with('success', 'Program created successfully.');
    }

    public function update(Request $request, $id)
    {
        $program = Program::findOrFail($id);
        [$validated, $offerings] = $this->validateProgram($request);
        $primary = array_key_exists('school_id', $validated) ? $validated['school_id'] : $program->school_id;
        $pivot = $offerings === null ? null : $this->offeringPivot($primary, $offerings);
        $newImage = $this->uploadImage($request);
        $previousImage = null;
        if ($newImage) {
            $validated['image'] = $newImage;
        } else {
            unset($validated['image']);
        }

        try {
            DB::transaction(function () use ($request, $program, $validated, $primary, $pivot, &$previousImage) {
                // Match school-workspace writes: lock schools before the programme.
                $required = [$primary, ...array_keys($pivot ?? [])];
                $this->lockSchools([$program->school_id, ...$required], $required);
                $locked = Program::whereKey($program->id)->lockForUpdate()->firstOrFail();
                if ((string) $locked->school_id !== (string) $program->school_id) {
                    throw ValidationException::withMessages(['school_id' => 'The programme school changed. Reload before editing again.']);
                }
                $movingSchool = $request->has('school_id') && (string) ($validated['school_id'] ?? '') !== (string) ($locked->school_id ?? '');
                $guardHistory = function () use ($locked, $movingSchool) {
                    if ($movingSchool && SchoolWorkspaceRecord::available() && SchoolWorkspaceRecord::where('program_id', $locked->id)->exists()) {
                        throw ValidationException::withMessages(['school_id' => 'This programme has school management history. Keep its school association; archive it and create a separate programme if needed.']);
                    }
                };
                $guardHistory();
                if ($movingSchool && $pivot === null && Program::schoolOfferingsInstalled() && $locked->additionalSchools()->when($primary, fn ($schools) => $schools->whereKey($primary))->exists()) {
                    throw ValidationException::withMessages(['school_id' => 'This school already offers the programme. Edit the school list together.']);
                }
                $previousImage = $locked->image;
                // Only supplied fields are patched; omitted fields remain intact.
                $patch = collect($validated)->filter(fn ($value, $key) => $key === 'image' || $request->has($key))->all();
                $locked->update($patch);
                if ($pivot !== null) {
                    $locked->additionalSchools()->sync($pivot);
                }
                // A model observer can add history inside this same transaction.
                $guardHistory();
            });
        } catch (\Throwable $error) {
            if ($newImage) {
                Storage::disk('public')->delete($newImage);
            }
            throw $error;
        }
        if ($newImage && $previousImage && $previousImage !== $newImage) {
            Storage::disk('public')->delete($previousImage);
        }

        return redirect()->back()->with('success', 'Program updated successfully.');
    }

    private function uploadImage(Request $request): ?string
    {
        if (! $request->hasFile('image')) {
            return null;
        }

        $image = $request->file('image')->store('programs/banners', 'public');
        if (! $image) {
            throw ValidationException::withMessages(['image' => 'The programme banner could not be stored. Please try again.']);
        }

        return $image;
    }

    public function destroy($id)
    {
        $program = Program::findOrFail($id);
        $deleted = DB::transaction(function () use ($program) {
            School::whereKey($program->school_id)->lockForUpdate()->first();
            $locked = Program::whereKey($program->id)->lockForUpdate()->firstOrFail();
            if (SchoolWorkspaceRecord::available() && SchoolWorkspaceRecord::where('program_id', $locked->id)->exists()) {
                return null;
            }
            $locked->delete();

            return $locked;
        });
        if (! $deleted) {
            return back()->with('error', 'This programme has school management history. Archive it instead of deleting it.');
        }
        if ($deleted->image) {
            Storage::disk('public')->delete($deleted->image);
        }

        return redirect()->back()->with('success', 'Program deleted successfully.');
    }

    public function publicIndex()
    {
        return inertia('programs/ProgramsLevels', [
            'programs' => ProgramSchoolBranding::apply($this->fetchPublishedPrograms()),
            'activePromos' => PromoFeed::active(),
        ]);
    }

    public function feeGuideIndex()
    {
        return inertia('programs/FeeGuide', ['programs' => $this->fetchPublishedPrograms()]);
    }

    private function fetchPublishedPrograms()
    {
        $programs = Program::publiclyListed()->orderBy('level')->latest()->get();
        $programs->each(fn ($p) => $this->appendImageUrl($p));

        return $programs;
    }

    /**
     * Full program detail as JSON for the staff-side ProgramDetailsModal (the
     * lead profile's Programs cards). Any authenticated staff member can read a
     * program's catalogue info — it's the same content shown on the public site.
     */
    public function detailsJson($id)
    {
        $program = Program::with('school:id,name')->findOrFail($id);

        return response()->json(['program' => $program->detailPayload()]);
    }

    public function publicShow(Program $program)
    {
        abort_if($program->status !== 'published' || $program->category === Program::CATEGORY_DOCTORATE, 404);
        $this->appendImageUrl($program);
        ProgramSchoolBranding::apply($program->newCollection([$program]));

        return inertia('programs/ProgramDetails', [
            'program' => $program,
            // Per-programme SEO metadata (unique title/description/canonical/OG +
            // breadcrumb JSON-LD), rendered server-side in app.blade.php. Takes
            // precedence over the config-driven lookup for this path.
            'seo' => app(\App\Support\Seo::class)->forProgram($program),
        ]);
    }
}
