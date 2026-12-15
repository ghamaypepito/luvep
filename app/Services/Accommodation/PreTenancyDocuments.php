<?php

namespace App\Services\Accommodation;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PreTenancyDocuments
{
    public const KINDS = ['valid_id', 'visa'];

    public const FILE_RULES = 'required|file|mimes:pdf,jpg,jpeg,png,heic,webp|max:20480';

    private const PENDING = 'pre-tenancy-pending';

    public function upload(Request $request): array
    {
        $data = $request->validate([
            'applicant' => 'required|uuid',
            'kind' => 'required|in:'.implode(',', self::KINDS),
            'file' => self::FILE_RULES,
        ]);

        $file = $data['file'];
        $path = $file->store(self::PENDING.'/'.now()->toDateString(), 'local');
        if (! $path) {
            throw new RuntimeException('Could not store the pre-tenancy upload.');
        }

        $name = $file->getClientOriginalName();

        return [
            'name' => $name,
            'token' => Crypt::encryptString(json_encode([
                'session' => $request->session()->getId(),
                'applicant' => $data['applicant'],
                'kind' => $data['kind'],
                'name' => $name,
                'path' => $path,
                'expires' => now()->addDay()->timestamp,
            ], JSON_THROW_ON_ERROR)),
        ];
    }

    /** Replace each validated upload token with private file metadata for saving. */
    public function resolveOccupants(Request $request, array $occupants): array
    {
        $errors = [];
        foreach ($occupants as $index => &$occupant) {
            foreach (self::KINDS as $kind) {
                if (! isset($occupant[$kind])) {
                    continue;
                }

                try {
                    $upload = json_decode(Crypt::decryptString($occupant[$kind]), true, flags: JSON_THROW_ON_ERROR);
                } catch (DecryptException|\JsonException) {
                    $upload = null;
                }

                if (! is_array($upload)
                    || ($upload['session'] ?? null) !== $request->session()->getId()
                    || ($upload['applicant'] ?? null) !== $occupant['document_key']
                    || ($upload['kind'] ?? null) !== $kind
                    || ($upload['expires'] ?? 0) <= now()->timestamp
                    || ! str_starts_with($upload['path'] ?? '', self::PENDING.'/')
                    || ! Storage::disk('local')->exists($upload['path'])) {
                    $label = $kind === 'valid_id' ? 'valid ID' : 'visa';
                    $errors["occupants.$index.$kind"] = 'Upload the '.$label.' again for Tenant '.($index + 2).'.';

                    continue;
                }

                $occupant[$kind] = ['path' => $upload['path'], 'name' => $upload['name']];
            }
            unset($occupant['document_key']);
        }
        unset($occupant);

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $occupants;
    }

    public function store(array $data, string $directory, array &$stored, array &$pending): array
    {
        $disk = Storage::disk('local');
        $documents = [];
        foreach (self::KINDS as $kind) {
            if (! isset($data[$kind])) {
                continue;
            }
            /** @var UploadedFile $file */
            $file = $data[$kind];
            $path = $file->store($directory, 'local');
            if (! $path) {
                throw new RuntimeException('Could not store the applicant document.');
            }
            $stored[] = $path;
            $documents[$kind] = ['path' => $path, 'name' => $file->getClientOriginalName()];
        }

        $occupants = $data['has_additional_occupants'] === 'yes' ? ($data['occupants'] ?? []) : [];
        foreach ($occupants as $index => &$occupant) {
            foreach (self::KINDS as $kind) {
                if (! isset($occupant[$kind])) {
                    continue;
                }
                $upload = $occupant[$kind];
                $path = $directory.'/tenant-'.($index + 2).'/'.Str::uuid().'-'.basename($upload['path']);
                if (! $disk->copy($upload['path'], $path)) {
                    throw new RuntimeException('Could not store the additional applicant document.');
                }
                $stored[] = $path;
                $pending[] = $upload['path'];
                $occupant['documents'][$kind] = ['path' => $path, 'name' => $upload['name']];
                unset($occupant[$kind]);
            }
        }
        unset($occupant);

        return [$documents, $occupants];
    }

    public static function download(Request $request, array $data, string $kind): BinaryFileResponse
    {
        abort_unless(in_array($kind, self::KINDS, true), 404);
        $documents = $data['documents'] ?? [];
        if ($request->query->has('occupant')) {
            $index = filter_var($request->query('occupant'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            abort_if($index === false, 404);
            $documents = $data['occupants'][$index]['documents'] ?? [];
        }

        $doc = $documents[$kind] ?? null;
        $disk = Storage::disk('local');
        abort_unless(! empty($doc['path']) && $disk->exists($doc['path']), 404);

        return response()->download(
            $disk->path($doc['path']),
            $doc['name'] ?? basename($doc['path']),
            [],
            $request->boolean('inline') ? 'inline' : 'attachment',
        );
    }

    public static function pruneExpiredUploads(): void
    {
        $disk = Storage::disk('local');
        $oldestRetainedDay = now()->subDay()->toDateString();
        foreach ($disk->directories(self::PENDING) as $directory) {
            $day = basename($directory);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day) && $day < $oldestRetainedDay) {
                $disk->deleteDirectory($directory);
            }
        }
    }
}
