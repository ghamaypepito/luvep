<?php

namespace App\Http\Controllers\Immigration;

use App\Http\Controllers\Controller;
use App\Mail\PrivateCaseVif;
use App\Models\{Assessment, CaseVifLink, FamilyIntake, Lead, ResidentIntake, WorkIntake};
use App\Services\Immigration\{AssessmentCaseLink, CaseAssessmentDraft, CaseVifWorkflow};
use App\Support\{AssessmentFormSchema, VifSupplement};
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\{Arr, Str};
use Illuminate\Support\Facades\{DB, Mail, URL};
use Illuminate\Validation\{Rule, ValidationException};

class CaseVifController extends Controller
{
    public function __construct(private CaseVifWorkflow $workflow) {}

    public function requestForm(Request $request, Lead $lead)
    {
        $this->guardStaff($request, $lead);
        $data = $request->validate($this->targetRules() + ['recipient' => 'required|email:rfc|max:255']);
        DB::transaction(function () use ($request, $lead, $data) {
            $case = Lead::lockForUpdate()->findOrFail($lead->id);
            $target = $this->selectedTarget($case, $data);
            $identity = $target['identity']->replicate();
            $this->workflow->require((bool) $identity->first_name && (bool) $identity->last_name, 'Record the applicant’s first and last name before sending a VIF.');
            $recipient = $data['recipient'];
            $this->workflow->require(! $identity->email || strcasecmp(trim($identity->email), $recipient) === 0,
                'Use the email recorded for this applicant. Update their case first if the email has changed.');
            $identity->email = $recipient;
            $type = AssessmentFormSchema::typeForClass($target['class']);

            $link = CaseVifLink::where('lead_id', $case->id)->where('dependent_id', $target['dependent_id'])
                ->where('visa_type_id', $target['visa']->id)->whereNotNull('public_id')->whereNull('submitted_at')
                ->lockForUpdate()->latest('id')->first();
            if ($link) {
                $this->workflow->require(strcasecmp($link->recipient, $recipient) === 0,
                    'This pending request was addressed to a different email. Ask Support to review it before sending another link.');
                $source = $this->workflow->source($link->source_type, $link->source_id);
                $this->workflow->require($source && ! AssessmentCaseLink::hasApplicantConflict($source, $identity), AssessmentCaseLink::APPLICANT_CONFLICT);
            } else {
                $assessment = app(CaseAssessmentDraft::class)->createForApplicant($identity, $target['visa'], $target['class']);
                $source = $assessment->intakeable;
                $this->setRequestedVisa($source, $target);
                $link = CaseVifLink::create($this->linkFields($case, $target, $type, $source, $request) + [
                    'public_id' => (string) Str::uuid(), 'recipient' => $recipient,
                ]);
            }

            $link->expires_at = $link->expires_at?->isFuture() ? $link->expires_at : now()->addDays(7);
            $path = URL::temporarySignedRoute('case-vif.private', $link->expires_at, ['publicId' => $link->public_id], absolute: false);
            try {
                Mail::to($recipient)->send(new PrivateCaseVif(rtrim(config('app.url'), '/').$path));
            } catch (\Throwable $error) {
                logger()->warning('Private case VIF mail failed', ['lead_id' => $case->id]);
                throw ValidationException::withMessages(['assessment' => 'The VIF email could not be sent. Try again.']);
            }
            $link->sent_at = now();
            $link->save();
        }, 1);

        return back()->with('success', 'Private VIF link sent. The applicant can open it without a portal account.');
    }

    public function review(Request $request, Lead $lead)
    {
        $this->guardStaff($request, $lead);
        $data = $request->validate($this->targetRules() + $this->sourceRules());
        $target = $this->selectedTarget($lead, $data);
        $source = $this->workflow->byReference($data['source_type'], $data['reference']);
        $this->checkLink($lead, $target, $source, $data['source_type']);

        return response()->json([
            'applicant' => trim($source->first_name.' '.($source->last_name ?? $source->family_name)),
            'reference' => $source instanceof Lead ? $source->lead_id : $source->intake_id,
            'submitted_at' => $source->created_at?->toDateString(),
            'target' => Arr::except($this->workflow->summary($target), 'email'),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function link(Request $request, Lead $lead)
    {
        $this->guardStaff($request, $lead);
        $data = $request->validate($this->targetRules() + $this->sourceRules() + ['confirmed' => 'accepted']);
        DB::transaction(function () use ($request, $lead, $data) {
            $case = Lead::lockForUpdate()->findOrFail($lead->id);
            $target = $this->selectedTarget($case, $data);
            $source = $this->workflow->byReference($data['source_type'], $data['reference']);
            $source = $source->newQuery()->lockForUpdate()->findOrFail($source->id);
            if ($this->checkLink($case, $target, $source, $data['source_type'])) {
                return;
            }
            CaseVifLink::create($this->linkFields($case, $target, $data['source_type'], $source, $request) + [
                'submitted_at' => $source->created_at,
            ]);
        });

        return back()->with('success', 'Submitted VIF linked to this applicant and visa application.');
    }

    public function privateForm(Request $request, string $publicId)
    {
        $link = CaseVifLink::where('public_id', $publicId)->firstOrFail();
        abort_unless($link->sent_at && $link->expires_at?->isFuture(), 403, 'This link has expired. Ask your adviser for a new link.');
        if ($request->isMethod('post')) {
            return $this->savePrivateForm($request, $link);
        }

        $assessment = null;
        if (! $link->submitted_at) {
            $target = $this->privateTarget($link);
            $intake = $this->privateDraft($link, $target);
            $type = $link->source_type;
            $values = collect($intake->only(AssessmentFormSchema::fields($type)))->map(fn ($value) => match (true) {
                $value instanceof \DateTimeInterface => $value->format('Y-m-d'),
                is_bool($value) => $value ? 'Yes' : 'No',
                default => $value,
            })->all();
            $assessment = [
                'type' => $type,
                'values' => array_merge($values, VifSupplement::values($intake, $type)),
                'read_only_fields' => $this->lockedFields($intake),
                'stats' => AssessmentFormSchema::stats($intake, $type),
                'save_url' => $request->getRequestUri(),
                'can_submit' => true,
            ];
        }

        return inertia('visa/PrivateCaseVif', ['assessment' => $assessment])
            ->toResponse($request)->withHeaders([
                'Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer',
                'X-Robots-Tag' => 'noindex, nofollow', 'X-Frame-Options' => 'DENY',
            ]);
    }

    private function savePrivateForm(Request $request, CaseVifLink $link)
    {
        DB::transaction(function () use ($request, $link) {
            $case = Lead::immigrationCase()->lockForUpdate()->findOrFail($link->lead_id);
            $link = CaseVifLink::lockForUpdate()->findOrFail($link->id);
            abort_unless($link->expires_at?->isFuture(), 403);
            if ($link->submitted_at) {
                return;
            }
            $target = $this->privateTarget($link, $case);
            $intake = $this->privateDraft($link, $target);
            $intake = $intake->newQuery()->lockForUpdate()->findOrFail($intake->id);
            $this->saveAnswers($request, $intake, $link->source_type);
            if ($request->boolean('submit_assessment')) {
                $intake->forceFill(['status' => 'Submitted'])->save();
                Assessment::whereMorphedTo('intakeable', $intake)->where('visa_type_id', $link->visa_type_id)->sole()->update(['status' => 'submitted']);
                $link->update(['submitted_at' => now()]);
            }
        });

        return redirect()->to($request->getRequestUri(), 303)->header('Referrer-Policy', 'no-referrer');
    }

    private function saveAnswers(Request $request, Model $intake, string $type): void
    {
        $data = $request->validate(['field_values' => 'present|array', 'submit_assessment' => 'sometimes|boolean']);
        $keys = array_merge(AssessmentFormSchema::fields($type), VifSupplement::rootKeys($type), ['vif_answers']);
        $values = Arr::only($data['field_values'], array_intersect($keys, $intake->getFillable()));
        $values = Arr::except($values, $this->lockedFields($intake));
        if (is_array($values['vif_answers'] ?? null) && $intake instanceof WorkIntake) {
            unset($values['vif_answers']['work_visa_category']);
        }
        $values = VifSupplement::normalizeInput($type, $values);
        $casts = $intake->getCasts();
        $rules = collect(array_diff($keys, ['vif_answers']))->mapWithKeys(fn ($key) => [
            'field_values.'.$key => match ($casts[$key] ?? null) {
                'date', 'datetime' => 'nullable|date',
                'boolean', 'bool' => ['nullable', Rule::in(['Yes', 'No', true, false, '1', '0'])],
                'array', 'json' => 'nullable|array',
                default => 'nullable|string|max:5000',
            },
        ])->all();
        $rules = array_replace($rules, VifSupplement::rules($type, 'field_values.'));
        if ($intake instanceof ResidentIntake) {
            $rules['field_values.english_evidence'] = ['nullable', Rule::in(ResidentIntake::ENGLISH_EVIDENCE)];
        }
        $request->merge(['field_values' => $values]);
        $request->validate($rules);
        foreach ($values as $key => $value) {
            if (in_array($casts[$key] ?? null, ['boolean', 'bool'], true)) {
                $value = $value === null ? null : in_array($value, [true, 'Yes', '1'], true);
            }
            $intake->{$key} = $key === 'vif_answers' && is_array($value)
                ? array_replace($intake->vif_answers ?? [], $value) : $value;
        }
        $active = VifSupplement::activeData($type, $intake->toArray());
        $intake->vif_answers = $active['vif_answers'] ?? null;
        $intake->save();
    }

    private function lockedFields(Model $intake): array
    {
        return array_merge(['first_name', 'family_name', 'last_name', 'dob', 'visa_type'],
            $intake instanceof ResidentIntake ? $intake->applicantReadOnlyFields() : []);
    }

    private function setRequestedVisa(Model $source, array $target): void
    {
        if ($source instanceof FamilyIntake) {
            $source->update(['visa_type' => $target['visa']->name]);
        }
        if ($source instanceof WorkIntake) {
            $category = match (strtoupper($target['visa']->code)) {
                'POST_STUDY_WORK', 'PSWV' => 'Post-Study Work Visa',
                'WORK_AEWV', 'AEWV' => 'Accredited Employer Work Visa',
                default => null,
            };
            if ($category) {
                $source->update(['vif_answers' => ['work_visa_category' => $category]]);
            }
        }
    }

    private function privateTarget(CaseVifLink $link, ?Lead $case = null): array
    {
        $case ??= Lead::immigrationCase()->findOrFail($link->lead_id);
        $target = $this->workflow->target($case, $link->dependent_id);
        abort_unless($target && (int) $target['visa']->id === $link->visa_type_id
            && (! $target['identity']->email || strcasecmp(trim($target['identity']->email), $link->recipient) === 0),
            403, 'The applicant or visa has changed. Ask your adviser for a new link.');

        return $target;
    }

    private function privateDraft(CaseVifLink $link, array $target): Model
    {
        $intake = $this->workflow->source($link->source_type, $link->source_id);
        abort_unless($intake && strtolower($intake->status) === 'draft' && ! AssessmentCaseLink::hasApplicantConflict($intake, $target['identity']),
            403, 'Ask your adviser to verify the applicant on this request.');

        return $intake;
    }

    private function guardStaff(Request $request, Lead $lead): void
    {
        abort_unless(CaseVifWorkflow::permitted($request), 403);
        abort_unless(Lead::immigrationCase()->whereKey($lead->id)->exists(), 404);
    }

    private function targetRules(): array
    {
        return ['dependent_id' => 'nullable|integer|min:1', 'visa_type_id' => 'required|integer|min:1'];
    }

    private function sourceRules(): array
    {
        return ['source_type' => ['required', Rule::in(array_keys(CaseVifWorkflow::SOURCES))], 'reference' => 'required|string|max:120'];
    }

    private function selectedTarget(Lead $lead, array $data): array
    {
        $target = $this->workflow->target($lead, isset($data['dependent_id']) ? (int) $data['dependent_id'] : null);
        $this->workflow->require($target && (int) $target['visa']->id === (int) $data['visa_type_id'], 'Select an applicant and the visa assigned to this case.');

        return $target;
    }

    private function checkLink(Lead $case, array $target, Model $source, string $type): bool
    {
        $this->workflow->verifySubmitted($case, $target, $source, $type);
        $existing = CaseVifLink::where('source_type', $type)->where('source_id', $source->id)->first();
        $this->workflow->require(! $existing || ($existing->lead_id === $case->id && $existing->dependent_id === $target['dependent_id']
            && $existing->visa_type_id === $target['visa']->id && $existing->submitted_at),
            'This VIF is already linked to another applicant or visa application.');

        return $existing !== null;
    }

    private function linkFields(Lead $case, array $target, string $type, Model $source, Request $request): array
    {
        return [
            'lead_id' => $case->id, 'dependent_id' => $target['dependent_id'], 'visa_type_id' => $target['visa']->id,
            'source_type' => $type, 'source_id' => $source->id, 'created_by' => $request->user()->id,
        ];
    }
}
