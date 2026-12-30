<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\EnglishClassEnrollment;
use App\Models\EnglishInstructor;
use Illuminate\Http\Request;

class EnglishInstructorController extends Controller
{
    public function index()
    {
        return inertia('portal/english/Instructors', [
            'portal' => 'english',
            'instructors' => EnglishInstructor::orderBy('name')->orderBy('id')->get(['id', 'name', 'email', 'phone']),
        ]);
    }

    public function show(EnglishInstructor $instructor)
    {
        $classes = $instructor->classes()
            ->with(['enrollments' => fn ($query) => $query
                ->whereIn('status', ['active', 'completed'])
                ->whereHas('lead', fn ($lead) => $lead->where('is_english_student', true))
                ->with('lead:id,first_name,last_name,lead_id')])
            ->orderBy('name')->orderBy('id')->get(['id', 'name', 'status', 'english_instructor_id']);

        return inertia('portal/english/Instructors', [
            'portal' => 'english',
            'instructor' => $instructor->only(['id', 'name', 'email', 'phone']),
            'classes' => $classes->map(fn ($class) => [
                'id' => $class->id,
                'name' => $class->name,
                'status' => $class->status,
                'learners' => $class->enrollments->map(fn (EnglishClassEnrollment $enrollment) => [
                    'id' => $enrollment->lead_id,
                    'reference' => $enrollment->lead->lead_id,
                    'name' => trim($enrollment->lead->first_name.' '.$enrollment->lead->last_name) ?: 'Unknown',
                    'status' => $enrollment->status,
                ]),
            ]),
        ]);
    }

    public function store(Request $request)
    {
        $instructor = EnglishInstructor::create($this->validateDetails($request));

        return to_route('portal.english.instructors.show', $instructor)->with('success', 'Instructor added.');
    }

    public function update(Request $request, EnglishInstructor $instructor)
    {
        $instructor->update($this->validateDetails($request));

        return back()->with('success', 'Instructor updated.');
    }

    private function validateDetails(Request $request): array
    {
        return $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:50',
        ]);
    }
}
