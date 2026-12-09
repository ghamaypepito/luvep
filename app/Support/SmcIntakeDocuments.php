<?php

namespace App\Support;

final class SmcIntakeDocuments
{
    public static function categories(): array
    {
        static $categories;

        return $categories ??= json_decode(
            file_get_contents(resource_path('js/data/smcIntakeDocuments.json')),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
    }

    public static function labels(): array
    {
        return array_map(fn (array $category) => $category['label'], self::categories());
    }
}
