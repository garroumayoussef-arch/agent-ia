<?php
// Executed before every PHPUnit, migration and concurrency process.
$repo = getenv('VTC_SOURCE');
if (!$repo || !is_file($repo.'/vendor/autoload.php') || is_file($repo.'/bootstrap/cache/config.php')) throw new RuntimeException('Invalid source');
if (getenv('APP_ENV') !== 'testing' || getenv('DB_URL') !== '' || getenv('QUEUE_CONNECTION') !== 'sync') throw new RuntimeException('Unsafe environment');
$driver = getenv('DB_CONNECTION');
if ($driver === 'pgsql') {
    if (getenv('GITHUB_ACTIONS') !== 'true' || getenv('RUNNER_ENVIRONMENT') !== 'github-hosted' || getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_PORT') !== '5432' || getenv('DB_DATABASE') !== 'checkpoint_vtc_disposable_ci' || getenv('DB_USERNAME') !== 'checkpoint_vtc' || getenv('MAIL_MAILER') !== 'log') throw new RuntimeException('Unsafe PostgreSQL target');
    $probe = new PDO('pgsql:host=127.0.0.1;port=5432;dbname=checkpoint_vtc_disposable_ci;connect_timeout=3', 'checkpoint_vtc', getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $id = $probe->query('SELECT current_database() db, current_user usr, host(inet_server_addr()) host, inet_server_port() port')->fetch(PDO::FETCH_ASSOC);
    if ($id['db'] !== 'checkpoint_vtc_disposable_ci' || $id['usr'] !== 'checkpoint_vtc' || $id['host'] !== '127.0.0.1' || (int)$id['port'] !== 5432) throw new RuntimeException('PostgreSQL identity mismatch');
    $probe = null;
} elseif ($driver === 'sqlite') {
    if (getenv('DB_DATABASE') !== ':memory:' || getenv('MAIL_MAILER') !== 'array') throw new RuntimeException('Unsafe SQLite target');
} else throw new RuntimeException('Unsupported database');
require $repo.'/vendor/autoload.php';
$app = require $repo.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if ($app->configurationIsCached() || config('app.env') !== 'testing' || config('database.default') !== $driver || config("database.connections.$driver.url") || config('queue.default') !== 'sync' || config('mail.default') !== getenv('MAIL_MAILER')) throw new RuntimeException('Unsafe Laravel configuration');
if ($driver === 'pgsql') {
    $id = $app->make('db')->connection()->selectOne('SELECT current_database() db, current_user usr, host(inet_server_addr()) host, inet_server_port() port');
    if ($id->db !== 'checkpoint_vtc_disposable_ci' || $id->usr !== 'checkpoint_vtc' || $id->host !== '127.0.0.1' || (int)$id->port !== 5432) throw new RuntimeException('Laravel PostgreSQL identity mismatch');
} else {
    if (config('database.connections.sqlite.database') !== ':memory:' || $app->make('db')->connection()->selectOne('PRAGMA database_list')->file !== '') throw new RuntimeException('SQLite identity mismatch');
}
echo "VTC_GUARD_OK\n";
