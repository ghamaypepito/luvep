<?php

namespace App\Services\MediaDrive;

use App\Models\MediaFile;
use App\Models\MediaFolder;
use App\Models\MediaShare;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Organize
{
    public function __construct(private Access $access, private Library $library) {}

    private function root(User $user, MediaFolder $folder): MediaFolder
    {
        $root = $this->access->assertFolder($user, $folder);
        abort_unless($this->access->canShare($user) && ! $root->isPurchaseInvoice(), 403);

        return $root;
    }

    public function destinations(User $user, MediaFolder $folder): array
    {
        $folders = $this->root($user, $folder)->subtree()->get(['id', 'name', 'ancestry'])->keyBy('id');

        return $folders->map(function (MediaFolder $destination) use ($folders) {
            $path = array_map(fn (int $id) => $folders[$id]->name, $destination->ancestorIds());

            return ['id' => $destination->id, 'path' => implode(' / ', [...$path, $destination->name])];
        })->sortBy('path', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
    }

    public function move(User $user, MediaFolder $destination, array $ids): int
    {
        $root = $this->root($user, $destination);

        return DB::transaction(function () use ($root, $user, $destination, $ids) {
            // Sharing changes lock this same root before affecting inherited access.
            MediaFolder::whereKey($root->id)->lockForUpdate()->firstOrFail();
            $destination = MediaFolder::findOrFail($destination->id);
            $this->root($user, $destination);
            $folders = $root->subtree()->get(['id', 'ancestry'])->keyBy('id');
            $files = MediaFile::whereIn('folder_id', $folders->keys())->whereKey($ids)
                ->orderBy('id')->lockForUpdate()->get();
            abort_unless($files->count() === count($ids), 422, 'Choose files from the same client folder as the destination.');

            $sharedFolders = MediaShare::whereIn('folder_id', $folders->keys())
                ->whereNull('revoked_at')->where('expires_at', '>', now())
                ->pluck('folder_id')->map(fn ($id) => (int) $id)->unique()->all();
            $scope = fn (MediaFolder $folder) => array_values(array_intersect($sharedFolders, [...$folder->ancestorIds(), $folder->id]));
            $destinationScope = $scope($destination);
            $moved = 0;
            foreach ($files as $file) {
                $from = $folders[$file->folder_id];
                if ($from->id === $destination->id) {
                    continue;
                }
                if ($scope($from) !== $destinationScope) {
                    throw ValidationException::withMessages(['destination' => 'Moving here would change access through an existing sharing link. Choose a folder with the same sharing access.']);
                }

                $file->update(['folder_id' => $destination->id]);
                $this->library->event($destination, 'file_moved', $user->id, null, $file, ['from_folder_id' => $from->id]);
                $from->touch();
                $moved++;
            }
            if ($moved > 0) {
                $destination->touch();
                $root->touch();
            }

            return $moved;
        }, 3);
    }

    public function rename(User $user, MediaFile $file, string $name): MediaFile
    {
        $root = $this->root($user, $file->folder);

        return DB::transaction(function () use ($user, $file, $name, $root) {
            MediaFolder::whereKey($root->id)->lockForUpdate()->firstOrFail();
            $file = MediaFile::whereKey($file->id)->lockForUpdate()->firstOrFail();
            $this->root($user, $file->folder);
            $name = trim($name);
            if ($name === '' || in_array($name, ['.', '..'], true) || Uploads::safeName($name) !== $name
                || strcasecmp(pathinfo($name, PATHINFO_EXTENSION), pathinfo($file->original_name, PATHINFO_EXTENSION)) !== 0) {
                throw ValidationException::withMessages(['name' => 'Enter a file name without slashes or control characters and keep the original extension.']);
            }
            if ($file->displayName() !== $name) {
                $previous = $file->displayName();
                $file->update(['display_name' => $name === $file->original_name ? null : $name]);
                $this->library->event($file->folder, 'file_renamed', $user->id, null, $file, ['previous_name' => $previous, 'name' => $name]);
            }

            return $file;
        }, 3);
    }
}
