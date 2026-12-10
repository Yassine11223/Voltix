param(
    [string]$PhpPath = (Join-Path $env:USERPROFILE 'php\php.exe'),
    [switch]$Frontend,
    [string]$PostgresBin = 'C:\Program Files\PostgreSQL\18\bin'
)

$ErrorActionPreference = 'Stop'
$repositoryPath = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..\..')).Path
$temporaryRoot = [IO.Path]::GetFullPath([IO.Path]::GetTempPath())
$clusterPath = Join-Path $temporaryRoot ('voltix-foundation-' + [Guid]::NewGuid().ToString('N'))
$dataPath = Join-Path $clusterPath 'data'
$started = $false
$completed = $false
function Invoke-ClusterControl([string[]]$ControlArguments, [string]$LogPrefix) {
    # Wait for pg_ctl itself; Start-Process -Wait would also wait for the long-lived server descendants.
    $controlProcess = Start-Process -FilePath (Join-Path $PostgresBin 'pg_ctl.exe') -ArgumentList $ControlArguments -WindowStyle Hidden -PassThru -RedirectStandardOutput ($LogPrefix + '.out') -RedirectStandardError ($LogPrefix + '.err')
    $null = $controlProcess.Handle # Retain the handle so Windows PowerShell can read ExitCode after exit.
    if (-not $controlProcess.WaitForExit(30000)) { throw 'Temporary cluster control timed out.' }
    if ($controlProcess.ExitCode -ne 0) { throw 'Temporary cluster control failed.' }
}
$previousEnvironment = @{}
foreach ($key in @('VOLTIX_TEST_PORT', 'VOLTIX_TEST_CLUSTER', 'VOLTIX_FRONTEND_TESTS', 'PGSSLMODE', 'PGPASSWORD')) {
    $previousEnvironment[$key] = [Environment]::GetEnvironmentVariable($key, 'Process')
}
try {
    foreach ($executable in @('initdb', 'pg_ctl', 'createdb', 'psql')) {
        if (-not (Test-Path -LiteralPath (Join-Path $PostgresBin ($executable + '.exe')))) { throw 'PostgreSQL binaries are missing.' }
    }
    if (-not (Test-Path -LiteralPath $PhpPath)) { throw 'PHP executable is missing.' }
    New-Item -ItemType Directory -Path $clusterPath | Out-Null
    $listener = [Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback, 0)
    $listener.Start()
    $testPort = $listener.LocalEndpoint.Port
    $listener.Stop()
    $env:VOLTIX_TEST_PORT = [string]$testPort
    $env:VOLTIX_TEST_CLUSTER = $clusterPath
    $env:VOLTIX_FRONTEND_TESTS = if ($Frontend) { '1' } else { '0' }
    $env:PGSSLMODE = 'disable' # This fresh loopback cluster only; production Connection is unchanged.
    $env:PGPASSWORD = ''
    & (Join-Path $PostgresBin 'initdb.exe') -D $dataPath -U postgres --auth=trust --encoding=UTF8 --locale=C --no-instructions *> (Join-Path $clusterPath 'initdb.log')
    if ($LASTEXITCODE -ne 0) { throw 'Temporary cluster initialization failed.' }
    $postgresLog = Join-Path $clusterPath 'postgres.log'
    $started = $true # Startup can succeed even when the caller subsequently receives an error.
    Invoke-ClusterControl @('-D', ('"' + $dataPath + '"'), '-l', ('"' + $postgresLog + '"'), '-o', ('"-h 127.0.0.1 -p ' + $testPort + ' -F"'), '-w', 'start') (Join-Path $clusterPath 'start')
    & (Join-Path $PostgresBin 'createdb.exe') -h 127.0.0.1 -p $testPort -U postgres --no-password voltix_foundation_test
    if ($LASTEXITCODE -ne 0) { throw 'Temporary database creation failed.' }
    $sqlArguments = @('-h', '127.0.0.1', '-p', [string]$testPort, '-U', 'postgres', '--no-password', '-d', 'voltix_foundation_test', '-X', '-q', '-v', 'ON_ERROR_STOP=1')
    & (Join-Path $PostgresBin 'psql.exe') @sqlArguments -f (Join-Path $repositoryPath 'database\schema.sql') *> (Join-Path $clusterPath 'schema.log')
    if ($LASTEXITCODE -ne 0) { throw 'Schema installation failed in the temporary database.' }
    & $PhpPath (Join-Path $PSScriptRoot 'integration.php')
    if ($LASTEXITCODE -ne 0) { throw 'Integration tests failed.' }
    & (Join-Path $PostgresBin 'psql.exe') @sqlArguments -f (Join-Path $repositoryPath 'database\verify.sql') *> (Join-Path $clusterPath 'verification.log')
    if ($LASTEXITCODE -ne 0) { throw 'Existing SQL verification failed in the temporary database.' }
    Write-Output '95 existing SQL assertions passed in the disposable local database.'
    $completed = $true
} finally {
    $canRemove = -not $started
    if ($started) {
        try {
            Invoke-ClusterControl @('-D', ('"' + $dataPath + '"'), '-m', 'fast', '-w', 'stop') (Join-Path $clusterPath 'stop')
            $canRemove = $true
        } catch { $canRemove = $false }
    }
    foreach ($key in $previousEnvironment.Keys) { [Environment]::SetEnvironmentVariable($key, $previousEnvironment[$key], 'Process') }
    # Resolve and check the exact generated path before recursive cleanup; never remove a supplied DB directory.
    if (Test-Path -LiteralPath $clusterPath) {
        $resolvedCluster = (Resolve-Path -LiteralPath $clusterPath).Path
        $resolvedTemporary = (Resolve-Path -LiteralPath $temporaryRoot).Path.TrimEnd('\')
        $parentPath = [IO.Path]::GetDirectoryName($resolvedCluster)
        $leafName = [IO.Path]::GetFileName($resolvedCluster)
        if ($completed -and $canRemove -and $parentPath -eq $resolvedTemporary -and $leafName -match '^voltix-foundation-[a-f0-9]{32}$') {
            Remove-Item -LiteralPath $resolvedCluster -Recurse -Force
        } else { Write-Output ('Temporary test files retained for diagnosis: ' + $resolvedCluster) }
    }
}
