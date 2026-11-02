$ErrorActionPreference = 'Stop'
$projectRoot = Split-Path -Parent $PSScriptRoot
if (-not (Test-Path -LiteralPath (Join-Path $projectRoot 'examples/react-console/dist/index.html'))) {
    throw '請先在專案根目錄執行 npm.cmd run build。'
}
$previousOwnerKey = [Environment]::GetEnvironmentVariable('MOEVIBE_OWNER_KEY', 'Process')
$secretInput = Read-Host '請設定本次本機核准管理使用的金鑰（至少 32 個字元；不會顯示或存檔）' -AsSecureString
$secretPointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secretInput)
try {
    $ownerKeyValue = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($secretPointer)
    if ($ownerKeyValue.Length -lt 32) { throw '金鑰至少需要 32 個字元。' }
    [Environment]::SetEnvironmentVariable('MOEVIBE_OWNER_KEY', $ownerKeyValue, 'Process')
    $ownerKeyValue = $null
    Write-Host '本機介面：http://127.0.0.1:3333。以剛才的金鑰登入核准管理；不要將金鑰交給 AI。'
    Push-Location $projectRoot
    try { & npm.cmd run dev:server } finally { Pop-Location }
} finally {
    [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($secretPointer)
    $secretInput.Dispose()
    [Environment]::SetEnvironmentVariable('MOEVIBE_OWNER_KEY', $previousOwnerKey, 'Process')
    $previousOwnerKey = $null
    $ownerKeyValue = $null
}
