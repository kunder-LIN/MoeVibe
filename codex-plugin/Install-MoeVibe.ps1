param([string]$CodexPath)
$ErrorActionPreference = 'Stop'
try {
    $nodeCommand = Get-Command node -CommandType Application -ErrorAction Stop | Select-Object -First 1
    $nodeVersion = & $nodeCommand.Source --version
    if ($LASTEXITCODE -ne 0 -or $nodeVersion -notmatch '^v(\d+)\.' -or [int]$Matches[1] -lt 24) {
        throw 'Node.js 24 or later is required. Install it, then run this installer again.'
    }
    if ($CodexPath) { $codexCommand = (Get-Item -LiteralPath $CodexPath -ErrorAction Stop).FullName }
    else {
        $candidate = Get-Command codex.exe -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1
        if (-not $candidate) { $candidate = Get-Command codex.cmd -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1 }
        if (-not $candidate) { throw 'Codex CLI was not found. Install/update Codex, then run this installer again.' }
        $codexCommand = $candidate.Source
    }
    $catalog = Join-Path $PSScriptRoot '.agents/plugins/marketplace.json'
    if (-not (Test-Path -LiteralPath $catalog -PathType Leaf)) { throw 'Extract the entire MoeVibe Codex ZIP before running this installer.' }
    $verifier = Join-Path $PSScriptRoot 'Verify-MoeVibe.mjs'
    & $nodeCommand.Source $verifier --source-only
    if ($LASTEXITCODE -ne 0) { throw 'The download is incomplete or damaged. Extract the complete MoeVibe Codex ZIP and double-click Install-MoeVibe.cmd again.' }
    $packageManifest = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'install-manifest.json') -Raw | ConvertFrom-Json
    $codexProfile = if ($env:CODEX_HOME) { $env:CODEX_HOME } else { Join-Path $env:USERPROFILE '.codex' }
    $installedRoot = Join-Path $codexProfile ('plugins/cache/moevibe-local/moevibe/' + $packageManifest.version)
    Write-Host 'Adding the local MoeVibe marketplace...'
    & $codexCommand plugin marketplace add $PSScriptRoot
    if ($LASTEXITCODE -ne 0) { throw 'Codex could not register this marketplace. Update Codex and retry.' }
    Write-Host 'Installing MoeVibe WordPress...'
    & $codexCommand plugin add 'moevibe@moevibe-local'
    if ($LASTEXITCODE -ne 0) { throw 'Installation did not finish. Close Codex, double-click Install-MoeVibe.cmd again, then reopen Codex. Your website authorization is preserved; no terminal commands are needed.' }
    & $nodeCommand.Source $verifier --target $installedRoot
    if ($LASTEXITCODE -ne 0) { throw 'Installation could not be verified. Close Codex and run Install-MoeVibe.cmd again. Do not start a new website authorization to repair installation files.' }
    Write-Host 'Installed and verified. Restart Codex and start a new chat; no project folder is required. Ask MoeVibe to connect your WordPress URL.'
    Write-Host 'Keep this extracted folder in its current location for future updates. Website access requires your browser consent.'
} catch {
    Write-Error $_ -ErrorAction Continue
    exit 1
}
