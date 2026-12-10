param([string]$Php='D:\php\php.exe',[string]$Node='',[string]$PreviewOutput='',[string]$Python='')
$ErrorActionPreference='Stop'
$addon=(Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$core=(Resolve-Path -LiteralPath (Join-Path $addon '..\oj-integration-rebuild\oj-platform')).Path
if($Node){
    & $Node --check (Join-Path $addon 'assets\webzine.js')
    if($LASTEXITCODE -ne 0){throw 'Webzine JavaScript syntax check failed.'}
}
foreach($file in (Get-ChildItem -LiteralPath $addon -Filter '*.php' -Recurse -File)){
    & $Php -l $file.FullName | Out-Null
    if($LASTEXITCODE -ne 0){throw ('PHP lint failed: '+$file.FullName)}
}
foreach($test in @('smoke.php','rss-catalog.php','ui.php','server-preparation.php','access.php')){
    & $Php -d extension=pdo_sqlite (Join-Path $PSScriptRoot $test)
    if($LASTEXITCODE -ne 0){throw ('Webzine test failed: '+$test)}
}
& $Php -d extension=pdo_sqlite (Join-Path $PSScriptRoot 'contract.php') $core
if($LASTEXITCODE -ne 0){throw 'Webzine addon contract test failed.'}
& (Join-Path $PSScriptRoot 'test-core-integration.ps1') -Php $Php
if($LASTEXITCODE -ne 0){throw 'Webzine core integration test failed.'}
if(-not $Python){$Python=$env:PYTHON_BINARY}
if(-not $Python){$command=Get-Command python,python3 -ErrorAction SilentlyContinue|Select-Object -First 1;if($command){$Python=$command.Source}}
if(-not $Python){throw 'Python is required for the real WordPress/MariaDB test. Set PYTHON_BINARY or pass -Python.'}
& $Python (Join-Path $PSScriptRoot 'server-setup-test.py')
if($LASTEXITCODE -ne 0){throw 'Webzine PHP extension preparation script regression test failed.'}
$nativeArgs=@((Join-Path $PSScriptRoot 'test-wordpress-db.py'),'--php',$Php,'--core',$core)
if($PreviewOutput){$nativeArgs+=@('--preview-output',$PreviewOutput)}
& $Python @nativeArgs
if($LASTEXITCODE -ne 0){throw 'Native WordPress/MariaDB integration test failed.'}
Write-Output 'PASS: webzine release pre-checks.'
