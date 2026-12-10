param(
    [string]$PhpPath = (Join-Path $env:USERPROFILE 'php\php.exe'),
    [switch]$Integration,
    [switch]$Frontend,
    [string]$PostgresBin = 'C:\Program Files\PostgreSQL\18\bin'
)

$ErrorActionPreference = 'Stop'
$backendPath = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$phpFiles = Get-ChildItem -LiteralPath $backendPath -Recurse -Filter '*.php'
foreach ($phpFile in $phpFiles) {
    & $PhpPath -l $phpFile.FullName | Out-Null
    if ($LASTEXITCODE -ne 0) { throw ('PHP lint failed: ' + $phpFile.Name) }
}
Write-Output ($phpFiles.Count.ToString() + ' PHP files passed syntax checks.')
foreach ($suite in @('run.php', 'foundation.php', 'health.php')) {
    & $PhpPath (Join-Path $backendPath ('tests\' + $suite))
    if ($LASTEXITCODE -ne 0) { throw ('Backend checks failed: ' + $suite) }
}
if ($Integration -or $Frontend) {
    & (Join-Path $backendPath 'tests\run-integration.ps1') -PhpPath $PhpPath -PostgresBin $PostgresBin -Frontend:$Frontend
}
