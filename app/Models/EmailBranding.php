<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Per-department email banner + CTA, managed in the admin UI. Resolution for any
 * branding key is: uploaded image here → file asset in config/email_branding.php
 * → the global default ePathways artwork.
 */
class EmailBranding extends Model
{
    public const NONE = 'none';

    protected $fillable = [
        'department', 'banner_path', 'footer_path', 'booking_url', 'call_number', 'hide_banner', 'hide_footer',
        // Editable footer text (per department).
        'footer_company', 'footer_website_label', 'footer_website_url',
        'footer_email', 'footer_whatsapp', 'footer_location',
    ];

    protected $casts = [
        'hide_banner' => 'boolean',
        'hide_footer' => 'boolean',
    ];

    public function getBannerUrlAttribute(): ?string
    {
        return $this->banner_path && Storage::disk('public')->exists($this->banner_path)
            ? self::abs(Storage::disk('public')->url($this->banner_path)) : null;
    }

    public function getFooterUrlAttribute(): ?string
    {
        return $this->footer_path && Storage::disk('public')->exists($this->footer_path)
            ? self::abs(Storage::disk('public')->url($this->footer_path)) : null;
    }

    private static function abs(string $url): string
    {
        return Str::startsWith($url, ['http://', 'https://'])
            ? $url
            : rtrim((string) config('app.url'), '/').'/'.ltrim($url, '/');
    }

    private static function absPublic(string $rel): string
    {
        return rtrim((string) config('app.url'), '/').'/'.ltrim($rel, '/');
    }

    /**
     * Resolve the banner + CTA to use for a branding key.
     *
     * @return array{bannerUrl: string, footerUrl: string, footerPath: string}
     */
    /**
     * Per-department accent colour for the baked CTA buttons (BOOK NOW / CALL).
     * Null = the default brand green. Immigration uses cyan.
     */
    public static function accentFor(?string $key): ?string
    {
        return [
            'immigration' => '#0692af',
        ][$key ?: 'default'] ?? null;
    }

    public static function resolveAssets(?string $key): array
    {
        if ($key === self::NONE) {
            return [
                'bannerUrl' => null,
                'footerUrl' => null,
                'footerPath' => null,
                'bookingUrl' => config('services.contact.booking_url') ?: rtrim((string) config('app.url'), '/').'/booking',
                'callNumber' => config('services.contact.phone'),
            ];
        }

        $key = $key ?: 'default';
        $cfg = config("email_branding.$key") ?: config('email_branding.default', []);
        $default = config('email_branding.default', []);
        $row = static::where('department', $key)->first();

        // Hidden = the email renders no banner / no CTA for this department.
        $bannerHidden = (bool) ($row?->hide_banner);
        $footerHidden = (bool) ($row?->hide_footer);

        // Banner (URL only) — DB upload → config asset → default artwork.
        if ($bannerHidden) {
            $bannerUrl = null;
        } elseif ($row && $row->banner_path && Storage::disk('public')->exists($row->banner_path)) {
            $bannerUrl = self::abs(Storage::disk('public')->url($row->banner_path));
        } elseif (($cfg['banner'] ?? null) && is_file(public_path($cfg['banner']))) {
            $bannerUrl = self::absPublic($cfg['banner']);
        } elseif (($default['banner'] ?? null) && is_file(public_path($default['banner']))) {
            $bannerUrl = self::absPublic($default['banner']);
        } else {
            $bannerUrl = self::absPublic('images/email/team-header.png');
        }

        // Footer/CTA — needs both a URL (preview) and a filesystem path (the
        // email bakes the BOOK NOW / CALL buttons onto the pixels).
        if ($footerHidden) {
            $footerPath = null;
            $footerUrl = null;
        } elseif ($row && $row->footer_path && Storage::disk('public')->exists($row->footer_path)) {
            $footerPath = Storage::disk('public')->path($row->footer_path);
            $footerUrl = self::abs(Storage::disk('public')->url($row->footer_path));
        } elseif (($cfg['footer'] ?? null) && is_file(public_path($cfg['footer']))) {
            $footerPath = public_path($cfg['footer']);
            $footerUrl = self::absPublic($cfg['footer']);
        } elseif (($default['footer'] ?? null) && is_file(public_path($default['footer']))) {
            $footerPath = public_path($default['footer']);
            $footerUrl = self::absPublic($default['footer']);
        } else {
            $footerPath = public_path('images/coffee-cta.png');
            $footerUrl = self::absPublic('images/coffee-cta.png');
        }

        // CTA button links: the BOOK NOW destination and the CALL number baked
        // onto the footer — per-department override, else the global contact config.
        $bookingUrl = ($row?->booking_url) ?: (config('services.contact.booking_url') ?: rtrim((string) config('app.url'), '/').'/booking');
        $callNumber = ($row?->call_number) ?: config('services.contact.phone');

        return compact('bannerUrl', 'footerUrl', 'footerPath', 'bookingUrl', 'callNumber');
    }

    /** Global fallback footer text — used when a department leaves a field blank. */
    private static function footerDefaults(): array
    {
        $siteUrl = rtrim((string) config('app.url'), '/');

        return [
            'company' => 'EP',
            'website_label' => preg_replace('#^https?://#', '', $siteUrl),
            'website_url' => $siteUrl,
            'email' => (string) config('services.contact.email'),
            'whatsapp' => "+64 21 227 8000 Emma\n+63939 5863 654 Bryll",
            'location' => '21 Vazey Way, Hobsonville, Auckland, 0618, New Zealand',
        ];
    }

    /**
     * Resolve the editable footer text for a branding key: a department's own
     * value wins, otherwise the global default. Every field is always present.
     *
     * @return array{company:string, website_label:string, website_url:string, email:string, whatsapp:string, location:string}
     */
    public static function resolveFooter(?string $key): array
    {
        $defaults = self::footerDefaults();
        $row = static::where('department', $key ?: 'default')->first();

        $pick = fn (string $col, string $default) => filled($row?->{$col}) ? (string) $row->{$col} : $default;

        return [
            'company' => $pick('footer_company', $defaults['company']),
            'website_label' => $pick('footer_website_label', $defaults['website_label']),
            'website_url' => $pick('footer_website_url', $defaults['website_url']),
            'email' => $pick('footer_email', $defaults['email']),
            'whatsapp' => $pick('footer_whatsapp', $defaults['whatsapp']),
            'location' => $pick('footer_location', $defaults['location']),
        ];
    }
}
