[CmdletBinding()]
param(
    [Parameter()]
    [string]$Version,

    [Parameter()]
    [switch]$DryRun
)

$ErrorActionPreference = 'Stop'
$Root = $PSScriptRoot
$OriginalLocation = Get-Location

try {
    # 1. Validate source and determine version

    $MainFile = Join-Path $Root 'advanced-role-manager.php'

    if (-not (Test-Path -LiteralPath $MainFile -PathType Leaf)) {
        throw "Main plugin file not found: $MainFile"
    }

    if ([string]::IsNullOrWhiteSpace($Version)) {
        $Header = Get-Content -LiteralPath $MainFile -Raw
        $VersionMatch = [regex]::Match(
            $Header,
            '(?im)^[ \t\/*#@]*Version:[ \t]*(\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?)[ \t]*$'
        )

        if (-not $VersionMatch.Success) {
            throw 'Could not detect a valid Version header.'
        }

        $Version = $VersionMatch.Groups[1].Value
    }

    if ($Version -notmatch '^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?$') {
        throw "Invalid version format: $Version"
    }

    # 2. Define paths

    $PublishRoot = Join-Path $Root 'publishPackages'
    $VersionRoot = Join-Path $PublishRoot "v$Version"
    $PluginDir = Join-Path $VersionRoot 'advanced-role-manager'
    $DistDir = Join-Path $PluginDir 'dist'
    $ZipPath = Join-Path $VersionRoot "advanced-role-manager-$Version.zip"
    $ManifestPath = Join-Path $VersionRoot 'manifest.json'

    $RootFiles = @(
        'advanced-role-manager.php',
        'readme.txt',
        'uninstall.php'
    )

    $Directories = @(
        'includes',
        'languages'
    )

    $RequiredSourcePaths = @(
        'advanced-role-manager.php',
        'readme.txt',
        'uninstall.php',
        'includes',
        'languages',
        'assets/src/index.js',
        'webpack.config.js',
        'package.json'
    )

    $ExcludedPaths = @(
        'assets/src',
        'node_modules',
        'vendor',
        'tests',
        'cypress',
        '.git',
        'composer.json',
        'composer.lock',
        'package.json',
        'package-lock.json',
        'webpack.config.js',
        'CHANGELOG.md'
    )

    foreach ($RelativePath in $RequiredSourcePaths) {
        $FullPath = Join-Path $Root $RelativePath

        if (-not (Test-Path -LiteralPath $FullPath)) {
            throw "Required source path not found: $RelativePath"
        }
    }

    if (Test-Path -LiteralPath $VersionRoot) {
        throw "Output version folder already exists; refusing to overwrite: $VersionRoot"
    }

    # 3. Dry run

    Write-Host ''
    Write-Host '=== ARM PUBLISH PLAN ===' -ForegroundColor Cyan
    Write-Host "Version       : $Version"
    Write-Host "Source        : $Root"
    Write-Host "Output folder : $VersionRoot"
    Write-Host "Plugin folder : $PluginDir"
    Write-Host "ZIP target    : $ZipPath"
    Write-Host ''
    Write-Host 'Selected root files:' -ForegroundColor Yellow

    foreach ($File in $RootFiles) {
        $Item = Get-Item -LiteralPath (Join-Path $Root $File)
        Write-Host ("  {0} ({1} bytes)" -f $File, $Item.Length)
    }

    Write-Host ''
    Write-Host 'Selected directories:' -ForegroundColor Yellow

    foreach ($Directory in $Directories) {
        $SourceDir = Join-Path $Root $Directory
        $Files = @(Get-ChildItem -LiteralPath $SourceDir -Recurse -File)
        $TotalBytes = ($Files | Measure-Object -Property Length -Sum).Sum

        if ($null -eq $TotalBytes) {
            $TotalBytes = 0
        }

        Write-Host ("  {0}/ : {1} files, {2:N2} KB" -f $Directory, $Files.Count, ($TotalBytes / 1KB))
    }

    Write-Host ''
    Write-Host 'Excluded development content:' -ForegroundColor Yellow

    foreach ($ExcludedPath in $ExcludedPaths) {
        Write-Host "  $ExcludedPath"
    }

    Write-Host ''
    Write-Host "Production build target: $DistDir"
    Write-Host 'The original source dist directory will not be used as the build output.'
    Write-Host ''

    if ($DryRun) {
        Write-Host 'DRY RUN PASSED - no files were created or modified.' -ForegroundColor Green
        return
    }

    # 4. Create isolated staging package

    New-Item -ItemType Directory -Path $PluginDir -Force | Out-Null
    New-Item -ItemType Directory -Path $DistDir -Force | Out-Null

    foreach ($File in $RootFiles) {
        Copy-Item -LiteralPath (Join-Path $Root $File) -Destination $PluginDir -Force
    }

    foreach ($Directory in $Directories) {
        $SourceDir = Join-Path $Root $Directory
        $TargetDir = Join-Path $PluginDir $Directory

        New-Item -ItemType Directory -Path $TargetDir -Force | Out-Null

        Get-ChildItem -LiteralPath $SourceDir -Force |
            Copy-Item -Destination $TargetDir -Recurse -Force
    }

    # 5. Build into staging only

    if (-not (Get-Command npm -ErrorAction SilentlyContinue)) {
        throw 'npm was not found. Install Node.js/npm before publishing.'
    }

    Push-Location $Root

    try {
        Write-Host 'Running isolated production build...' -ForegroundColor Cyan

        & npm run build -- --output-path "$DistDir"

        if ($LASTEXITCODE -ne 0) {
            throw "Production build failed with exit code $LASTEXITCODE."
        }
    }
    finally {
        Pop-Location
    }

    # 6. Validate build outputs

    $RequiredBuildFiles = @(
        'app.js',
        'app.css',
        'app.asset.php',
        'app.js.LICENSE.txt'
    )

    foreach ($BuildFile in $RequiredBuildFiles) {
        $BuildPath = Join-Path $DistDir $BuildFile

        if (-not (Test-Path -LiteralPath $BuildPath -PathType Leaf)) {
            throw "Required production build file is missing: $BuildFile"
        }

        $BuildItem = Get-Item -LiteralPath $BuildPath

        if ($BuildItem.Length -le 0) {
            throw "Required production build file is empty: $BuildFile"
        }

        Write-Host ("Build output OK: {0} ({1:N0} bytes)" -f $BuildFile, $BuildItem.Length)
    }

    # 7. Reject excluded content in staging

    foreach ($ExcludedPath in $ExcludedPaths) {
        $StagedPath = Join-Path $PluginDir $ExcludedPath

        if (Test-Path -LiteralPath $StagedPath) {
            throw "Excluded development content found in staging: $ExcludedPath"
        }
    }

    # 8. Create ZIP using file entries only.
    # No directory entries are added. All archive paths use forward slashes.

    if (Test-Path -LiteralPath $ZipPath) {
        throw "ZIP already exists; refusing to overwrite: $ZipPath"
    }

    Write-Host ''
    Write-Host 'Creating ZIP archive with file entries only...' -ForegroundColor Cyan

    Add-Type -AssemblyName System.IO.Compression
    Add-Type -AssemblyName System.IO.Compression.FileSystem

    $Archive = $null

    try {
        $Archive = [System.IO.Compression.ZipFile]::Open(
            $ZipPath,
            [System.IO.Compression.ZipArchiveMode]::Create
        )

        $StagedFiles = @(
            Get-ChildItem -LiteralPath $PluginDir -File -Recurse
        )

        if ($StagedFiles.Count -eq 0) {
            throw 'Staging directory contains no files.'
        }

        foreach ($File in $StagedFiles) {
            $RelativePath = $File.FullName.Substring($PluginDir.Length)
            $RelativePath = $RelativePath.TrimStart([char[]]@('\', '/'))
            $EntryPath = 'advanced-role-manager/' + $RelativePath.Replace('\', '/')

            if ($EntryPath.Contains('\')) {
                throw "Invalid ZIP entry path generated: $EntryPath"
            }

            [System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile(
                $Archive,
                $File.FullName,
                $EntryPath,
                [System.IO.Compression.CompressionLevel]::Optimal
            ) | Out-Null
        }
    }
    finally {
        if ($null -ne $Archive) {
            $Archive.Dispose()
        }
    }

    if (-not (Test-Path -LiteralPath $ZipPath -PathType Leaf)) {
        throw 'ZIP archive was not created.'
    }

    if ((Get-Item -LiteralPath $ZipPath).Length -le 0) {
        throw 'ZIP archive is empty.'
    }

    # 9. Validate ZIP paths and contents.
    # Reject backslashes and directory entries rather than normalizing them.

    $Archive = [System.IO.Compression.ZipFile]::OpenRead($ZipPath)

    try {
        $Entries = @(
            foreach ($Entry in $Archive.Entries) {
                [PSCustomObject]@{
                    FullName = $Entry.FullName
                    Name     = $Entry.Name
                    Length   = $Entry.Length
                }
            }
        )

        if ($Entries.Count -eq 0) {
            throw 'ZIP contains no entries.'
        }

        $DirectoryEntries = @(
            $Entries | Where-Object {
                [string]::IsNullOrEmpty($_.Name) -or
                $_.FullName.EndsWith('/')
            }
        )

        if ($DirectoryEntries.Count -gt 0) {
            $DirectoryEntries | ForEach-Object {
                Write-Host "Unexpected directory entry: $($_.FullName)" -ForegroundColor Red
            }

            throw 'ZIP contains directory entries; file entries only are permitted.'
        }

        $BackslashEntries = @(
            $Entries | Where-Object {
                $_.FullName.Contains('\')
            }
        )

        if ($BackslashEntries.Count -gt 0) {
            $BackslashEntries | ForEach-Object {
                Write-Host "Non-standard ZIP path: $($_.FullName)" -ForegroundColor Red
            }

            throw 'ZIP contains backslashes in entry paths.'
        }

        $ExpectedPrefix = 'advanced-role-manager/'

        $BadEntries = @(
            $Entries | Where-Object {
                -not $_.FullName.StartsWith(
                    $ExpectedPrefix,
                    [System.StringComparison]::Ordinal
                )
            }
        )

        if ($BadEntries.Count -gt 0) {
            $BadEntries | ForEach-Object {
                Write-Host "Unexpected ZIP path: $($_.FullName)" -ForegroundColor Red
            }

            throw 'ZIP contains unexpected root paths.'
        }

        $UnsafeEntries = @(
            $Entries | Where-Object {
                $_.FullName -match '(^|/)\.\.?(/|$)' -or
                $_.FullName.Contains('//')
            }
        )

        if ($UnsafeEntries.Count -gt 0) {
            throw "ZIP contains an unsafe entry path: $($UnsafeEntries[0].FullName)"
        }

        $RequiredZipFiles = @(
            'advanced-role-manager/advanced-role-manager.php',
            'advanced-role-manager/readme.txt',
            'advanced-role-manager/uninstall.php',
            'advanced-role-manager/dist/app.js',
            'advanced-role-manager/dist/app.css',
            'advanced-role-manager/dist/app.asset.php',
            'advanced-role-manager/dist/app.js.LICENSE.txt'
        )

        foreach ($RequiredEntry in $RequiredZipFiles) {
            $Found = $false

            foreach ($Entry in $Entries) {
                if ($Entry.FullName -ceq $RequiredEntry) {
                    $Found = $true
                    break
                }
            }

            if (-not $Found) {
                throw "Required ZIP file is missing: $RequiredEntry"
            }
        }

        $RequiredDirectories = @(
            'advanced-role-manager/includes/',
            'advanced-role-manager/languages/'
        )

        foreach ($RequiredDirectory in $RequiredDirectories) {
            $MatchingFiles = @(
                $Entries | Where-Object {
                    $_.FullName.StartsWith(
                        $RequiredDirectory,
                        [System.StringComparison]::Ordinal
                    )
                }
            )

            if ($MatchingFiles.Count -eq 0) {
                throw "Required ZIP directory is missing or empty: $RequiredDirectory"
            }
        }

        $ForbiddenPatterns = @(
            '(^|/)assets/src(/|$)',
            '(^|/)node_modules(/|$)',
            '(^|/)vendor(/|$)',
            '(^|/)tests(/|$)',
            '(^|/)cypress(/|$)',
            '(^|/)\.git(/|$)',
            '(^|/)composer\.json$',
            '(^|/)composer\.lock$',
            '(^|/)package\.json$',
            '(^|/)package-lock\.json$',
            '(^|/)webpack\.config\.js$',
            '(^|/)CHANGELOG\.md$'
        )

        foreach ($Entry in $Entries) {
            foreach ($Pattern in $ForbiddenPatterns) {
                if ($Entry.FullName -match $Pattern) {
                    throw "Forbidden development file found in ZIP: $($Entry.FullName)"
                }
            }
        }

        Write-Host ("ZIP entries validated: {0}" -f $Entries.Count)
        Write-Host 'ZIP content validation: PASS' -ForegroundColor Green
    }
    finally {
        $Archive.Dispose()
    }

    # 10. Generate manifest and checksum

    $ZipHash = (Get-FileHash -LiteralPath $ZipPath -Algorithm SHA256).Hash
    $ZipSize = (Get-Item -LiteralPath $ZipPath).Length

    $Manifest = [ordered]@{
        plugin       = 'advanced-role-manager'
        version      = $Version
        created_utc  = [DateTime]::UtcNow.ToString('o')
        archive      = [System.IO.Path]::GetFileName($ZipPath)
        archive_size = $ZipSize
        sha256       = $ZipHash
    }

    $ManifestJson = $Manifest | ConvertTo-Json -Depth 5
    Set-Content -LiteralPath $ManifestPath -Value $ManifestJson -Encoding UTF8

    # 11. Final summary

    Write-Host ''
    Write-Host '=== ARM PUBLISH SUCCEEDED ===' -ForegroundColor Green
    Write-Host "Version  : $Version"
    Write-Host "ZIP      : $ZipPath"
    Write-Host "Manifest : $ManifestPath"
    Write-Host "Size     : $([Math]::Round($ZipSize / 1KB, 2)) KB"
    Write-Host "SHA-256  : $ZipHash"
    Write-Host ''
    Write-Host 'Package structure and build outputs validated.'
    Write-Host 'Runtime installation and dependency/license compliance require separate verification.'
}
catch {
    Write-Host ''
    Write-Host '=== ARM PUBLISH FAILED ===' -ForegroundColor Red
    Write-Host $_.Exception.Message -ForegroundColor Red
    Write-Host 'Any incomplete staging output has been left in place for inspection.'
    exit 1
}
finally {
    Set-Location $OriginalLocation
}