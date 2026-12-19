<?php

namespace App\Http\Controllers;

use App\Services\Education\VisaApplicationProgress;

class ClientEducationVisaProcessController
{
    public function __invoke(VisaApplicationProgress $progress)
    {
        $lead = request()->user()->lead;

        return inertia('portal/lead/VisaApplicationProcess', [
            'currentStep' => $lead ? $progress->currentStep($lead) : null,
        ]);
    }
}
