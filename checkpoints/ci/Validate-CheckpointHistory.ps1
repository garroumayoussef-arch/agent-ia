# CI-only controls. Never imports local Windows helpers or writes checkpoint state.
# Library mode defines pure helpers only, for isolated control tests.
[CmdletBinding()]
param(
    [ValidateSet('Library','Plan','Run','Finalize')][string]$Mode = 'Plan',
    [string]$Repository = (Get-Location).Path,
    [string]$OutputDirectory = $env:RUNNER_TEMP,
    [string]$Commit,
    [string]$PlanPath,
    [string]$ResultsDirectory,
    [string]$JobResults
)
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

function Assert-Ci([bool]$Condition, [string]$Message) {
    if (-not $Condition) { throw $Message }
}
function Get-ByteHash([byte[]]$Bytes) {
    $hash = [Security.Cryptography.SHA256]::Create()
    try { return [Convert]::ToHexString($hash.ComputeHash($Bytes)).ToLowerInvariant() }
    finally { $hash.Dispose() }
}
function Read-CiJson([string]$Text) {
    # Hashtable parsing preserves case-sensitive keys; reject duplicate property names first.
    $document = [System.Text.Json.JsonDocument]::Parse($Text)
    function Check-JsonNames($Element) {
        if ($Element.ValueKind -eq [System.Text.Json.JsonValueKind]::Object) {
            $names = [Collections.Generic.HashSet[string]]::new([StringComparer]::Ordinal)
            foreach ($property in $Element.EnumerateObject()) {
                Assert-Ci ($names.Add($property.Name)) 'Duplicate JSON property.'
                Check-JsonNames $property.Value
            }
        } elseif ($Element.ValueKind -eq [System.Text.Json.JsonValueKind]::Array) {
            foreach ($item in $Element.EnumerateArray()) { Check-JsonNames $item }
        }
    }
    try { Check-JsonNames $document.RootElement } finally { $document.Dispose() }
    return ConvertFrom-Json -InputObject $Text -AsHashtable
}
function Write-CiJson([string]$Path, $Value) {
    [IO.File]::WriteAllText($Path, (ConvertTo-Json -InputObject $Value -Depth 30 -Compress), [Text.UTF8Encoding]::new($false))
}
function Invoke-CiNative([string]$File, [string[]]$Arguments, [string]$Directory, [int[]]$AcceptedCodes = @(0)) {
    $info = [Diagnostics.ProcessStartInfo]::new()
    $info.FileName = $File; $info.WorkingDirectory = $Directory
    $info.UseShellExecute = $false; $info.RedirectStandardOutput = $true; $info.RedirectStandardError = $true
    foreach ($argument in $Arguments) { $info.ArgumentList.Add($argument) }
    $process = [Diagnostics.Process]::new(); $process.StartInfo = $info
    try {
        Assert-Ci ($process.Start()) 'Cannot start required process.'
        $stream = [IO.MemoryStream]::new()
        $copy = $process.StandardOutput.BaseStream.CopyToAsync($stream)
        $errors = $process.StandardError.ReadToEndAsync()
        $process.WaitForExit(); $null = $copy.GetAwaiter().GetResult(); $null = $errors.GetAwaiter().GetResult()
        Assert-Ci ($process.ExitCode -in $AcceptedCodes) "Required process failed: $File (exit $($process.ExitCode)); raw output withheld."
        $bytes = $stream.ToArray(); $stream.Dispose()
        return ,$bytes
    } finally { $process.Dispose() }
}
function Git-Text([string[]]$Arguments) {
    return [Text.Encoding]::UTF8.GetString((Invoke-CiNative 'git' $Arguments $script:Repository)).TrimEnd("`r","`n")
}
function Assert-Commit([string]$Sha) {
    Assert-Ci ($Sha -cmatch '^[0-9a-f]{40}$') 'Invalid commit SHA.'
    $null = Git-Text @('cat-file','-e',"${Sha}^{commit}")
}
function Get-HistoricalSpecification {
    return @(
        @{step='2.6.26';sha='25682f331a6577d72be6ce92c06f434a66654055';bytes=10566;hash='ce9c4d37e59362e0be5dbba0feadb46c4f21b43a99911cf9513c06c51270fd14';depends='2.6.25'},
        @{step='2.6.27';sha='37fac6f1cad7e2495752457394290c0d59ff5d88';bytes=13806;hash='bbc1eb085a308df4fbd949ac4e6896ec2836bffc9c502e854a7f319b3e931e32';depends='2.6.26'},
        @{step='2.6.28';sha='594444548cf3b611399fc08222c229472dbf3c53';bytes=18327;hash='6283c757c6c2f59cf232bec1353ff41f443b49f359ae65c2315a5da3e298fd45';depends='2.6.27'},
        @{step='2.6.29';sha='af1f60ddb01a4d890847397cecff9071884b36ea';bytes=19626;hash='6af29a78cf7d6d10af912c0b2cbd9cf341c189cee6641e3d0c184d276e196a5c';depends='2.6.28'}
    )
}
function Read-Registry([byte[]]$Bytes) {
    $registry = Read-CiJson ([Text.UTF8Encoding]::new($false,$true).GetString($Bytes))
    Assert-Ci ($registry.schema_version -eq 1 -and $registry.purpose -ceq 'historical-manifest-reconciliation') 'Unknown registry schema.'
    Assert-Ci ($registry.provenance -ceq 'local-working-tree' -and $registry.approval_scope -ceq 'retrospective-reconciliation') 'Incorrect provenance.'
    Assert-Ci ($registry.entries.Count -eq 4) 'Exactly four reconciliation entries are required.'
    $specification = Get-HistoricalSpecification
    $seen = [Collections.Generic.HashSet[string]]::new([StringComparer]::Ordinal)
    foreach ($entry in $registry.entries) {
        Assert-Ci ($seen.Add($entry.step)) 'Duplicate reconciliation entry.'
        $spec = @($specification | Where-Object { $_.step -ceq $entry.step })
        Assert-Ci ($spec.Count -eq 1) 'Unknown historical checkpoint.'
        $spec = $spec[0]
        Assert-Ci ($entry.commit_sha -ceq $spec.sha -and $entry.tag -ceq "checkpoint/$($spec.step)") 'Historical SHA/tag mismatch.'
        Assert-Ci ($entry.manifest_path -ceq "checkpoints/steps/$($spec.step).json" -and $entry.manifest_encoding -ceq 'base64') 'Invalid archive path or encoding.'
        $decoded = [Convert]::FromBase64String($entry.manifest_base64)
        Assert-Ci ($entry.manifest_byte_length -eq $spec.bytes -and $decoded.Length -eq $spec.bytes) 'Manifest byte length mismatch.'
        Assert-Ci ($entry.manifest_sha256 -ceq $spec.hash -and (Get-ByteHash $decoded) -ceq $spec.hash) 'Manifest SHA-256 mismatch.'
        $manifest = Read-CiJson ([Text.UTF8Encoding]::new($false,$true).GetString($decoded))
        Assert-Ci ($manifest.step -ceq $spec.step -and $manifest.depends_on -ceq $spec.depends) 'Manifest step/dependency mismatch.'
    }
    return $registry
}
function Assert-HistoricalApproval($Registry) {
    Assert-Ci ($Registry.approval.status -ceq 'approved') 'Historical reconciliation approval is pending: archived manifests cannot be used.'
    foreach ($key in @('operator','approved_at','reference','statement')) {
        Assert-Ci ($Registry.approval.Contains($key) -and -not [string]::IsNullOrWhiteSpace($Registry.approval[$key])) "Human approval lacks $key."
    }
    $date = [DateTimeOffset]::MinValue
    Assert-Ci ([DateTimeOffset]::TryParse($Registry.approval.approved_at, [ref]$date)) 'Invalid approval date.'
    Assert-Ci ($Registry.historical_authenticity -ceq 'operator-attested') 'Retrospective provenance must be explicitly attested.'
}
function Get-AdditionalSpecification {
    return @(
        @{step='2.6.30';sha='9f18f2b5f8d7c8c4c3ec44a374d18cb59d308534';bytes=11489;hash='46327674aa50e0c4ac88a6b0ff62533c386a9ccb0916d5700ed3a29ef1cacf46';publicBytes=1165;publicHash='369aee94421f5c4cc39f254738dc9c028f8a74138dfe02af9798fffe88339be3';depends='2.6.29'},
        @{step='2.6.31';sha='80aa0fe89acabdfee6cd423edc663d0ffdec0320';bytes=4180;hash='a8b4bf7c56a88cc07a50684d02ec89e71649416a05959cf21bbd750ca34eba88';publicBytes=2067;publicHash='efdbc219d66042c05d7d575d6a951c81415cfe8a4cb40e818e6cb854ee72cac1';depends='2.6.30'}
    )
}
function Assert-AdditionalRegistry($Registry, [array]$Specification) {
    Assert-Ci ($Registry.schema_version -eq 2 -and $Registry.purpose -ceq 'public-checkpoint-reconciliation' -and $Registry.provenance -ceq 'projection-of-local-working-tree') 'Invalid additional reconciliation schema.'
    Assert-Ci ((@($Registry.Keys | Sort-Object) -join ',') -ceq 'approval,entries,provenance,purpose,schema_version') 'Unexpected additional registry field.'
    Assert-Ci ($Registry.entries.Count -eq $Specification.Count -and $Specification.Count -eq 2) 'Exactly two additional entries are required.'
    $seen = [Collections.Generic.HashSet[string]]::new([StringComparer]::Ordinal)
    foreach ($entry in $Registry.entries) {
        Assert-Ci ($seen.Add($entry.step)) 'Duplicate additional checkpoint.'
        $matches = @($Specification | Where-Object { $_.step -ceq $entry.step })
        Assert-Ci ($matches.Count -eq 1) 'Unknown additional checkpoint.'
        $spec = $matches[0]
        Assert-Ci ($entry.commit_sha -ceq $spec.sha -and $entry.tag -ceq "checkpoint/$($spec.step)") 'Additional SHA/tag mismatch.'
        Assert-Ci ((@($entry.Keys | Sort-Object) -join ',') -ceq ((@('step','commit_sha','tag','local_archive_byte_length','local_archive_sha256','public_manifest_byte_length','public_manifest_sha256','public_manifest_json') | Sort-Object) -join ',')) 'Unexpected additional registry field.'
        Assert-Ci ($entry.local_archive_byte_length -eq $spec.bytes -and $entry.local_archive_sha256 -ceq $spec.hash) 'Local archive identity mismatch.'
        $bytes = [Text.UTF8Encoding]::new($false,$true).GetBytes($entry.public_manifest_json)
        Assert-Ci ($entry.public_manifest_byte_length -eq $spec.publicBytes -and $bytes.Length -eq $spec.publicBytes) 'Public projection length mismatch.'
        Assert-Ci ($entry.public_manifest_sha256 -ceq $spec.publicHash -and (Get-ByteHash $bytes) -ceq $spec.publicHash) 'Public projection SHA-256 mismatch.'
        $manifest = Read-CiJson ([Text.UTF8Encoding]::new($false,$true).GetString($bytes))
        Assert-Ci ((@($manifest.Keys | Sort-Object) -join ',') -ceq 'allowed_paths,depends_on,locked,step,test_command') 'Unexpected public manifest field.'
        Assert-Ci ($manifest.step -ceq $spec.step -and $manifest.depends_on -ceq $spec.depends) 'Additional manifest step/dependency mismatch.'
        Assert-Ci ($manifest.locked -eq $false -and $manifest.allowed_paths -is [array] -and $manifest.allowed_paths.Count -gt 0 -and -not [string]::IsNullOrWhiteSpace($manifest.test_command)) 'Invalid public manifest contract.'
    }
    Assert-Ci ($Registry.Contains('approval') -and $Registry.approval -is [System.Collections.IDictionary] -and $Registry.approval.Contains('status') -and $Registry.approval.status -ceq 'approved') 'Additional reconciliation approval is pending or absent.'
    Assert-Ci ((@($Registry.approval.Keys | Sort-Object) -join ',') -ceq 'approved_at,operator,reference,statement,status') 'Unexpected additional approval field.'
    foreach ($key in @('operator','approved_at','reference','statement')) {
        Assert-Ci ($Registry.approval.Contains($key) -and -not [string]::IsNullOrWhiteSpace($Registry.approval[$key])) "Additional human approval lacks $key."
    }
    $date = [DateTimeOffset]::MinValue
    Assert-Ci ([DateTimeOffset]::TryParse($Registry.approval.approved_at, [ref]$date)) 'Invalid additional approval date.'
}
function Read-AdditionalRegistry([byte[]]$Bytes) {
    $registry = Read-CiJson ([Text.UTF8Encoding]::new($false,$true).GetString($Bytes))
    Assert-AdditionalRegistry $registry @(Get-AdditionalSpecification)
    return $registry
}
function Get-EventSelection($Event, [string]$Name) {
    if ($Name -eq 'push') {
        if ($Event.deleted -eq $true) { return @{deleted=$true;base=$null;head=$null} }
        return @{deleted=$false;base=$Event.before;head=$Event.after}
    }
    if ($Name -eq 'pull_request') {
        return @{deleted=$false;base=$Event.pull_request.base.sha;head=$Event.pull_request.head.sha}
    }
    throw 'Unsupported CI event; no implicit successful fallback.'
}
function Get-CommitRange($Selection) {
    if ($Selection.deleted) { return @() }
    Assert-Commit $Selection.head
    if ($Selection.base -ceq ('0' * 40)) { $range = Git-Text @('rev-list','--reverse','--topo-order',$Selection.head) }
    else { Assert-Commit $Selection.base; $range = Git-Text @('rev-list','--reverse','--topo-order',$Selection.head,'--not',$Selection.base) }
    return @($range -split "`n" | Where-Object { $_ })
}
function Is-Ancestor([string]$Ancestor, [string]$Head) {
    # merge-base itself must succeed; distinguish non-ancestry from missing objects.
    return (Git-Text @('merge-base',$Ancestor,$Head)) -ceq $Ancestor
}
function Get-Manifest([string]$Sha, [string]$Step, $Registry, $AdditionalRegistry = $null) {
    Assert-Ci ($Step -cmatch '^[A-Za-z0-9][A-Za-z0-9._-]{0,79}$') 'Unsafe checkpoint identifier.'
    $path = "checkpoints/steps/$Step.json"
    $tree = Git-Text @('ls-tree',$Sha,'--',$path)
    $historical = @($Registry.entries | Where-Object { $_.commit_sha -ceq $Sha -and $_.step -ceq $Step })
    if ($historical.Count -eq 1) { Assert-HistoricalApproval $Registry }
    if ($null -ne $AdditionalRegistry) {
        Assert-AdditionalRegistry $AdditionalRegistry @(Get-AdditionalSpecification)
        $additional = @($AdditionalRegistry.entries | Where-Object { $_.commit_sha -ceq $Sha -and $_.step -ceq $Step })
        if ($additional.Count -eq 1) {
            if ($tree) {
                Assert-Ci ($tree -cmatch '^100644 blob ') 'Manifest must be a regular Git file.'
                $original = Invoke-CiNative 'git' @('show',"${Sha}:$path") $script:Repository
                Assert-Ci ((Get-ByteHash $original) -ceq $additional[0].local_archive_sha256) 'Git manifest differs from local archive identity.'
            }
            $manifest = Read-CiJson $additional[0].public_manifest_json
            return @{manifest=$manifest;source='approved-public-projection';hash=$additional[0].public_manifest_sha256}
        }
    }
    if ($tree) {
        Assert-Ci ($tree -cmatch '^100644 blob ') 'Manifest must be a regular Git file.'
        $bytes = Invoke-CiNative 'git' @('show',"${Sha}:$path") $script:Repository
        if ($historical.Count -eq 1) { Assert-Ci ((Get-ByteHash $bytes) -ceq $historical[0].manifest_sha256) 'Historical Git manifest differs from archive.' }
        $source = 'commit-tree'
    } else {
        Assert-Ci ($historical.Count -eq 1) "Missing manifest for unregistered checkpoint $Step at $Sha."
        $bytes = [Convert]::FromBase64String($historical[0].manifest_base64); $source = 'approved-retrospective-archive'
    }
    $manifest = Read-CiJson ([Text.UTF8Encoding]::new($false,$true).GetString($bytes))
    Assert-Ci ($manifest.step -ceq $Step -and $manifest.locked -eq $false) 'Checkpoint manifest is inconsistent or locked.'
    Assert-Ci ($manifest.allowed_paths -is [array]) 'Allowlist must be an array.'
    Assert-Ci ($manifest.allowed_paths.Count -gt 0) 'A committed checkpoint must declare an allowlist.'
    Assert-Ci (-not [string]::IsNullOrWhiteSpace($manifest.test_command)) 'Committed checkpoint has no mandatory test command.'
    return @{manifest=$manifest;source=$source;hash=(Get-ByteHash $bytes)}
}
function Check-Commit([string]$Sha, $Registry, $AdditionalRegistry = $null) {
    $message = Git-Text @('log','-1','--format=%s',$Sha)
    if ($message -cnotmatch '^checkpoint\(step-([A-Za-z0-9][A-Za-z0-9._-]{0,79})\):\s+.+') {
        Assert-Ci ($message -cnotmatch '^checkpoint\(') 'Malformed checkpoint commit message.'
        return $null
    }
    $step = $Matches[1]; $resolved = Get-Manifest $Sha $step $Registry $AdditionalRegistry
    $parents = (Git-Text @('rev-list','--parents','-n','1',$Sha)).Split(' ')
    Assert-Ci ($parents.Count -le 2) 'Merge checkpoint commits require an explicitly reviewed validation policy.'
    $changed = (Git-Text @('diff-tree','--root','--no-commit-id','--name-only','-r','--no-renames',$Sha)) -split "`n"
    foreach ($path in $changed) {
        $allowed = $false
        foreach ($pattern in $resolved.manifest.allowed_paths) {
            Assert-Ci ($pattern -is [string] -and $pattern -ne '' -and $pattern -notmatch '(^/|\\|\.\./)') 'Unsafe allowlist pattern.'
            if ($path -like $pattern) { $allowed = $true }
        }
        Assert-Ci ($allowed) "Checkpoint $step contains a path outside its allowlist: $path"
    }
    $null = Git-Text @('show','--format=','--check',$Sha)
    # Scan the entire committed tree; grep 1 means no match, other errors block.
    $conflicts = Invoke-CiNative 'git' @('grep','-n','-E','^(<<<<<<< |>>>>>>> |=======$)',$Sha,'--','.') $script:Repository @(0,1)
    Assert-Ci ($conflicts.Length -eq 0) "Conflict marker in committed tree at $Sha."
    return @{sha=$Sha;step=$step;source=$resolved.source;manifest_sha256=$resolved.hash;test_command=$resolved.manifest.test_command}
}
function Get-NewCheckpointPlan($Selection, [array]$Commits, $Registry, $AdditionalRegistry, [array]$Historical) {
    if ($Selection.deleted) { return @() }
    $scheduled = [Collections.Generic.HashSet[string]]::new([StringComparer]::Ordinal)
    $result = [Collections.Generic.List[object]]::new()
    foreach ($entry in $AdditionalRegistry.entries) {
        Assert-Commit $entry.commit_sha
        if (Is-Ancestor $entry.commit_sha $Selection.head) {
            Assert-Ci ((Git-Text @('rev-parse',"$($entry.tag)^{}")) -ceq $entry.commit_sha) 'Additional checkpoint tag differs.'
            $checked = Check-Commit $entry.commit_sha $Registry $AdditionalRegistry
            Assert-Ci ($null -ne $checked -and $checked.sha -ceq $entry.commit_sha -and $checked.step -ceq $entry.step) 'Additional checkpoint commit/step mismatch.'
            Assert-Ci ($scheduled.Add($checked.sha)) 'Duplicate additional checkpoint.'
            $result.Add($checked)
        }
    }
    foreach ($sha in $Commits) {
        $checked = Check-Commit $sha $Registry $AdditionalRegistry
        if ($null -ne $checked -and $checked.sha -notin @($Historical | ForEach-Object { $_.sha }) -and $scheduled.Add($checked.sha)) {
            $result.Add($checked)
        }
    }
    return $result.ToArray()
}
function Get-RuntimeProfile {
    Assert-Ci ($env:CHECKPOINT_PWSH_VERSION -match '^7\.\d+\.\d+$' -and $PSVersionTable.PSVersion.ToString() -ceq $env:CHECKPOINT_PWSH_VERSION) 'PowerShell exact version is not configured or differs.'
    Assert-Ci ($env:CHECKPOINT_COMPOSER_VERSION -ceq '2.10.2') 'Composer 2.10.2 is required.'
    Assert-Ci ($env:CHECKPOINT_POSTGRES_IMAGE -cmatch '^postgres:(?:16|17)\.[0-9]+(?:-[a-z0-9.-]+)?@sha256:[0-9a-f]{64}$') 'PostgreSQL image must include version and digest.'
    $phpPath = (Get-Command php -CommandType Application).Source
    $expectedPhp = Join-Path $env:RUNNER_TEMP 'checkpoint-php-8.5.8/install/bin/php'
    Assert-Ci ($env:CHECKPOINT_CI_PHP -ceq $expectedPhp -and $phpPath -ceq $expectedPhp) 'Unexpected PHP binary.'
    $php = [Text.Encoding]::UTF8.GetString((Invoke-CiNative $phpPath @('-r','echo PHP_VERSION;') $script:Repository))
    Assert-Ci ($php -ceq '8.5.8') 'PHP historical replay requires exactly 8.5.8.'
    $composerPath = (Get-Command composer -CommandType Application).Source
    Assert-Ci ($composerPath -ceq (Join-Path $env:RUNNER_TEMP 'checkpoint-php-8.5.8/install/bin/composer')) 'Unexpected Composer binary.'
    $composer = [Text.Encoding]::UTF8.GetString((Invoke-CiNative $composerPath @('--version','--no-ansi') $script:Repository))
    Assert-Ci ($composer -match "Composer version $([regex]::Escape($env:CHECKPOINT_COMPOSER_VERSION))(?:\s|$)") 'Composer installed version differs.'
    $extensions = [Text.Encoding]::UTF8.GetString((Invoke-CiNative $phpPath @('-r','foreach (["pdo_sqlite","sqlite3","pdo_pgsql","mbstring","intl","dom","xml","curl","zip"] as $e) { if (!extension_loaded($e)) {exit(1);} echo $e."=".phpversion($e).";"; }') $script:Repository))
    return [ordered]@{php=$php;composer=$env:CHECKPOINT_COMPOSER_VERSION;pwsh=$PSVersionTable.PSVersion.ToString();postgres_image=$env:CHECKPOINT_POSTGRES_IMAGE;runner_image=$env:ImageVersion;extensions=$extensions;git=(Git-Text @('--version'));pdo_pgsql=[Text.Encoding]::UTF8.GetString((Invoke-CiNative $phpPath @('--ri','pdo_pgsql') $script:Repository))}
}
function Get-CertificationKey([string]$Head, $Profile) {
    # Only narrowly identified documentation can change without invalidating replay.
    $tree = Git-Text @('ls-tree','-r',$Head)
    $relevant = @($tree -split "`n" | Where-Object { $_ -notmatch "`t(?:README\.md|checkpoints/ci/README\.md|docs/[^`t]+\.md)$" })
    return Get-ByteHash ([Text.Encoding]::UTF8.GetBytes(($relevant -join "`n") + "`n" + (ConvertTo-Json $Profile -Depth 10 -Compress)))
}
function Find-TrustedReceipt([string]$Key, [string]$Head) {
    if (-not $env:GH_TOKEN -or $env:GITHUB_REPOSITORY -notmatch '^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$') { return $null }
    $headers = @{Authorization="Bearer $env:GH_TOKEN";Accept='application/vnd.github+json';'X-GitHub-Api-Version'='2022-11-28'}
    $api = "https://api.github.com/repos/$env:GITHUB_REPOSITORY"
    try {
        $branch = Invoke-RestMethod -Headers $headers -Uri "$api/branches/avant-claude"
        if ($branch.protected -ne $true) { Write-Host 'Trusted branch is not protected; complete historical replay required.'; return $null }
        $runs = Invoke-RestMethod -Headers $headers -Uri "$api/actions/workflows/checkpoint-validate.yml/runs?event=push&branch=avant-claude&status=success&per_page=20"
        foreach ($run in $runs.workflow_runs) {
            if ($run.id.ToString() -eq $env:GITHUB_RUN_ID -or $run.head_repository.full_name -cne $env:GITHUB_REPOSITORY -or $run.path -cne '.github/workflows/checkpoint-validate.yml' -or $run.head_branch -cne 'avant-claude' -or $run.conclusion -cne 'success' -or $run.event -cne 'push') { continue }
            if ([DateTimeOffset]::Parse($run.updated_at) -lt [DateTimeOffset]::UtcNow.AddDays(-30)) { continue }
            if (-not (Is-Ancestor $run.head_sha $Head)) { continue }
            $artifacts = Invoke-RestMethod -Headers $headers -Uri "$api/actions/runs/$($run.id)/artifacts?per_page=100"
            $artifactMatches = @($artifacts.artifacts | Where-Object { $_.name -ceq 'checkpoint-certification' -and -not $_.expired })
            if ($artifactMatches.Count -ne 1 -or $artifactMatches[0].size_in_bytes -gt 1048576) { continue }
            $zipPath = Join-Path $script:OutputDirectory "receipt-$($run.id).zip"
            Invoke-WebRequest -Headers $headers -Uri "$api/actions/artifacts/$($artifactMatches[0].id)/zip" -OutFile $zipPath
            if (-not $artifactMatches[0].PSObject.Properties['digest'] -or $artifactMatches[0].digest -cnotmatch '^sha256:([0-9a-f]{64})$') { continue }
            if ((Get-ByteHash ([IO.File]::ReadAllBytes($zipPath))) -cne $Matches[1]) { continue }
            $zip = [IO.Compression.ZipFile]::OpenRead($zipPath)
            try {
                if ($zip.Entries.Count -ne 1 -or $zip.Entries[0].FullName -cne 'certification.json' -or $zip.Entries[0].Length -gt 1048576) { continue }
                $reader = [IO.StreamReader]::new($zip.Entries[0].Open())
                try { $receipt = Read-CiJson $reader.ReadToEnd() } finally { $reader.Dispose() }
            } finally { $zip.Dispose() }
            if ($receipt.schema_version -eq 1 -and $receipt.key -ceq $Key -and $receipt.head -ceq $run.head_sha -and $receipt.run_id -eq $run.id.ToString() -and $receipt.run_attempt -eq $run.run_attempt.ToString() -and $receipt.repository -ceq $env:GITHUB_REPOSITORY -and $receipt.historical_complete -eq $true -and $receipt.Contains('certified_at')) {
                $certifiedAt = [DateTimeOffset]::Parse($receipt.certified_at)
                if ($certifiedAt -lt [DateTimeOffset]::UtcNow.AddDays(-30) -or $certifiedAt -gt [DateTimeOffset]::Parse($run.updated_at).AddMinutes(5)) { continue }
                return @{run_id=$run.id.ToString();head=$run.head_sha;key=$Key;certified_at=$receipt.certified_at}
            }
        }
    } catch { Write-Host 'Historical proof unavailable or invalid; complete replay is required.' }
    return $null
}
function Assert-ResultCoverage($Expected, $Actual, [string]$Key) {
    $wanted = @($Expected | ForEach-Object { $_.sha } | Sort-Object)
    $found = @($Actual | ForEach-Object { $_.sha } | Sort-Object)
    Assert-Ci (($wanted -join ',') -ceq ($found -join ',')) 'Missing, duplicate or unexpected mandatory test result.'
    foreach ($result in $Actual) {
        Assert-Ci ($result.status -ceq 'passed' -and $result.key -ceq $Key -and $result.tests -gt 0 -and $result.skipped -eq 0) 'Mandatory test result is invalid.'
        $scheduled = @($Expected | Where-Object { $_.sha -ceq $result.sha })[0]
        if ($scheduled.Contains('manifest_sha256')) {
            Assert-Ci ($result.manifest_sha256 -ceq $scheduled.manifest_sha256 -and $result.step -ceq $scheduled.step) 'Mandatory result belongs to another manifest or step.'
        }
    }
}

if ($Mode -eq 'Library') { return }
Assert-Ci ($env:GITHUB_ACTIONS -ceq 'true') 'Execution is restricted to disposable GitHub Actions runners.'
$script:Repository = [IO.Path]::GetFullPath($Repository)
$script:OutputDirectory = [IO.Path]::GetFullPath($OutputDirectory)
Assert-Ci ($script:OutputDirectory.StartsWith([IO.Path]::GetFullPath($env:RUNNER_TEMP) + [IO.Path]::DirectorySeparatorChar) -or $script:OutputDirectory -ceq [IO.Path]::GetFullPath($env:RUNNER_TEMP)) 'CI output must be inside RUNNER_TEMP.'
$null = [IO.Directory]::CreateDirectory($script:OutputDirectory)
$registry = Read-Registry ([IO.File]::ReadAllBytes((Join-Path $PSScriptRoot '../reconciliation/2.6.26-2.6.29.json')))
$additionalRegistry = Read-AdditionalRegistry ([IO.File]::ReadAllBytes((Join-Path $PSScriptRoot '../reconciliation/2.6.30-2.6.31.draft.json')))

if ($Mode -eq 'Plan') {
    $event = Read-CiJson ([IO.File]::ReadAllText($env:GITHUB_EVENT_PATH))
    $selection = Get-EventSelection $event $env:GITHUB_EVENT_NAME
    $commits = @(Get-CommitRange $selection)
    $historical = @(); $new = @()
    if (-not $selection.deleted) {
        foreach ($entry in $registry.entries) {
            Assert-Commit $entry.commit_sha
            if (Is-Ancestor $entry.commit_sha $selection.head) {
                Assert-HistoricalApproval $registry
                Assert-Ci ((Git-Text @('rev-parse',"$($entry.tag)^{}")) -ceq $entry.commit_sha) 'Historical tag differs.'
                $historical += Check-Commit $entry.commit_sha $registry
            }
        }
        $new = @(Get-NewCheckpointPlan $selection $commits $registry $additionalRegistry $historical)
    }
    $profile = Get-RuntimeProfile
    $head = if ($selection.deleted) { Git-Text @('rev-parse','HEAD') } else { $selection.head }
    $key = Get-CertificationKey $head $profile
    $proof = if ($historical.Count -gt 0) { Find-TrustedReceipt $key $head } else { $null }
    $replay = @(); if ($null -eq $proof) { $replay = $historical }
    $plan = @{schema_version=1;head=$head;key=$key;profile=$profile;historical=$historical;replay=$replay;new=$new;proof=$proof;deleted=$selection.deleted;run_id=$env:GITHUB_RUN_ID}
    Write-CiJson (Join-Path $OutputDirectory 'plan.json') $plan
    $matrixHistory = if ($replay.Count) { @{include=@($replay | ForEach-Object { @{sha=$_.sha;step=$_.step} })} } else { @{include=@(@{sha='none';step='none'})} }
    $matrixNew = if ($new.Count) { @{include=@($new | ForEach-Object { @{sha=$_.sha;step=$_.step} })} } else { @{include=@(@{sha='none';step='none'})} }
    if ($env:GITHUB_OUTPUT) {
        @("history=$($replay.Count)","new=$($new.Count)","matrix_history=$(ConvertTo-Json $matrixHistory -Compress -Depth 5)","matrix_new=$(ConvertTo-Json $matrixNew -Compress -Depth 5)") | Add-Content -LiteralPath $env:GITHUB_OUTPUT
    }
    Write-Host "Mandatory historical replay: $($replay.Count); new checkpoints: $($new.Count); trusted proof: $($null -ne $proof)."
    if ($env:GITHUB_STEP_SUMMARY) { "Historical replay: $($replay.Count). New checkpoints: $($new.Count). Proof: $(ConvertTo-Json $proof -Compress)." | Add-Content $env:GITHUB_STEP_SUMMARY }
    return
}
$plan = Read-CiJson ([IO.File]::ReadAllText($PlanPath))
Assert-Ci ($plan.run_id -eq $env:GITHUB_RUN_ID) 'Plan belongs to a different CI run.'
if ($Mode -eq 'Run') {
    Assert-Commit $Commit
    $items = @(@($plan.replay) + @($plan.new) | Where-Object { $_.sha -ceq $Commit })
    Assert-Ci ($items.Count -eq 1) 'Checkpoint is not scheduled exactly once.'
    $item = $items[0]; $checked = Check-Commit $Commit $registry $additionalRegistry
    Assert-Ci ($checked.manifest_sha256 -ceq $item.manifest_sha256 -and $checked.test_command -ceq $item.test_command) 'Scheduled contract changed.'
    $profile = Get-RuntimeProfile
    Assert-Ci ((ConvertTo-Json $profile -Compress -Depth 10) -ceq (ConvertTo-Json $plan.profile -Compress -Depth 10)) 'Runtime differs from planning environment.'
    # Only the currently supported official PHPUnit command grammar is executable.
    # Unknown commands block, rather than invoking arbitrary manifest shell code.
    $vtc = $item.step -ceq '2.6.31' -and $Commit -ceq '80aa0fe89acabdfee6cd423edc663d0ffdec0320'
    $filter = ''
    if (-not $vtc) {
        Assert-Ci ($item.test_command -cmatch '^php -d memory_limit=512M vendor/bin/phpunit --do-not-cache-result --filter="([A-Za-z0-9_|]+)"$') 'Unsupported mandatory test command; explicit adapter required.'
        $filter = $Matches[1]
    }
    $scratch = Join-Path $OutputDirectory "source-$Commit"
    Assert-Ci (-not (Test-Path -LiteralPath $scratch)) 'Scratch source already exists.'
    $null = [IO.Directory]::CreateDirectory($scratch)
    $archive = Join-Path $OutputDirectory "$Commit.tar"
    [IO.File]::WriteAllBytes($archive, (Invoke-CiNative 'git' @('archive','--format=tar',$Commit) $Repository))
    $null = Invoke-CiNative 'tar' @('-xf',$archive,'-C',$scratch) $Repository
    Assert-Ci (-not (Test-Path (Join-Path $scratch '.env'))) 'A source archive must not contain .env.'
    $env:APP_ENV='testing'; $env:DB_CONNECTION='sqlite'; $env:DB_DATABASE=':memory:'; $env:DB_URL=''
    $env:APP_KEY='base64:' + [Convert]::ToBase64String([Security.Cryptography.RandomNumberGenerator]::GetBytes(32))
    # Never expose API credentials to application dependencies or test processes.
    $env:GH_TOKEN=''; $env:GITHUB_TOKEN=''
    $null = Invoke-CiNative 'composer' @('install','--no-interaction','--prefer-dist','--no-progress') $scratch
    $null = Invoke-CiNative 'composer' @('check-platform-reqs') $scratch
    $junit = Join-Path $OutputDirectory "junit-$Commit.xml"
    Assert-Ci ($env:CHECKPOINT_PG_NET_PID -cmatch '^[0-9]+$') 'Missing verified disposable PostgreSQL namespace.'
    $phpPath = (Get-Command php -CommandType Application).Source
    Assert-Ci ($phpPath -ceq $env:CHECKPOINT_CI_PHP) 'PostgreSQL test PHP differs from the verified binary.'
    $runnerUid = [Text.Encoding]::UTF8.GetString((Invoke-CiNative 'id' @('-u') $scratch)).Trim()
    $runnerGid = [Text.Encoding]::UTF8.GetString((Invoke-CiNative 'id' @('-g') $scratch)).Trim()
    Assert-Ci ($runnerUid -cmatch '^[1-9][0-9]*$' -and $runnerGid -cmatch '^[1-9][0-9]*$') 'PHPUnit requires a non-root runner UID/GID.'
    if ($vtc) {
        $count = & (Join-Path $PSScriptRoot 'Run-Vtc2631.ps1') -Source $scratch -OutputDirectory $OutputDirectory -NamespacePid $env:CHECKPOINT_PG_NET_PID -RunnerUid $runnerUid -RunnerGid $runnerGid
        Assert-Ci ($count -is [int] -and $count -gt 0) 'VTC adapter returned no test count.'
        & (Join-Path $PSScriptRoot 'Initialize-DisposablePostgres.ps1') -Mode VerifyEmpty
        $result = @{sha=$Commit;step=$item.step;status='passed';tests=$count;skipped=0;key=$plan.key;manifest_sha256=$item.manifest_sha256;profile=$profile}
        Write-CiJson (Join-Path $OutputDirectory "result-$Commit.json") $result
        return
    }
    $null = Invoke-CiNative 'sudo' @('-n','-E','nsenter','--target',$env:CHECKPOINT_PG_NET_PID,'--net',"--setgid=$runnerGid","--setuid=$runnerUid",'--',$phpPath,'-d','memory_limit=512M','vendor/bin/phpunit','--do-not-cache-result',"--filter=$filter",'--fail-on-skipped','--fail-on-empty-test-suite','--log-junit',$junit) $scratch
    $settings = [Xml.XmlReaderSettings]::new(); $settings.DtdProcessing = [Xml.DtdProcessing]::Prohibit; $settings.XmlResolver = $null
    $reader = [Xml.XmlReader]::Create($junit,$settings)
    try { $xml = [Xml.XmlDocument]::new(); $xml.XmlResolver = $null; $xml.Load($reader) } finally { $reader.Dispose() }
    $cases = @($xml.SelectNodes('//testcase'))
    Assert-Ci ($cases.Count -gt 0 -and $xml.SelectNodes('//skipped|//failure|//error').Count -eq 0) 'Mandatory tests were absent, skipped or failed.'
    foreach ($suite in $filter.Split('|')) {
        Assert-Ci (@($cases | Where-Object { $_.GetAttribute('class').EndsWith($suite,[StringComparison]::Ordinal) -or $_.GetAttribute('classname').EndsWith($suite,[StringComparison]::Ordinal) }).Count -gt 0) "Required suite was not collected: $suite"
    }
    & (Join-Path $PSScriptRoot 'Initialize-DisposablePostgres.ps1') -Mode VerifyEmpty
    $result = @{sha=$Commit;step=$item.step;status='passed';tests=$cases.Count;skipped=0;key=$plan.key;manifest_sha256=$item.manifest_sha256;profile=$profile}
    Write-CiJson (Join-Path $OutputDirectory "result-$Commit.json") $result
    Write-Host "Checkpoint $($item.step): $($cases.Count) tests, no skips, disposable databases empty."
    return
}
if ($Mode -eq 'Finalize') {
    $jobs = Read-CiJson $JobResults
    Assert-Ci ($jobs.integrity -ceq 'success' -and $jobs.control_tests -ceq 'success' -and $jobs.local_system -ceq 'success') 'Integrity, CI control or local checkpoint system tests did not succeed.'
    foreach ($pair in @(@{name='historical';count=$plan.replay.Count},@{name='new_checkpoints';count=$plan.new.Count})) {
        $expected = if ($pair.count -gt 0) { 'success' } else { 'skipped' }
        Assert-Ci ($jobs[$pair.name] -ceq $expected) "Unexpected job outcome: $($pair.name)"
    }
    $actual = @(); foreach ($file in @(Get-ChildItem -LiteralPath $ResultsDirectory -Filter 'result-*.json' -Recurse -File)) { $actual += Read-CiJson ([IO.File]::ReadAllText($file.FullName)) }
    Assert-ResultCoverage (@($plan.replay) + @($plan.new)) $actual $plan.key
    if ($plan.historical.Count -gt 0) { Assert-Ci ($plan.replay.Count -eq $plan.historical.Count -or $null -ne $plan.proof) 'Missing historical certification.' }
    $certifiedAt = if ($null -ne $plan.proof) { $plan.proof.certified_at } else { [DateTimeOffset]::UtcNow.ToString('o') }
    $receipt = @{schema_version=1;key=$plan.key;head=$plan.head;repository=$env:GITHUB_REPOSITORY;run_id=$env:GITHUB_RUN_ID;run_attempt=$env:GITHUB_RUN_ATTEMPT;historical_complete=($plan.historical.Count -eq 4);certified_at=$certifiedAt;proof=$plan.proof;profile=$plan.profile}
    Write-CiJson (Join-Path $OutputDirectory 'certification.json') $receipt
    Write-Host 'All mandatory jobs and exact result coverage verified.'
}
