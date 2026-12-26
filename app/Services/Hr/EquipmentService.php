<?php

namespace App\Services\Hr;

use App\Models\HrChecklistTask;
use App\Models\HrEmployee;
use App\Models\HrEquipment;
use App\Models\HrEquipmentEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class EquipmentService
{
    public function scopedEmployees(User $actor, ?string $kind = null): array
    {
        if (! app(ChecklistService::class)->eligibleOwner($actor)) {
            return [];
        }

        return HrChecklistTask::where('owner_user_id', $actor->id)->whereNull('completed_at')->whereIn('kind', $kind ? [$kind] : ['equipment_issue', 'equipment_return'])->with('checklist')->get()->pluck('checklist.hr_employee_id')->unique()->values()->all();
    }

    public function canManage(User $actor): bool
    {
        $access = app(HrAccess::class);

        return $access->allows($actor, 'operations.manage') || ($access->internal($actor) && $actor->isAdmin());
    }

    public function canHandle(User $actor, HrEmployee $employee, string $kind): bool
    {
        return $this->canManage($actor) || in_array($employee->id, $this->scopedEmployees($actor, $kind), true);
    }

    public function issue(User $actor, HrEmployee $employee, string $assetTag, string $description, array $attributes = [], array $files = [], bool $draft = false): HrEquipment
    {
        abort_unless($this->canHandle($actor, $employee, 'equipment_issue'), 403);
        abort_if($draft && ! $this->canManage($actor), 403);
        $assetTag = strtoupper(trim($assetTag));
        Validator::make(compact('assetTag', 'description'), ['assetTag' => 'required|string|max:80|regex:/^[A-Z0-9][A-Z0-9._-]*$/', 'description' => 'required|string|max:500'])->validate();

        return DB::transaction(function () use ($actor, $employee, $assetTag, $description, $attributes, $files, $draft) {
            HrEmployee::whereKey($employee->id)->lockForUpdate()->firstOrFail();
            abort_if($employee->fresh()->status === 'archived', 409);
            // A locking read after insert-or-ignore sees a concurrent winner even under MySQL REPEATABLE READ.
            HrEquipment::query()->insertOrIgnore(['asset_tag' => $assetTag, 'description' => $description, 'hr_employee_id' => $employee->id, 'status' => 'returned', 'created_at' => now(), 'updated_at' => now()]);
            $item = HrEquipment::where('asset_tag', $assetTag)->lockForUpdate()->firstOrFail();
            abort_if($item->source === 'self_reported', 409, 'Staff-added equipment cannot be reassigned as an HR-issued asset.');
            abort_unless(in_array($item->status, ['available', 'returned'], true), 409, 'Choose equipment that is available for issuance.');
            $item->update([...$attributes, 'description' => $description, 'hr_employee_id' => $employee->id, 'status' => $draft ? 'reserved' : 'issued',
                'issued_at' => $attributes['issued_at'] ?? now(), 'returned_at' => null, 'condition' => $attributes['condition'] ?? null, 'version' => $item->version + 1]);
            app(EquipmentAcknowledgement::class)->create($actor, $employee, $item, $files, $draft);
            if ($draft) {
                app(HrAudit::class)->record($actor, 'equipment.draft_saved', $item, ['employee_id' => $employee->id, 'version' => $item->version]);
            } else {
                $this->recordIssue($actor, $item);
            }

            return $item;
        }, 3);
    }

    public function recordIssue(User $actor, HrEquipment $asset): void
    {
        $this->event($actor, $asset, 'issued');
    }

    public function recordOwn(User $actor, string $description): HrEquipment
    {
        $employee = app(HrAccess::class)->employee($actor);
        abort_unless($employee, 403);
        $description = trim($description);
        Validator::make(compact('description'), ['description' => 'required|string|max:500'])->validate();

        return DB::transaction(function () use ($actor, $employee, $description) {
            $employee = HrEmployee::whereKey($employee->id)->lockForUpdate()->firstOrFail();
            abort_unless(app(HrAccess::class)->employee($actor)?->id === $employee->id, 403);
            $item = HrEquipment::create(['hr_employee_id' => $employee->id, 'asset_tag' => 'SELF-'.Str::uuid(),
                'description' => $description, 'source' => 'self_reported', 'status' => 'issued', 'issued_at' => now(), 'version' => 1]);
            $this->event($actor, $item, 'self_reported');

            return $item;
        });
    }

    public function canReturn(User $actor, HrEquipment $item): bool
    {
        return ($item->employee && $this->canHandle($actor, $item->employee, 'equipment_return'))
            || ($item->source === 'self_reported' && app(HrAccess::class)->employee($actor)?->id === $item->hr_employee_id);
    }

    public function recordReturn(User $actor, HrEquipment $item, string $condition, int $version): HrEquipment
    {
        abort_unless($this->canReturn($actor, $item), 403);
        Validator::make(compact('condition'), ['condition' => 'required|string|max:2000'])->validate();

        return DB::transaction(function () use ($actor, $item, $condition, $version) {
            $item = HrEquipment::whereKey($item->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->canReturn($actor, $item), 403);
            if ($item->status === 'returned') {
                return $item;
            }
            abort_unless(in_array($item->status, ['issued', 'pending_return'], true), 409);
            abort_unless($item->version === $version, 409, 'This asset changed. Refresh before recording its return.');
            $issuance = $item->latestIssuance;
            if ($issuance && in_array($issuance->status, ['pending', 'issue_raised'], true)) {
                $issuance->update(['status' => 'cancelled']);
            }
            $item->update(['status' => 'returned', 'returned_at' => now(), 'condition' => $condition, 'version' => $version + 1]);
            $this->event($actor, $item, 'returned');

            return $item;
        });
    }

    public function setInventoryStatus(User $actor, HrEquipment $item, string $status, int $version): void
    {
        abort_unless($this->canManage($actor), 403);
        DB::transaction(function () use ($actor, $item, $status, $version) {
            $item = HrEquipment::whereKey($item->id)->lockForUpdate()->firstOrFail();
            abort_unless($item->source !== 'self_reported' && $item->version === $version, 409);
            abort_if($item->status === 'reserved', 409);
            $assigned = in_array($item->status, ['issued', 'pending_return'], true);
            abort_unless($assigned ? $status === 'pending_return' : in_array($status, ['available', 'maintenance', 'retired'], true), 409);
            $item->update(['status' => $status, 'version' => $item->version + 1]);
            app(HrAudit::class)->record($actor, 'equipment.status_changed', $item, ['status' => $status]);
        });
    }

    private function event(User $actor, HrEquipment $item, string $action): void
    {
        HrEquipmentEvent::create(['hr_equipment_id' => $item->id, 'hr_employee_id' => $item->hr_employee_id, 'actor_id' => $actor->id, 'action' => $action, 'asset_tag' => $item->asset_tag, 'description' => $item->description, 'condition' => $item->condition, 'created_at' => now()]);
        app(HrAudit::class)->record($actor, 'equipment.'.$action, $item, ['employee_id' => $item->hr_employee_id, 'version' => $item->version]);
        app(HrEvents::class)->record('equipment.'.$action, $item, $actor, 'equipment:'.$item->id.':'.$item->version);
    }
}
