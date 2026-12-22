<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AccommodationRenewalRequestController extends Controller
{
    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:150',
            'email' => 'required|email|max:254',
            'phone' => 'required|string|max:40',
            'property' => 'required|string|max:255',
        ]);
        DB::table('accommodation_renewal_requests')->insert($data + [
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return back()->with('success', 'Your renewal request was received. The Accommodation team will follow up.');
    }
}
