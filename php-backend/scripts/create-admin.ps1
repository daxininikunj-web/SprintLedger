Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

$phpScript = Join-Path $PSScriptRoot 'create-admin.php'
$phpIni = [System.IO.Path]::GetFullPath((Join-Path $PSScriptRoot '..\..\php.ini'))
if (-not (Get-Command php.exe -ErrorAction SilentlyContinue)) {
    throw 'PHP CLI was not found on PATH.'
}
if (-not (Test-Path -LiteralPath $phpIni -PathType Leaf)) {
    throw 'The project-local php.ini was not found.'
}

$name = (Read-Host 'Administrator name').Trim()
$email = (Read-Host 'Administrator email').Trim()
$passwordSecure = Read-Host 'Administrator password' -AsSecureString
$confirmSecure = Read-Host 'Confirm password' -AsSecureString
$passwordBstr = [IntPtr]::Zero
$confirmBstr = [IntPtr]::Zero
$password = $null
$confirmation = $null

try {
    $passwordBstr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($passwordSecure)
    $confirmBstr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($confirmSecure)
    $password = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($passwordBstr)
    $confirmation = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($confirmBstr)
    if ($password -cne $confirmation) {
        throw 'The passwords did not match. No account was created.'
    }

    $payload = @{ name = $name; email = $email; password = $password } | ConvertTo-Json -Compress
    $payload | & php.exe -c $phpIni $phpScript
    if ($LASTEXITCODE -ne 0) {
        exit $LASTEXITCODE
    }
} finally {
    if ($passwordBstr -ne [IntPtr]::Zero) {
        [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($passwordBstr)
    }
    if ($confirmBstr -ne [IntPtr]::Zero) {
        [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($confirmBstr)
    }
    $password = $null
    $confirmation = $null
    $payload = $null
    $passwordSecure.Dispose()
    $confirmSecure.Dispose()
}
