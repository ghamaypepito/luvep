<?php

use App\Http\Controllers\TaskController;
use App\Models\LeadTask;
use App\Models\LeadTaskAttachment;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

if (realpath(getcwd()) !== '/var/www/epathways-production') {
    throw new RuntimeException('Expected production directory.');
}
$release = json_decode(file_get_contents('.deployment-source.json'), true, 512, JSON_THROW_ON_ERROR);
if (($release['commit'] ?? null) !== '14a51a78bc1a7bb9a590a3508d1cc536c4fc35ca') {
    throw new RuntimeException('Expected the exact release for PR #380.');
}

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$database = DB::connection();
if (! $database->getDatabaseName() || str_contains(strtolower($database->getDatabaseName()), 'stag')) {
    throw new RuntimeException('Expected the production application database.');
}
foreach (['users', 'lead_tasks', 'lead_task_attachments'] as $table) {
    $engine = $database->selectOne('select ENGINE as engine from information_schema.TABLES where TABLE_SCHEMA = database() and TABLE_NAME = ?', [$table]);
    if (strtolower($engine->engine ?? '') !== 'innodb') {
        throw new RuntimeException('Synthetic fixtures require transactional tables.');
    }
}

$key = Str::random(24);
$email = "gyinqp-{$key}@example.test";
$newTitle = "QA GYINQP create {$key}";
$editTitle = "QA GYINQP edit {$key}";
$root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gyinqp-'.$key;
if (! mkdir($root, 0700)) {
    throw new RuntimeException('Could not create isolated attachment storage.');
}
$files = new Filesystem;
$disk = Storage::build(['driver' => 'local', 'root' => $root.'/attachments', 'throw' => true]);
Storage::set('public', $disk);
Mail::fake();
Notification::fake();
$dispatcher = Model::getEventDispatcher();
Model::unsetEventDispatcher();
$taskIds = [];
$uploadedIds = [];
$database->beginTransaction();

try {
    $user = User::create(['role' => 'admin', 'name' => 'Synthetic Task Upload QA', 'email' => $email,
        'password' => Str::random(48), 'is_active' => true]);
    Auth::setUser($user);
    $existing = LeadTask::create(['title' => $editTitle, 'created_by' => $user->id, 'assignee_id' => $user->id,
        'department' => 'admin', 'category' => 'General', 'status' => 'not_started', 'due_at' => now()->addDay()]);
    $taskIds[] = $existing->id;
    $controller = $app->make(TaskController::class);

    foreach (['create', 'edit'] as $operation) {
        foreach ([21, 20] as $megabytes) {
            $filename = "$operation-{$megabytes}mb.pdf";
            $path = $root.DIRECTORY_SEPARATOR.$filename;
            $stream = fopen($path, 'wb');
            $bytes = $megabytes * 1024 * 1024;
            fwrite($stream, "%PDF-1.4\n% Synthetic production verification\n");
            fseek($stream, $bytes - 7);
            fwrite($stream, "\n%%EOF\n");
            fclose($stream);
            $file = new UploadedFile($path, $filename, 'application/pdf', UPLOAD_ERR_OK, true);
            $route = $operation === 'create' ? '/api/tasks' : "/api/tasks/{$existing->id}/attachments";
            $request = Request::create($route, 'POST', [
                'task_type' => 'dept', 'title' => $newTitle, 'category' => 'General', 'department' => 'admin',
                'due_at' => now()->addDay()->toDateTimeString(),
            ], [], ['attachments' => [$file]]);
            $request->setUserResolver(fn () => $user);
            $request->headers->set('referer', config('app.url').'/admin/tasks');
            try {
                $response = $operation === 'create' ? $controller->store($request) : $controller->attach($request, $existing->id);
                if ($megabytes !== 20 || ! $response->isRedirection()) {
                    throw new RuntimeException("Unexpected response from $operation at $megabytes MB.");
                }
                $task = $operation === 'create' ? LeadTask::where('created_by', $user->id)->where('title', $newTitle)->sole() : $existing;
                $taskIds[] = $task->id;
                $attachment = $task->attachments()->sole();
                $uploadedIds[] = $attachment->id;
                if ($attachment->original_filename !== $filename || (int) $attachment->size !== $bytes
                    || $disk->size($attachment->file_path) !== $bytes) {
                    throw new RuntimeException("$operation did not save exactly 20 MB.");
                }
                echo "$operation accepted 20 MB and saved the exact file size.\n";
            } catch (ValidationException $error) {
                $message = $error->errors()['attachments.0'][0] ?? '';
                if ($megabytes !== 21 || ! preg_match('/20[, ]?480|20 MB/i', $message)) {
                    throw $error;
                }
                if (($operation === 'create' && LeadTask::where('created_by', $user->id)->where('title', $newTitle)->exists())
                    || ($operation === 'edit' && $existing->attachments()->exists())) {
                    throw new RuntimeException("The rejected $operation upload created a record.");
                }
                echo "$operation rejected 21 MB at the 20 MB file limit.\n";
            }
        }
    }
} finally {
    $database->rollBack();
    if ($dispatcher !== null) {
        Model::setEventDispatcher($dispatcher);
    }
    if (! $files->deleteDirectory($root) || is_dir($root)) {
        throw new RuntimeException('Could not remove synthetic upload files.');
    }
}

if (User::withTrashed()->where('email', $email)->exists() || LeadTask::withTrashed()->whereKey($taskIds)->exists()
    || LeadTaskAttachment::whereKey($uploadedIds)->exists()) {
    throw new RuntimeException('Synthetic records were not rolled back.');
}
echo "Synthetic records and temporary files removed. No notifications or mail dispatched.\n";
