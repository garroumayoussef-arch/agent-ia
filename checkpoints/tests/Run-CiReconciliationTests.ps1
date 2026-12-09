# Isolated control tests. No application, network or database; not run during preparation.
[CmdletBinding()]
param([switch]$PgDiagnosticOnly)
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
if ($PgDiagnosticOnly) {
    $source = Join-Path $PSScriptRoot '../ci/Initialize-DisposablePostgres.ps1'
    $tokens = $null; $parseErrors = $null
    $ast = [System.Management.Automation.Language.Parser]::ParseFile($source, [ref]$tokens, [ref]$parseErrors)
    if ($parseErrors.Count -ne 0) { throw 'Production parser failure.' }
    $definitions = @($ast.FindAll({ param($node) $node -is [System.Management.Automation.Language.FunctionDefinitionAst] -and $node.Name -ceq 'Invoke-PgProcess' }, $true))
    if ($definitions.Count -ne 1) { throw 'Expected one diagnostic function.' }
    . ([scriptblock]::Create($definitions[0].Extent.Text))
    $executable = [Diagnostics.Process]::GetCurrentProcess().MainModule.FileName
    $ids = @('PG_UID','PG_GID','PG_INSPECT','PG_BOOTSTRAP','PG_PHP_VERSION','PG_PDO_VERIFY')
    $secret = 'fixture_sensitive_7f39a'
    function Assert-PgFixture([bool]$Condition, [string]$Label) {
        if (-not $Condition) { throw "Diagnostic fixture failed: $Label" }
    }
    function Invoke-PgFailureFixture(
        [ValidateSet('REJECT_UNKNOWN','REJECT_CASE','REJECT_MARKER','LAUNCH','NONZERO_1','NONZERO_7','NONZERO_23')]
        [string]$Scenario,
        [scriptblock]$Action,
        [string]$Expected
    ) {
        $caught = $null; $other = [System.Collections.Generic.List[object]]::new()
        try { & $Action *>&1 | ForEach-Object { $other.Add($_) } } catch { $caught = $_ }
        Assert-PgFixture ($other.Count -eq 0) "$Scenario unexpected output"
        Assert-PgFixture ($null -ne $caught) "$Scenario expected failure"
        $rendered = ($caught | Format-List * -Force | Out-String) + ($other | Out-String)
        Assert-PgFixture (-not $rendered.Contains($secret)) "$Scenario sensitive value leaked"
        if ($caught.Exception.Message -cne $Expected) {
            $category = switch -CaseSensitive ($caught.Exception.Message) {
                'Disposable PostgreSQL invalid operation identifier.' { 'REJECTION'; break }
                'Disposable PostgreSQL operation=PG_UID category=LAUNCH; raw details withheld.' { 'LAUNCH_PG_UID'; break }
                'Disposable PostgreSQL operation=PG_UID category=EXECUTION; raw details withheld.' { 'EXECUTION_PG_UID'; break }
                'Disposable PostgreSQL operation=PG_PDO_VERIFY category=LAUNCH; raw details withheld.' { 'LAUNCH_PG_PDO_VERIFY'; break }
                'Disposable PostgreSQL operation=PG_PDO_VERIFY category=EXECUTION; raw details withheld.' { 'EXECUTION_PG_PDO_VERIFY'; break }
                'Disposable PostgreSQL operation=PG_PDO_VERIFY category=NONZERO exit=1; raw details withheld.' { 'NONZERO_1'; break }
                'Disposable PostgreSQL operation=PG_PDO_VERIFY category=NONZERO exit=7; raw details withheld.' { 'NONZERO_7'; break }
                'Disposable PostgreSQL operation=PG_PDO_VERIFY category=NONZERO exit=23; raw details withheld.' { 'NONZERO_23'; break }
                'Disposable PostgreSQL operation=PG_PDO_VERIFY category=NONZERO exit=91; raw details withheld.' { 'NONZERO_91'; break }
                'Disposable PostgreSQL operation=PG_PDO_VERIFY category=NONZERO exit=92; raw details withheld.' { 'NONZERO_92'; break }
                default { 'OTHER' }
            }
            throw "Diagnostic fixture failed: $Scenario unexpected diagnostic category=$category"
        }
    }
    function Encoded-PgFixture([string]$Code) {
        return [Convert]::ToBase64String([Text.Encoding]::Unicode.GetBytes($Code))
    }
    $readFixture = '$read=[Console]::In.ReadToEndAsync(); if (-not $read.Wait(20000)) { exit 91 }; if ($read.GetAwaiter().GetResult() -cne ''fixture_sensitive_7f39a'') { exit 92 }; '
    $successCode = Encoded-PgFixture ($readFixture + "[Console]::Out.Write('PG_FIXTURE_OK')")
    foreach ($id in $ids) {
        $output = Invoke-PgProcess $id $executable @('-NoProfile','-NonInteractive','-EncodedCommand',$successCode) $secret
        Assert-PgFixture ($output -ceq 'PG_FIXTURE_OK') 'successful output'
    }
    $rejections = @(
        @{ Scenario='REJECT_UNKNOWN'; Value='PG_UNKNOWN' }
        @{ Scenario='REJECT_CASE'; Value='pg_uid' }
        @{ Scenario='REJECT_MARKER'; Value=("PG_"+$secret) }
    )
    foreach ($rejection in $rejections) {
        $bad = $rejection.Value
        Invoke-PgFailureFixture $rejection.Scenario { Invoke-PgProcess $bad $executable @('-NoProfile') } 'Disposable PostgreSQL invalid operation identifier.'
    }
    $missing = Join-Path ([IO.Path]::GetTempPath()) ('missing-pg-fixture-' + [guid]::NewGuid().ToString('N'))
    Invoke-PgFailureFixture 'LAUNCH' { Invoke-PgProcess 'PG_UID' $missing @($secret) $secret } 'Disposable PostgreSQL operation=PG_UID category=LAUNCH; raw details withheld.'
    foreach ($code in @(1,7,23)) {
        $child = Encoded-PgFixture ($readFixture + "[Console]::Out.Write('$secret'); [Console]::Error.Write('$secret'); exit $code")
        $expected = "Disposable PostgreSQL operation=PG_PDO_VERIFY category=NONZERO exit=$code; raw details withheld."
        Invoke-PgFailureFixture "NONZERO_$code" { Invoke-PgProcess 'PG_PDO_VERIFY' $executable @('-NoProfile','-NonInteractive','-EncodedCommand',$child) $secret } $expected
    }
    $simulationModule = New-Module -ScriptBlock {}
    & $simulationModule {
        param($simulationSource)
        $ErrorActionPreference = 'Stop'
        try {
            $source=$simulationSource
            $tokens=$null; $errors=$null
            $ast=[System.Management.Automation.Language.Parser]::ParseFile($source,[ref]$tokens,[ref]$errors)
            if ($errors.Count -ne 0) { throw 'Invalid source syntax.' }
            $functions=@($ast.FindAll({param($n) $n -is [Management.Automation.Language.FunctionDefinitionAst] -and $n.Name -ceq 'Invoke-PgProcess'},$true))
            if ($functions.Count -ne 1) { throw 'Function missing or not unique.' }
            $original=$functions[0].Extent.Text
            $old='$process = [Diagnostics.Process]::new(); $process.StartInfo=$info'
            $new='$process = New-FakeProcess; $process.StartInfo=$info'
            if (([regex]::Matches($original,[regex]::Escape($old))).Count -ne 1) { throw 'Unexpected constructor.' }
            $instrumented=$original.Replace($old,$new)
            if (([regex]::Matches($instrumented,[regex]::Escape($new))).Count -ne 1 -or $instrumented.Replace($new,$old) -cne $original) { throw 'Substitution not reversible.' }
            $it=$null; $ie=$null
            $null=[Management.Automation.Language.Parser]::ParseInput($instrumented,[ref]$it,[ref]$ie)
            if ($ie.Count -ne 0) { throw 'Invalid instrumented syntax.' }
            . ([scriptblock]::Create($instrumented))
            function New-FakeReader([string]$value, [string]$role) {
                $reader=[pscustomobject]@{ Value=$value; Role=$role }
                $reader | Add-Member ScriptMethod ReadToEndAsync { return $this }
                $reader | Add-Member ScriptMethod GetAwaiter { return $this }
                $reader | Add-Member ScriptMethod GetResult { $script:trace[$this.Role]++; return $this.Value }
                return $reader
            }
            function New-FakeProcess {
                $stdin=[pscustomobject]@{}
                $stdin | Add-Member ScriptMethod Write {
                    param($value)
                    $script:trace.Write++
                    if ($script:caseName -cin @('EXECUTION','EXECUTION_DISPOSE')) {
                        $script:trace.WriteFailure++
                        throw $script:primarySecret
                    }
                }
                $stdin | Add-Member ScriptMethod Close { $script:trace.Close++ }
                $process=[pscustomobject]@{ StartInfo=$null; StandardInput=$stdin; StandardOutput=(New-FakeReader $script:stdoutMarker 'Stdout'); StandardError=(New-FakeReader $script:stderrMarker 'Stderr'); ExitCode=0 }
                if ($script:caseName -ceq 'NONZERO_DISPOSE') { $process.ExitCode=7 }
                $process | Add-Member ScriptMethod Start {
                    $script:trace.Start++
                    if ($script:caseName -ceq 'LAUNCH_DISPOSE') {
                        $script:trace.StartFailure++
                        throw $script:primarySecret
                    }
                    $script:trace.StartSuccess++
                    return $true
                }
                $process | Add-Member ScriptMethod WaitForExit { $script:trace.Wait++ }
                $process | Add-Member ScriptMethod Dispose {
                    $script:trace.Dispose++
                    if ($script:caseName -cne 'EXECUTION') {
                        $script:trace.DisposeFailure++
                        throw $script:cleanupSecret
                    }
                }
                return $process
            }
            $cases=@(
                @{ Name='EXECUTION'; Expected='Disposable PostgreSQL operation=PG_BOOTSTRAP category=EXECUTION; raw details withheld.' }
                @{ Name='SUCCESS_DISPOSE'; Expected='Disposable PostgreSQL process cleanup failed; raw details withheld.' }
                @{ Name='LAUNCH_DISPOSE'; Expected='Disposable PostgreSQL operation=PG_BOOTSTRAP category=LAUNCH; raw details withheld. Cleanup failed; raw details withheld.' }
                @{ Name='EXECUTION_DISPOSE'; Expected='Disposable PostgreSQL operation=PG_BOOTSTRAP category=EXECUTION; raw details withheld. Cleanup failed; raw details withheld.' }
                @{ Name='NONZERO_DISPOSE'; Expected='Disposable PostgreSQL operation=PG_BOOTSTRAP category=NONZERO exit=7; raw details withheld. Cleanup failed; raw details withheld.' }
            )
            foreach ($case in $cases) {
                $script:caseName=$case.Name
                $script:trace=@{ Start=0; StartSuccess=0; StartFailure=0; Write=0; WriteFailure=0; Close=0; Wait=0; Stdout=0; Stderr=0; Dispose=0; DisposeFailure=0 }
                $script:primarySecret='primary_'+[guid]::NewGuid().ToString('N')
                $script:cleanupSecret='cleanup_'+[guid]::NewGuid().ToString('N')
                $script:stdoutMarker='stdout_'+[guid]::NewGuid().ToString('N')
                $script:stderrMarker='stderr_'+[guid]::NewGuid().ToString('N')
                $argMarker='arg_'+[guid]::NewGuid().ToString('N')
                $stdinMarker='stdin_'+[guid]::NewGuid().ToString('N')
                $caught=$null
                $output=[System.Collections.Generic.List[object]]::new()
                try {
                    Invoke-PgProcess -Operation 'PG_BOOTSTRAP' -File 'fixture.exe' -Arguments @($argMarker) -InputText $stdinMarker *>&1 | ForEach-Object { $output.Add($_) }
                } catch { $caught=$_ }
                if ($null -eq $caught -or $caught.Exception.Message -cne $case.Expected) { throw 'Unexpected diagnostic.' }
                if ($output.Count -ne 0) { throw 'Unexpected normal output.' }
                $expectedTrace=@{ Start=1; StartSuccess=1; StartFailure=0; Write=1; WriteFailure=0; Close=1; Wait=1; Stdout=1; Stderr=1; Dispose=1; DisposeFailure=1 }
                if ($case.Name -ceq 'LAUNCH_DISPOSE') {
                    $expectedTrace.StartSuccess=0; $expectedTrace.StartFailure=1
                    $expectedTrace.Write=0; $expectedTrace.Close=0; $expectedTrace.Wait=0; $expectedTrace.Stdout=0; $expectedTrace.Stderr=0
                } elseif ($case.Name -cin @('EXECUTION','EXECUTION_DISPOSE')) {
                    $expectedTrace.WriteFailure=1; $expectedTrace.Close=0; $expectedTrace.Wait=0; $expectedTrace.Stdout=0; $expectedTrace.Stderr=0
                    if ($case.Name -ceq 'EXECUTION') { $expectedTrace.DisposeFailure=0 }
                }
                foreach ($key in $expectedTrace.Keys) {
                    if ($script:trace[$key] -ne $expectedTrace[$key]) { throw 'Unexpected simulated path.' }
                }
                $rendered=($caught | Format-List * -Force | Out-String)+($output | Out-String)
                foreach ($marker in @($script:primarySecret,$script:cleanupSecret,$script:stdoutMarker,$script:stderrMarker,$argMarker,$stdinMarker)) {
                    if ($rendered.Contains($marker)) { throw 'Fixture disclosure detected.' }
                }
                Write-Output ($case.Name+': simulated assertions passed.')
            }
        } catch { throw }
    } $source
    Write-Host 'Targeted subprocess diagnostic fixtures passed.'
    return
}
. (Join-Path $PSScriptRoot '../ci/Validate-CheckpointHistory.ps1') -Mode Library
$validator = Join-Path $PSScriptRoot '../ci/Validate-CheckpointHistory.ps1'
$registryPath = Join-Path $PSScriptRoot '../reconciliation/2.6.26-2.6.29.json'
$original = [IO.File]::ReadAllBytes($registryPath)
$passed = 0
function Accept([string]$Name, [scriptblock]$Action) {
    & $Action
    $script:passed++
    Write-Host "PASS $Name"
}
function Reject([string]$Name, [scriptblock]$Action, [string]$Expected) {
    $caught=$false
    try { & $Action } catch { $caught=$true; Assert-Ci ($_.Exception.Message -like "*$Expected*") "Wrong rejection in $Name." }
    Assert-Ci $caught "Expected rejection did not occur: $Name"
    $script:passed++
    Write-Host "PASS $Name (rejected)"
}
function Fresh-Registry { return Read-Registry $script:original }
function Registry-Bytes($Value) { return ,[Text.Encoding]::UTF8.GetBytes((ConvertTo-Json $Value -Depth 20 -Compress)) }

# A PATH containing several executables must not influence the installed PHP choice.
$phpFixture = Join-Path ([IO.Path]::GetTempPath()) ('checkpoint-php-selection-'+[guid]::NewGuid().ToString('N'))
$savedPath=$env:PATH; $savedRunnerTemp=$env:RUNNER_TEMP; $savedPhp=$env:CHECKPOINT_CI_PHP
try {
    $builtDir=Join-Path $phpFixture 'checkpoint-php-8.5.8/install/bin'
    $decoy1=Join-Path $phpFixture 'decoy1'; $decoy2=Join-Path $phpFixture 'decoy2'
    foreach($dir in @($builtDir,$decoy1,$decoy2)) { $null=[IO.Directory]::CreateDirectory($dir); [IO.File]::WriteAllText((Join-Path $dir 'php'),'fixture') }
    $env:RUNNER_TEMP=$phpFixture; $env:CHECKPOINT_CI_PHP=Join-Path $builtDir 'php'
    $env:PATH=(@($decoy1,$builtDir,$decoy2) -join [IO.Path]::PathSeparator)
    Accept 'multiple PHP paths select only installed binary' { Assert-Ci ((Get-CheckpointPhp) -ceq $env:CHECKPOINT_CI_PHP) 'Wrong PHP selected.' }
    [IO.File]::Delete($env:CHECKPOINT_CI_PHP)
    Reject 'missing installed PHP is refused' { Get-CheckpointPhp } 'PHP binary is missing or has an unexpected path'
    [IO.File]::WriteAllText($env:CHECKPOINT_CI_PHP,'fixture')
    Reject 'PATH decoy PHP is refused' { $env:CHECKPOINT_CI_PHP=Join-Path $decoy1 'php'; Get-CheckpointPhp } 'PHP binary is missing or has an unexpected path'
} finally {
    $env:PATH=$savedPath; $env:RUNNER_TEMP=$savedRunnerTemp; $env:CHECKPOINT_CI_PHP=$savedPhp
    $resolved=[IO.Path]::GetFullPath($phpFixture); $temp=[IO.Path]::GetFullPath([IO.Path]::GetTempPath())
    Assert-Ci ($resolved.StartsWith($temp,[StringComparison]::OrdinalIgnoreCase) -and [IO.Path]::GetFileName($resolved).StartsWith('checkpoint-php-selection-')) 'Unsafe PHP fixture cleanup path.'
    Remove-Item -LiteralPath $resolved -Recurse -Force
}

Accept 'four immutable archives decode with exact hashes' { $r=Fresh-Registry; Assert-Ci ($r.entries.Count -eq 4) 'Wrong registry size.' }
Reject 'pending approval never authorizes historical use' { $r=Fresh-Registry; $r.approval=@{status='pending'}; Assert-HistoricalApproval $r } 'approval is pending'
Reject 'approved label without attestation fails' { $r=Fresh-Registry; $r.approval=@{status='approved'}; Assert-HistoricalApproval $r } 'Human approval lacks'
# Synthetic approval is restricted to in-memory fixture tests, never written to repository.
Accept 'complete synthetic approval contract is accepted' {
    $r=Fresh-Registry; $r.historical_authenticity='operator-attested'
    $r.approval=@{status='approved';operator='FIXTURE-NOT-AN-ATTESTATION';approved_at='2000-01-01T00:00:00Z';reference='fixture';statement='fixture only'}
    Assert-HistoricalApproval $r
}
Reject 'fifth entry is forbidden' { $r=Fresh-Registry; $r.entries+= $r.entries[0]; Read-Registry (Registry-Bytes $r) } 'Exactly four'
Reject 'duplicate entry is forbidden' { $r=Fresh-Registry; $r.entries[1]=$r.entries[0]; Read-Registry (Registry-Bytes $r) } 'Duplicate'
Reject 'unknown historical SHA is forbidden' { $r=Fresh-Registry; $r.entries[0].commit_sha='a'*40; Read-Registry (Registry-Bytes $r) } 'SHA/tag mismatch'
Reject 'archive path cannot escape' { $r=Fresh-Registry; $r.entries[0].manifest_path='../manifest.json'; Read-Registry (Registry-Bytes $r) } 'archive path'
Reject 'one-byte tampering is forbidden' { $r=Fresh-Registry; $bytes=[Convert]::FromBase64String($r.entries[0].manifest_base64); $bytes[0]=$bytes[0] -bxor 1; $r.entries[0].manifest_base64=[Convert]::ToBase64String($bytes); Read-Registry (Registry-Bytes $r) } 'SHA-256 mismatch'
Reject 'byte length cannot be rewritten' { $r=Fresh-Registry; $r.entries[0].manifest_byte_length++; Read-Registry (Registry-Bytes $r) } 'byte length'
Reject 'duplicate JSON names are forbidden' { Read-CiJson '{"schema_version":1,"schema_version":2}' } 'Duplicate JSON'

# Two entirely synthetic manifests and a synthetic approval: never write an attestation.
function New-AdditionalFixture {
    $specs = @(); $entries = @()
    foreach ($number in 1..2) {
        $step = "fixture-$number"; $depends = "previous-$number"; $sha = [string]$number * 40
        $bytes = [Text.Encoding]::UTF8.GetBytes((ConvertTo-Json @{step=$step;depends_on=$depends;locked=$false;allowed_paths=@('fixture.php');test_command='fixture'} -Compress))
        $hash = Get-ByteHash $bytes
        $specs += @{step=$step;depends=$depends;sha=$sha;bytes=123;hash=('a'*64);publicBytes=$bytes.Length;publicHash=$hash}
        $entries += @{step=$step;commit_sha=$sha;tag="checkpoint/$step";local_archive_byte_length=123;local_archive_sha256=('a'*64);public_manifest_byte_length=$bytes.Length;public_manifest_sha256=$hash;public_manifest_json=[Text.Encoding]::UTF8.GetString($bytes)}
    }
    return @{specs=$specs;registry=@{schema_version=2;purpose='public-checkpoint-reconciliation';provenance='projection-of-local-working-tree';entries=$entries;approval=@{status='approved';operator='FIXTURE';approved_at='2000-01-01T00:00:00Z';reference='fixture';statement='fixture only'}}}
}
Accept 'synthetic additional archives and attestation are valid' { $f=New-AdditionalFixture; Assert-AdditionalRegistry $f.registry $f.specs }
Reject 'additional missing attestation is refused' { $f=New-AdditionalFixture; $f.registry.approval=@{}; Assert-AdditionalRegistry $f.registry $f.specs } 'approval is pending or absent'
Reject 'additional altered hash is refused' { $f=New-AdditionalFixture; $f.registry.entries[0].public_manifest_sha256='0'*64; Assert-AdditionalRegistry $f.registry $f.specs } 'SHA-256 mismatch'
Reject 'additional altered public content is refused' { $f=New-AdditionalFixture; $f.registry.entries[0].public_manifest_json=$f.registry.entries[0].public_manifest_json.Replace('fixture.php','Fixture.php'); Assert-AdditionalRegistry $f.registry $f.specs } 'SHA-256 mismatch'
Reject 'additional altered local fingerprint is refused' { $f=New-AdditionalFixture; $f.registry.entries[0].local_archive_sha256='0'*64; Assert-AdditionalRegistry $f.registry $f.specs } 'Local archive identity mismatch'
Reject 'additional unexpected commit is refused' { $f=New-AdditionalFixture; $f.registry.entries[0].commit_sha='a'*40; Assert-AdditionalRegistry $f.registry $f.specs } 'SHA/tag mismatch'
Reject 'synthetic pending additional registry is refused' { $f=New-AdditionalFixture; $f.registry.approval.status='pending'; Assert-AdditionalRegistry $f.registry $f.specs } 'approval is pending or absent'
Accept 'push uses event before and after' {
    $s=Get-EventSelection @{before='a'*40;after='b'*40;deleted=$false} 'push'
    Assert-Ci ($s.base -ceq ('a'*40) -and $s.head -ceq ('b'*40)) 'Wrong push range.'
}
Accept 'PR uses real base and head, not synthetic GITHUB_SHA' {
    $s=Get-EventSelection @{pull_request=@{base=@{sha='a'*40};head=@{sha='b'*40}}} 'pull_request'
    Assert-Ci ($s.base -ceq ('a'*40) -and $s.head -ceq ('b'*40)) 'Wrong PR range.'
}
Reject 'unsupported event cannot succeed' { Get-EventSelection @{} 'workflow_dispatch' } 'Unsupported CI event'
Accept 'deletion is explicitly empty' { $s=Get-EventSelection @{deleted=$true} 'push'; Assert-Ci $s.deleted 'Missing deletion marker.' }
Accept 'complete result coverage is accepted' { Assert-ResultCoverage @(@{sha='a'}) @(@{sha='a';status='passed';key='k';tests=1;skipped=0}) 'k' }
Reject 'missing result blocks final success' { Assert-ResultCoverage @(@{sha='a'}) @() 'k' } 'Missing, duplicate'
Reject 'duplicate result blocks final success' { Assert-ResultCoverage @(@{sha='a'}) @(@{sha='a'},@{sha='a'}) 'k' } 'Missing, duplicate'
Reject 'skipped mandatory test blocks final success' { Assert-ResultCoverage @(@{sha='a'}) @(@{sha='a';status='passed';key='k';tests=1;skipped=1}) 'k' } 'Mandatory test result'
Reject 'zero tests blocks final success' { Assert-ResultCoverage @(@{sha='a'}) @(@{sha='a';status='passed';key='k';tests=0;skipped=0}) 'k' } 'Mandatory test result'
Reject 'stale proof key blocks result coverage' { Assert-ResultCoverage @(@{sha='a'}) @(@{sha='a';status='passed';key='old';tests=1;skipped=0}) 'k' } 'Mandatory test result'

# Model a push with before=2.6.31 and only a non-checkpoint CI fix in the range.
# Git responses are isolated fixtures; no repository object or tag is written.
& {
    $sha30='9f18f2b5f8d7c8c4c3ec44a374d18cb59d308534'
    $sha31='80aa0fe89acabdfee6cd423edc663d0ffdec0320'
    $fix='f'*40
    $fixtureAdditional=@{entries=@(@{step='2.6.30';commit_sha=$sha30;tag='checkpoint/2.6.30'},@{step='2.6.31';commit_sha=$sha31;tag='checkpoint/2.6.31'})}
    function Assert-Commit([string]$Sha) { Assert-Ci ($Sha -in @($sha30,$sha31)) 'Unexpected fixture commit.' }
    function Is-Ancestor([string]$Ancestor,[string]$Head) { return ($Ancestor -in @($sha30,$sha31) -and $Head -ceq $fix) }
    function Git-Text([string[]]$Arguments) {
        switch ($Arguments[1]) { 'checkpoint/2.6.30^{}' { return $sha30 }; 'checkpoint/2.6.31^{}' { return $sha31 }; default { throw 'Unexpected fixture tag.' } }
    }
    function Check-Commit([string]$Sha,$Registry,$AdditionalRegistry) {
        if ($Sha -ceq $fix) { return $null }
        $entry=@($fixtureAdditional.entries | Where-Object { $_.commit_sha -ceq $Sha })
        Assert-Ci ($entry.Count -eq 1) 'Unexpected fixture checkpoint.'
        return @{sha=$Sha;step=$entry[0].step;manifest_sha256="hash-$($entry[0].step)";test_command='fixture'}
    }
    $selection=Get-EventSelection @{before=$sha31;after=$fix;deleted=$false} 'push'
    $planned=@(Get-NewCheckpointPlan $selection @($fix) @{} $fixtureAdditional @())
    Accept 'CI-only push schedules both attested ancestors once' {
        Assert-Ci ($selection.base -ceq $sha31 -and $planned.Count -eq 2 -and @($planned | Where-Object { $_.sha -ceq $sha30 -and $_.step -ceq '2.6.30' }).Count -eq 1 -and @($planned | Where-Object { $_.sha -ceq $sha31 -and $_.step -ceq '2.6.31' }).Count -eq 1) 'Additional checkpoints were not planned exactly once.'
        $dedup=@(Get-NewCheckpointPlan $selection @($fix,$sha31) @{} $fixtureAdditional @())
        Assert-Ci ($dedup.Count -eq 2) 'Checkpoint in push range was duplicated.'
    }
    Accept 'CI-only push accepts both exact results' {
        $actual=@($planned | ForEach-Object { @{sha=$_.sha;step=$_.step;manifest_sha256=$_.manifest_sha256;status='passed';key='k';tests=1;skipped=0} })
        Assert-ResultCoverage $planned $actual 'k'
    }
    Reject 'CI-only push rejects incorrect checkpoint tag' {
        $bad=@{entries=@(@{step='2.6.30';commit_sha=$sha30;tag='checkpoint/2.6.31'})}
        Get-NewCheckpointPlan $selection @($fix) @{} $bad @()
    } 'tag differs'
    foreach ($missing in @($sha30,$sha31)) {
        Reject "CI-only push rejects missing result $missing despite historical proof" {
            $actual=@($planned | Where-Object { $_.sha -cne $missing } | ForEach-Object { @{sha=$_.sha;step=$_.step;manifest_sha256=$_.manifest_sha256;status='passed';key='k';tests=1;skipped=0} })
            Assert-ResultCoverage $planned $actual 'k'
        } 'Missing, duplicate'
    }
}

# Real Git fixtures exist exclusively under the OS temporary directory when authorized.
$sandbox = Join-Path ([IO.Path]::GetTempPath()) ('checkpoint-ci-control-'+[guid]::NewGuid().ToString('N'))
$null=[IO.Directory]::CreateDirectory($sandbox)
$script:Repository=$sandbox
function Fixture-Git([string[]]$Arguments) { return Git-Text $Arguments }
function Fixture-Commit([string]$Message) { $null=Fixture-Git @('add','--','.'); $null=Fixture-Git @('commit','--allow-empty','-m',$Message); return Fixture-Git @('rev-parse','HEAD') }
try {
    $null=Fixture-Git @('init'); $null=Fixture-Git @('config','user.name','CI fixture'); $null=Fixture-Git @('config','user.email','fixture@example.invalid')
    $fixtureHooks = Join-Path $sandbox 'disabled-fixture-hooks'
    $null=[IO.Directory]::CreateDirectory($fixtureHooks)
    $null=Fixture-Git @('config','core.hooksPath',$fixtureHooks)
    [IO.File]::WriteAllText((Join-Path $sandbox 'root.txt'),'root')
    $root=Fixture-Commit 'fixture root'
    Accept 'new branch selection includes root' { $range=@(Get-CommitRange @{deleted=$false;base=('0'*40);head=$root}); Assert-Ci ($range -contains $root) 'Root omitted.' }
    Reject 'unknown checkpoint without manifest fails' { $sha=Fixture-Commit 'checkpoint(step-unknown): fixture'; Check-Commit $sha (Fresh-Registry) } 'Missing manifest'
    $null=[IO.Directory]::CreateDirectory((Join-Path $sandbox 'checkpoints/steps'))
    $manifest=@{step='fixture';depends_on='root';locked=$false;allowed_paths=@('allowed.php');test_command='php -d memory_limit=512M vendor/bin/phpunit --do-not-cache-result --filter="FixtureTest"'}
    Write-CiJson (Join-Path $sandbox 'checkpoints/steps/fixture.json') $manifest
    $null=Fixture-Commit 'chore(checkpoint): fixture manifest before code'
    [IO.File]::WriteAllText((Join-Path $sandbox 'allowed.php'),'<?php // fixture')
    $valid=Fixture-Commit 'checkpoint(step-fixture): fixture'
    Accept 'future checkpoint reads pre-versioned manifest' { $c=Check-Commit $valid (Fresh-Registry); Assert-Ci ($c.source -ceq 'commit-tree') 'Wrong source.' }
    [IO.File]::WriteAllText((Join-Path $sandbox 'forbidden.php'),'<?php // forbidden')
    $invalid=Fixture-Commit 'checkpoint(step-fixture): forbidden file'
    Reject 'allowlist cannot absorb forbidden file' { Check-Commit $invalid (Fresh-Registry) } 'outside its allowlist'
    Reject 'missing Git object is fatal' { Get-CommitRange @{deleted=$false;base=('f'*40);head=$valid} } 'Required process failed'
    $null=Fixture-Git @('checkout','-b','side',$root)
    [IO.File]::WriteAllText((Join-Path $sandbox 'side.txt'),'side'); $side=Fixture-Commit 'side fixture'
    Accept 'divergent history excludes base reachable commits only' {
        $range=@(Get-CommitRange @{deleted=$false;base=$side;head=$valid})
        Assert-Ci ($range -contains $valid -and $range -notcontains $side -and $range -notcontains $root) 'Wrong divergent selection.'
    }
} finally {
    # Delete only the verified fixture directory; never the shared repository.
    $resolved=[IO.Path]::GetFullPath($sandbox)
    $temp=[IO.Path]::GetFullPath([IO.Path]::GetTempPath())
    Assert-Ci ($resolved.StartsWith($temp,[StringComparison]::Ordinal) -and [IO.Path]::GetFileName($resolved).StartsWith('checkpoint-ci-control-')) 'Unsafe fixture cleanup path.'
    Remove-Item -LiteralPath $resolved -Recurse -Force
}
Write-Host "CI reconciliation control tests passed: $passed. No application or PostgreSQL connection was used."
