<?php

namespace App\Http\Controllers;

use App\Models\AccommodationHomeEnquiry as Enquiry;
use App\Models\EoiSubmission;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AccommodationHomeEnquiryController extends Controller
{
    public function create()
    {
        return inertia('accommodation/HomeEnquiry', [
            'submissionToken' => (string) Str::uuid(),
            'suburbs' => Enquiry::SUBURBS,
            'otherSuburb' => Enquiry::OTHER_SUBURB,
            'furnishings' => Enquiry::FURNISHING,
            'budgets' => Enquiry::BUDGETS,
            'stays' => Enquiry::STAYS,
        ]);
    }

    public function store(Request $request)
    {
        $suburbs = $request->input('suburbs');
        $hasOther = is_array($suburbs) && in_array(Enquiry::OTHER_SUBURB, $suburbs, true);
        $data = $request->validate([
            'submission_token' => ['required', 'uuid'],
            'full_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['required', 'string', 'max:40', 'regex:/\A(?=(?:\D*\d){7,15}\D*\z)\+?[0-9(). -]+\z/'],
            'suburbs' => ['required', 'array', 'min:1', 'max:11'],
            'suburbs.*' => ['required', 'string', 'distinct', Rule::in(Enquiry::SUBURBS)],
            'other_suburb' => [Rule::excludeIf(! $hasOther), 'required', 'string', 'max:255'],
            'home_size' => ['required', 'string', 'max:255'],
            'household_size' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'furnishing' => ['required', Rule::in(Enquiry::FURNISHING)],
            'weekly_budget' => ['required', 'integer', Rule::in(Enquiry::BUDGETS)],
            'move_in_date' => ['required', 'date_format:Y-m-d'],
            'stay_duration' => ['required', Rule::in(Enquiry::STAYS)],
            'requirements' => ['required', 'string', 'max:4000'],
        ], ['phone.regex' => 'Enter a valid phone number.']);

        Enquiry::firstOrCreate(
            ['submission_token' => $data['submission_token']],
            [...$data, 'source' => Enquiry::SOURCE],
        );

        return redirect()->route('accommodation.home-enquiry.create')->with('success', 'Your enquiry has been submitted.');
    }

    public function index()
    {
        return inertia('portal/accommodation/ColdLeads', [
            'enquiries' => Enquiry::query()
                ->select(['id', 'full_name', 'email', 'phone', 'suburbs', 'other_suburb', 'weekly_budget'])
                ->latest('id')->paginate(20, pageName: 'enquiries')->withQueryString(),
            'registrations' => EoiSubmission::query()->unarchived()->cold()
                ->select(['id', 'full_legal_name', 'email', 'mobile'])
                ->latest('id')->paginate(20, pageName: 'registrations')->withQueryString(),
        ]);
    }

    public function show(Enquiry $enquiry)
    {
        return inertia('portal/accommodation/ColdLeadDetails', ['enquiry' => $enquiry]);
    }
}
