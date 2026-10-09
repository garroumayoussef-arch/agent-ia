# Isolated control tests. No application, network or database; not run during preparation.
[CmdletBinding()]
param()
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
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
