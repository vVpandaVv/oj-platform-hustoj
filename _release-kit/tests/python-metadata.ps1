$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot '../builders/oj-ai-manager.ps1')
. (Join-Path $PSScriptRoot '../lib/Content.ps1')
. (Join-Path $PSScriptRoot '../lib/Latest.ps1')

$actualRoot = $script:PluginsRoot
$python = Find-Tool 'python' '' 'PYTHON_BINARY' @()
$fixture = Join-Path $actualRoot ('_notes/tmp/python-metadata-' + [guid]::NewGuid().ToString('N'))
Assert-UnderRoot $fixture (Join-Path $actualRoot '_notes/tmp')
$oldPython = $env:PYTHON_BINARY
$script:checks = 0
function Check([bool]$Condition, [string]$Message) {
    if (-not $Condition) { throw "FAIL: $Message" }
    $script:checks++
}
function Reject([scriptblock]$Action, [string]$Message) {
    $failed = $false
    try { & $Action 2>$null | Out-Null } catch { $failed = $true }
    Check $failed $Message
}
function Write-Project([string]$VersionLine = 'version = "0.4.0rc3"') {
    Write-Utf8 (Join-Path $fixture 'manager/pyproject.toml') (@'
# Version: 99.99.99
[tool.example]
version = '88.88.88'
[project]
name = 'oj-ai-manager'
requires-python = '>=3.12'
dependencies = [
  'example>=1',
]
'@ + "`n" + $VersionLine + "`n")
}
function New-SourceZip([string]$Extra = '', [switch]$Corrupt) {
    $path = Join-Path $fixture ('archive-' + [guid]::NewGuid().ToString('N') + '.zip')
    $zip = [IO.Compression.ZipFile]::Open($path, [IO.Compression.ZipArchiveMode]::Create)
    try {
        foreach ($relative in @('pyproject.toml', 'oj_ai_manager/__init__.py', 'Start.command', 'installer/install.py')) {
            $entry = $zip.CreateEntry("oj-ai-manager-0.4.0rc3/$relative")
            $stream = $entry.Open()
            try {
                $bytes = [IO.File]::ReadAllBytes((Join-Path $fixture "manager/$relative"))
                if ($Corrupt -and $relative -eq 'Start.command') { $bytes = [Text.Encoding]::ASCII.GetBytes('modified') }
                $stream.Write($bytes, 0, $bytes.Length)
            } finally { $stream.Dispose() }
        }
        if ($Extra) { [void]$zip.CreateEntry("oj-ai-manager-0.4.0rc3/$Extra") }
    } finally { $zip.Dispose() }
    return $path
}

try {
    $env:PYTHON_BINARY = $python
    $script:PluginsRoot = $fixture
    $product = [pscustomobject]@{
        id = 'oj-ai-manager'; source = 'manager'; mainFile = 'pyproject.toml'
        kind = 'server'; server = $true; metadataFormat = 'python-project'
        extraPackages = @('Install_OJ_AI_Manager.command')
        platformRequires = '>=2.23.0 <3.0.0'
        builder = [pscustomobject]@{ type = 'python-project' }
    }
    Write-Project
    $info = Get-PluginInfo $product
    Check ($info.Version -ceq '0.4.0rc3') 'structured project version, not comments or tool tables'
    Check ($info.ProjectName -ceq 'oj-ai-manager' -and $info.RequiresPython -ceq '>=3.12') 'native Python name and requirement'
    Check (-not $info.RequiresWp -and -not $info.RequiresPhp -and -not $info.PackageVersion -and -not $info.TextDomain) 'no fabricated WordPress metadata'
    Check ($info.IsServer -and $info.Kind -ceq 'server') 'independent server classification'
    Check ($info.Packages.Count -eq 2 -and $info.Packages[1] -ceq 'Install_OJ_AI_Manager.command') 'non-ZIP extra deliverable retained'
    $expected = Join-Path $fixture '_releases/oj-ai-manager/0.4.0rc3'
    Check ($info.OutDir -ieq $expected) 'canonical version output'
    Check ((Assert-ManagerOutput $expected $info.Version) -ieq $expected) 'builder accepts canonical output'
    foreach ($badOutput in @((Join-Path $fixture 'elsewhere'), (Join-Path $fixture '_releases/other/0.4.0rc3'), (Join-Path $fixture '_releases/oj-ai-manager/0.4.0rc2'))) {
        Reject { Assert-ManagerOutput $badOutput $info.Version } 'builder refuses noncanonical output'
        $info.OutDir = $badOutput
        Reject { Invoke-PluginBuild $info ([pscustomobject]@{}) } 'dispatcher refuses noncanonical output before building'
    }
    $info.OutDir = $expected
    Write-Utf8 (Join-Path $expected 'existing.txt') 'immutable'
    Reject { Assert-ManagerOutput $expected $info.Version } 'builder refuses existing output'
    Check ((Read-Utf8 (Join-Path $expected 'existing.txt')) -ceq 'immutable') 'existing output untouched'

    foreach ($line in @('version = "../escape"', 'version = "0.4.0rc3/escape"', 'version = "0.4.0rc"', 'version = "0.4"', 'version = 4', 'version = ""', '# no version')) {
        Write-Project $line
        Reject { Get-PluginInfo $product } 'malformed/missing project version fails closed'
    }
    Write-Utf8 (Join-Path $fixture 'manager/pyproject.toml') "[project`n"
    Reject { Get-PluginInfo $product } 'malformed TOML fails closed'
    Write-Project
    $product.server = $false
    Reject { Get-PluginInfo $product } 'Python metadata requires an explicit server product'
    $product.server = $true

    Write-Utf8 (Join-Path $fixture 'wordpress/main.php') @'
<?php
/*
Plugin Name: WordPress Fixture
Version: 1.2.3-rc.4
Requires at least: 6.6
Requires PHP: 8.3
Text Domain: wp-fixture
*/
'@
    Write-Utf8 (Join-Path $fixture 'wordpress/plugin-package.php') "<?php return ['version' => '1.2.3-rc.4', 'requires' => ['oj-platform:>=2.18.0 <3.0.0']];"
    $wp = Get-PluginInfo ([pscustomobject]@{ id = 'wp-fixture'; source = 'wordpress'; mainFile = 'main.php'; extraPackages = @('server-{version}.zip') })
    Check ($wp.Name -ceq 'WordPress Fixture' -and $wp.Version -ceq '1.2.3-rc.4') 'existing nonserver header parsing unchanged'
    Check ($wp.RequiresWp -ceq '6.6' -and $wp.RequiresPhp -ceq '8.3' -and $wp.PackageVersion -ceq $wp.Version) 'existing WordPress requirements unchanged'
    Check ($wp.PlatformRequires -ceq '>=2.18.0 <3.0.0' -and $wp.Packages[1] -ceq 'server-1.2.3-rc.4.zip') 'existing dependencies and extras unchanged'

    Write-Utf8 (Join-Path $fixture 'manager/oj_ai_manager/__init__.py') '__version__ = "0.4.0rc3"'
    Write-Utf8 (Join-Path $fixture 'manager/Start.command') '#!/bin/bash'
    Write-Utf8 (Join-Path $fixture 'manager/installer/install.py') '# fixture'
    $archive = New-SourceZip
    $files = @(Test-ManagerSourceArchive $archive (Join-Path $fixture 'manager') '0.4.0rc3')
    Check ($files.Count -eq 4 -and $files[0].sha256 -ceq (Get-Sha256 (Join-Path $fixture 'manager/pyproject.toml'))) 'source archive inventory has actual file count and hashes'
    Reject { Test-ManagerSourceArchive (New-SourceZip -Corrupt) (Join-Path $fixture 'manager') '0.4.0rc3' } 'source archive byte mismatch rejected'
    foreach ($privatePath in @('keys/signing.key', 'secrets/token.txt', 'metadata.db', 'db.sqlite3-wal', '.venv/pyvenv.cfg', 'venv/bin/python', '.env', 'setup-key.txt', '../escape.txt')) {
        Reject { Test-ManagerSourceArchive (New-SourceZip $privatePath) (Join-Path $fixture 'manager') '0.4.0rc3' } 'keys, DB, venv and unsafe paths excluded'
    }

    $registry = Get-Registry
    $allInfos = @($info)
    [IO.File]::Copy($archive, (Join-Path $info.OutDir $info.Packages[0]), $false)
    Write-Utf8 (Join-Path $info.OutDir $info.Packages[1]) '# fixture installer'
    Sync-Latest
    $set = Read-Utf8 (Join-Path $registry.latestRoot 'release-set.json') | ConvertFrom-Json
    $latestCommand = Join-Path $registry.latestRoot 'packages/Install_OJ_AI_Manager.command'
    Check ((Test-Path -LiteralPath $latestCommand) -and (Test-Path -LiteralPath "$latestCommand.sha256")) 'latest supports command deliverable and checksum'
    Check ($set.plugins[0].status -ceq 'ready' -and $set.plugins[0].files[1] -ceq 'Install_OJ_AI_Manager.command') 'latest inventories non-ZIP extra package'
    Check ($set.plugins[0].sha256[1] -ceq (Get-Sha256 $latestCommand)) 'latest command hash matches delivered bytes'
    Write-Host "[python-metadata-test] $script:checks checks passed"
} finally {
    $script:PluginsRoot = $actualRoot
    $env:PYTHON_BINARY = $oldPython
    Assert-UnderRoot $fixture (Join-Path $actualRoot '_notes/tmp')
    if (Test-Path -LiteralPath $fixture) { Remove-Item -LiteralPath $fixture -Recurse -Force }
}
