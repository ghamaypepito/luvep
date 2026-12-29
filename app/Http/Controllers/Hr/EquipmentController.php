<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Models\HrEmployee;
use App\Models\HrEquipment;
use App\Models\HrEquipmentEvent;
use App\Models\HrEquipmentIssuance;
use App\Services\Hr\EquipmentAcknowledgement;
use App\Services\Hr\EquipmentService;
use App\Services\Hr\HrAccess;
use App\Services\Hr\HrAudit;
use App\Services\Hr\HrContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class EquipmentController extends Controller
{
    public function index(Request $request)
    {
        $actor = $request->user();
        $context = app(HrContext::class);
        $preview = $context->isPreview($request);
        $userView = $request->attributes->has('user_view_actor');
        $subject = $preview ? $context->subject($request) : app(HrAccess::class)->employee($actor);
        $mine = $request->query('scope') === 'mine';
        $manage = ! $mine && ! $preview && app(EquipmentService::class)->canManage($actor);
        $service = app(EquipmentService::class);
        $scope = $preview || $mine ? [] : $service->scopedEmployees($actor);
        $ids = array_values(array_unique([...$scope, ...($subject ? [$subject->id] : [])]));
        $profile = $manage && $request->integer('employee') > 0 ? HrEmployee::with('user')->findOrFail($request->integer('employee')) : null;
        $items = HrEquipment::with(['employee.user', 'latestIssuance' => fn ($query) => $query->select(
            'hr_equipment_issuances.id', 'hr_equipment_issuances.hr_equipment_id', 'hr_equipment_issuances.status',
        )])
            ->when(! $manage, fn ($q) => $q->whereIn('hr_employee_id', $ids)->where('status', '!=', 'reserved'))
            ->when($profile, fn ($q) => $q->where('hr_employee_id', $profile->id))->latest('id')->get()
            ->map(fn ($i) => [...$i->only(['id', 'asset_tag', 'description', 'status', 'version', 'source', 'issued_at', 'returned_at', 'condition', 'category', 'serial_number', 'details']),
                'employee_name' => $i->employee?->user?->name, 'employee_number' => $i->employee?->employee_number,
                'department' => $i->employee?->department, 'position' => $i->employee?->position,
                'acknowledgement' => $i->latestIssuance?->status, 'can_return' => ! $preview && $service->canReturn($actor, $i)]);
        $history = HrEquipmentEvent::when(! $manage, fn ($q) => $q->whereIn('hr_employee_id', $ids))
            ->when($profile, fn ($q) => $q->where('hr_employee_id', $profile->id))->latest('id')->get()
            ->map(fn ($e) => $e->only(['id', 'asset_tag', 'description', 'action', 'condition', 'created_at']));
        $issueIds = $preview || $mine ? [] : $service->scopedEmployees($actor, 'equipment_issue');
        $employees = $preview || $mine ? [] : HrEmployee::with('user')->where('status', '!=', 'archived')->when(! $manage, fn ($q) => $q->whereIn('id', $issueIds))->get()->map(fn ($e) => ['id' => $e->id, 'name' => $e->user?->name]);

        $issuances = $preview || $userView ? [] : HrEquipmentIssuance::with('files:id,hr_equipment_issuance_id,original_filename')
            ->when(! $manage, fn ($q) => $q->where('hr_employee_id', $subject?->id)->whereNotIn('status', ['draft', 'cancelled_draft']))
            ->when($profile, fn ($q) => $q->where('hr_employee_id', $profile->id))
            ->orderByRaw("case when status in ('pending', 'issue_raised') then 0 else 1 end")
            ->latest('id')
            ->get(['id', 'hr_employee_id', 'status', 'snapshot', 'declaration', 'consent', 'concern', 'revision', 'signed_at', 'signature_method'])
            ->map(fn ($i) => [...$i->toArray(), 'detail_values' => $i->details(), 'can_sign' => $subject?->id === $i->hr_employee_id]);

        $employeeProfile = $profile ? [...$profile->only(['id', 'employee_number', 'department', 'position', 'status', 'office', 'employment_start']), 'name' => $profile->user?->name] : null;

        return Inertia::render('hr/Equipment', [...compact('items', 'history', 'employees', 'issuances', 'manage', 'employeeProfile'), 'scope' => $mine ? 'mine' : 'manage', 'canAddOwn' => ! $preview && $subject !== null, 'canManageEquipment' => ! $preview && $service->canManage($actor)]);
    }

    public function recordOwn(Request $request)
    {
        abort_if(app(HrContext::class)->isPreview($request), 403);
        $data = $request->validate(['description' => 'required|string|max:500', 'employee_id' => 'prohibited', 'asset_tag' => 'prohibited', 'source' => 'prohibited']);
        $item = app(EquipmentService::class)->recordOwn($request->user(), $data['description']);

        return $request->expectsJson() ? response()->json(['id' => $item->id], 201) : back()->with('success', 'Your equipment was added.');
    }

    public function store(Request $request)
    {
        $this->requireInteractive($request);
        $d = $request->validate([...$this->assetRules(), 'employee_id' => 'required|integer|exists:hr_employees,id',
            'issued_at' => 'nullable|date_format:Y-m-d|before_or_equal:today', 'draft' => 'sometimes|boolean',
            'attachments' => 'sometimes|array|max:3', 'attachments.*' => 'required|file|max:2048']);
        $attributes = array_diff_key($d, array_flip(['employee_id', 'asset_tag', 'description', 'attachments', 'draft']));
        $item = app(EquipmentService::class)->issue($request->user(), HrEmployee::findOrFail($d['employee_id']), $d['asset_tag'],
            $d['description'], $attributes, $d['attachments'] ?? [], (bool) ($d['draft'] ?? false));

        return $request->expectsJson() ? response()->json(['id' => $item->id], 201) : back()->with('success', 'Equipment assignment recorded.');
    }

    public function recordReturn(Request $request, HrEquipment $item)
    {
        $this->requireInteractive($request);
        $d = $request->validate(['condition' => 'required|string|max:2000', 'version' => 'required|integer|min:0']);
        $item = app(EquipmentService::class)->recordReturn($request->user(), $item, $d['condition'], (int) $d['version']);

        return $request->expectsJson() ? response()->json(['status' => $item->status]) : back()->with('success', 'Equipment return recorded.');
    }

    public function register(Request $request)
    {
        $this->requireInteractive($request);
        abort_unless(app(EquipmentService::class)->canManage($request->user()), 403);
        $data = $request->validate($this->assetRules());
        $request->merge(['asset_tag' => strtoupper(trim($data['asset_tag']))]);
        $data = [...$data, ...$request->validate(['asset_tag' => 'required|string|max:80|regex:/^[A-Z0-9][A-Z0-9._-]*$/|unique:hr_equipment,asset_tag'])];
        $asset = HrEquipment::create([...$data, 'status' => 'available']);
        app(HrAudit::class)->record($request->user(), 'equipment.registered', $asset);

        return back()->with('success', 'Asset added to the equipment register.');
    }

    public function inventoryStatus(Request $request, HrEquipment $item)
    {
        $this->requireInteractive($request);
        $data = $request->validate(['status' => 'required|in:available,maintenance,retired,pending_return', 'version' => 'required|integer|min:0']);
        app(EquipmentService::class)->setInventoryStatus($request->user(), $item, $data['status'], (int) $data['version']);

        return back()->with('success', 'Inventory status updated.');
    }

    public function updateAsset(Request $request, HrEquipment $item)
    {
        $this->requireInteractive($request);
        abort_unless(app(EquipmentService::class)->canManage($request->user()), 403);
        $rules = $this->assetRules();
        unset($rules['asset_tag']);
        $data = $request->validate([...$rules, 'version' => 'required|integer|min:0']);
        DB::transaction(function () use ($request, $item, $data) {
            $asset = HrEquipment::whereKey($item->id)->lockForUpdate()->firstOrFail();
            abort_unless($asset->source === 'hr_issued' && ! in_array($asset->status, ['issued', 'pending_return', 'reserved'], true)
                && $asset->version === (int) $data['version'], 409);
            $asset->update([...$data, 'version' => $asset->version + 1]);
            app(HrAudit::class)->record($request->user(), 'equipment.asset_updated', $asset, ['fields' => array_keys($data), 'version' => $asset->version]);
        });

        return back()->with('success', 'Equipment details updated.');
    }

    public function sign(Request $request, HrEquipmentIssuance $issuance, EquipmentAcknowledgement $service)
    {
        $this->requireInteractive($request);
        abort_unless($service->owns($request->user(), $issuance), 403);
        $data = $request->validate(['revision' => 'required|integer|min:1', 'method' => 'required|in:drawn,typed',
            'consent' => 'accepted', 'name' => 'required_if:method,typed|nullable|string|max:255',
            'drawing' => 'required_if:method,drawn|nullable|string|max:550000']);
        $service->sign($request->user(), $issuance, $data);

        return back()->with('success', 'Equipment acknowledgement signed.');
    }

    public function concern(Request $request, HrEquipmentIssuance $issuance, EquipmentAcknowledgement $service)
    {
        $this->requireInteractive($request);
        $data = $request->validate(['revision' => 'required|integer|min:1', 'reason' => 'required|string|max:2000']);
        $service->concern($request->user(), $issuance, (int) $data['revision'], $data['reason']);

        return back()->with('success', 'Equipment concern sent to HR.');
    }

    public function reopen(Request $request, HrEquipmentIssuance $issuance, EquipmentAcknowledgement $service)
    {
        $this->requireInteractive($request);
        $data = $request->validate(['revision' => 'required|integer|min:1', 'condition' => 'required|string|max:2000', 'accessories' => 'nullable|string|max:2000']);
        $service->reopen($request->user(), $issuance, (int) $data['revision'], $data);

        return back()->with('success', 'Equipment details updated and acknowledgement reopened.');
    }

    public function remind(Request $request, HrEquipmentIssuance $issuance, EquipmentAcknowledgement $service)
    {
        $this->requireInteractive($request);
        $data = $request->validate(['revision' => 'required|integer|min:1']);
        $service->remind($request->user(), $issuance, (int) $data['revision']);

        return back()->with('success', 'Acknowledgement reminder requested.');
    }

    public function publish(Request $request, HrEquipmentIssuance $issuance, EquipmentAcknowledgement $service)
    {
        $this->requireInteractive($request);
        $data = $request->validate(['revision' => 'required|integer|min:1']);
        $service->publish($request->user(), $issuance, (int) $data['revision']);

        return back()->with('success', 'Draft issued and employee acknowledgement requested.');
    }

    public function cancel(Request $request, HrEquipmentIssuance $issuance, EquipmentAcknowledgement $service)
    {
        $this->requireInteractive($request);
        $data = $request->validate(['revision' => 'required|integer|min:1']);
        $service->cancel($request->user(), $issuance, (int) $data['revision']);

        return back()->with('success', 'Draft cancelled and asset released.');
    }

    public function attachment(Request $request, HrEquipmentIssuance $issuance, int $file, EquipmentAcknowledgement $service)
    {
        $this->requireInteractive($request);
        $employeeAccess = ! in_array($issuance->status, ['draft', 'cancelled_draft'], true) && $service->owns($request->user(), $issuance);
        abort_unless($employeeAccess || app(EquipmentService::class)->canManage($request->user()), 403);
        $attachment = $issuance->files()->findOrFail($file);
        $response = response(base64_decode($attachment->contents), 200, [
            'Content-Type' => $attachment->mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition('attachment', $attachment->original_filename, 'supporting-file-'.$attachment->id));

        return $response;
    }

    public function pdf(Request $request, HrEquipmentIssuance $issuance, EquipmentAcknowledgement $service)
    {
        $this->requireInteractive($request);
        abort_unless($service->owns($request->user(), $issuance) || app(EquipmentService::class)->canManage($request->user()), 403);
        abort_unless($issuance->status === 'signed' && $issuance->signed_pdf, 404);

        return response(base64_decode($issuance->signed_pdf), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="equipment-acknowledgement-'.$issuance->id.'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function requireInteractive(Request $request): void
    {
        abort_if(app(HrContext::class)->isPreview($request) || $request->attributes->has('user_view_actor'), 403);
    }

    private function assetRules(): array
    {
        return [
            'asset_tag' => 'required|string|max:80', 'description' => 'required|string|max:500',
            'category' => 'nullable|in:Laptop,Headset,Monitor,Mobile,Other',
            'serial_number' => 'nullable|string|max:100', 'condition' => 'nullable|string|max:2000',
            'details' => 'nullable|array:make,model,accessories,notes,expected_return,purchased_at,specifications,processor,ram,storage,operating_system,charger,bag,connection,screen_size,resolution,power_cable,display_cable,imei,mobile_number,sim_card',
            'details.make' => 'nullable|string|max:120', 'details.model' => 'nullable|string|max:120',
            'details.accessories' => 'nullable|string|max:2000', 'details.notes' => 'nullable|string|max:2000',
            'details.expected_return' => 'nullable|date_format:Y-m-d',
            'details.purchased_at' => 'nullable|date_format:Y-m-d|before_or_equal:today',
            'details.specifications' => 'nullable|string|max:2000',
            'details.processor' => 'nullable|string|max:120', 'details.ram' => 'nullable|string|max:120',
            'details.storage' => 'nullable|string|max:120', 'details.operating_system' => 'nullable|string|max:120',
            'details.charger' => 'nullable|in:Yes,No', 'details.bag' => 'nullable|in:Yes,No',
            'details.connection' => 'nullable|in:Wired,Wireless,Bluetooth',
            'details.screen_size' => 'nullable|string|max:120', 'details.resolution' => 'nullable|string|max:120',
            'details.power_cable' => 'nullable|in:Yes,No', 'details.display_cable' => 'nullable|in:Yes,No',
            'details.imei' => 'nullable|string|max:40', 'details.mobile_number' => 'nullable|string|max:40',
            'details.sim_card' => 'nullable|in:Yes,No',
        ];
    }
}
