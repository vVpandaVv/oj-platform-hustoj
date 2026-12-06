param([Parameter(Mandatory = $true)][string]$Php, [string]$Node = '')
$ErrorActionPreference = 'Stop'
$osRoot = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '..'))
$osUtf8 = New-Object Text.UTF8Encoding($false, $true)
foreach ($osFile in Get-ChildItem -LiteralPath $osRoot -Recurse -File) {
    $osBytes = [IO.File]::ReadAllBytes($osFile.FullName)
    if ($osBytes.Length -ge 3 -and $osBytes[0] -eq 239 -and $osBytes[1] -eq 187 -and $osBytes[2] -eq 191) { throw "UTF-8 BOM: $($osFile.FullName)" }
    $osText = $osUtf8.GetString($osBytes)
    if ($osText -match '\\u(?:[0-9a-fA-F]{4}|\{[0-9a-fA-F]+\})') { throw "Unicode escape: $($osFile.FullName)" }
    if ($osFile.Extension -eq '.php') { & $Php -l $osFile.FullName; if ($LASTEXITCODE -ne 0) { throw "PHP syntax: $($osFile.Name)" } }
    if ($osFile.Extension -in @('.js', '.mjs', '.cjs') -and $Node) { & $Node --check $osFile.FullName; if ($LASTEXITCODE -ne 0) { throw "JS syntax: $($osFile.Name)" } }
}
if (-not $Node) { throw 'Node is required to verify the browser engine.' }
$osTests = @(Get-ChildItem -LiteralPath (Join-Path $osRoot 'tests') -Filter '*.test.mjs' -File | ForEach-Object { $_.FullName })
& $Node --test @osTests
if ($LASTEXITCODE -ne 0) { throw 'OS engine checks failed.' }
$osSqlite = @(& $Php -m) -contains 'pdo_sqlite'
if ($osSqlite) { & $Php (Join-Path $osRoot 'tests/backend.php') }
else { & $Php -d extension=pdo_sqlite (Join-Path $osRoot 'tests/backend.php') }
if ($LASTEXITCODE -ne 0) { throw 'OS storage and permission checks failed.' }
Write-Output 'OS Lab verification passed.'
