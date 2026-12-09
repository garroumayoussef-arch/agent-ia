# No application bootstrap, .env, migrations, persistent database or external host.
[CmdletBinding()]
param([ValidateSet('Initialize','VerifyEmpty')][string]$Mode = 'Initialize')
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'Get-CheckpointPhp.ps1')
function Require-Pg([bool]$Condition, [string]$Message) { if (-not $Condition) { throw $Message } }
function Invoke-PgProcess {
    param(
        [Parameter(Mandatory)][string]$Operation,
        [Parameter(Mandatory)][string]$File,
        [Parameter(Mandatory)][string[]]$Arguments,
        [string]$InputText = ''
    )
    if ($Operation -cnotin @('PG_UID','PG_GID','PG_INSPECT','PG_BOOTSTRAP','PG_PHP_VERSION','PG_PDO_VERIFY')) { throw 'Disposable PostgreSQL invalid operation identifier.' }
    $process = $null
    $phase = 'LAUNCH'
    $output = $null
    $diagnostic = $null
    $cleanupFailed = $false
    try {
        $info = [Diagnostics.ProcessStartInfo]::new()
        $info.FileName=$File; $info.UseShellExecute=$false
        $info.RedirectStandardInput=$true; $info.RedirectStandardOutput=$true; $info.RedirectStandardError=$true
        foreach ($argument in $Arguments) { $info.ArgumentList.Add($argument) }
        $process = [Diagnostics.Process]::new(); $process.StartInfo=$info
        if (-not $process.Start()) { throw 'start failed' }
        $phase = 'EXECUTION'
        $stdout=$process.StandardOutput.ReadToEndAsync(); $stderr=$process.StandardError.ReadToEndAsync()
        $process.StandardInput.Write($InputText); $process.StandardInput.Close(); $process.WaitForExit()
        $output=$stdout.GetAwaiter().GetResult(); $null=$stderr.GetAwaiter().GetResult()
        if ($process.ExitCode -ne 0) {
            $code = [int]$process.ExitCode
            $phase = 'NONZERO'
            throw 'nonzero exit'
        }
    } catch {
        if ($phase -ceq 'NONZERO') {
            $diagnostic = "Disposable PostgreSQL operation=$Operation category=NONZERO exit=$code; raw details withheld."
        } elseif ($phase -ceq 'LAUNCH') {
            $diagnostic = "Disposable PostgreSQL operation=$Operation category=LAUNCH; raw details withheld."
        } else {
            $diagnostic = "Disposable PostgreSQL operation=$Operation category=EXECUTION; raw details withheld."
        }
    } finally {
        if ($null -ne $process) { try { $process.Dispose() } catch { $cleanupFailed = $true } }
    }
    if ($null -ne $diagnostic) {
        if ($cleanupFailed) { throw "$diagnostic Cleanup failed; raw details withheld." }
        throw $diagnostic
    }
    if ($cleanupFailed) { throw 'Disposable PostgreSQL process cleanup failed; raw details withheld.' }
    return $output
}
Require-Pg ($env:GITHUB_ACTIONS -ceq 'true' -and $env:RUNNER_ENVIRONMENT -ceq 'github-hosted') 'Only GitHub-hosted disposable runners are permitted.'
Require-Pg ($env:CHECKPOINT_PG_SERVICE_ID -cmatch '^[0-9a-f]{12,64}$') 'Missing disposable service container identity.'
Require-Pg ($env:GITHUB_RUN_ID -cmatch '^[0-9]+$') 'Invalid CI run identity.'
Require-Pg ($env:CHECKPOINT_POSTGRES_IMAGE -cmatch '^postgres:(?:16|17)\.[0-9]+(?:-[a-z0-9.-]+)?@sha256:[0-9a-f]{64}$') 'Exact PostgreSQL 16/17 version and digest are required.'
$runnerUid = (Invoke-PgProcess 'PG_UID' 'id' @('-u')).Trim()
$runnerGid = (Invoke-PgProcess 'PG_GID' 'id' @('-g')).Trim()
Require-Pg ($runnerUid -cmatch '^[1-9][0-9]*$' -and $runnerGid -cmatch '^[1-9][0-9]*$') 'A non-root runner UID/GID is required.'
$inspection = Invoke-PgProcess 'PG_INSPECT' 'docker' @('inspect',$env:CHECKPOINT_PG_SERVICE_ID)
$container = (ConvertFrom-Json $inspection -AsHashtable -NoEnumerate)[0]
Require-Pg ($container.State.Running -eq $true -and $container.Config.Image -ceq $env:CHECKPOINT_POSTGRES_IMAGE) 'Unexpected PostgreSQL service.'
Require-Pg ($container.Config.Labels['magarrou.checkpoint.disposable'] -ceq 'true' -and $container.Config.Labels['magarrou.checkpoint.run'] -ceq $env:GITHUB_RUN_ID) 'Container does not belong to this disposable CI run.'
Require-Pg (@($container.Mounts | Where-Object { $_.Destination -like '/var/lib/postgresql*' -and $_.Type -ne 'tmpfs' }).Count -eq 0) 'Persistent PostgreSQL data mount is prohibited.'
Require-Pg ($container.HostConfig.Tmpfs.Contains('/var/lib/postgresql/data')) 'Ephemeral PGDATA tmpfs is required.'
Require-Pg ($container.Config.Env -contains 'PGDATA=/var/lib/postgresql/data/pgdata') 'Unexpected PostgreSQL data directory.'
Require-Pg ($container.Config.Env -contains 'POSTGRES_INITDB_ARGS=--auth-host=scram-sha-256 --auth-local=scram-sha-256') 'SCRAM is required for TCP and Unix sockets.'
Require-Pg ([int]$container.State.Pid -gt 1) 'Disposable network namespace is unavailable.'
$namespacePid = $container.State.Pid.ToString()
if ($Mode -eq 'Initialize') {
    $env:CHECKPOINT_PG_NET_PID = $namespacePid
    if ($env:GITHUB_ENV) { "CHECKPOINT_PG_NET_PID=$namespacePid" | Add-Content -LiteralPath $env:GITHUB_ENV }
} else { Require-Pg ($env:CHECKPOINT_PG_NET_PID -ceq $namespacePid) 'PostgreSQL namespace changed.' }
Require-Pg ($env:CHECKPOINT_PG_PORT -cmatch '^[0-9]+$' -and [int]$env:CHECKPOINT_PG_PORT -ge 1 -and [int]$env:CHECKPOINT_PG_PORT -le 65535) 'Invalid disposable TCP port.'
$bindings = @($container.NetworkSettings.Ports['5432/tcp'])
Require-Pg ($bindings.Count -gt 0 -and @($bindings | Where-Object { $_.HostIp -cne '127.0.0.1' -or $_.HostPort -cne $env:CHECKPOINT_PG_PORT }).Count -eq 0) 'Every PostgreSQL port binding must use runner loopback.'
Require-Pg ($env:CHECKPOINT_PG_PORT -ceq '5432') 'Historical test contracts require namespace-local server port 5432.'
if ($Mode -eq 'Initialize') {
    # Authenticate the bootstrap socket, inspect effective rules, then retire the
    # predictable service bootstrap password before any dependency/test executes.
    $adminPassword = [Convert]::ToHexString([Security.Cryptography.RandomNumberGenerator]::GetBytes(32)).ToLowerInvariant()
    Write-Host "::add-mask::$adminPassword"
    $sql = @'
DO $$ BEGIN
    IF current_setting('password_encryption') <> 'scram-sha-256'
       OR NOT EXISTS (SELECT 1 FROM pg_hba_file_rules)
       OR EXISTS (SELECT 1 FROM pg_hba_file_rules WHERE error IS NOT NULL OR auth_method IS DISTINCT FROM 'scram-sha-256')
    THEN RAISE EXCEPTION 'Effective SCRAM configuration refused'; END IF;
END $$;
REVOKE CONNECT ON DATABASE postgres FROM PUBLIC;
REVOKE CONNECT ON DATABASE template1 FROM PUBLIC;
REVOKE CONNECT ON DATABASE checkpoint_admin FROM PUBLIC;
ALTER SYSTEM SET lc_messages = 'C';
SELECT pg_reload_conf();
'@
    $sql += "`nALTER ROLE checkpoint_admin PASSWORD '$adminPassword';`n"
    foreach ($step in 26..29) {
        $database="magarrou_26${step}_disposable_ci"; $role="checkpoint_26${step}"
        $password=[Convert]::ToHexString([Security.Cryptography.RandomNumberGenerator]::GetBytes(32)).ToLowerInvariant()
        Write-Host "::add-mask::$password"
        $prefix="D2_6_${step}_PG_"
        foreach ($pair in @(@('HOST','127.0.0.1'),@('PORT',$env:CHECKPOINT_PG_PORT),@('DATABASE',$database),@('DISPOSABLE_DATABASE',$database),@('USER',$role),@('PASSWORD',$password))) {
            [Environment]::SetEnvironmentVariable($prefix+$pair[0],$pair[1],'Process')
            if ($env:GITHUB_ENV) { "$prefix$($pair[0])=$($pair[1])" | Add-Content -LiteralPath $env:GITHUB_ENV }
        }
        # Names/passwords are generated from fixed safe alphabets, never user input.
        $sql += "CREATE ROLE $role LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION PASSWORD '$password';`n"
        $sql += "CREATE DATABASE $database OWNER $role TEMPLATE template0 ENCODING 'UTF8';`n"
        $sql += "REVOKE CONNECT ON DATABASE $database FROM PUBLIC;`nGRANT CONNECT ON DATABASE $database TO $role;`n"
    }
    # Separate database and least-privilege role for VTC; never reused by historical tests.
    $vtcPassword=[Convert]::ToHexString([Security.Cryptography.RandomNumberGenerator]::GetBytes(32)).ToLowerInvariant()
    Write-Host "::add-mask::$vtcPassword"
    [Environment]::SetEnvironmentVariable('CHECKPOINT_VTC_PG_PASSWORD',$vtcPassword,'Process')
    if ($env:GITHUB_ENV) { "CHECKPOINT_VTC_PG_PASSWORD=$vtcPassword" | Add-Content -LiteralPath $env:GITHUB_ENV }
    $sql += "CREATE ROLE checkpoint_vtc LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION PASSWORD '$vtcPassword';`n"
    $sql += "CREATE DATABASE checkpoint_vtc_disposable_ci OWNER checkpoint_vtc TEMPLATE template0 ENCODING 'UTF8';`n"
    $sql += "REVOKE CONNECT ON DATABASE checkpoint_vtc_disposable_ci FROM PUBLIC;`nGRANT CONNECT ON DATABASE checkpoint_vtc_disposable_ci TO checkpoint_vtc;`n"
    $sql += @'
DO $$ BEGIN
    IF EXISTS (SELECT 1 FROM pg_authid WHERE rolname IN ('checkpoint_2626','checkpoint_2627','checkpoint_2628','checkpoint_2629','checkpoint_vtc','checkpoint_admin') AND (rolpassword IS NULL OR rolpassword NOT LIKE 'SCRAM-SHA-256$%'))
    THEN RAISE EXCEPTION 'Non-SCRAM role password refused'; END IF;
END $$;
'@
    # Constant shell program; password stays in the container environment, never argv.
    $null = Invoke-PgProcess 'PG_BOOTSTRAP' 'docker' @('exec','-i',$env:CHECKPOINT_PG_SERVICE_ID,'sh','-c','PGPASSWORD="$POSTGRES_PASSWORD" exec psql -X -v ON_ERROR_STOP=1 -U checkpoint_admin -d postgres') $sql
    $adminPassword = $null
}
# Host-side PDO verification matches the immutable test contracts, including TCP identity.
$php = @'
<?php
try {
    $status=file_get_contents('/proc/self/status');
    foreach (['Uid','Gid'] as $kind) {
        if (!preg_match('/^'.$kind.':\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)$/m',$status,$ids) || in_array('0',array_slice($ids,1),true)) { throw new RuntimeException(); }
    }
    foreach (['CapEff','CapPrm','CapAmb'] as $kind) {
        if (!preg_match('/^'.$kind.':\s+(0+)$/m',$status)) { throw new RuntimeException(); }
    }
    if (!preg_match('/^Groups:[ \t]*$/m',$status)) { throw new RuntimeException(); }
    // PDO/libpq collapses connection-time server SQLSTATE into 08006.
    // Require the precise server diagnostic, never an arbitrary connection error.
    $expectRefusal = static function ($dsn,$user,$password,$diagnostic) {
        try { new PDO($dsn,$user,$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_TIMEOUT=>3]); }
        catch (PDOException $error) {
            if ((string)$error->getCode() === '08006' && str_contains($error->getMessage(),$diagnostic)) { return; }
            throw new RuntimeException();
        }
        throw new RuntimeException();
    };
    if (!in_array('pgsql', PDO::getAvailableDrivers(), true)) { throw new RuntimeException(); }
    foreach (range(26,29) as $step) {
        $prefix="D2_6_{$step}_PG_";
        $database="magarrou_26{$step}_disposable_ci";
        $host=getenv($prefix.'HOST'); $port=getenv($prefix.'PORT'); $user=getenv($prefix.'USER');
        if ($host !== '127.0.0.1' || $port !== getenv('CHECKPOINT_PG_PORT') || getenv($prefix.'DATABASE') !== $database || getenv($prefix.'DISPOSABLE_DATABASE') !== $database || $user !== "checkpoint_26{$step}") { throw new RuntimeException(); }
        $pdo=new PDO("pgsql:host=$host;port=$port;dbname=$database;connect_timeout=3",$user,getenv($prefix.'PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        if ($pdo->query('SHOW lc_messages')->fetchColumn() !== 'C') { throw new RuntimeException(); }
        $identity=$pdo->query('SELECT current_database() AS db, current_user AS username, host(inet_server_addr()) AS address, inet_server_port() AS port')->fetch(PDO::FETCH_ASSOC);
        if ($identity['db'] !== $database || $identity['username'] !== $user || !in_array($identity['address'],['127.0.0.1','::1'],true) || (int)$identity['port'] !== (int)$port) { throw new RuntimeException(); }
        $count=$pdo->query("SELECT count(*) FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname <> 'information_schema' AND left(n.nspname,3) <> 'pg_'")->fetchColumn();
        if ((int)$count !== 0) { throw new RuntimeException(); }
        $dsn="pgsql:host=$host;port=$port;dbname=$database;connect_timeout=3";
        $expectRefusal($dsn,$user,'intentionally-invalid-ci-password','password authentication failed for user "'.$user.'"');
        $other = $step === 29 ? 26 : $step + 1;
        $expectRefusal($dsn,"checkpoint_26{$other}",getenv($prefix.'PASSWORD'),'password authentication failed for user "checkpoint_26'.$other.'"');
        foreach (range(26,29) as $target) {
            if ($target !== $step) {
                $expectRefusal("pgsql:host=$host;port=$port;dbname=magarrou_26{$target}_disposable_ci;connect_timeout=3",$user,getenv($prefix.'PASSWORD'),'permission denied for database "magarrou_26'.$target.'_disposable_ci"');
            }
        }
        // A fresh successful connection also proves the server remains available.
        $probe=new PDO($dsn,$user,getenv($prefix.'PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_TIMEOUT=>3]);
        if ($probe->query('SELECT current_user')->fetchColumn() !== $user) { throw new RuntimeException(); }
    }
} catch (Throwable $error) { fwrite(STDERR,"Disposable PostgreSQL verification refused; details withheld.\n"); exit(1); }
'@
# A Docker published port yields the container's bridge IP in inet_server_addr().
# Enter ONLY its network namespace, keeping host PHP/filesystem, so the existing
# tests really see 127.0.0.1 on both client and server. No test guard is weakened.
$phpPath = Get-CheckpointPhp
$namespaceVersion = Invoke-PgProcess 'PG_PHP_VERSION' 'sudo' @('-n','-E','nsenter','--target',$namespacePid,'--net',"--setgid=$runnerGid","--setuid=$runnerUid",'--',$phpPath,'-r','echo PHP_VERSION;')
Require-Pg ($namespaceVersion -ceq '8.5.8') 'PHP version inside the PostgreSQL namespace differs.'
$null = Invoke-PgProcess 'PG_PDO_VERIFY' 'sudo' @('-n','-E','nsenter','--target',$namespacePid,'--net',"--setgid=$runnerGid","--setuid=$runnerUid",'--',$phpPath) $php
Write-Host 'Four disposable databases verified empty; non-root PHP and 20 mandatory authentication/isolation refusals verified.'
