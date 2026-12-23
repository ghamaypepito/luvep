<?php

namespace App\Services;

use App\Models\User;

final class AffiliateAgreementTemplates
{
    public const CORPORATE = 'affiliate-corporate';

    public const CORPORATE_COMMISSION_LIMIT = 12000;

    public const OPTIONS = [
        self::CORPORATE => 'Affiliate Partner Agreement - Corporate',
        'affiliate-ph' => 'Affiliate Partner Agreement PH',
        'affiliate-india' => 'Affiliate Partner Agreement India',
        'interim-ph' => 'Interim Affiliate Agreement PH',
        'interim-india' => 'Interim Affiliate Agreement India',
    ];

    public static function fields(string $key): array
    {
        if ($key === self::CORPORATE) {
            return [
                ['group' => 'Agreement', 'fields' => [self::field('effective_date', 'Effective date', 'e.g. 15 January 2027')]],
                ['group' => 'Affiliate Partner details', 'fields' => [
                    self::field('corporate_name', 'Company legal name'),
                    self::field('corporate_country', 'Country of registration'),
                    self::field('corporate_licence', 'Trade Licence Number'),
                    self::field('corporate_office', 'Registered office address'),
                ]],
                ['group' => 'Commission and Payment', 'fields' => [
                    self::field('commission_and_payment', 'Section 7 terms') + [
                        'type' => 'textarea', 'rows' => 9, 'maxLength' => self::CORPORATE_COMMISSION_LIMIT,
                    ],
                ]],
                ['group' => 'Student commissions (Schedule A)', 'fields' => [
                    self::field('corporate_nz_1_5', 'New Zealand – 1 to 5 students') + ['type' => 'textarea'],
                    self::field('corporate_nz_6plus', 'New Zealand – 6 or more students') + ['type' => 'textarea'],
                    self::field('corporate_au', 'Australia students') + ['type' => 'textarea'],
                ]],
                ['group' => 'Signatures', 'fields' => [
                    self::field('company_signatory', 'ePways signatory'),
                    self::field('company_title', 'ePways designation'),
                    self::field('corporate_representative', 'Authorised representative name'),
                    self::field('agent_title', 'Authorised representative designation'),
                    self::field('company_date', 'ePways signing date'),
                    self::field('agent_date', 'Affiliate Partner signing date'),
                ]],
            ];
        }

        $interim = str_starts_with($key, 'interim-');
        $india = str_ends_with($key, '-india');

        $partner = [
            self::field('agent_full_name', 'Affiliate Partner full name'),
            self::field('agent_passport', 'Passport number'),
            self::field('agent_city', 'Address', 'City, region, country'),
        ];
        if (! $interim) {
            array_splice($partner, 1, 0, [self::field('agent_citizenship', 'Citizenship')]);
        }
        if ($key === 'affiliate-india') {
            $partner[] = self::field('affiliate_email', 'Affiliate Partner email');
        }
        $groups = [
            ['group' => 'Agreement', 'fields' => [self::field('effective_date', 'Effective date', 'e.g. 15 January 2027')]],
            ['group' => 'Affiliate Partner details', 'fields' => $partner],
        ];
        if ($india) {
            $groups[] = ['group' => 'Student visa fee share (NZD)', 'fields' => self::feeFields('student', ['4,000', '2,350', '1,650'])];
            $groups[] = ['group' => 'Visitor visa fee share (NZD)', 'fields' => self::feeFields('visitor', ['3,000', '1,700', '1,300'])];
        } else {
            $groups[] = ['group' => 'Student commissions (PhP)', 'fields' => [
                self::field('nz_1_5_amount', 'New Zealand – 1 to 5 students', 'e.g. PhP 10,000.00'),
                self::field('nz_6plus_amount', 'New Zealand – 6 or more students', 'e.g. PhP 20,000.00'),
                self::field('au_amount', 'Australia students', 'Negotiated and agreed in writing'),
            ]];
        }
        $groups[] = ['group' => 'Signatures', 'fields' => [
            self::field('company_signatory', 'ePways signatory'),
            ...($interim ? [] : [self::field('company_title', 'ePways designation'), self::field('agent_title', 'Affiliate Partner designation')]),
            self::field('company_date', 'ePways signing date'),
            self::field('agent_date', 'Affiliate Partner signing date'),
        ]];

        return $groups;
    }

    public static function defaults(string $key, User $agent): array
    {
        if ($key === self::CORPORATE) {
            return [
                'corporate_name' => $agent->name ?? '',
                'company_signatory' => 'Dinah Suarin',
                'company_title' => 'Founder & Chief Executive Officer',
                'commission_and_payment' => trim(file_get_contents(resource_path('views/agreements/affiliate/corporate-commission-and-payment.txt'))),
                'corporate_nz_1_5' => '50% of Consultation Fee per enrolled student',
                'corporate_nz_6plus' => 'Subject to separate discussion and mutual agreement in writing.',
                'corporate_au' => 'Commission percentage negotiable and agreed in writing on a case-by-case basis.',
            ];
        }

        return [
            'agent_full_name' => $agent->name ?? '',
            'agent_city' => $agent->location ?? '',
            'company_signatory' => str_starts_with($key, 'interim-') ? 'Eireen Serrano' : 'Dinah Suarin',
            ...match ($key) {
                'affiliate-ph' => ['company_title' => 'Founder & Chief Executive Officer', 'agent_title' => 'Affiliate Partner (Independent Contractor)'],
                'affiliate-india' => ['company_title' => 'Director', 'agent_title' => 'Individual', 'affiliate_email' => $agent->email ?? ''],
                default => [],
            },
        ];
    }

    private static function feeFields(string $prefix, array $examples): array
    {
        return [
            self::field($prefix.'_total_fee', 'Total fee', 'e.g. NZD '.$examples[0]),
            self::field($prefix.'_ep_share', 'ePways share', 'e.g. NZD '.$examples[1]),
            self::field($prefix.'_partner_share', 'Affiliate Partner share', 'e.g. NZD '.$examples[2]),
        ];
    }

    private static function field(string $key, string $label, ?string $placeholder = null): array
    {
        return ['key' => $key, 'label' => $label, 'placeholder' => $placeholder ?? $label];
    }
}
