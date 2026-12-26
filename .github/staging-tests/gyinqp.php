<?php

use App\Http\Controllers\TaskController;
use App\Models\LeadTask;
use App\Models\User;
use App\Support\UploadValidation;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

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
    case 'exercise':
        Auth::setUser($user);
        $controller = $app->make(TaskController::class);
        $existing = LeadTask::where('created_by', $user->id)->where('title', $editTitle)->sole();
        $submit = function (string $operation, int $mb, bool $shouldPass) use ($controller, $existing, $user, $createTitle): void {
            $path = tempnam(sys_get_temp_dir(), 'gyinqp-');
            $stream = fopen($path, 'wb');
            fwrite($stream, "%PDF-1.4\n% Synthetic staging test document\n");
            fseek($stream, $mb * 1024 * 1024 - 7);
            fwrite($stream, "\n%%EOF\n");
            fclose($stream);
            try {
                $file = new UploadedFile($path, "$operation-{$mb}mb.pdf", 'application/pdf', UPLOAD_ERR_OK, true);
                $request = Request::create('/api/tasks', 'POST', [
                    'task_type' => 'dept', 'title' => $createTitle, 'category' => 'General', 'department' => 'admin',
                    'due_at' => now()->addDay()->toDateTimeString(),
                ], [], ['attachments' => [$file]]);
                $request->setUserResolver(fn () => $user);
                $request->headers->set('referer', config('app.url').'/admin/tasks');
                $appResponse = $operation === 'create' ? $controller->store($request) : $controller->attach($request, $existing->id);
                if (! $shouldPass || ! $appResponse->isRedirection()) {
                    throw new RuntimeException("Unexpected response for $operation at $mb MB.");
                }
                echo "$operation accepted $mb MB.\n";
            } catch (ValidationException $exception) {
                if ($shouldPass || ! isset($exception->errors()['attachments.0'])) {
                    throw $exception;
                }
                echo "$operation rejected $mb MB: ".$exception->errors()['attachments.0'][0]."\n";
            } finally {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        };
        if ($candidate) {
            $submit('create', 21, false);
            $submit('edit', 21, false);
            $submit('create', 20, true);
        } else {
            $submit('create', 15, false);
        }
        $submit('edit', 20, true);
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
