<?php

namespace App\Http\Controllers\Portal\Accommodation;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Models\PropertyDocumentReview;
use App\Models\PropertyHealthyHomesDocument;
use App\Models\PropertySafetyRecord;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PropertyRecordsController extends Controller
{
    public static function canAccess(Request $request): bool
    {
        $user = $request->user();

        return $user?->is_active && ($user->isAdmin() || $user->role === 'accommodation')
            && ! $request->attributes->has('user_view_actor');
    }

    public function index(Request $request, Property $property)
    {
        abort_unless(self::canAccess($request), 403);

        return response()->json([
            'documents' => $property->healthyHomesDocuments()->latest('id')->get(['id', 'category', 'name', 'created_at']),
            'safety' => $property->safetyRecords()->orderByDesc('recorded_on')->latest('id')->get(['id', 'category', 'recorded_on', 'title', 'details']),
            'reviews' => $property->documentReviews()->latest('id')->get(['id', 'status', 'checked_on', 'staff_name', 'follow_up', 'created_at']),
            'documentCategories' => PropertyHealthyHomesDocument::CATEGORIES,
            'safetyCategories' => PropertySafetyRecord::CATEGORIES,
            'reviewStatuses' => PropertyDocumentReview::STATUSES,
            'localDate' => now('Pacific/Auckland')->toDateString(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function storeDocument(Request $request, Property $property)
    {
        abort_unless(self::canAccess($request), 403);
        $data = $request->validate([
            'category' => ['required', Rule::in(array_keys(PropertyHealthyHomesDocument::CATEGORIES))],
            'file' => 'required|file|mimes:pdf,jpg,jpeg,png,doc,docx|extensions:pdf,jpg,jpeg,png,doc,docx|max:10240',
        ]);
        $file = $request->file('file');
        $name = mb_substr(basename(str_replace('\\', '/', $file->getClientOriginalName())), 0, 255);
        $path = $file->store("properties/{$property->id}/healthy-homes", PropertyHealthyHomesDocument::DISK);
        abort_unless(is_string($path) && $path !== '', 500, 'Could not store the document.');
        try {
            $document = DB::transaction(function () use ($request, $property, $data, $file, $path, $name) {
                $locked = Property::whereKey($property->id)->lockForUpdate()->firstOrFail();

                return $locked->healthyHomesDocuments()->create([
                    'category' => $data['category'],
                    'name' => $name,
                    'path' => $path,
                    'mime' => $file->getMimeType(),
                    'uploaded_by' => $request->user()->id,
                ]);
            });
        } catch (\Throwable $exception) {
            Storage::disk(PropertyHealthyHomesDocument::DISK)->delete($path);
            throw $exception;
        }

        return response()->json($document->only(['id', 'category', 'name', 'created_at']), 201);
    }

    public function viewDocument(Request $request, Property $property, string $document)
    {
        abort_unless(self::canAccess($request), 403);
        $file = $property->healthyHomesDocuments()->findOrFail($document);
        $disk = Storage::disk(PropertyHealthyHomesDocument::DISK);
        abort_unless($disk->exists($file->path), 404);
        $displayInline = in_array($file->mime, ['application/pdf', 'image/jpeg', 'image/png'], true);
        $headers = [
            'Content-Type' => $displayInline ? $file->mime : 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ];

        return $disk->response($file->path, $file->name, $headers, $displayInline ? 'inline' : 'attachment');
    }

    public function storeSafetyRecord(Request $request, Property $property)
    {
        abort_unless(self::canAccess($request), 403);
        $data = $request->validate([
            'category' => ['required', Rule::in(array_keys(PropertySafetyRecord::CATEGORIES))],
            'recorded_on' => $this->dateRules('required'),
            'title' => 'required|string|max:255',
            'details' => 'required|string|max:5000',
        ]);

        $record = $property->safetyRecords()->create([...$data, 'recorded_by' => $request->user()->id]);

        return response()->json($record->setVisible(['id', 'category', 'recorded_on', 'title', 'details']), 201);
    }

    public function storeReview(Request $request, Property $property)
    {
        abort_unless(self::canAccess($request), 403);
        $data = $request->validate([
            'review_id' => 'present|nullable|integer|min:1',
            'status' => ['required', Rule::in(array_keys(PropertyDocumentReview::STATUSES))],
            'checked_on' => $this->dateRules('nullable|required_if:status,reviewed,follow_up_required'),
            'follow_up' => 'nullable|required_if:status,follow_up_required|prohibited_if:status,reviewed|string|max:5000',
        ], ['follow_up.prohibited_if' => 'Clear outstanding follow-up before marking this property Reviewed.']);

        $review = DB::transaction(function () use ($request, $property, $data) {
            $locked = Property::whereKey($property->id)->lockForUpdate()->firstOrFail();
            $currentId = $locked->documentReviews()->latest('id')->value('id');
            if (($currentId === null ? null : (int) $currentId) !== ($data['review_id'] === null ? null : (int) $data['review_id'])) {
                throw ValidationException::withMessages(['review_id' => 'Another staff member saved a review. Reopen the Property Details tab before updating it.']);
            }

            return $locked->documentReviews()->create([
                'status' => $data['status'],
                'checked_on' => $data['checked_on'] ?? null,
                'follow_up' => $data['follow_up'] ?? null,
                'updated_by' => $request->user()->id,
                'staff_name' => $request->user()->name,
            ]);
        });

        return response()->json($review->setVisible(['id', 'status', 'checked_on', 'staff_name', 'follow_up', 'created_at']), 201);
    }

    private function dateRules(string $presence): string
    {
        return $presence.'|date_format:Y-m-d|before_or_equal:'.now('Pacific/Auckland')->toDateString();
    }
}
