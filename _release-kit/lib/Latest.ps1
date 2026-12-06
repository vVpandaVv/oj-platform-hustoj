# Publish plugin packages independently of a failed content refresh.
# Missing content remains a hard failure; never manufacture a new content inventory.
function Sync-Latest {
    $latest = $registry.latestRoot
    Assert-UnderRoot $latest $registry.releasesRoot
    $contentPlan = $null; $contentError = $null; $previousContent = @{}
    try {
        $contentPlan = Get-ContentPlan $registry $allInfos
        Write-ContentSnapshot $registry $contentPlan
    } catch {
        $contentError = $_
        $contentPlan = $null
        $priorPath = Join-Path $latest 'release-set.json'
        if (Test-Path -LiteralPath $priorPath) {
            $prior = Read-Utf8 $priorPath | ConvertFrom-Json
            $seen = @{}
            foreach ($entry in $prior.plugins) {
                $paths = @(Get-Prop $entry 'contentFiles' @())
                $hashes = @(Get-Prop $entry 'contentSha256' @())
                if ($paths.Count -ne $hashes.Count) { throw 'Previous content inventory is incomplete.' }
                for ($i = 0; $i -lt $paths.Count; $i++) {
                    Assert-ContentRelative $paths[$i]
                    if ($seen.ContainsKey($paths[$i])) { throw 'Previous content inventory has duplicate paths.' }
                    $seen[$paths[$i]] = $true
                    $file = Join-Path (Join-Path $latest 'content') $paths[$i]
                    Assert-ContentDirectory $file $latest
                    if (-not (Test-Path -LiteralPath $file -PathType Leaf) -or (Get-Sha256 $file) -ne $hashes[$i]) {
                        throw "Previous content is missing or corrupted: $($paths[$i])"
                    }
                }
                $previousContent[$entry.id] = @{ Paths = $paths; Hashes = $hashes }
            }
        }
        Write-Warning 'Content refresh failed. Verified previous content is preserved; plugin packages will still refresh.'
    }
    $packagesDir = Join-Path $latest 'packages'
    Assert-ContentDirectory $packagesDir $latest
    if (Test-Path -LiteralPath $packagesDir) { Remove-Item -LiteralPath $packagesDir -Recurse -Force }
    [IO.Directory]::CreateDirectory($packagesDir) | Out-Null
    $serverDir = Join-Path $latest 'server'
    Assert-ContentDirectory $serverDir $latest
    if (Test-Path -LiteralPath $serverDir) { Remove-Item -LiteralPath $serverDir -Recurse -Force }
    $set = @(); $sums = @()
    foreach ($info in $allInfos) {
        $files = @(); $hashes = @(); $signatureFiles = @(); $signatureHashes = @(); $status = 'ready'
        foreach ($name in $info.Packages) {
            $zip = Join-Path $info.OutDir $name
            if (-not (Test-Path -LiteralPath $zip)) { $status = 'missing'; continue }
            Copy-Item -LiteralPath $zip -Destination $packagesDir
            $hash = Get-Sha256 $zip
            Write-Utf8 (Join-Path $packagesDir "$name.sha256") "$hash  $name`n"
            $files += $name; $hashes += $hash; $sums += "$hash  $name"
            $signature = "$zip.sig.json"
            if (Test-Path -LiteralPath $signature) {
                $signatureName = "$name.sig.json"
                Copy-Item -LiteralPath $signature -Destination $packagesDir
                $signatureHash = Get-Sha256 $signature
                $signatureFiles += $signatureName; $signatureHashes += $signatureHash; $sums += "$signatureHash  $signatureName"
            } elseif (Get-Prop $info.Plugin 'signatureRequired' $false) { throw "Release signature missing: $signature" }
        }
        $contents = @(); $contentHashes = @()
        if ($contentPlan) {
            foreach ($file in @($contentPlan.Files | Where-Object { $_.PluginId -eq $info.Id })) {
                $sums += "$($file.Sha256)  content/$($file.Target)"
                $contents += $file.Target; $contentHashes += $file.Sha256
            }
        } elseif ($previousContent.ContainsKey($info.Id)) {
            $contents = @($previousContent[$info.Id].Paths)
            $contentHashes = @($previousContent[$info.Id].Hashes)
            for ($i = 0; $i -lt $contents.Count; $i++) { $sums += "$($contentHashes[$i])  content/$($contents[$i])" }
        }
        $set += [ordered]@{ id = $info.Id; name = $info.Name; version = $info.Version; status = $status; files = $files; sha256 = $hashes; signatureFiles = $signatureFiles; signatureSha256 = $signatureHashes; contentFiles = $contents; contentSha256 = $contentHashes; requiresWp = $info.RequiresWp; requiresPhp = $info.RequiresPhp; platformRequires = $info.PlatformRequires }
        if ($status -ne 'ready') { Write-Warning "$($info.Id) $($info.Version) is not packaged yet; latest set is incomplete." }
    }
    Write-Utf8 (Join-Path $latest 'SHA256SUMS.txt') (($sums -join "`n") + "`n")
    $contentStatus = if ($contentError) { 'preserved-after-error' } else { 'ready' }
    Write-Utf8 (Join-Path $latest 'release-set.json') ([ordered]@{ generatedAt = (Get-Date).ToString('s'); contentStatus = $contentStatus; plugins = $set } | ConvertTo-Json -Depth 5)
    Copy-Item -LiteralPath (Join-Path $PSScriptRoot '../templates/latest-README.md') -Destination (Join-Path $latest 'README.md') -Force
    Write-Host "[latest] $packagesDir"
    if ($contentError) { throw $contentError }
}
