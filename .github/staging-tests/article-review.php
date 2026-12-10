<?php

use App\Models\EditorialArticle;
use App\Models\EditorialSocialDelivery;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$origin = 'https://staging.epathways.co.nz';
$run = getenv('ARTICLE_QA_RUN');
$mode = getenv('ARTICLE_QA_MODE');
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}
$slug = "tqpmho-staging-qa-{$run}";
$accounts = [
    'admin' => "qa-article-editor-{$run}@example.test",
    'delegated' => "qa-article-delegated-{$run}@example.test",
    'super_admin' => "qa-article-reviewer-{$run}@example.test",
];

try {
    if ($mode === 'cleanup') {
        $sent = DB::transaction(function () use ($accounts, $slug) {
            $article = EditorialArticle::where('slug', $slug)->first();
            $sent = $article && EditorialSocialDelivery::where('editorial_article_id', $article->id)->exists();
            if ($article && ! $sent) {
                $article->delete();
            }
            foreach (User::whereIn('email', array_values($accounts))->get() as $user) {
                $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }
            return $sent;
        });
        if ($sent) {
            fwrite(STDERR, "Unexpected article social delivery detected.\n");
            exit(1);
        }
        echo "No social delivery was queued. Sample article removed and test accounts disabled.\n";
        exit;
    }

    $source = 'resources/js/components/editorial/ArticleDialog.jsx';
    $calendar = 'resources/js/pages/admin/editorial/ContentCalendar.jsx';
    if ($mode !== 'setup'
        || ! hash_equals(getenv('ARTICLE_QA_SOURCE_HASH') ?: '', hash_file('sha256', $source))
        || ! hash_equals(getenv('ARTICLE_QA_CALENDAR_HASH') ?: '', hash_file('sha256', $calendar))
        || User::withTrashed()->whereIn('email', array_values($accounts))->exists()
        || EditorialArticle::where('slug', $slug)->exists()) {
        exit(1);
    }

    $fixture = DB::transaction(function () use ($origin, $accounts, $slug) {
        $fixture = ['origin' => $origin, 'slug' => $slug];
        foreach ($accounts as $role => $email) {
            $password = Str::random(52);
            User::createQuietly([
                'name' => $role === 'admin' ? 'Staging Editorial QA' : 'Staging Reviewer QA',
                'email' => $email, 'password' => $password, 'role' => $role === 'delegated' ? 'admin' : $role, 'is_active' => true,
                'module_permissions' => $role === 'delegated' ? ['article_approval'] : [],
            ]);
            $fixture['users'][$role] = compact('email', 'password');
        }
        $title = 'Sample article — review and publish';
        $priorTitle = 'Sample article — previous published revision';
        $month = now('Asia/Manila')->format('Y-m');
        $snapshot = [
            'title' => $priorTitle,
            'summary' => 'Synthetic staging article for the review handoff test.',
            'body_html' => '<p>This is sample staging content.</p>',
            'primary_keyword' => 'sample article',
            'meta_title' => $priorTitle,
            'meta_description' => 'Synthetic staging article for the review handoff test.',
            'author' => 'Staging QA',
            'image_url' => 'https://staging.epathways.co.nz/favicon.ico',
            'image_alt' => 'Sample illustration',
            'pillar' => 'Study',
        ];
        // Publishing a revision of an already-published article never queues a first-publication share.
        $article = EditorialArticle::create([
            ...$snapshot,
            'title' => $title,
            'meta_title' => $title,
            'slug' => $slug,
            'planned_date' => $month.'-01',
            'status' => 'in_review',
            'revision' => 2,
            'published_slug' => $slug,
            'published' => $snapshot,
            'published_at' => now(),
            'published_updated_at' => now(),
        ]);
        return $fixture + ['id' => $article->id, 'title' => $title, 'priorTitle' => $priorTitle, 'month' => $month];
    });

    echo json_encode($fixture, JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, "Article staging fixture {$mode} failed (".$error::class.").\n");
    exit(1);
}
