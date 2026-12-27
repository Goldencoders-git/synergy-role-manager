$ErrorActionPreference = 'Stop'
$root = 'D:\wamp64\www\wordpressProjects\wp-content\plugins\synergy-role-manager'
Set-Location $root

'=== package manifest + zip hashes ==='
Get-FileHash -Algorithm SHA256 'publishPackages\v1.1.15\manifest.json','publishPackages\v1.1.15\synergy-role-manager-1.1.15.zip' | ForEach-Object { $_.Hash + '  ' + $_.Path.Substring($_.Path.IndexOf('synergy-role-manager') + 22) }

'=== package manifest content ==='
Get-Content -Encoding UTF8 'publishPackages\v1.1.15\manifest.json'

'=== zip entry checks ==='
Add-Type -AssemblyName System.IO.Compression.FileSystem
$zipPath = Join-Path $root 'publishPackages\v1.1.15\synergy-role-manager-1.1.15.zip'
$zip = [System.IO.Compression.ZipFile]::OpenRead($zipPath)
$entries = $zip.Entries
'entries=' + $entries.Count
'has_RTL_License=' + [bool]($entries | Where-Object { $_.FullName -match 'RTL_License' })
'has_assets_src=' + [bool]($entries | Where-Object { $_.FullName -match 'assets/src/' })
'has_tests=' + [bool]($entries | Where-Object { $_.FullName -match '(^|/)tests/' })
'has_phpunit=' + [bool]($entries | Where-Object { $_.FullName -match 'phpunit' })
'has_license_artifact=' + [bool]($entries | Where-Object { $_.FullName -match '255c7cbb4a805598' })
$entry = $entries | Where-Object { $_.FullName -match 'synergy-role-manager\.php$' } | Select-Object -First 1
if ($entry) {
    $sr = New-Object System.IO.StreamReader($entry.Open())
    $txt = $sr.ReadToEnd()
    $sr.Close()
    $lines = $txt -split "`n"
    'entry_path=' + $entry.FullName
    'entry_bytes=' + $entry.Length
    'entry_lines=' + $lines.Count
    'entry_sha256=' + [System.BitConverter]::ToString((New-Object System.Security.Cryptography.SHA256Managed).ComputeHash([System.Text.Encoding]::UTF8.GetBytes($txt))).Replace('-','')
    'entry_has_commented_require=' + ($txt -match '//require_once \$rtlLicenseFilePath')
    'entry_has_license_class_check=' + ($txt -match 'class_exists\(\$rtlLicenseClassName')
    'entry_has_license_state=' + ($txt -match '\$rtlLicenseState')
    '--- entry lines 84-100 ---'
    $lines[83..99] | ForEach-Object -Begin { $i = 84 } -Process { '{0}: {1}' -f $i++, $_.TrimEnd() }
}
$zip.Dispose()

'=== workspace entry override check ==='
$wpEntry = Get-Content -Encoding UTF8 'synergy-role-manager.php'
$wpEntry[83..99] | ForEach-Object -Begin { $i = 84 } -Process { '{0}: {1}' -f $i++, $_.TrimEnd() }
