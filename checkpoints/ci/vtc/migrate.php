<?php
require __DIR__.'/guard.php';
if (getenv('DB_CONNECTION') !== 'pgsql') throw new RuntimeException('PostgreSQL required');
$n = Illuminate\Support\Facades\DB::selectOne("select count(*) as n from pg_class c join pg_namespace n on n.oid=c.relnamespace where c.relkind in ('r','p') and n.nspname not in ('pg_catalog','information_schema') and n.nspname not like 'pg_toast%'")->n;
if ((int)$n !== 0) throw new RuntimeException('VTC database must be empty');
exit($app->make(Illuminate\Contracts\Console\Kernel::class)->call('migrate', ['--force'=>true]));
