<?php

namespace App\Http\Controllers;

use App\Models\Program;
use App\Models\Setting;
use App\Services\FeaturedEducationPrograms;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FeaturedEducationProgramController extends Controller
{
    public function __invoke(Request $request)
    {
        $data = $request->validate([
            'program_ids' => ['required', 'array', 'list', 'size:'.FeaturedEducationPrograms::COUNT],
            'program_ids.*' => ['required', 'integer', 'distinct'],
        ]);

        $ids = array_map('intval', $data['program_ids']);

        DB::transaction(function () use ($ids): void {
            $published = Program::query()->whereKey($ids)->where('status', 'published')
                ->orderBy('id')->lockForUpdate()->get(['id', 'title', 'level']);

            if ($published->map(FeaturedEducationPrograms::qualification(...))->unique()->count() !== FeaturedEducationPrograms::COUNT) {
                throw ValidationException::withMessages([
                    'program_ids' => 'Choose ten distinct programmes that are currently published.',
                ]);
            }

            Setting::query()->upsert([[
                'key' => FeaturedEducationPrograms::SETTING,
                'value' => json_encode($ids, JSON_THROW_ON_ERROR),
                'type' => 'json',
                'label' => 'Education Journey Best 10 programme IDs',
                'group' => 'education',
            ]], ['key'], ['value', 'updated_at']);
        }, 3);

        Cache::store('array')->forget('setting:'.FeaturedEducationPrograms::SETTING);

        return back()->with('success', 'The Best 10 lineup is published.');
    }
}
