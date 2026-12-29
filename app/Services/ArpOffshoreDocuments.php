<?php

namespace App\Services;

use App\Models\AffiliateApplication;
use Illuminate\Validation\ValidationException;

final class ArpOffshoreDocuments
{
    public const COMPANY = 'ARP Smart Migration Consultancy LLC';

    public const AGREEMENT = 'consultancy_offshore_arp';

    public const AGREEMENT_CURRENCY = 'aed';

    public const PROPOSAL = 'proposal_offshore_arp';

    public const BANK = [
        'bank_account_holder' => self::COMPANY,
        'bank_account_name' => self::COMPANY,
        'bank_account_currency' => 'AED',
        'bank_iban' => 'AE700860000009001352527',
        'bank_swift' => 'WIOBAEADXXX',
        'bank_account_number' => '9001352527',
        'bank_routing_code' => '808610001',
    ];

    public static function contact(): ?array
    {
        $matches = AffiliateApplication::query()
            ->where('applicant_type', 'company')->where('decision', 'approved')->whereNull('archived_at')
            ->where('name', self::COMPANY)->whereHas('user', fn ($user) => $user->where('role', 'agent'))
            ->limit(2)->get(['id', 'representative_name', 'representative_email', 'representative_phone']);
        if ($matches->count() !== 1) {
            return null;
        }
        $record = $matches->first();
        if (! filled($record->representative_name) || (! filled($record->representative_email) && ! filled($record->representative_phone))) {
            return null;
        }

        return $record->only(['representative_name', 'representative_email', 'representative_phone']);
    }

    public static function requireContact(): array
    {
        return self::contact() ?? throw ValidationException::withMessages([
            'arp_contact' => 'Link one approved ARP Company application and add its representative name and email or phone in Affiliate Partners.',
        ]);
    }

    public static function bank(array $overrides): array
    {
        return array_replace(self::BANK, array_intersect_key($overrides, self::BANK));
    }
}
