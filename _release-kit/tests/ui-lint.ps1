$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot '../lib/UiLint.ps1')
$cases = @{
    'addon/playground-src/backend/.venv/Lib/site-packages/sklearn/estimator.css' = $true
    'addon/playground-src/backend/.venv/Lib/site-packages/mypy/report.js' = $true
    'addon/resources/workspace.css' = $false
    'addon/src/Handler.php' = $false
    'addon/assets/settings.js' = $false
}
foreach ($path in $cases.Keys) {
    if (($path -match $script:UiLintSkip) -ne $cases[$path]) { throw "Unexpected UI lint exclusion: $path" }
    if (($path.Replace('/', '\') -match $script:UiLintSkip) -ne $cases[$path]) { throw "Unexpected Windows exclusion: $path" }
}
if ('body' -notmatch $script:UiLintGlobal) { throw 'Global CSS still needs validation.' }
if ('.addon-root button' -match $script:UiLintGlobal) { throw 'Scoped controls must stay valid.' }
Write-Output 'PASS: development virtual environments excluded; addon source validation retained.'
