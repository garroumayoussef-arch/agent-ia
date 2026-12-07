[CmdletBinding()]
param([Parameter(Mandatory)][string]$Source, [Parameter(Mandatory)][string]$OutputDirectory,
      [Parameter(Mandatory)][string]$NamespacePid, [Parameter(Mandatory)][string]$RunnerUid, [Parameter(Mandatory)][string]$RunnerGid)
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
function Require-Vtc([bool]$Condition, [string]$Message) { if (-not $Condition) { throw $Message } }
Require-Vtc ($env:GITHUB_ACTIONS -ceq 'true' -and $env:RUNNER_ENVIRONMENT -ceq 'github-hosted') 'VTC requires a GitHub-hosted runner.'
Require-Vtc ($NamespacePid -cmatch '^[0-9]+$' -and $RunnerUid -cmatch '^[1-9][0-9]*$' -and $RunnerGid -cmatch '^[1-9][0-9]*$') 'Invalid namespace or runner identity.'
Require-Vtc (-not [string]::IsNullOrWhiteSpace($env:CHECKPOINT_VTC_PG_PASSWORD)) 'Missing dedicated VTC database credential.'
$Source=[IO.Path]::GetFullPath($Source); $OutputDirectory=[IO.Path]::GetFullPath($OutputDirectory)
$root=Join-Path $OutputDirectory 'vtc-2631'
Require-Vtc (-not (Test-Path -LiteralPath $root)) 'VTC output directory already exists.'
$null=[IO.Directory]::CreateDirectory($root)
$env:VTC_SOURCE=$Source; $env:VTC_WORK_DIR=$root
$env:APP_ENV='testing'; $env:DB_URL=''; $env:MAIL_URL=''; $env:QUEUE_CONNECTION='sync'; $env:CACHE_STORE='array'; $env:SESSION_DRIVER='array'; $env:BCRYPT_ROUNDS='4'
$env:MAIL_FROM_ADDRESS='vtc-test@example.test'; $env:MAIL_FROM_NAME='VTC TEST'; $env:VIEW_COMPILED_PATH=Join-Path $root 'views'
$null=[IO.Directory]::CreateDirectory($env:VIEW_COMPILED_PATH)
$php=(Get-Command php -CommandType Application).Source
Require-Vtc ($php -ceq $env:CHECKPOINT_CI_PHP -and $php -ceq (Join-Path $env:RUNNER_TEMP 'checkpoint-php-8.5.8/install/bin/php')) 'VTC tests require the verified PHP binary.'
$prefix=@('-n','-E','nsenter','--target',$NamespacePid,'--net',"--setgid=$RunnerGid","--setuid=$RunnerUid",'--',$php,'-d','memory_limit=512M')
function Start-Vtc([string[]]$Arguments) {
    $info=[Diagnostics.ProcessStartInfo]::new(); $info.FileName='sudo'; $info.WorkingDirectory=$Source
    $info.UseShellExecute=$false; $info.RedirectStandardOutput=$true; $info.RedirectStandardError=$true
    foreach($argument in @($prefix)+@($Arguments)) { $info.ArgumentList.Add($argument) }
    $p=[Diagnostics.Process]::new(); $p.StartInfo=$info
    Require-Vtc ($p.Start()) 'Cannot start VTC process.'
    return @{process=$p;out=$p.StandardOutput.ReadToEndAsync();err=$p.StandardError.ReadToEndAsync()}
}
function Finish-Vtc($Run) {
    $p=$Run.process
    try {
        if (-not $p.WaitForExit(120000)) { $p.Kill($true); throw 'VTC process timed out.' }
        $stdout=$Run.out.GetAwaiter().GetResult(); $stderr=$Run.err.GetAwaiter().GetResult()
        Require-Vtc ($p.ExitCode -eq 0 -and $stdout -match '(?m)^VTC_GUARD_OK\r?$') 'VTC process failed or target guard was absent.'
        return $stdout
    } finally { $p.Dispose() }
}
function Invoke-Vtc([string[]]$Arguments) { return Finish-Vtc (Start-Vtc $Arguments) }
function Set-VtcDriver([string]$Driver) {
    $env:DB_CONNECTION=$Driver
    if ($Driver -ceq 'sqlite') { $env:DB_DATABASE=':memory:'; $env:DB_HOST=''; $env:DB_PORT=''; $env:DB_USERNAME=''; $env:DB_PASSWORD=''; $env:MAIL_MAILER='array' }
    else { $env:DB_DATABASE='checkpoint_vtc_disposable_ci'; $env:DB_HOST='127.0.0.1'; $env:DB_PORT='5432'; $env:DB_USERNAME='checkpoint_vtc'; $env:DB_PASSWORD=$env:CHECKPOINT_VTC_PG_PASSWORD; $env:MAIL_MAILER='log' }
}
$bootstrap=[Security.SecurityElement]::Escape((Join-Path $PSScriptRoot 'vtc/bootstrap.php'))
$configuration=Join-Path $root 'phpunit.xml'
[IO.File]::WriteAllText($configuration,"<phpunit bootstrap=`"$bootstrap`" colors=`"false`"/>",[Text.UTF8Encoding]::new($false))
$suites=@{sqlite=@('VtcDriverCreationTest','VtcQuotationTest','VtcRoadRoutingTest','VtcRoadFareTest','VtcRideInvoiceGenerationTest','VtcDemoRouteTest');pgsql=@('VtcDriverCreationTest','VtcQuotationTest','VtcRoadRoutingTest','VtcRideInvoiceGenerationTest')}
$count=0
foreach ($driver in @('sqlite','pgsql')) {
    Set-VtcDriver $driver
    if ($driver -ceq 'pgsql') { $null=Invoke-Vtc @((Join-Path $PSScriptRoot 'vtc/migrate.php')) }
    foreach ($suite in $suites[$driver]) {
        $relative=if ($suite -ceq 'VtcRoadFareTest') { "tests/Unit/$suite.php" } else { "tests/Feature/$suite.php" }
        $file=Join-Path $Source $relative; Require-Vtc (Test-Path -LiteralPath $file -PathType Leaf) "Missing mandatory suite: $relative"
        $junit=Join-Path $root "$driver-$suite.xml"
        $arguments=@((Join-Path $Source 'vendor/bin/phpunit'),'--configuration',$configuration,'--do-not-cache-result','--fail-on-risky','--fail-on-skipped','--fail-on-empty-test-suite','--log-junit',$junit)
        if ($suite -ceq 'VtcRideInvoiceGenerationTest') { $arguments+=@('--filter','/^(?!.*test_plusieurs_processus_concurrents_ne_produisent_jamais_deux_factures_pour_la_meme_course).*/') }
        $arguments+=@($file); $null=Invoke-Vtc $arguments
        Require-Vtc (Test-Path -LiteralPath $junit -PathType Leaf) "Missing JUnit: $driver $suite"
        $settings=[Xml.XmlReaderSettings]::new(); $settings.DtdProcessing=[Xml.DtdProcessing]::Prohibit; $settings.XmlResolver=$null
        $reader=[Xml.XmlReader]::Create($junit,$settings)
        try { $xml=[Xml.XmlDocument]::new(); $xml.XmlResolver=$null; $xml.Load($reader) } finally { $reader.Dispose() }
        $cases=@($xml.SelectNodes('//testcase'))
        Require-Vtc ($cases.Count -gt 0 -and $xml.SelectNodes('//skipped|//failure|//error').Count -eq 0) "Incomplete or failed suite: $driver $suite"
        foreach($case in $cases) { Require-Vtc ($case.GetAttribute('classname').EndsWith($suite,[StringComparison]::Ordinal) -or $case.GetAttribute('class').EndsWith($suite,[StringComparison]::Ordinal)) "Unexpected testcase: $suite" }
        if ($suite -ceq 'VtcRideInvoiceGenerationTest') { Require-Vtc (@($cases | Where-Object { $_.GetAttribute('name') -match 'test_plusieurs_processus_concurrents_ne_produisent_jamais_deux_factures_pour_la_meme_course' }).Count -eq 0) 'Excluded SQLite child-migration scenario was collected.' }
        $count += $cases.Count
        Write-Host "VTC $driver $suite : $($cases.Count) tests"
    }
}
Write-Host 'Excluded: SQLite multiprocess test with an unguarded child migration; concurrent invoice and send are verified on PostgreSQL.'
$concurrency=Join-Path $PSScriptRoot 'vtc/concurrency.php'
$null=Invoke-Vtc @($concurrency,'setup')
foreach($mode in @('invoice','send')) {
    $workers=@((Start-Vtc @($concurrency,$mode,'1')),(Start-Vtc @($concurrency,$mode,'2')))
    try {
        $deadline=[DateTime]::UtcNow.AddSeconds(45)
        while (-not ((Test-Path (Join-Path $root "$mode-1.ready")) -and (Test-Path (Join-Path $root "$mode-2.ready")))) {
            Require-Vtc ([DateTime]::UtcNow -lt $deadline -and -not $workers[0].process.HasExited -and -not $workers[1].process.HasExited) "VTC $mode barrier failed."
            Start-Sleep -Milliseconds 100
        }
        [IO.File]::WriteAllText((Join-Path $root "$mode.go"),'go')
        $results=@(foreach($worker in $workers) { $output=Finish-Vtc $worker; $lines=@($output -split "`n" | Where-Object { $_ -match '^RESULT=' }); Require-Vtc ($lines.Count -eq 1) 'Missing concurrent result.'; $lines[0].Substring(7) | ConvertFrom-Json -AsHashtable })
        if ($mode -ceq 'invoice') { Require-Vtc ($results[0].invoice_id -eq $results[1].invoice_id -and $results[0].number -ceq $results[1].number) 'Concurrent invoices differ.' }
        else { Require-Vtc (@($results | Where-Object { $_.result -ceq 'logged' }).Count -eq 1 -and @($results | Where-Object { $_.result -ceq 'already_requested' }).Count -eq 1) 'Concurrent sends differ.' }
    } finally { foreach($worker in $workers) { try { if (-not $worker.process.HasExited) { $worker.process.Kill($true) } } catch {} } }
}
function Get-VtcCounts { $out=Invoke-Vtc @($concurrency,'count'); $lines=@($out -split "`n" | Where-Object { $_.Trim().StartsWith('{') }); Require-Vtc ($lines.Count -eq 1) 'Missing VTC counts.'; return ConvertFrom-Json -InputObject $lines[0] -AsHashtable }
$before=Get-VtcCounts
Require-Vtc (@($before.invoices).Count -eq 1 -and $before.FAC_sequence -eq 1 -and $before.messages -eq 1 -and @($before.requests).Count -eq 1) 'Invoice, sequence or send count incorrect.'
$null=Invoke-Vtc @($concurrency,'resend'); $after=Get-VtcCounts
Require-Vtc ($after.messages -eq ($before.messages + 1) -and @($after.invoices).Count -eq 1 -and $after.FAC_sequence -eq 1) 'Explicit resend did not add exactly one message.'
Write-Host 'VTC PostgreSQL concurrency: one invoice, one number, one send, and exactly one additional resend.'
return [int]$count
