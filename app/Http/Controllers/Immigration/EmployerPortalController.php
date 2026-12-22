<?php

namespace App\Http\Controllers\Immigration;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\ImmigrationEmployer;
use App\Models\ImmigrationEmployerEngagement;
use App\Models\ImmigrationJobCheck;
use App\Models\User;
use App\Services\Immigration\EmployerEngagementDocuments;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class EmployerPortalController extends Controller
{
    public function track(Request $request, int $employer)
    {
        $user = $request->user();
        if ($user->role === User::ROLE_EMPLOYER) {
            abort_unless($user->is_active && (int) $user->immigration_employer_id === $employer, 404);

            return to_route('employer-portal.dashboard');
        }

        $this->staff($request);

        return to_route('portal.immigration.employers.show', $employer);
    }

    public function requestAccess(Request $request, int $employer)
    {
        $this->staff($request);
        DB::transaction(function () use ($request, $employer) {
            $record = ImmigrationEmployer::lockForUpdate()->findOrFail($employer);
            $this->requireContact($record);
            if ($record->portal_requested_at || $record->portalAccount()->withTrashed()->exists()) {
                throw ValidationException::withMessages(['error' => 'Portal access has already been requested or created.']);
            }

            $record->forceFill(['portal_requested_at' => now(), 'portal_requested_by' => $request->user()->id,
                'updated_by' => $request->user()->id, 'update_summary' => 'Portal access requested'])->save();
            ActivityLog::record('immigration_employer.portal_requested', ['properties' => ['employer_id' => $record->id]]);
        });

        return back()->with('success', 'Employer portal access requested.');
    }

    public function invitations(Request $request)
    {
        $this->staff($request);
        $encrypted = $request->session()->pull('employer_credentials');
        if ($encrypted) {
            Inertia::encryptHistory();
        }

        return inertia('admin/EmployerPortalInvitations', [
            'invitations' => ImmigrationEmployer::query()->whereNotNull('portal_requested_at')
                ->select('id', 'legal_name', 'contact_email', 'portal_requested_at')
                ->with('portalAccount:id,immigration_employer_id,email,is_active')
                ->orderByDesc('portal_requested_at')->paginate(25),
            'canManageLoginDetails' => $request->user()->can('administer-accounts'),
            'credentials' => $encrypted ? json_decode(Crypt::decryptString($encrypted), true, flags: JSON_THROW_ON_ERROR) : null,
        ])->toResponse($request)->header('Cache-Control', 'private, no-store');
    }

    public function generate(Request $request, int $employer)
    {
        $this->staff($request);
        $password = app(\App\Services\PortalPassphrase::class)->generate();
        try {
            $account = $this->createAccount($employer, $password);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['error' => 'An account already exists for this employer or contact email. Refresh the invitations list.']);
        }

        $login = route('login');
        try {
            $delivery = Mail::raw("Your EP Employer Portal account is ready.\n\nLogin URL: {$login}\nEmail: {$account->email}\nPassword: {$password}\n\nPlease change your password after signing in.", function ($message) use ($account) {
                $message->to($account->email)->subject('Your EP Employer Portal login details');
            });
        } catch (\Throwable) {
            // The account already exists. Keep the one-time copy dialog
            // available and never log the message body or credentials.
            $delivery = null;
        }

        return to_route('admin.employer-portal-invitations')->with([
            'success' => $delivery ? 'Employer credentials sent to the mail service.' : 'Account created. Email delivery was not confirmed. Copy the details to share them with the employer.',
            'employer_credentials' => Crypt::encryptString(json_encode([
                'email' => $account->email, 'password' => $password, 'name' => $account->name,
                'lead_id' => 'Employer #'.$employer,
            ], JSON_THROW_ON_ERROR)),
        ]);
    }

    public function resetInvitationPassword(Request $request, int $employer)
    {
        $this->staff($request);
        $request->validate(['confirm_reset' => ['required', 'accepted']]);

        $credentials = DB::transaction(function () use ($employer) {
            $record = ImmigrationEmployer::lockForUpdate()->findOrFail($employer);
            $account = $record->portalAccount()->lockForUpdate()->firstOrFail();
            abort_unless($account->is_active && $account->role === User::ROLE_EMPLOYER, 422, 'The employer account is inactive.');
            $password = app(\App\Services\PortalPassphrase::class)->generate();
            $account->forceFill(['password' => $password, 'remember_token' => null])->save();
            app(\App\Services\Immigration\FamilyAssessmentAccess::class)->removeDatabaseSessions($account);
            ActivityLog::record('immigration_employer.portal_password_reset', [
                'entity_type' => ImmigrationEmployer::class, 'entity_id' => $record->id,
                'properties' => ['account_id' => $account->id],
            ]);

            return ['email' => $account->email, 'password' => $password, 'name' => $account->name,
                'login_url' => route('login'), 'lead_id' => 'Employer #'.$record->id];
        });

        return response()->json(['credentials' => $credentials])->header('Cache-Control', 'private, no-store');
    }

    private function createAccount(int $employer, string $password): User
    {
        return DB::transaction(function () use ($employer, $password) {
            $record = ImmigrationEmployer::lockForUpdate()->findOrFail($employer);
            $this->requireContact($record);
            $email = strtolower(trim($record->contact_email));
            if (! $record->portal_requested_at || $record->portalAccount()->withTrashed()->exists()) {
                throw ValidationException::withMessages(['error' => 'An employer needs a pending request and no existing account.']);
            }
            if (User::withTrashed()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
                throw ValidationException::withMessages(['error' => 'This email already belongs to an account. Ask an administrator to review the employer contact.']);
            }

            $account = $record->portalAccount()->create([
                'name' => $record->contact_name ?: $record->legal_name,
                'email' => $email,
                'password' => $password,
                'role' => User::ROLE_EMPLOYER,
                'is_active' => true,
            ]);
            ActivityLog::record('immigration_employer.portal_credentials_generated', ['properties' => ['employer_id' => $record->id]]);

            return $account;
        });

    }

    public function dashboard(Request $request)
    {
        $record = $this->ownEmployer($request);

        return inertia('EmployerClientDashboard', [
            'employer' => $record->only(['legal_name', 'accreditation_expires_on']),
            'employerEngagement' => $record->engagements()->first()?->summary(),
            'employerInvoice' => $this->invoiceSummary($record->documentDrafts()->where('kind', 'invoice')->whereNotNull('invoice_document_id')->first()),
            'jobChecks' => $record->jobChecks()->with([
                'engagements',
                'documentDrafts' => fn ($drafts) => $drafts->where('kind', 'invoice')->whereNotNull('invoice_document_id')
                    ->select('id', 'job_check_id'),
            ])->orderByDesc('id')->paginate(25, ['id', 'role_title', 'stage'])->through(function (ImmigrationJobCheck $job) {
                return [
                    ...$job->only(['id', 'role_title', 'stage']),
                    'engagement' => $job->engagements->first()?->summary(),
                    'standalone_invoice' => $this->invoiceSummary($job->documentDrafts->first()),
                ];
            }),
            'stages' => ImmigrationJobCheck::STAGES,
        ]);
    }

    private function invoiceSummary(?\App\Models\ImmigrationEmployerDocumentDraft $draft): ?array
    {
        return $draft ? ['id' => $draft->id, 'number' => $draft->invoiceNumber()] : null;
    }

    public function standaloneInvoice(Request $request, int $invoice, EmployerEngagementDocuments $documents)
    {
        $employer = $this->ownEmployer($request);
        $draft = \App\Models\ImmigrationEmployerDocumentDraft::query()
            ->where(fn ($query) => $query->where('employer_id', $employer->id)
                ->orWhereIn('job_check_id', $employer->jobChecks()->select('id')))
            ->where('kind', 'invoice')->whereNotNull('invoice_document_id')->findOrFail($invoice);

        return response($documents->bytes($draft->invoice_document_id), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$draft->invoiceNumber().'-invoice.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function engagementPdf(Request $request, int $pack, string $document, EmployerEngagementDocuments $documents)
    {
        $record = $this->ownEngagement($request, $pack);
        $id = match ($document) {
            'agreement' => $record->agreement_document_id,
            'invoice' => $record->invoice_document_id,
            'signed' => $record->signed_document_id,
        };
        abort_unless($id, 404);
        $bytes = $documents->bytes($id);
        if ($document === 'agreement') {
            $request->session()->put('employer_document_review.'.$pack, hash('sha256', $bytes));
        }

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$record->invoiceNumber().'-'.$document.'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function signEngagement(Request $request, int $pack, EmployerEngagementDocuments $documents)
    {
        $record = $this->ownEngagement($request, $pack);
        $signature = $request->validate([
            'signer_name' => ['required', 'string', 'max:160'],
            'signer_title' => ['required', 'string', 'max:100'],
            'signature_data' => ['required', 'string', 'max:1500000'],
            'terms_accepted' => ['accepted'],
        ]);
        $documents->sign($record, $request->user(), $request->session()->get('employer_document_review.'.$pack), $signature);
        $request->session()->forget('employer_document_review.'.$pack);

        return back()->with('success', 'Employer agreement signed.');
    }

    private function ownEngagement(Request $request, int $id): ImmigrationEmployerEngagement
    {
        $employer = $this->ownEmployer($request);

        return ImmigrationEmployerEngagement::where(fn ($query) => $query->where('employer_id', $employer->id)
            ->orWhereIn('job_check_id', $employer->jobChecks()->select('id')))->findOrFail($id);
    }

    public function changePassword(Request $request)
    {
        $this->ownEmployer($request);
        $data = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', 'different:current_password', Password::defaults()],
        ]);
        $request->user()->update(['password' => $data['password']]);
        $request->session()->regenerate();

        return back()->with('success', 'Password updated.');
    }

    private function ownEmployer(Request $request): ImmigrationEmployer
    {
        $user = $request->user();
        abort_unless($user->role === User::ROLE_EMPLOYER && $user->is_active && $user->immigration_employer_id, 403);

        return ImmigrationEmployer::findOrFail($user->immigration_employer_id);
    }

    private function staff(Request $request): void
    {
        $user = $request->user();
        abort_unless(! $request->attributes->has('user_view_actor') && $user->is_active && (
            $user->isAdmin() || $user->hasAnyRole(['immigration', ...User::IMMIGRATION_ROLES])
        ), 403);
    }

    private function requireContact(ImmigrationEmployer $employer): void
    {
        if (! filter_var($employer->contact_email, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages(['error' => 'Add a valid employer contact email first.']);
        }
    }
}
