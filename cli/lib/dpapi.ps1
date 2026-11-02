# Current-user DPAPI and a kernel file lock. Input/output secrets travel only through anonymous pipes.
$ErrorActionPreference = 'Stop'
[Console]::InputEncoding = New-Object System.Text.UTF8Encoding($false)
[Console]::OutputEncoding = New-Object System.Text.UTF8Encoding($false)
try {
    $request = [Console]::ReadLine() | ConvertFrom-Json
    if ($request.op -eq 'secure') {
        $identity = [System.Security.Principal.WindowsIdentity]::GetCurrent().User
        $acl = New-Object System.Security.AccessControl.DirectorySecurity
        $acl.SetAccessRuleProtection($true, $false)
        $rule = New-Object System.Security.AccessControl.FileSystemAccessRule($identity, 'FullControl', 'ContainerInherit,ObjectInherit', 'None', 'Allow')
        $acl.AddAccessRule($rule)
        # .NET Framework API avoids module auto-loading differences in Node-launched PowerShell.
        [System.IO.Directory]::SetAccessControl($request.path, $acl)
        [Console]::WriteLine('ok')
    } elseif ($request.op -eq 'lock') {
        $deadline = [DateTime]::UtcNow.AddSeconds(10)
        $handle = $null
        while ($null -eq $handle) {
            try { $handle = [System.IO.File]::Open($request.path, 'OpenOrCreate', 'ReadWrite', 'None') }
            catch [System.IO.IOException] {
                if ([DateTime]::UtcNow -ge $deadline) { throw 'busy' }
                Start-Sleep -Milliseconds 100
            }
        }
        try { [Console]::WriteLine('ready'); [Console]::ReadLine() | Out-Null }
        finally { $handle.Dispose() }
    } else {
        Add-Type -AssemblyName System.Security
        $entropy = [Text.Encoding]::UTF8.GetBytes('MoeVibe shared login v1')
        if ($request.op -eq 'encrypt') {
            $bytes = [Text.Encoding]::UTF8.GetBytes($request.data)
            $protected = [Security.Cryptography.ProtectedData]::Protect($bytes, $entropy, 'CurrentUser')
            [Console]::WriteLine([Convert]::ToBase64String($protected))
        } elseif ($request.op -eq 'decrypt') {
            $bytes = [Convert]::FromBase64String($request.data)
            $plain = [Security.Cryptography.ProtectedData]::Unprotect($bytes, $entropy, 'CurrentUser')
            [Console]::WriteLine([Text.Encoding]::UTF8.GetString($plain))
        } else { throw 'invalid operation' }
    }
} catch { [Console]::Error.WriteLine('MoeVibe credential storage unavailable or busy (' + $request.op + '; ' + $_.Exception.GetType().Name + ').'); exit 1 }
