<?php

use App\Models\LeadTask;
use App\Models\User;
use App\Support\UploadValidation;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

$run = getenv('QA_RUN');
$origin = 'https://staging.epathways.co.nz';
if (realpath(getcwd()) !== '/var/www/epathways-staging' || ! preg_match('/^\d+-\d+$/', $run ?: '')) {
    throw new RuntimeException('Expected the staging directory and a workflow run identifier.');
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (rtrim((string) config('app.url'), '/') !== $origin || ! str_contains(strtolower(DB::connection()->getDatabaseName()), 'stag')) {
    throw new RuntimeException('Expected isolated staging configuration.');
}

$email = "gyinqp-{$run}@example.test";
$editTitle = "QA GYINQP edit {$run}";
$createTitle = "QA GYINQP create {$run}";
$candidate = defined(UploadValidation::class.'::TASK_BOARD_MAX_KB');
$user = User::withTrashed()->where('email', $email)->first();

switch (getenv('QA_MODE')) {
    case 'setup':
        if ($user) {
            throw new RuntimeException('Fixture already exists.');
        }
        $password = Str::random(48);
        $user = User::create(['role' => 'admin', 'name' => 'Task Upload QA', 'email' => $email,
            'password' => $password, 'is_active' => true]);
        LeadTask::create(['title' => $editTitle, 'created_by' => $user->id, 'assignee_id' => $user->id,
            'department' => 'admin', 'category' => 'General', 'status' => 'not_started', 'due_at' => now()->addDay()]);
        echo json_encode(compact('origin', 'email', 'password', 'editTitle', 'createTitle', 'candidate'), JSON_THROW_ON_ERROR);
        break;
    case 'verify':
        $tasks = LeadTask::where('created_by', $user->id)->get()->keyBy('title');
        $expected = [$editTitle => 'edit-20mb.pdf'];
        if ($candidate) {
            $expected[$createTitle] = 'create-20mb.pdf';
        }
        if ($tasks->count() !== count($expected)) {
            throw new RuntimeException('Unexpected task count after the upload checks.');
        }
        foreach ($expected as $title => $name) {
            $attachment = $tasks[$title]->attachments()->sole();
            if ($attachment->original_filename !== $name || (int) $attachment->size !== 20 * 1024 * 1024
                || Storage::disk('public')->size($attachment->file_path) !== 20 * 1024 * 1024) {
                throw new RuntimeException('The expected 20 MB upload was not persisted.');
            }
        }
        echo $candidate ? "Creation and editing each stored exactly one 20 MB PDF.\n" : "Editing stored a 20 MB PDF and creation rejected 15 MB.\n";
        break;
    case 'cleanup':
        if ($user) {
            foreach (LeadTask::withTrashed()->where('created_by', $user->id)->whereIn('title', [$editTitle, $createTitle])->get() as $task) {
                foreach ($task->attachments as $attachment) {
                    Storage::disk('public')->delete($attachment->file_path);
                }
                $task->forceDelete();
            }
            $user->forceDelete();
        }
        break;
    default:
        throw new RuntimeException('Unexpected fixture mode.');
}
