$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot '../lib/Common.ps1')
. (Join-Path $PSScriptRoot '../lib/Content.ps1')
. (Join-Path $PSScriptRoot '../lib/Latest.ps1')
$actualRoot = $script:PluginsRoot
$fixture = Join-Path $actualRoot ("_notes/tmp/latest-test-" + [guid]::NewGuid().ToString('N'))
Assert-ContentDirectory $fixture (Join-Path $actualRoot '_notes/tmp')
$script:PluginsRoot = $fixture
$registry = [pscustomobject]@{ releasesRoot = (Join-Path $fixture '_releases'); latestRoot = (Join-Path $fixture '_releases/latest') }
$plugin = [pscustomobject]@{ contentCatalog = 'catalog.json' }
$info = [pscustomobject]@{ Id='test'; Name='Test'; Version='1.0.0'; Plugin=$plugin; OutDir=(Join-Path $fixture '_releases/test/1.0.0'); Packages=@('test-1.0.0.zip'); RequiresWp='6.0'; RequiresPhp='8.1'; PlatformRequires='2.0' }
$allInfos = @($info)
$catalog = [pscustomobject]@{ schemaVersion=1; collections=@([pscustomobject]@{ id='sample'; title='Sample'; status='ready'; note='Test'; sourceRoot='source'; editingRoot='source'; files=@('one.txt') }) }
$script:checks=0
function Check([bool]$Condition,[string]$Message){if(-not $Condition){throw "FAIL: $Message"};$script:checks++}
function Reject([scriptblock]$Action){$failed=$false;try{& $Action | Out-Null}catch{$failed=$true};Check $failed 'content failure remains a nonzero failure'}
function Package([string]$Version){$info.Version=$Version;$info.OutDir=Join-Path $fixture "_releases/test/$Version";$info.Packages=@("test-$Version.zip");Write-Utf8 (Join-Path $info.OutDir $info.Packages[0]) "test fixture package $Version"}
try {
    Write-Utf8 (Join-Path $fixture 'source/one.txt') 'original content'
    Write-Utf8 (Join-Path $fixture 'catalog.json') ($catalog | ConvertTo-Json -Depth 8)
    Package '1.0.0';Sync-Latest
    $content=Join-Path $registry.latestRoot 'content/sample/one.txt'
    $original=Get-Sha256 $content
    Check ((Read-Utf8 (Join-Path $registry.latestRoot 'release-set.json') | ConvertFrom-Json).contentStatus -eq 'ready') 'normal content ready'
    Package '1.0.1'
    Remove-Item -LiteralPath (Join-Path $fixture 'source/one.txt') -Force
    Reject { Sync-Latest }
    $set=Read-Utf8 (Join-Path $registry.latestRoot 'release-set.json') | ConvertFrom-Json
    $latest=Join-Path $registry.latestRoot 'packages/test-1.0.1.zip'
    Check (Test-Path -LiteralPath $latest) 'new plugin stays in canonical latest/packages'
    Check ((Get-Sha256 $latest) -eq (Get-Sha256 (Join-Path $info.OutDir $info.Packages[0]))) 'latest package equals immutable archive'
    Check ($set.plugins[0].version -eq '1.0.1') 'latest manifest advances package version'
    Check ($set.contentStatus -eq 'preserved-after-error') 'content preservation is not mislabeled ready'
    Check ((Get-Sha256 $content) -eq $original -and $set.plugins[0].contentSha256[0] -eq $original) 'previous content and inventory unchanged'
    Check ((Read-Utf8 (Join-Path $registry.latestRoot 'SHA256SUMS.txt')).Contains("$original  content/sample/one.txt")) 'checksum inventory retains previous content'
    Package '1.0.2';Write-Utf8 $content 'corrupted'
    Reject { Sync-Latest }
    Check (Test-Path -LiteralPath $latest) 'corrupted fallback cannot replace existing package set'
    Check (-not (Test-Path -LiteralPath (Join-Path $registry.latestRoot 'packages/test-1.0.2.zip'))) 'unverified fallback is not published'
    Write-Utf8 (Join-Path $fixture 'source/one.txt') 'new content'
    Sync-Latest
    $set=Read-Utf8 (Join-Path $registry.latestRoot 'release-set.json') | ConvertFrom-Json
    Check ($set.contentStatus -eq 'ready' -and $set.plugins[0].version -eq '1.0.2') 'restored source completes refresh'
    Check ((Read-Utf8 $content) -eq 'new content') 'restored source replaces preserved snapshot'
    $set.contentStatus='preserved-after-error';Set-ContentEntries $set (Get-ContentPlan $registry $allInfos)
    Check ($set.contentStatus -eq 'ready') 'content-only refresh clears preservation marker'
    Write-Host "[latest-test] $script:checks checks passed"
} finally {
    $script:PluginsRoot=$actualRoot
    Assert-ContentDirectory $fixture (Join-Path $actualRoot '_notes/tmp')
    if(Test-Path -LiteralPath $fixture){Remove-Item -LiteralPath $fixture -Recurse -Force}
}
