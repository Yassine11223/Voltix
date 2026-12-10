param(
    [string]$PhpPath = (Join-Path $env:USERPROFILE 'php\php.exe'),
    [ValidateRange(1024, 65535)]
    [int]$Port = 8000
)

$ErrorActionPreference = 'Stop'
$backendPath = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
if (-not (Test-Path -LiteralPath $PhpPath -PathType Leaf)) {
    throw 'PHP executable is missing. Supply its location with -PhpPath.'
}
$phpExecutable = (Resolve-Path -LiteralPath $PhpPath).Path
& $phpExecutable -d display_errors=0 -d display_startup_errors=0 -r "exit(PHP_VERSION_ID >= 80200 && extension_loaded('pdo_pgsql') ? 0 : 1);"
if ($LASTEXITCODE -ne 0) {
    throw 'PHP 8.2+ with PDO_PGSQL enabled is required.'
}

$previousAppEnvironment = [Environment]::GetEnvironmentVariable('APP_ENV', 'Process')
$previousSecureCookie = [Environment]::GetEnvironmentVariable('SESSION_COOKIE_SECURE', 'Process')
try {
    # Process-only overrides. The existing SessionConfig also enforces loopback.
    $env:APP_ENV = 'development'
    $env:SESSION_COOKIE_SECURE = 'false'
    Write-Output ('Voltix: http://127.0.0.1:' + $Port + '/')
    Write-Output 'Local development only. Press Ctrl+C to stop.'
    & $phpExecutable -d display_errors=0 -d display_startup_errors=0 -d expose_php=0 `
        -S ('127.0.0.1:' + $Port) -t (Join-Path $backendPath 'public') `
        (Join-Path $backendPath 'dev-router.php')
    if ($LASTEXITCODE -ne 0) {
        throw 'The local server exited with an error. Check that the selected port is available.'
    }
} finally {
    [Environment]::SetEnvironmentVariable('APP_ENV', $previousAppEnvironment, 'Process')
    [Environment]::SetEnvironmentVariable('SESSION_COOKIE_SECURE', $previousSecureCookie, 'Process')
}
