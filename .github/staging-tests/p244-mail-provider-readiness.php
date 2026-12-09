<?php

// Read Laravel's merged configuration in isolated processes. Only report
// transport types and comparisons, never addresses, endpoints or secrets.
require 'vendor/autoload.php';
{
    $app = require 'bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $default = (string) config('mail.default');
    $mailers = (array) config('mail.mailers');
    $active = $mailers[$default] ?? [];
    $transport = $active['transport'] ?? 'unknown';
    $outbound = ['smtp', 'sendmail', 'ses', 'ses-v2', 'mailgun', 'postmark', 'resend'];
    $candidates = in_array($transport, ['failover', 'roundrobin'], true)
        ? array_values(array_intersect(array_map(fn ($name) => $mailers[$name]['transport'] ?? '', $active['mailers'] ?? []), $outbound))
        : array_values(array_intersect([$transport], $outbound));
    $smtp = $transport === 'smtp' ? $active : ($mailers['smtp'] ?? []);
    $url = (string) ($smtp['url'] ?? '');
    $parsed = $url === '' ? [] : (parse_url($url) ?: []);
    $endpoint = strtolower((string) ($parsed['host'] ?? $smtp['host'] ?? ''));
    echo json_encode([
        'transport' => in_array($transport, array_merge($outbound, ['failover', 'roundrobin', 'log', 'array']), true) ? $transport : 'other',
        'outbound' => $candidates,
        'smtp' => in_array('smtp', $candidates, true) ? hash('sha256', json_encode([$endpoint, (int) ($parsed['port'] ?? $smtp['port'] ?? 0)])) : null,
        'smtp_local' => in_array($endpoint, ['', 'localhost', '127.0.0.1', '::1'], true),
        'sender' => hash('sha256', strtolower((string) config('mail.from.address'))),
    ], JSON_THROW_ON_ERROR);
    exit;
}
