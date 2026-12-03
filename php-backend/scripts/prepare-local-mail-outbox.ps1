param([string] $OutboxPath = (Join-Path $env:LOCALAPPDATA 'SprintLedger\MailOutbox'))

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$resolved = [System.IO.Path]::GetFullPath($OutboxPath)
$localAppData = [System.IO.Path]::GetFullPath($env:LOCALAPPDATA).TrimEnd('\') + '\'
if (-not $resolved.StartsWith($localAppData, [StringComparison]::OrdinalIgnoreCase)) {
    throw 'Choose a folder under the current developer profile LocalAppData directory.'
}
$projectRoot = [System.IO.Path]::GetFullPath((Join-Path $PSScriptRoot '..\..')).TrimEnd('\') + '\'
$projectRootWithSeparator = $projectRoot.TrimEnd('\') + '\'
if ($resolved.StartsWith($projectRootWithSeparator, [StringComparison]::OrdinalIgnoreCase) -or $resolved.TrimEnd('\').Equals($projectRoot.TrimEnd('\'), [StringComparison]::OrdinalIgnoreCase)) {
    throw 'Choose an outbox folder outside the project and web root.'
}
if ((Test-Path -LiteralPath $resolved -PathType Container) -and (Get-ChildItem -LiteralPath $resolved -Force | Where-Object { $_.Name -ne '.sprintledger-private-outbox' } | Select-Object -First 1)) {
    throw 'Outbox folder already contains files. Choose a new empty folder to avoid changing existing file permissions.'
}
$null = New-Item -ItemType Directory -Force -Path $resolved
$identity = [System.Security.Principal.WindowsIdentity]::GetCurrent().Name

# Remove inherited access and grant only the current developer, SYSTEM, and
# local administrators. The outbox must be outside the project and web root.
& icacls.exe $resolved /inheritance:r /grant:r "${identity}:(OI)(CI)F" '*S-1-5-18:(OI)(CI)F' '*S-1-5-32-544:(OI)(CI)F' | Out-Null
if ($LASTEXITCODE -ne 0) {
    throw 'Could not restrict local email outbox permissions.'
}
$marker = Join-Path $resolved '.sprintledger-private-outbox'
if (-not (Test-Path -LiteralPath $marker)) {
    Set-Content -LiteralPath $marker -Value 'private' -NoNewline
}
& icacls.exe $marker /inheritance:r /grant:r "${identity}:F" '*S-1-5-18:F' '*S-1-5-32-544:F' | Out-Null
if ($LASTEXITCODE -ne 0) {
    throw 'Could not restrict local outbox marker permissions.'
}

Write-Output 'Private local email outbox is ready.'
