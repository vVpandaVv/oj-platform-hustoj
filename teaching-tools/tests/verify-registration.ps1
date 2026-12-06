param([Parameter(Mandatory=$true)][string]$Php, [string]$Node)
$ErrorActionPreference = 'Stop'
& $Php (Join-Path $PSScriptRoot 'registration-contract.php')
exit $LASTEXITCODE
