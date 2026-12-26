set -euo pipefail
test "$(pwd -P)" = /var/www/epathways-staging
[[ "${QA_PORT:-}" =~ ^[0-9]{5}$ ]]
router=$(mktemp /tmp/uf1tuv-router-XXXXXXXX.php)
cleanup() {
    if [ -n "${php_pid:-}" ]; then kill "$php_pid" 2>/dev/null || true; fi
    rm -f "$router"
}
trap cleanup EXIT
trap 'exit 0' HUP INT TERM
cat > "$router" <<'PHP'
<?php
$_SERVER['HTTPS'] = 'on';
$_SERVER['HTTP_HOST'] = 'staging.epathways.co.nz';
$_SERVER['SERVER_NAME'] = 'staging.epathways.co.nz';
$_SERVER['SERVER_PORT'] = 443;
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/';
$staticFile = realpath(getcwd().rawurldecode($path));
if ($staticFile && str_starts_with($staticFile, getcwd().'/') && is_file($staticFile)) {
    return false;
}
require '../vendor/autoload.php';
$app = require '../bootstrap/app.php';
$app->afterBootstrapping(\Illuminate\Foundation\Bootstrap\LoadConfiguration::class, function ($app) {
    $app['config']->set([
        'hr.enabled' => true,
        'hr.portal_mode' => true,
        'hr.main_url' => 'https://staging.epathways.co.nz',
        'hr.notifications_enabled' => false,
    ]);
});
$app->handleRequest(\Illuminate\Http\Request::capture());
PHP
cd public
timeout --signal=TERM 300 php -S "127.0.0.1:$QA_PORT" "$router" &
php_pid=$!
wait "$php_pid"
