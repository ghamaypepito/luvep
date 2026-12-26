<?php

namespace App\Services\Hr;

use App\Models\HrEmployee;
use App\Models\HrEquipment;
use App\Models\HrEquipmentIssuance;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EquipmentAcknowledgement
{
    public function create(User $actor, HrEmployee $employee, HrEquipment $asset, array $files = [], bool $draft = false): void
    {
        $issuance = HrEquipmentIssuance::create([
            'hr_equipment_id' => $asset->id, 'hr_employee_id' => $employee->id, 'issued_by' => $actor->id,
            'asset_version' => $asset->version, 'status' => $draft ? 'draft' : 'pending',
            'snapshot' => [
                'employee' => $employee->user?->name, 'employee_number' => $employee->employee_number,
                'department' => $employee->department, 'position' => $employee->position, 'issuer' => $actor->name,
                'asset_tag' => $asset->asset_tag, 'description' => $asset->description, 'serial_number' => $asset->serial_number,
                'category' => $asset->category, 'condition' => $asset->condition, 'details' => $asset->details ?? [],
                'date_issued' => $asset->issued_at->copy()->timezone('Pacific/Auckland')->toDateString(),
            ],
            'declaration' => HrEquipmentIssuance::DECLARATION, 'consent' => HrEquipmentIssuance::CONSENT,
        ]);
        foreach ($files as $file) {
            $attributes = app(HrFile::class)->validate($file);
            $issuance->files()->create([
                'original_filename' => $attributes['original_filename'], 'mime' => $attributes['mime'],
                'contents' => base64_encode(file_get_contents($file->getRealPath())),
            ]);
        }
    }

    public function owns(User $actor, HrEquipmentIssuance $issuance): bool
    {
        return app(HrAccess::class)->employee($actor)?->id === $issuance->hr_employee_id;
    }

    public function sign(User $actor, HrEquipmentIssuance $issuance, array $input): void
    {
        abort_unless($this->owns($actor, $issuance), 403);
        $image = $input['method'] === 'drawn' ? $this->signature($input['drawing'] ?? '') : null;
        $name = $input['method'] === 'typed' ? trim($input['name']) : $actor->name;

        $this->updateCurrent($issuance, (int) $input['revision'], function (HrEquipmentIssuance $current) use ($actor, $input, $image, $name) {
            abort_unless($this->owns($actor, $current), 403);
            if ($current->status === 'signed') {
                return;
            }
            abort_unless($current->status === 'pending', 409);
            $current->fill(['signature_method' => $input['method'], 'signed_name' => $name,
                'signed_by' => $actor->id, 'signed_at' => now()]);
            $pdf = Pdf::loadView('hr.equipment-acknowledgement', ['issuance' => $current, 'drawing' => $image])->setPaper('a4')->output();
            $current->update(['signed_pdf' => base64_encode($pdf), 'status' => 'signed']);
            app(HrAudit::class)->record($actor, 'equipment.acknowledged', $current, ['fields' => [$input['method']], 'version' => $current->revision]);
        });
    }

    public function concern(User $actor, HrEquipmentIssuance $issuance, int $revision, string $reason): void
    {
        abort_unless($this->owns($actor, $issuance), 403);
        $this->updateCurrent($issuance, $revision, function (HrEquipmentIssuance $current) use ($actor, $reason) {
            abort_unless($this->owns($actor, $current), 403);
            abort_unless($current->status === 'pending', 409);
            $current->update(['status' => 'issue_raised', 'concern' => $reason]);
            app(HrAudit::class)->record($actor, 'equipment.concern_raised', $current, ['version' => $current->revision]);
            app(HrEvents::class)->record('equipment.concern_raised', $current, $actor, "equipment-concern:{$current->id}:{$current->revision}");
        });
    }

    public function reopen(User $actor, HrEquipmentIssuance $issuance, int $revision, array $corrections): void
    {
        abort_unless(app(EquipmentService::class)->canManage($actor), 403);
        $this->updateCurrent($issuance, $revision, function (HrEquipmentIssuance $current, HrEquipment $asset) use ($actor, $corrections) {
            abort_unless($current->status === 'issue_raised', 409);
            $previous = $current->snapshot;
            $details = [...$previous['details'], 'accessories' => $corrections['accessories'] ?? null];
            $asset->update(['condition' => $corrections['condition'], 'details' => $details]);
            $current->update(['snapshot' => [...$previous, 'condition' => $corrections['condition'], 'details' => $details],
                'status' => 'pending', 'revision' => $current->revision + 1]);
            app(HrAudit::class)->record($actor, 'equipment.acknowledgement_corrected', $current, ['fields' => ['condition', 'accessories'], 'version' => $current->revision]);
            app(HrEvents::class)->record('equipment.acknowledgement_requested', $current, $actor, "equipment-reopened:{$current->id}:{$current->revision}");
        });
    }

    public function remind(User $actor, HrEquipmentIssuance $issuance, int $revision): void
    {
        abort_unless(app(EquipmentService::class)->canManage($actor), 403);
        $this->updateCurrent($issuance, $revision, function (HrEquipmentIssuance $current) use ($actor) {
            abort_unless($current->status === 'pending', 409);
            $date = now()->toDateString();
            app(HrEvents::class)->record('equipment.acknowledgement_requested', $current, $actor, "equipment-reminder:{$current->id}:{$current->revision}:{$date}");
        });
    }

    public function publish(User $actor, HrEquipmentIssuance $issuance, int $revision): void
    {
        abort_unless(app(EquipmentService::class)->canManage($actor), 403);
        $this->updateCurrent($issuance, $revision, function (HrEquipmentIssuance $current, HrEquipment $asset) use ($actor) {
            abort_unless($current->status === 'draft' && $asset->status === 'reserved', 409);
            abort_unless($current->employee->status === 'active', 409, 'The employee must be active before equipment can be issued.');
            $current->update(['status' => 'pending', 'revision' => $current->revision + 1]);
            $asset->update(['status' => 'issued']);
            app(EquipmentService::class)->recordIssue($actor, $asset);
        });
    }

    public function cancel(User $actor, HrEquipmentIssuance $issuance, int $revision): void
    {
        abort_unless(app(EquipmentService::class)->canManage($actor), 403);
        $this->updateCurrent($issuance, $revision, function (HrEquipmentIssuance $current, HrEquipment $asset) use ($actor) {
            abort_unless($current->status === 'draft' && $asset->status === 'reserved', 409);
            $current->update(['status' => 'cancelled_draft']);
            $asset->update(['status' => 'available', 'hr_employee_id' => null, 'issued_at' => null, 'version' => $asset->version + 1]);
            app(HrAudit::class)->record($actor, 'equipment.draft_cancelled', $current, ['version' => $current->revision]);
        });
    }

    private function updateCurrent(HrEquipmentIssuance $issuance, int $revision, callable $change): void
    {
        DB::transaction(function () use ($issuance, $revision, $change) {
            $asset = HrEquipment::whereKey($issuance->hr_equipment_id)->lockForUpdate()->firstOrFail();
            $current = HrEquipmentIssuance::whereKey($issuance->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($asset->status, ['issued', 'pending_return', 'reserved'], true) && $asset->latestIssuance()->value('hr_equipment_issuances.id') === $current->id
                && (int) $current->revision === $revision, 409, 'This issuance changed. Reopen it to review the latest details.');
            $change($current, $asset);
        }, 3);
    }

    private function signature(string $data): string
    {
        $prefix = 'data:image/png;base64,';
        $bytes = str_starts_with($data, $prefix) ? base64_decode(substr($data, strlen($prefix)), true) : false;
        $info = $bytes ? @getimagesizefromstring($bytes) : false;
        if (! $info || $info[2] !== IMAGETYPE_PNG || max($info[0], $info[1]) > 1000 || ! ($png = @imagecreatefromstring($bytes))) {
            throw ValidationException::withMessages(['drawing' => 'Draw a signature using the signature field.']);
        }
        for ($y = 0; $y < $info[1]; $y++) {
            for ($x = 0; $x < $info[0]; $x++) {
                $pixel = imagecolorsforindex($png, imagecolorat($png, $x, $y));
                if ($pixel['alpha'] < 100 && min($pixel['red'], $pixel['green'], $pixel['blue']) < 235) {
                    ob_start();
                    imagesavealpha($png, true);
                    imagepng($png);

                    return $prefix.base64_encode(ob_get_clean());
                }
            }
        }

        throw ValidationException::withMessages(['drawing' => 'Draw a signature before submitting.']);
    }
}
