[CmdletBinding()]
param([string]$OutputDirectory = '', [string]$PhpBinary = '')

$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest
Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem
$root = [IO.Path]::GetFullPath((Split-Path -Parent $PSScriptRoot))
$utf8 = [Text.UTF8Encoding]::new($false, $true)
function Get-ReleaseFileHash([string]$Path) {
    # Avoid depending on hash-function module autoloading in Windows PowerShell.
    $reader = [IO.File]::OpenRead($Path)
    $sha = [Security.Cryptography.SHA256]::Create()
    try { return ([BitConverter]::ToString($sha.ComputeHash($reader))).Replace('-', '').ToLowerInvariant() }
    finally { $sha.Dispose(); $reader.Dispose() }
}
$header = [IO.File]::ReadAllText((Join-Path $root 'edu-games.php'), $utf8)
$version = [regex]::Match($header, '(?m)^ \* Version: ([0-9.]+)').Groups[1].Value
if (!$version -or !$header.Contains("define('EDU_GAMES_VERSION', '$version');")) { throw 'Plugin header/runtime versions differ.' }
$package = [IO.File]::ReadAllText((Join-Path $root 'plugin-package.php'), $utf8)
if (!$package.Contains("'version' => '$version'")) { throw 'Plugin package version differs.' }
$npm = [IO.File]::ReadAllText((Join-Path $root 'package.json'), $utf8) | ConvertFrom-Json
if ($npm.version -ne $version) { throw 'Build package version differs.' }
if (!$OutputDirectory) { $OutputDirectory = Join-Path (Split-Path -Parent $root) '_releases' }
$output = [IO.Path]::GetFullPath($OutputDirectory)
[IO.Directory]::CreateDirectory($output) | Out-Null
$archive = Join-Path $output "edu-games-$version.zip"
$manifestPath = Join-Path $output "edu-games-$version.manifest.json"
$hashPath = Join-Path $output "edu-games-$version.zip.sha256"
foreach ($target in @($archive, $manifestPath, $hashPath)) {
    if (Test-Path -LiteralPath $target) { throw "Existing release will not be overwritten: $target" }
}

# Fail before creating a ZIP when the platform refuses the manifest.
if (!$PhpBinary) { $PhpBinary = $env:PHP_BINARY }
if (!$PhpBinary) {
    $phpCommand = Get-Command php -ErrorAction SilentlyContinue
    if ($phpCommand) { $PhpBinary = $phpCommand.Source }
    elseif (Test-Path -LiteralPath 'D:\php\php.exe') { $PhpBinary = 'D:\php\php.exe' }
    else { throw 'Provide -PhpBinary or PHP_BINARY to run the addon registration check.' }
}
& $PhpBinary (Join-Path $root 'tests/addon-assets.php')
if ($LASTEXITCODE -ne 0) { throw 'Addon registration check failed; no ZIP was created. Check OJ_PLATFORM_SOURCE and the reported error.' }
& $PhpBinary (Join-Path $root 'tests/vault-shortinit.php')
if ($LASTEXITCODE -ne 0) { throw 'Vault SHORTINIT relay check failed; no ZIP was created.' }
& $PhpBinary (Join-Path $root 'tests/vault-race.php')
if ($LASTEXITCODE -ne 0) { throw 'Vault race check failed; no ZIP was created.' }
& $PhpBinary (Join-Path $root 'tests/device-shortinit.php')
if ($LASTEXITCODE -ne 0) { throw 'Device SHORTINIT relay check failed; no ZIP was created.' }
& $PhpBinary '-d' 'extension=pdo_sqlite' (Join-Path $root 'tests/typing-levels.php')
if ($LASTEXITCODE -ne 0) { throw 'Typing difficulty check failed; no ZIP was created.' }
& $PhpBinary '-d' 'extension=pdo_sqlite' (Join-Path $root 'tests/typing-edit.php')
if ($LASTEXITCODE -ne 0) { throw 'Evaluation editing check failed; no ZIP was created.' }
& $PhpBinary '-d' 'extension=pdo_sqlite' (Join-Path $root 'tests/typing-incremental.php')
if ($LASTEXITCODE -ne 0) { throw 'Incremental typing storage check failed; no ZIP was created.' }
& $PhpBinary '-d' 'extension=pdo_sqlite' (Join-Path $root 'tests/typing-v4.php')
if ($LASTEXITCODE -ne 0) { throw 'Typing v4 historical comparison check failed; no ZIP was created.' }
& $PhpBinary (Join-Path $root 'tests/typing-schema.php')
if ($LASTEXITCODE -ne 0) { throw 'Typing schema check failed; no ZIP was created.' }
& $PhpBinary '-d' 'extension=pdo_sqlite' (Join-Path $root 'tests/typing-review.php')
if ($LASTEXITCODE -ne 0) { throw 'Typing approval and publication check failed; no ZIP was created.' }
& $PhpBinary '-d' 'extension=pdo_sqlite' (Join-Path $root 'tests/typing-receipts.php')
if ($LASTEXITCODE -ne 0) { throw 'Typing original and permission check failed; no ZIP was created.' }
& $PhpBinary '-d' 'extension=pdo_sqlite' (Join-Path $root 'tests/group-members-rankings.php')
if ($LASTEXITCODE -ne 0) { throw 'Group member ranking permissions and scoring check failed; no ZIP was created.' }

# Package the working tree, including uncommitted runtime assets, never Git history or test data.
$files = [Collections.Generic.List[IO.FileInfo]]::new()
foreach ($name in @('edu-games.php', 'binary-relay.php', 'realtime-addon.json', 'plugin-package.php', 'uninstall.php', 'README.md', 'CHANGELOG.md')) {
    $files.Add((Get-Item -LiteralPath (Join-Path $root $name)))
}
foreach ($name in @('src', 'blocks', 'assets', 'resources', 'languages', 'realtime-server')) {
    foreach ($entry in Get-ChildItem -LiteralPath (Join-Path $root $name) -Recurse -Force) {
        if ($entry.Attributes -band [IO.FileAttributes]::ReparsePoint) { throw "Linked paths are not allowed: $($entry.FullName)" }
        if (!$entry.PSIsContainer) { $files.Add($entry) }
    }
}
$sources = [Collections.Generic.List[object]]::new()
foreach ($file in $files) { $sources.Add(@{File=$file; Relative=$file.FullName.Substring($root.Length + 1).Replace('\', '/')}) }
# Ship the same host as the other addons, without their plugin dependencies.
$shared = [IO.Path]::GetFullPath((Join-Path $root '../_shared/oj-realtime-hub'))
foreach ($name in @('package.json','package-lock.json','install.sh','LICENSE.txt','README.md','src','deploy')) {
    $path = Join-Path $shared $name
    foreach ($file in Get-ChildItem -LiteralPath $path -Recurse -File -Force) {
        if ($file.Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'Linked common runtime file.' }
        $sources.Add(@{File=$file; Relative='common-server/'+$file.FullName.Substring($shared.Length+1).Replace('\','/')})
    }
}
$entries = [Collections.Generic.List[object]]::new()
$stream = [IO.File]::Open($archive, [IO.FileMode]::CreateNew)
$zip = [IO.Compression.ZipArchive]::new($stream, [IO.Compression.ZipArchiveMode]::Create, $false, $utf8)
try {
    foreach ($source in ($sources | Sort-Object Relative)) {
        $file = $source.File
        $relative = $source.Relative
        if ($relative -match '(^|/)(\.git|node_modules|__pycache__)(/|$)' -or $relative -match '\.(zip|log|pyc)$') { throw "Unexpected runtime file: $relative" }
        $name = 'edu-games/' + $relative
        [IO.Compression.ZipFileExtensions]::CreateEntryFromFile($zip, $file.FullName, $name, [IO.Compression.CompressionLevel]::Optimal) | Out-Null
        $entries.Add([ordered]@{path=$name; bytes=$file.Length; sha256=(Get-ReleaseFileHash $file.FullName)})
    }
} finally { $zip.Dispose(); $stream.Dispose() }

# Verify every archived byte against the source manifest before publishing the checksum.
$zip = [IO.Compression.ZipFile]::OpenRead($archive)
try {
    if ($zip.Entries.Count -ne $entries.Count) { throw 'Archive entry count differs.' }
    foreach ($item in $entries) {
        $entry = $zip.GetEntry($item.path)
        if (!$entry -or $entry.Length -ne $item.bytes) { throw "Archive entry mismatch: $($item.path)" }
        $reader = $entry.Open(); $sha = [Security.Cryptography.SHA256]::Create()
        try { $actual = ([BitConverter]::ToString($sha.ComputeHash($reader))).Replace('-', '').ToLowerInvariant() }
        finally { $sha.Dispose(); $reader.Dispose() }
        if ($actual -ne $item.sha256) { throw "Archive hash mismatch: $($item.path)" }
    }
} finally { $zip.Dispose() }
$hash = Get-ReleaseFileHash $archive
$manifest = [ordered]@{plugin='edu-games'; version=$version; source='working-tree'; archive=[IO.Path]::GetFileName($archive); sha256=$hash; fileCount=$entries.Count; bytes=(Get-Item -LiteralPath $archive).Length; excluded=@('.git','tests','scripts','docs','node_modules'); files=@($entries.ToArray())}
[IO.File]::WriteAllText($manifestPath, ($manifest | ConvertTo-Json -Depth 5), $utf8)
[IO.File]::WriteAllText($hashPath, "$hash  $([IO.Path]::GetFileName($archive))`n", $utf8)
Write-Output "Verified $($entries.Count) runtime files: $archive"
Write-Output "SHA256 $hash"
