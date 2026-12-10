param(
    [Parameter(Mandatory=$true)][string]$StagingCore
)
$ErrorActionPreference='Stop'
$source=(Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$core=(Resolve-Path -LiteralPath $StagingCore).Path
$known=(Resolve-Path -LiteralPath (Join-Path $source '..\oj-integration-rebuild\oj-platform')).Path
if ($core -eq $known) { throw 'Use an isolated OJ staging copy, not the working checkout.' }
if (-not (Test-Path -LiteralPath (Join-Path $core 'src\Kernel\Addon\WebzineHost.php') -PathType Leaf)) { throw 'Webzine-enabled OJ staging core is required.' }
$base=Join-Path $core 'bundled'
if ((Test-Path -LiteralPath $base) -and ((Get-Item -LiteralPath $base).Attributes -band [IO.FileAttributes]::ReparsePoint)) { throw 'A linked bundle directory is not supported.' }
$target=Join-Path $base 'oj-science-webzine'
if (Test-Path -LiteralPath $target) { throw 'Bundle already exists; use a fresh staging copy.' }
New-Item -ItemType Directory -Path $target -Force|Out-Null
foreach($part in @('oj-science-webzine.php','module.php','plugin-package.php','src','assets')) {
    Copy-Item -LiteralPath (Join-Path $source $part) -Destination $target -Recurse
}
Write-Output $target
