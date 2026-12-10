param([string]$Php='D:\php\php.exe')
$ErrorActionPreference='Stop'
$entry=Join-Path $PSScriptRoot '..\..\_release-kit\release.cmd'
if(-not (Test-Path -LiteralPath $entry)){throw 'The shared release kit is required.'}
& $entry package -Plugin oj-science-webzine -Php $Php
if($LASTEXITCODE -ne 0){throw 'The shared release kit did not complete.'}
