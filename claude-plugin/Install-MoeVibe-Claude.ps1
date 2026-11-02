param([string]$ClaudePath)
$ErrorActionPreference = 'Stop'
try {
    $nodeCommand = Get-Command node -CommandType Application -ErrorAction Stop | Select-Object -First 1
    $nodeVersion = & $nodeCommand.Source --version
    if ($LASTEXITCODE -ne 0 -or $nodeVersion -notmatch '^v(\d+)\.' -or [int]$Matches[1] -lt 24) {
        throw 'Node.js 24 or later is required. Install it, then run this installer again.'
    }
    if ($ClaudePath) { $claudeCommand = (Get-Item -LiteralPath $ClaudePath -ErrorAction Stop).FullName }
    else {
        $candidate = Get-Command claude.exe -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1
        if (-not $candidate) { $candidate = Get-Command claude.cmd -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1 }
        if (-not $candidate) { throw 'Claude Code CLI was not found. Install/update Claude Code, then run this installer again.' }
        $claudeCommand = $candidate.Source
    }
    $catalog = Join-Path $PSScriptRoot '.claude-plugin/marketplace.json'
    $manifestPath = Join-Path $PSScriptRoot 'install-manifest.json'
    if (-not (Test-Path -LiteralPath $catalog -PathType Leaf) -or -not (Test-Path -LiteralPath $manifestPath -PathType Leaf)) { throw 'Extract the entire MoeVibe Claude ZIP before running this installer.' }
    # Check every packaged file before handing the folder to Claude Code.
    $packageManifest = Get-Content -LiteralPath $manifestPath -Raw | ConvertFrom-Json
    $pluginRoot = Join-Path $PSScriptRoot 'plugins/moevibe'
    foreach ($entry in $packageManifest.files.PSObject.Properties) {
        $path = Join-Path $pluginRoot $entry.Name
        if (-not (Test-Path -LiteralPath $path -PathType Leaf) -or (Get-FileHash -LiteralPath $path -Algorithm SHA256).Hash.ToLowerInvariant() -ne $entry.Value) {
            throw 'The download is incomplete or damaged. Extract the complete MoeVibe Claude ZIP and run Install-MoeVibe-Claude.cmd again.'
        }
    }
    $known = (& $claudeCommand plugin marketplace list 2>&1 | Out-String) -match 'moevibe-local'
    if ($known) {
        Write-Host 'Refreshing the local MoeVibe marketplace...'
        & $claudeCommand plugin marketplace update moevibe-local
    } else {
        Write-Host 'Adding the local MoeVibe marketplace...'
        & $claudeCommand plugin marketplace add $PSScriptRoot
    }
    if ($LASTEXITCODE -ne 0) { throw 'Claude Code could not register this marketplace. Update Claude Code and retry.' }
    $installed = (& $claudeCommand plugin list 2>&1 | Out-String) -match 'moevibe@moevibe-local'
    Write-Host 'Installing MoeVibe WordPress for Claude Code...'
    if ($installed) { & $claudeCommand plugin update 'moevibe@moevibe-local' }
    else { & $claudeCommand plugin install 'moevibe@moevibe-local' }
    if ($LASTEXITCODE -ne 0) { throw 'Installation did not finish. Run Install-MoeVibe-Claude.cmd again. Your website authorization is preserved.' }
    Write-Host 'Installed. Restart Claude Code and start a new conversation, then ask MoeVibe to connect your WordPress URL.'
    Write-Host 'Keep this extracted folder in its current location for future updates. Website access requires your browser consent.'
} catch {
    Write-Error $_ -ErrorAction Continue
    exit 1
}
