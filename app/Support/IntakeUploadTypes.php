<?php

namespace App\Support;

/** Namespaced upload groups preserve the role and type in the existing private file map. */
final class IntakeUploadTypes
{
    public static function groups(): array
    {
        static $groups;
        if ($groups !== null) {
            return $groups;
        }
        $catalogue = json_decode(file_get_contents(resource_path('js/data/intakeUploadTypes.json')), true, flags: JSON_THROW_ON_ERROR);
        $groups = [];
        foreach ($catalogue['owners'] as $owner => $who) {
            foreach ($catalogue['types'] as $type => $label) {
                $groups["typed_{$owner}_{$type}"] = [
                    'owner' => $owner, 'type' => $type, 'label' => "{$who} - {$label}",
                ];
            }
        }

        return $groups;
    }

    public static function labels(): array
    {
        return array_map(fn (array $group) => $group['label'], self::groups());
    }

    public static function rules(): array
    {
        $rules = [];
        foreach (self::groups() as $key => $group) {
            $formats = match ($group['type']) {
                'passport_pdf' => 'pdf',
                'face_image' => 'jpg,jpeg',
                default => 'pdf,jpg,jpeg,png',
            };
            $rules["document_files.{$key}.*"] = "required|file|mimes:{$formats}|max:10240";
        }

        return $rules;
    }
}
