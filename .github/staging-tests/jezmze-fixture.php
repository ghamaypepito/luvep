<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

foreach (['education', 'admin'] as $role) {
    App\Models\User::factory()->create(['role' => $role, 'email' => $role.'@qa.example.test']);
}

$primary = App\Models\School::create(['name' => 'QA Primary Institute']);
$partner = App\Models\School::create(['name' => 'QA Partner Institute']);
foreach ([
    ['QA Engineering Diploma', 'Civil Engineering'],
    ['QA Applied Management', 'Human Resources, Management'],
    ['QA Programme Without Specialization', null],
] as [$title, $specialization]) {
    $program = App\Models\Program::create([
        'title' => $title, 'school_id' => $primary->id, 'category' => 'diplomas',
        'status' => 'published', 'level' => 6, 'location' => 'Invercargill',
        'specialization' => $specialization, 'tuition_fee' => 20500,
    ]);
    if ($title === 'QA Applied Management') {
        $program->additionalSchools()->attach($partner->id, [
            'position' => 1, 'specialization' => "management;\nSupply Chain Logistics",
        ]);
    }
}
