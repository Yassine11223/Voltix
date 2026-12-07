param(
    [Parameter(Mandatory = $true)][string]$Email,
    [string]$EmployeeCode = '',
    [string]$Name = '',
    [switch]$ResetPassword,
    [string]$PhpPath = (Join-Path $env:USERPROFILE 'php\php.exe')
)

$ErrorActionPreference = 'Stop'
$passwordValue = Read-Host 'Admin password (12+ characters, at most 72 UTF-8 bytes)' -AsSecureString
$confirmationValue = Read-Host 'Confirm password' -AsSecureString
$passwordPointer = [IntPtr]::Zero
$confirmationPointer = [IntPtr]::Zero
$previousOutputEncoding = $OutputEncoding
try {
    $OutputEncoding = [Text.UTF8Encoding]::new($false)
    $passwordPointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($passwordValue)
    $confirmationPointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($confirmationValue)
    $plainPassword = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($passwordPointer)
    $plainConfirmation = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($confirmationPointer)
    if ($plainPassword -cne $plainConfirmation) { throw 'Passwords do not match.' }
    $adminArguments = @((Join-Path $PSScriptRoot 'init-admin.php'), "--email=$Email", '--password-stdin')
    if ($EmployeeCode) { $adminArguments += "--employee-code=$EmployeeCode" }
    if ($Name) { $adminArguments += "--name=$Name" }
    if ($ResetPassword) { $adminArguments += '--reset-password' }
    # The password passes only through stdin, never an argument, file, or environment variable.
    $plainPassword | & $PhpPath @adminArguments
    if ($LASTEXITCODE -ne 0) { throw 'Admin initialization did not complete. See the sanitized result above.' }
} finally {
    $OutputEncoding = $previousOutputEncoding
    $plainPassword = $null
    $plainConfirmation = $null
    if ($passwordPointer -ne [IntPtr]::Zero) { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($passwordPointer) }
    if ($confirmationPointer -ne [IntPtr]::Zero) { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($confirmationPointer) }
    $passwordValue.Dispose()
    $confirmationValue.Dispose()
}
