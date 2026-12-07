function Get-CheckpointPhp {
    $expected = Join-Path $env:RUNNER_TEMP 'checkpoint-php-8.5.8/install/bin/php'
    if ([string]::IsNullOrWhiteSpace($env:CHECKPOINT_CI_PHP) -or
        -not [IO.Path]::IsPathRooted($env:CHECKPOINT_CI_PHP) -or
        [IO.Path]::GetFullPath($env:CHECKPOINT_CI_PHP) -cne $env:CHECKPOINT_CI_PHP -or
        $env:CHECKPOINT_CI_PHP -cne $expected -or
        -not (Test-Path -LiteralPath $env:CHECKPOINT_CI_PHP -PathType Leaf)) {
        throw 'Verified PHP binary is missing or has an unexpected path.'
    }
    return [string]$env:CHECKPOINT_CI_PHP
}
