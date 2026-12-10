param([string]$Php='D:\php\php.exe')
$ErrorActionPreference='Stop'
$addon=(Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$core=(Resolve-Path -LiteralPath (Join-Path $addon '..\oj-integration-rebuild\oj-platform')).Path
$temp=(Resolve-Path -LiteralPath $env:TEMP).Path
$stage=Join-Path $temp ('oj-webzine-probe-'+[Guid]::NewGuid().ToString('N'))
$fixture=Join-Path $stage 'platform'
$storage=Join-Path $stage 'private'
$marker=Join-Path $fixture 'src\Kernel\Addon'
New-Item -ItemType Directory -Path $storage,$marker -Force|Out-Null
try {
    Copy-Item -LiteralPath (Join-Path $core 'src\Kernel\Addon\WebzineHost.php') -Destination $marker
    & (Join-Path $addon 'tools\stage-bundle.ps1') -StagingCore $fixture |Out-Null
    & $Php -d extension=pdo_sqlite (Join-Path $PSScriptRoot 'core-integration.php') $core $core $fixture $storage
    if($LASTEXITCODE -ne 0){throw 'Webzine core fixture failed.'}
} finally {
    $dir=Get-Item -LiteralPath $stage
    if($dir.Parent.FullName -eq $temp -and $dir.Name -match '^oj-webzine-probe-[0-9a-f]{32}$' -and -not ($dir.Attributes -band [IO.FileAttributes]::ReparsePoint)){
        Remove-Item -LiteralPath $dir.FullName -Recurse -Force
    }
}
