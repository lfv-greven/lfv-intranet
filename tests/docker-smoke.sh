#!/usr/bin/env sh
set -eu

image=${1:-lfv-intranet:production}
container="lfv-docker-smoke-$$"
volume="$container"

cleanup() {
    result=$?
    if [ "$result" -ne 0 ]; then
        docker logs "$container" >&2 || true
    fi
    docker rm -f "$container" >/dev/null 2>&1 || true
    docker volume rm "$volume" >/dev/null 2>&1 || true
    exit "$result"
}
trap cleanup EXIT
trap 'exit 1' INT TERM

wait_for_http() {
    for attempt in $(seq 1 60); do
        if docker exec "$container" curl -fsS http://127.0.0.1:8090/up >/dev/null 2>&1; then
            return
        fi
        sleep 1
    done
    return 1
}

# Inspect the image before startup can create caches or runtime files.
docker run --rm --entrypoint sh "$image" -ec '
    test ! -f bootstrap/cache/config.php
    test ! -e .env
    test ! -e database/database.sqlite
    test ! -e public/hot
    test ! -d tests
    for tool in composer node npm gcc g++ make phpize; do
        ! command -v "$tool"
    done
'

docker volume create "$volume" >/dev/null
docker run -d --name "$container" \
    --mount "type=volume,source=$volume,target=/var/www/html/storage" \
    -e APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= \
    -e APP_URL=http://localhost:8090 -e PORT=8090 \
    -e DB_CONNECTION=sqlite -e DB_DATABASE=/var/www/html/storage/docker-smoke.sqlite \
    -e CACHE_STORE=file -e SESSION_DRIVER=file -e ENABLE_QUEUE_WORKER=false \
    "$image" >/dev/null
wait_for_http

docker exec -i --user www-data "$container" php <<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(function (Throwable $error): void {
    file_put_contents('php://stderr', (string) $error);
    exit(1);
});
function check(bool $ok, string $message): void {
    if (! $ok) { file_put_contents('php://stderr', $message."\n"); exit(1); }
}
foreach (['bcmath', 'curl', 'dom', 'exif', 'fileinfo', 'gd', 'intl', 'mbstring', 'openssl', 'pcntl', 'pdo_mysql', 'simplexml', 'xml', 'xmlreader', 'xmlwriter', 'zip', 'Zend OPcache'] as $extension) {
    check(extension_loaded($extension), "Missing extension: $extension");
}
check($app->isProduction() && config('app.debug') === false, 'Production defaults');
check(config('app.url') === 'http://localhost:8090', 'Runtime environment must reach the configuration cache');
check($app->configurationIsCached() && $app->routesAreCached() && $app->eventsAreCached(), 'Laravel caches');
check(is_file('bootstrap/cache/blade-icons.php'), 'Icon cache');
check(count(glob('storage/framework/views/*.php')) > 0, 'Compiled views');
check(str_contains(file_get_contents('/proc/1/status'), "Uid:\t33\t33\t33\t33"), 'PID 1 must run as www-data');
check(! is_writable('app/Providers/AppServiceProvider.php'), 'Application source must be read-only to www-data');
check(! filter_var(ini_get('display_errors'), FILTER_VALIDATE_BOOL) && ! filter_var(ini_get('expose_php'), FILTER_VALIDATE_BOOL), 'PHP production settings');
check(ini_get('opcache.validate_timestamps') === '0', 'Immutable OPcache');
check(class_exists(App\Models\User::class) && ! class_exists(PHPUnit\Framework\TestCase::class), 'Production autoload');
$manifest = json_decode(file_get_contents('public/build/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
$asset = reset($manifest)['file'];
check(file_get_contents('http://127.0.0.1:8090/build/'.$asset) !== false, 'Built assets');
check((bool) preg_grep('/Cache-Control:.*immutable/i', $http_response_header), 'Asset cache headers');
check(file_get_contents('http://127.0.0.1:8090/js/filament/filament/app.js') !== false, 'Filament assets');
$context = stream_context_create(['http' => ['ignore_errors' => true]]);
file_get_contents('http://127.0.0.1:8090/.env', false, $context);
check(str_contains($http_response_header[0], '403'), 'Hidden file protection');
imagepng(imagecreatetruecolor(8, 8), '/tmp/docker-smoke.png');
Spatie\Image\Image::load('/tmp/docker-smoke.png')->width(4)->quality(90)->save('/tmp/docker-smoke.jpg');
check(getimagesize('/tmp/docker-smoke.jpg')[0] === 4, 'GD image processing');
imagewebp(imagecreatetruecolor(8, 8), '/tmp/receipt.webp');
check(App\Rules\ReadableReceipt::mimeType(file_get_contents('/tmp/receipt.webp')) === 'image/webp', 'WebP receipt decoding');
file_put_contents(storage_path('app/persistent-smoke'), 'preserved');
touch(config('database.connections.sqlite.database'));
(new PDO('sqlite:'.config('database.connections.sqlite.database')))->exec('PRAGMA journal_mode=WAL');
PHP

docker exec --user www-data "$container" php artisan migrate --force --no-interaction >/dev/null
processes=$(docker top "$container" -eo pid,args)
printf '%s\n' "$processes" | awk '/artisan queue:work/ { found=1 } END { exit found }'
# Disabled workers retain their configuration for subsequent container starts.
docker exec "$container" test -f /etc/supervisor/conf.d/queue.conf
docker restart --time 150 "$container" >/dev/null
wait_for_http
processes=$(docker top "$container" -eo pid,args)
printf '%s\n' "$processes" | awk '/artisan queue:work/ { found=1 } END { exit found }'
docker stop --time 150 "$container" >/dev/null
docker rm "$container" >/dev/null
docker run -d --name "$container" \
    --mount "type=volume,source=$volume,target=/var/www/html/storage" \
    -e APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= \
    -e APP_URL=http://localhost:8090 -e PORT=8090 \
    -e DB_CONNECTION=sqlite -e DB_DATABASE=/var/www/html/storage/docker-smoke.sqlite \
    -e CACHE_STORE=file -e SESSION_DRIVER=file \
    "$image" >/dev/null
wait_for_http

docker exec -i --user www-data "$container" sh -c 'cat > /tmp/docker-queue-smoke.php' <<'PHP'
<?php
require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (($argv[1] ?? '') === 'shutdown') {
    dispatch(function () {
        file_put_contents(storage_path('app/shutdown-started'), 'ok');
        $until = time() + 12;
        while (time() < $until) { usleep(100000); }
        file_put_contents(storage_path('app/shutdown-finished'), 'ok');
    })->onConnection('database')->onQueue('default');
    return;
}
dispatch(function () { file_put_contents(storage_path('app/default-smoke'), 'ok'); })->onConnection('database')->onQueue('default');
dispatch(function () { file_put_contents(storage_path('app/low-smoke'), 'ok'); })->onConnection('database')->onQueue('vereinsflieger-low');
PHP
docker exec --user www-data "$container" php /tmp/docker-queue-smoke.php
for attempt in $(seq 1 30); do
    if docker exec "$container" sh -ec 'test -f storage/app/default-smoke && test -f storage/app/low-smoke'; then
        break
    fi
    sleep 1
done
docker exec "$container" sh -ec 'test -f storage/app/default-smoke && test -f storage/app/low-smoke && test "$(cat storage/app/persistent-smoke)" = preserved'
docker exec --user www-data "$container" php /tmp/docker-queue-smoke.php shutdown
for attempt in $(seq 1 30); do
    if docker exec "$container" test -f storage/app/shutdown-started; then
        break
    fi
    sleep 1
done
docker exec "$container" test -f storage/app/shutdown-started
docker stop --time 150 "$container" >/dev/null
test "$(docker inspect -f '{{.State.ExitCode}}' "$container")" = 0
docker start "$container" >/dev/null
wait_for_http
docker exec "$container" test -f storage/app/shutdown-finished
docker stop --time 150 "$container" >/dev/null

# A cache failure must fail deployment instead of silently starting the server.
if docker run --rm -e ENABLE_QUEUE_WORKER=false -e APP_CONFIG_CACHE=/proc/docker-smoke.php "$image" > /dev/null 2>&1; then
    echo 'Expected startup to fail for an unwritable configuration cache.' >&2
    exit 1
fi

echo 'Docker production smoke tests passed.'
