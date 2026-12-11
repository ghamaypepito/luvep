<?php

namespace App\Services\Accommodation;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

class AgreementSigners
{
    public static function indexes(array $people): array
    {
        $cutoff = CarbonImmutable::today('Pacific/Auckland')->subYearsNoOverflow(18)->toDateString();

        return array_keys(array_filter($people, function (array $person) use ($cutoff) {
            $dob = $person['dob'] ?? null;

            return $dob && $dob <= $cutoff;
        }));
    }

    public static function prepare(array $data, ?string $sourceEmail): array
    {
        $people = $data['subtenants'];
        $indexes = self::indexes($people);
        $today = CarbonImmutable::today('Pacific/Auckland')->toDateString();
        $errors = [];
        $emails = [];
        foreach ($people as $index => $person) {
            $dob = $person['dob'] ?? null;
            if (! $dob || $dob > $today) {
                $errors["data.subtenants.$index.dob"] = 'Enter a valid date of birth for sub-tenant '.($index + 1).'.';
            }
        }
        if (! in_array(0, $indexes, true)) {
            $errors['data.subtenants.0.dob'] ??= 'Put an adult first as the primary sub-tenant.';
        }

        foreach ($indexes as $index) {
            $email = $people[$index]['email'] ?? ($index === 0 ? $sourceEmail : null);
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errors["data.subtenants.$index.email"] = 'Enter a valid email for adult sub-tenant '.($index + 1).'.';
                continue;
            }
            $address = mb_strtolower($email);
            if (isset($emails[$address])) {
                $errors["data.subtenants.$index.email"] = 'Each adult must have their own email address.';
            }
            $emails[$address] = true;
            $people[$index]['email'] = $email;
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $data['subtenants'] = $people;
        $data['signer_indexes'] = $indexes;
        $data['recipient_email'] = $people[0]['email'];

        return $data;
    }
}
