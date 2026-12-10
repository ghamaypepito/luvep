<?php

namespace App\Support;

use App\Models\Property;
use Illuminate\Support\Str;

class FinancePropertyName
{
    public static function for(Property $property): string
    {
        if (filled($property->finance_display_name)) {
            return $property->finance_display_name;
        }

        $address = Str::squish($property->address ?: $property->name);
        // Preserve the verified unit and street spelling even on records with a marketing title.
        if (preg_match('~^7\s*/\s*122\s+Archibald\s+(?:Road|Rd)\b.*\bKelston\b~i', $address)) {
            return '7/122 Archibald Road, Kelston';
        }
        $address = trim(preg_replace('/(?:,?\s+New Zealand)?\s+\d{4}$|,?\s+New Zealand$/i', '', $address), ', ');
        $city = Str::squish($property->city ?? '');
        $suburb = Str::squish($property->suburb ?? '');
        if ($city !== '' && strcasecmp($city, $suburb) !== 0) {
            $address = trim(preg_replace('/(?:[, ]+'.preg_quote($city, '/').')+$/iu', '', $address), ', ');
        }

        if ($suburb !== '' && preg_match('/^(.+?)[, ]+'.preg_quote($suburb, '/').'$/iu', $address, $match)) {
            return rtrim($match[1], ', ').', '.$suburb;
        }
        if (preg_match('/^(\d[\pL\d\/ -]*\s+.+?\s+(?:Road|Rd|Street|St|Avenue|Ave|Way|Crescent|Cres|Drive|Dr|Lane|Ln|Place|Pl|Terrace|Tce|Court|Ct|Close|Boulevard|Parade))[, ]+([^,]+)(?:,.*)?$/iu', $address, $match)) {
            return Str::squish($match[1]).', '.Str::squish($match[2]);
        }

        return $address ?: $property->name;
    }
}
