<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\AccommodationAgreement;
use App\Models\ActivityLog;
use App\Models\EoiSubmission;
use App\Models\TenantDocument;
use App\Services\Accommodation\AgreementBuilder;
use App\Services\Accommodation\AgreementEmail;
use App\Services\Accommodation\AgreementSigners;
use App\Services\Accommodation\AgreementTerms;
use App\Services\OnboardingTransitionService;
use App\Support\OnboardingPipeline;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Forms → Agreements module. Left pane = one client list merged from both
 * pre-tenancy sources (general + onboarding); right pane = agreement-type
 * picker, auto-filled editable fields and a live preview. Generating renders
 * the chosen Exalt agreement to a stored PDF and, when the client came from an
 * onboarding record, links it so the onboarding Agreement stage can source it.
 */
class AccommodationAgreementController extends Controller
{
    /** Title shown at the top of each agreement type. */
    private const TITLES = [
        'whole_property' => 'Flat/House Sharing Agreement',
        'standard_flatmate' => 'Flat/House Sharing Agreement',
        'transient_flatmate' => 'Transient Flatmate Agreement — Short-Term',
    ];

    public function __construct(private readonly AgreementBuilder $builder) {}

    public function index(Request $request)
    {
        TenantDocument::authorizeStaff($request->user());
        $canManage = $request->user()->is_active && ! $request->attributes->get('user_view_actor');
        $agreements = AccommodationAgreement::with(['creator', 'tenant:id,property_id,current_status'])->latest()->get()->map(fn ($a) => [
            'id' => $a->id,
            'type' => $a->agreement_type,
            'type_label' => $a->typeLabel(),
            'client_name' => $a->client_name,
            'status' => $a->status,
            'tenancy_ended' => $a->status === AccommodationAgreement::STATUS_SIGNED
                && $a->property_id && $a->tenant?->property_id === $a->property_id
                && $a->tenant->current_status === 'vacated',
            'signing_url' => $a->archived_at || $a->hasIndividualSigners() ? null : $a->signingUrl(),
            'can_revise' => $canManage && $a->canRevise(),
            'can_resend' => $canManage && ($a->canSendSigningLinks() || (! $a->archived_at && ! $a->signed_at && $a->signing_token)),
            'signers' => $a->signerProgress(),
            'version' => $a->data['revision'] ?? 1,
            'tenant_id' => $a->tenant_id,
            'can_link_tenant' => $canManage && ! $a->archived_at && $a->status === 'signed',
            'signed' => $a->status === AccommodationAgreement::STATUS_SIGNED,
            'can_resend_copy' => ! $a->archived_at && $a->status === AccommodationAgreement::STATUS_SIGNED && ($a->data['workflow_version'] ?? null) === 2,
            'can_delete' => $canManage && $a->canDeleteFromGeneratedList(),
            'archived_at' => $a->archived_at?->toIso8601String(),
            'created_at' => optional($a->created_at)->toIso8601String(),
            'created_by' => optional($a->creator)->name,
        ]);
        [$archived, $active] = $agreements->partition(fn ($a) => $a['archived_at'] !== null);

        $properties = \App\Models\Property::where('is_active', true)
            ->get()->map(fn ($p) => ['id' => $p->id, 'label' => $p->address ?: $p->name])->values()->all();

        return inertia('portal/accommodation/forms/Agreements', [
            'clients' => $this->builder->clients(),
            'agreements' => $active->values(),
            'archivedAgreements' => $archived->sortByDesc('archived_at')->values(),
            'canManageAgreements' => $canManage,
            'types' => AccommodationAgreement::TYPES,
            'maxSubtenants' => AgreementTerms::MAX_SUBTENANTS,
            'properties' => $properties,
            'signatoryReady' => app(AgreementTerms::class)->signatory() !== null,
            // Immigration visa catalogue — drives the per-sub-tenant Visa Type dropdown.
            'visaTypes' => \App\Models\VisaType::where('active', true)->orderBy('name')->pluck('name')->values()->all(),
        ]);
    }

    /** JSON: auto-fill data for a chosen client (source + id). */
    public function prefill(Request $request)
    {
        \App\Models\TenantDocument::authorizeStaff(request()->user());
        $v = $request->validate([
            'source' => 'required|in:general,onboarding',
            'id' => 'required|integer',
        ]);

        $prefill = $this->builder->prefill($v['source'], (int) $v['id']);
        abort_if($prefill === null, 404);

        return response()->json(['data' => $prefill]);
    }

    /** Live HTML preview of the agreement for the current (edited) fields. */
    public function preview(Request $request)
    {
        \App\Models\TenantDocument::authorizeStaff(request()->user());
        $v = $request->validate([
            'agreement_type' => 'required|in:'.implode(',', array_keys(self::TITLES)),
            'data' => 'nullable|array',
            'source' => 'nullable|required_with:source_id|in:general,onboarding',
            'source_id' => 'nullable|required_with:source|integer',
            'revision_id' => 'nullable|integer',
        ]);

        $data = app(AgreementTerms::class)->calculate($v['data'] ?? [], agreementType: $v['agreement_type']);
        $ctx = isset($v['source']) ? $this->builder->resolve($v['source'], (int) $v['source_id']) : null;
        abort_if(isset($v['source']) && $ctx === null, 404);
        $data = $this->withWelcomePackages($data, $ctx);
        if (isset($v['revision_id'])) {
            $agreement = AccommodationAgreement::findOrFail($v['revision_id']);
            abort_unless($agreement->canRevise(), 409);
            $data = $this->withWelcomePackages($data, ['data' => $agreement->data]);
            $data = $this->withPrimaryBankDetails($data, $agreement->data['subtenants'][0]['bank_details'] ?? null);
        } elseif ($ctx !== null) {
            $data = $this->withPrimaryBankDetails($data, $ctx['data']['bank'] ?? []);
        }
        $data['signer_indexes'] = AgreementSigners::indexes($data['subtenants']);
        $data = $this->withCurrentLayout($data, $v['agreement_type']);
        $signatory = app(AgreementTerms::class)->signatory();
        $html = view('agreements.flatmate.agreement', [
            'agreementType' => $v['agreement_type'],
            'data' => $data,
            'titles' => self::TITLES,
            'preview' => true,
            // Confirmed Exalt signatory, independent of the generating staff account.
            'adminSignature' => $signatory?->signatureDataUriTrimmed(),
            'adminName' => AgreementTerms::SIGNATORY,
        ])->render();

        Arr::forget($data, 'subtenants.0.bank_details');

        return $request->expectsJson() ? response()->json(['html' => $html, 'data' => $data])
            : response($html)->header('Content-Type', 'text/html');
    }

    /**
     * Render the agreement to a stored PDF, generate a signing token, and email
     * the client the link to review & e-sign. When the client came from an
     * onboarding record, advance it to "Agreement sent".
     */
    public function generate(Request $request, OnboardingTransitionService $transition)
    {
        \App\Models\TenantDocument::authorizeStaff(request()->user());
        $v = $request->validate([
            'agreement_type' => 'required|in:'.implode(',', array_keys(self::TITLES)),
            'source' => 'required|in:general,onboarding',
            'source_id' => 'required|integer',
            'data' => 'required|array',
        ]);

        $ctx = $this->builder->resolve($v['source'], (int) $v['source_id']);
        abort_if($ctx === null, 404);

        $data = app(AgreementTerms::class)->calculate($v['data'], issuing: true, agreementType: $v['agreement_type']);
        $data = $this->withWelcomePackages($data, $ctx);
        $data = $this->withPrimaryBankDetails($data, $ctx['data']['bank'] ?? []);
        // Preserve the issued layout when the signing flow re-renders this agreement.
        $data = $this->withCurrentLayout($data, $v['agreement_type']);
        $signatory = app(AgreementTerms::class)->signatory();
        if (! $signatory) {
            throw \Illuminate\Validation\ValidationException::withMessages(['agreement' => 'Alane\'s approved Accommodation account must be active and have a saved signature before issuing agreements.']);
        }
        $data = AgreementSigners::prepare($data, $ctx['email']);

        $adminSignature = $signatory->signatureDataUriTrimmed();
        if (! $adminSignature) {
            throw \Illuminate\Validation\ValidationException::withMessages(['agreement' => 'The approved Exalt signature is unavailable. Restore it before issuing an agreement.']);
        }

        try {
            // Snapshot the confirmed Exalt signatory so later profile changes cannot alter this agreement.
            $adminName = AgreementTerms::SIGNATORY;
            $data['admin_signature'] = $adminSignature;
            $data['admin_name'] = $adminName;
            $data['admin_user_id'] = $signatory->id;
            $data['admin_signed_on'] = now('Pacific/Auckland')->toDateString();

            $pdf = Pdf::loadView('agreements.flatmate.agreement', [
                'agreementType' => $v['agreement_type'],
                'data' => $data,
                'titles' => self::TITLES,
                'preview' => false,
                'adminSignature' => $adminSignature,
                'adminName' => $adminName,
            ])->setPaper('a4')->output();

            $name = Str::slug(($ctx['name'] ?: 'client').'-'.$v['agreement_type']);
            $path = "accommodation-agreements/{$name}-".Str::random(6).'.pdf';
            if (! Storage::disk('local')->put($path, $pdf)) {
                throw new \RuntimeException('Agreement PDF could not be stored.');
            }

            $attributes = [
                'agreement_type' => $v['agreement_type'],
                'pre_tenancy_form_id' => $ctx['pre_tenancy_form_id'],
                'eoi_submission_id' => $ctx['eoi_submission_id'],
                'property_id' => $data['property_id'],
                'client_name' => $ctx['name'],
                'property_address' => $data['property_address'] ?? $ctx['property_address'],
                'data' => $data,
                'status' => AccommodationAgreement::STATUS_SENT,
                'pdf_path' => $path,
                'signing_token' => Str::random(48),
                'sent_at' => now(),
                'created_by' => $request->user()->id,
            ];
            $agreement = DB::transaction(function () use ($attributes) {
                if ($attributes['eoi_submission_id']) {
                    // Serialize with removal so an agreement cannot attach to a deleted source.
                    EoiSubmission::lockForUpdate()->findOrFail($attributes['eoi_submission_id']);
                }

                return AccommodationAgreement::create($attributes);
            }, 3);

            // Email the client the signing link.
            $email = app(AgreementEmail::class);
            $emailed = $email->signingLinks($agreement);

            // Advance the onboarding record to "Agreement sent" when applicable.
            if ($ctx['eoi_submission_id']) {
                $sub = EoiSubmission::find($ctx['eoi_submission_id']);
                if ($sub && OnboardingPipeline::canTransition($sub->status, 'agreement_sent')) {
                    $transition->transition($sub, 'agreement_sent');
                }
            }

            $msg = 'Agreement generated for '.$agreement->client_name.'.';
            $msg .= $emailed
                ? ' Individual signing emails queued.'
                : ' '.($email->signingDeliveryError() ?? 'Some signing emails could not be queued. Use Resend signing emails to retry.');

            return redirect()->route('portal.accommodation.forms.agreements')->with($emailed ? 'success' : 'error', $msg);
        } catch (\Throwable $e) {
            if (isset($path) && ! isset($agreement)) {
                Storage::disk('local')->delete($path);
            }
            Log::error('Accommodation agreement generate failed', ['error' => $e->getMessage()]);

            return back()->with('error', 'Could not generate the agreement. Please try again.');
        }
    }

    public function edit(Request $request, AccommodationAgreement $agreement)
    {
        $this->authorizeAgreementManagement($request);
        abort_unless($agreement->canRevise(), 409);

        $data = Arr::only($agreement->data ?? [], ['property_id', 'notes', 'subtenants', 'tenancy', 'costs', 'bank']);
        Arr::forget($data, 'subtenants.0.bank_details');

        return response()->json([
            'agreement_type' => $agreement->agreement_type,
            'version' => $agreement->data['revision'] ?? 1,
            'data' => $data,
        ]);
    }

    public function revise(Request $request, AccommodationAgreement $agreement)
    {
        $this->authorizeAgreementManagement($request);
        abort_unless($agreement->canRevise(), 409);
        $input = $request->validate([
            'version' => 'required|integer|min:1',
            'data' => 'required|array',
        ]);
        $signatory = app(AgreementTerms::class)->signatory();
        $signature = $signatory?->signatureDataUriTrimmed();
        if (! $signature) {
            throw ValidationException::withMessages(['agreement' => 'Restore the approved Exalt signature before issuing a revision.']);
        }
        $data = app(AgreementTerms::class)->calculate($input['data'], issuing: true, agreementType: $agreement->agreement_type);
        $data = AgreementSigners::prepare($data, $agreement->eoiSubmission?->email ?? $agreement->preTenancyForm?->email);
        $path = 'accommodation-agreements/revision-'.$agreement->id.'-'.Str::random(20).'.pdf';
        try {
            $current = DB::transaction(function () use ($agreement, $input, $data, $signatory, $signature, $path) {
                $current = AccommodationAgreement::lockForUpdate()->findOrFail($agreement->id);
                abort_unless($current->canRevise(), 409);
                $version = $current->data['revision'] ?? 1;
                if ((int) $input['version'] !== $version) {
                    throw ValidationException::withMessages(['agreement' => 'A newer version was sent. Reopen the agreement to revise it.']);
                }

                $revisions = $current->data['revisions'] ?? [];
                $revisions[] = [
                    'version' => $version,
                    'sent_at' => $current->sent_at?->toIso8601String(),
                    'superseded_at' => now()->toIso8601String(),
                    'pdf_path' => $current->pdf_path,
                    'signers' => $current->signerProgress(),
                    'data' => Arr::except($current->data ?? [], ['revisions']),
                ];
                $data = $this->withWelcomePackages($data, ['data' => $current->data]);
                $data = $this->withPrimaryBankDetails($data, $current->data['subtenants'][0]['bank_details'] ?? null);
                $data = $this->withCurrentLayout($data, $current->agreement_type);
                $data['admin_signature'] = $signature;
                $data['admin_name'] = AgreementTerms::SIGNATORY;
                $data['admin_user_id'] = $signatory->id;
                $data['admin_signed_on'] = now('Pacific/Auckland')->toDateString();
                $data['revision'] = $version + 1;

                $pdf = Pdf::loadView('agreements.flatmate.agreement', [
                    'agreementType' => $current->agreement_type,
                    'data' => $data,
                    'titles' => self::TITLES,
                    'preview' => false,
                    'adminSignature' => $signature,
                    'adminName' => AgreementTerms::SIGNATORY,
                ])->setPaper('a4')->output();
                if (! Storage::disk('local')->put($path, $pdf)) {
                    throw new \RuntimeException('Revised agreement PDF could not be stored.');
                }

                $primary = $data['subtenants'][0];
                $data['revisions'] = $revisions;
                $current->update([
                    'data' => $data,
                    'client_name' => trim($primary['first_name'].' '.($primary['last_name'] ?? '')),
                    'property_id' => $data['property_id'],
                    'property_address' => $data['property_address'],
                    'pdf_path' => $path,
                    'status' => AccommodationAgreement::STATUS_SENT,
                    'signing_token' => Str::random(48),
                    'sent_at' => now(),
                    'viewed_at' => null,
                ]);

                return $current;
            });
        } catch (\Throwable $error) {
            Storage::disk('local')->delete($path);
            throw $error;
        }

        $email = app(AgreementEmail::class);

        return $email->signingLinks($current)
            ? back()->with('success', 'Revision saved and signing emails queued. All adults need to sign the updated agreement.')
            : back()->with('error', 'Revision saved and previous links revoked. '.($email->signingDeliveryError()
                ?? 'Some emails could not be queued. Use Resend signing emails to retry.'));
    }

    /** Re-send the signing link to the client. */
    public function resend(AccommodationAgreement $agreement)
    {
        $this->authorizeAgreementManagement(request());
        abort_if($agreement->archived_at, 409);
        if ($agreement->status === AccommodationAgreement::STATUS_SIGNED && ($agreement->data['workflow_version'] ?? null) === 2) {
            abort_unless($agreement->signed_pdf_path && Storage::disk('local')->exists($agreement->signed_pdf_path), 404);

            return app(AgreementEmail::class)->completedCopy($agreement)
                ? back()->with('success', 'Signed agreement copy queued for the original client recipient.')
                : back()->with('error', 'Could not queue the completed PDF to the client.');
        }
        abort_if($agreement->status === AccommodationAgreement::STATUS_SIGNED, 409);
        $delivery = app(AgreementEmail::class);
        if ($error = $delivery->signingDeliveryError()) {
            return back()->with('error', $error);
        }

        $agreement = DB::transaction(function () use ($agreement) {
            $current = AccommodationAgreement::lockForUpdate()->findOrFail($agreement->id);
            abort_if($current->archived_at || $current->signed_at || $current->status === AccommodationAgreement::STATUS_SIGNED, 409);
            if (! $current->hasIndividualSigners() && ! $current->canSendSigningLinks()) {
                $current->update(['status' => AccommodationAgreement::STATUS_SENT, 'sent_at' => now()]);
            }

            if (! $current->signing_token && $current->canSendSigningLinks()) {
                $current->update(['signing_token' => Str::random(48)]);
            }

            return $current;
        });

        if ($agreement->hasIndividualSigners()) {
            return $delivery->signingLinks($agreement)
                ? back()->with('success', 'Signing emails queued for adults with pending signatures.')
                : back()->with('error', 'Some signing emails could not be queued. Check History and retry.');
        }
        $email = $agreement->legacySigningRecipient();
        if (! $email) {
            return back()->with('error', 'No client email on file — copy the signing link to send it manually.');
        }

        return $delivery->signingLink($agreement, $email)
            ? back()->with('success', 'Signing link queued to '.$email.'.')
            : back()->with('error', 'Could not queue the signing link.');
    }

    public function download(Request $request, AccommodationAgreement $agreement)
    {
        \App\Models\TenantDocument::authorizeStaff(request()->user());
        // Prefer the signed PDF (with the embedded signature + audit block).
        $path = ($agreement->signed_pdf_path && Storage::disk('local')->exists($agreement->signed_pdf_path))
            ? $agreement->signed_pdf_path
            : $agreement->pdf_path;
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        $suffix = $agreement->signed_pdf_path === $path ? '-signed' : '';
        $file = Str::slug(($agreement->client_name ?: 'agreement').'-'.$agreement->agreement_type).$suffix.'.pdf';

        // Inline (preview in a new tab) vs attachment (download).
        if ($request->boolean('inline')) {
            return response()->file(Storage::disk('local')->path($path), [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.$file.'"',
            ]);
        }

        return Storage::disk('local')->download($path, $file);
    }

    public function archive(Request $request, AccommodationAgreement $agreement)
    {
        return $this->setArchived($request, $agreement, true);
    }

    public function restore(Request $request, AccommodationAgreement $agreement)
    {
        return $this->setArchived($request, $agreement, false);
    }

    private function setArchived(Request $request, AccommodationAgreement $agreement, bool $archive)
    {
        $this->authorizeAgreementManagement($request);
        DB::transaction(function () use ($agreement, $archive) {
            $current = AccommodationAgreement::whereKey($agreement->id)->lockForUpdate()->firstOrFail();
            if (($current->archived_at !== null) === $archive) {
                return;
            }
            $current->archived_at = $archive ? now() : null;
            $current->save();
            ActivityLog::record($archive ? 'accommodation.agreement.archived' : 'accommodation.agreement.restored', [
                'portal' => 'accommodation',
                'entity_type' => AccommodationAgreement::class,
                'entity_id' => $current->id,
            ]);
        });

        return back()->with('success', $archive ? 'Agreement archived.' : 'Agreement restored.');
    }

    private function authorizeAgreementManagement(Request $request): void
    {
        TenantDocument::authorizeStaff($request->user());
        abort_unless($request->user()->is_active && ! $request->attributes->get('user_view_actor'), 403);
    }

    public function destroy(AccommodationAgreement $agreement)
    {
        $this->authorizeAgreementManagement(request());
        $result = DB::transaction(function () use ($agreement) {
            $current = AccommodationAgreement::whereKey($agreement->id)->lockForUpdate()->firstOrFail();
            if (! $current->canDeleteFromGeneratedList()) {
                return null;
            }
            $path = $current->pdf_path;
            ActivityLog::record('accommodation.agreement.deleted', [
                'portal' => 'accommodation',
                'entity_type' => AccommodationAgreement::class,
                'entity_id' => $current->id,
                'properties' => ['client_name' => $current->client_name, 'status' => $current->status],
            ]);
            $current->delete();

            return ['path' => $path];
        });
        if ($result === null) {
            return back()->with('error', 'Signed, partially signed, or tenant-linked agreements must be retained. Restore archived unsigned agreements before deleting them.');
        }
        // A failed/rolled-back delete must never remove the agreement's evidence.
        if ($result['path']) {
            Storage::disk('local')->delete($result['path']);
        }

        return back()->with('success', 'Agreement deleted.');
    }

    private function withCurrentLayout(array $data, string $agreementType): array
    {
        $data['layout_version'] = AccommodationAgreement::LAYOUT_EXALT_2026_11;
        if ($agreementType === 'standard_flatmate') {
            $data['welcome_packages_after_house_rules'] = true;
        }

        return $data;
    }

    private function withWelcomePackages(array $data, ?array $source): array
    {
        unset($data['welcome_packages']);
        $packages = $source['data']['welcome_packages'] ?? null;
        if (! empty($packages['packages'])) {
            $data['welcome_packages'] = $packages;
        }

        return $data;
    }

    private function withPrimaryBankDetails(array $data, mixed $bank): array
    {
        if (! isset($data['subtenants'][0]) || ! is_array($bank)) {
            return $data;
        }

        // Use the linked applicant's saved values on issue and the stored snapshot on revision.
        foreach (['account_name', 'account_number'] as $field) {
            $value = $bank[$field] ?? null;
            $data['subtenants'][0]['bank_details'][$field] = is_string($value) ? $value : '';
        }

        return $data;
    }
}
