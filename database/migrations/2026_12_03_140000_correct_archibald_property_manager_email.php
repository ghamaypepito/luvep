<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $matches = DB::table('accommodation_properties')
            ->where('is_active', true)
            ->whereIn('code', ['#09', '09', '#9', '9'])
            ->whereRaw("LOWER(TRIM(COALESCE(NULLIF(address, ''), name))) LIKE ?", ['7/122 archibald road%kelston%'])
            ->whereRaw('LOWER(TRIM(property_manager_email)) = ?', ['ls3.newage@harcourts.co.nz']);

        $ids = (clone $matches)->limit(2)->pluck('id');
        if ($ids->count() === 1) {
            $matches->where('id', $ids->sole())->update(['property_manager_email' => 'rentals3.newage@harcourts.co.nz']);
        }
    }

    public function down(): void
    {
        // A rollback must not overwrite a later contact correction.
    }
};
