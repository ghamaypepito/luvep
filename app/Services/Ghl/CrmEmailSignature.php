<?php

namespace App\Services\Ghl;

use App\Models\Setting;
use App\Models\User;

final class CrmEmailSignature
{
    public static function preferences(User $user): array
    {
        return Setting::get('unified_crm_email.user.'.$user->id, []);
    }

    public static function render(User $user): array
    {
        $preferences = self::preferences($user);
        $lines = $preferences['signatureLines'] ?? [['text' => $preferences['signature'] ?? '']];
        $html = [];
        $text = [];

        foreach ($lines as $line) {
            $content = nl2br(e($line['text']), false);
            foreach (['bold' => 'b', 'italic' => 'i', 'underline' => 'u'] as $style => $tag) {
                if (! empty($line[$style])) {
                    $content = "<{$tag}>{$content}</{$tag}>";
                }
            }
            $url = $line['url'] ?? '';
            if ($url) {
                $content = '<a href="'.e($url).'">'.$content.'</a>';
            }
            $html[] = $content ?: '<br>';
            $text[] = $line['text'].($url ? ' ('.$url.')' : '');
        }

        if (! empty($preferences['logoUrl'])) {
            $alt = $preferences['logoAlt'];
            $html[] = '<img src="'.e($preferences['logoUrl']).'" alt="'.e($alt).'" width="96" style="display:block;width:96px;max-width:100%;height:auto;border:0;margin-top:8px">';
            $text[] = $alt;
        }

        return [
            'html' => '<div style="font-family:Arial,sans-serif;font-size:13px;line-height:1.5;color:#18283f">'.implode('<br>', $html).'</div>',
            'text' => trim(implode("\n", $text)),
        ];
    }
}
