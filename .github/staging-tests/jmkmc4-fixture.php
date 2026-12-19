<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$first = App\Models\School::create(['name' => 'QA Main School']);
$second = App\Models\School::create(['name' => 'QA Partner School']);
foreach ([
    ['qa-specializations-all', 'QA Bachelor of Applied Management', 'Human Resources, Management', null],
    ['qa-specializations-single', 'QA Single Specialization', 'Business Analytics', 'Auckland'],
    ['qa-specializations-none', 'QA No Specialization', null, 'Wellington'],
] as [$slug, $title, $specialization, $location]) {
    $program = App\Models\Program::create([
        'slug' => $slug, 'title' => $title, 'institution' => $first->name, 'school_id' => $first->id,
        'category' => 'diplomas', 'status' => 'published', 'level' => 7, 'location' => $location,
        'specialization' => $specialization, 'tuition_fee' => 19900,
        'description' => 'Synthetic program used to verify the public overview.',
    ]);
    if ($slug === 'qa-specializations-all') {
        $program->additionalSchools()->attach($second->id, [
            'position' => 1, 'tuition_fee' => 27600,
            'specialization' => "management;\nStrategic Management, Supply Chain Logistics",
        ]);
    }
}
