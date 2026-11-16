
[CmdletBinding()]
param(
    [string]$PhpPath = "php"
)

$ErrorActionPreference = "Stop"

$PluginSlug = "synergy-role-manager"
$MainFile = "synergy-role-manager.php"

$CleanFolderName = "$PluginSlug-no-comments"

$CleanerPath = $null
$CreatedCleanDir = $false
$CreatedZip = $false
$Success = $false

# --------------------------------------------------
# 1. Ask for release version
# --------------------------------------------------

Write-Host ""
Write-Host "========================================"
Write-Host "  CLEAN RELEASE PACKAGE"
Write-Host "========================================"
Write-Host ""

$Version = Read-Host "Enter release package version (e.g. 1.0.0)"

if ([string]::IsNullOrWhiteSpace($Version)) {
    throw "Release version is required."
}

$Version = $Version.Trim()

if ($Version -notmatch '^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?$') {
    throw "Invalid version format: $Version"
}

# --------------------------------------------------
# 2. Ask for original package directory
# --------------------------------------------------

$DefaultPluginDir = Join-Path $PSScriptRoot `
    "publishPackages\v$Version\$PluginSlug"

Write-Host ""
Write-Host "Default package directory:"
Write-Host $DefaultPluginDir
Write-Host ""

$PluginDirInput = Read-Host `
    "Enter package directory (press Enter to use default)"

if ([string]::IsNullOrWhiteSpace($PluginDirInput)) {
    $PluginDir = $DefaultPluginDir
}
else {
    $PluginDir = $PluginDirInput.Trim().Trim('"')
}

$PluginDir = [System.IO.Path]::GetFullPath($PluginDir)

if (!(Test-Path -LiteralPath $PluginDir -PathType Container)) {
    throw "Package directory not found: $PluginDir"
}

$MainFilePath = Join-Path $PluginDir $MainFile

if (!(Test-Path -LiteralPath $MainFilePath -PathType Leaf)) {
    throw "Selected directory is not a valid plugin package. Main file is missing."
}

if ((Split-Path -Leaf $PluginDir) -ne $PluginSlug) {
    throw "Select the original '$PluginSlug' package folder, not a cleaned package."
}

# Output is placed beside the original package.
$VersionRoot = Split-Path -Parent $PluginDir

$CleanDir = Join-Path $VersionRoot $CleanFolderName

$ZipPath = Join-Path $VersionRoot `
    "$PluginSlug-$Version-no-comments.zip"

# --------------------------------------------------
# 3. Resolve PHP CLI before changing anything
# --------------------------------------------------

$PhpCommand = Get-Command $PhpPath -ErrorAction SilentlyContinue

if (!$PhpCommand) {
    throw "PHP CLI was not found. Specify its executable path with -PhpPath."
}

$PhpExe = $PhpCommand.Source

if ([string]::IsNullOrWhiteSpace($PhpExe)) {
    $PhpExe = $PhpCommand.Definition
}

$PhpVersionOutput = & $PhpExe -v 2>&1

if ($LASTEXITCODE -ne 0) {
    throw "PHP CLI could not be executed."
}

Write-Host ""
Write-Host "PHP executable:"
Write-Host $PhpExe
Write-Host ""

# --------------------------------------------------
# 4. Confirm replacement of previous output
# --------------------------------------------------

$CleanDirExists = Test-Path -LiteralPath $CleanDir
$ZipExists = Test-Path -LiteralPath $ZipPath

if ($CleanDirExists -or $ZipExists) {

    Write-Host "Previous cleaned output already exists:" `
        -ForegroundColor Yellow

    if ($CleanDirExists) {
        Write-Host "  Folder: $CleanDir"
    }

    if ($ZipExists) {
        Write-Host "  ZIP:    $ZipPath"
    }

    Write-Host ""
    Write-Host "The original release package will NOT be changed."
    Write-Host ""

    $Confirmation = Read-Host `
        "Delete previous cleaned output and rebuild? (Y/N)"

    if ($Confirmation -notmatch '^(Y|YES)$') {
        Write-Host ""
        Write-Host "Operation cancelled. Existing files were preserved."
        return
    }

    if ($CleanDirExists) {
        Remove-Item -LiteralPath $CleanDir -Recurse -Force
    }

    if ($ZipExists) {
        Remove-Item -LiteralPath $ZipPath -Force
    }
}

# --------------------------------------------------
# 5. Display operation summary
# --------------------------------------------------

Write-Host ""
Write-Host "========================================"
Write-Host "  OPERATION SUMMARY"
Write-Host "========================================"
Write-Host "Version       : $Version"
Write-Host "Source folder : $PluginDir"
Write-Host "Output folder : $CleanDir"
Write-Host "Output ZIP    : $ZipPath"
Write-Host "========================================"
Write-Host ""

# --------------------------------------------------
# 6. PHP comment cleaner source
# --------------------------------------------------

$PhpCleaner = @'
<?php

if ($argc < 2) {
    fwrite(STDERR, "Package directory is required.\n");
    exit(2);
}

$root = realpath($argv[1]);

if (!$root || !is_dir($root)) {
    fwrite(STDERR, "Invalid package directory.\n");
    exit(2);
}

$removed = 0;
$preserved = 0;
$processed = 0;
$changedFiles = 0;

$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator(
        $root,
        FilesystemIterator::SKIP_DOTS
    )
);

foreach ($iterator as $file) {

    if (!$file->isFile()) {
        continue;
    }

    if (strtolower($file->getExtension()) !== 'php') {
        continue;
    }

    $path = $file->getPathname();
    $source = file_get_contents($path);

    if ($source === false) {
        fwrite(STDERR, "Cannot read: $path\n");
        exit(3);
    }

    $tokens = token_get_all($source);

    $output = '';
    $seenCode = false;
    $fileChanged = false;

    foreach ($tokens as $token) {

        if (!is_array($token)) {

            $output .= $token;

            if (trim($token) !== '') {
                $seenCode = true;
            }

            continue;
        }

        $id = $token[0];
        $text = $token[1];

        // Preserve PHP opening tags and whitespace.
        if (
            $id === T_OPEN_TAG ||
            $id === T_WHITESPACE
        ) {
            $output .= $text;
            continue;
        }

        // Ignore an empty HTML token, such as a UTF-8 BOM.
        if ($id === T_INLINE_HTML) {

            $output .= $text;

            if (
                trim(
                    $text,
                    "\xEF\xBB\xBF \t\n\r\0\x0B"
                ) !== ''
            ) {
                $seenCode = true;
            }

            continue;
        }

        // Ordinary PHP comments.
        if ($id === T_COMMENT) {

            $isFileHeader = !$seenCode;

            // Preserve comments containing known tool directives
            // or important PHP annotations.
            $hasDirective = preg_match(
                '/@(?:var|param|return|throws|since|deprecated|license|copyright|author|package|subpackage|phpcs|phpstan|psalm|phan|internal|ignore|codeCoverageIgnore|noinspection)\b|phpcs:|phpstan:|psalm:|coding standards|@wordpress/i',
                $text
            );

            // Preserve comments that define or explain variables.
            $definesVariable = strpos($text, '$') !== false;

            if (
                $isFileHeader ||
                $hasDirective ||
                $definesVariable
            ) {
                $output .= $text;
                $preserved++;
            }
            else {

                // Replace comment characters with spaces.
                // Keep line endings and byte positions unchanged.
                $replacement = preg_replace(
                    '/[^\r\n]/',
                    ' ',
                    $text
                );

                $output .= $replacement;

                $removed++;
                $fileChanged = true;
            }

            continue;
        }

        // Preserve all PHPDoc blocks.
        if ($id === T_DOC_COMMENT) {

            $output .= $text;
            $preserved++;

            continue;
        }

        $output .= $text;
        $seenCode = true;
    }

    if ($fileChanged) {

        if (file_put_contents($path, $output) === false) {
            fwrite(STDERR, "Cannot write: $path\n");
            exit(4);
        }

        $changedFiles++;
    }

    $processed++;
}

echo "PHP_FILES=$processed\n";
echo "FILES_CHANGED=$changedFiles\n";
echo "COMMENTS_REMOVED=$removed\n";
echo "COMMENTS_PRESERVED=$preserved\n";
'@

# --------------------------------------------------
# 7. Execute cleaning and package creation
# --------------------------------------------------

try {

    # Create a temporary PHP cleaner without a UTF-8 BOM.
    $CleanerPath = Join-Path $env:TEMP `
        ("php-comment-cleaner-" + [guid]::NewGuid().ToString() + ".php")

    $Utf8NoBom = New-Object System.Text.UTF8Encoding($false)

    [System.IO.File]::WriteAllText(
        $CleanerPath,
        $PhpCleaner,
        $Utf8NoBom
    )

    # ----------------------------------------------
    # 7.1 Copy original package
    # ----------------------------------------------

    Write-Host "[1/5] Copying original release package..."

    New-Item -ItemType Directory -Path $CleanDir | Out-Null
    $CreatedCleanDir = $true

    # Copy all top-level items, including hidden items.
    Get-ChildItem -LiteralPath $PluginDir -Force |
        ForEach-Object {
            Copy-Item -LiteralPath $_.FullName `
                -Destination $CleanDir -Recurse -Force
        }

    # ----------------------------------------------
    # 7.2 Clean PHP comments
    # ----------------------------------------------

    Write-Host ""
    Write-Host "[2/5] Cleaning PHP comments..."

    $CleanerOutput = & $PhpExe $CleanerPath $CleanDir 2>&1

    if ($LASTEXITCODE -ne 0) {
        $CleanerOutput | ForEach-Object { Write-Host $_ }
        throw "PHP comment cleaning failed."
    }

    $CleanerOutput | ForEach-Object {
        Write-Host $_
    }

    # ----------------------------------------------
    # 7.3 Compare file and directory inventory
    # ----------------------------------------------

    Write-Host ""
    Write-Host "[3/5] Checking package integrity..."

    $OriginalFiles = @(
        Get-ChildItem -LiteralPath $PluginDir -File -Recurse -Force |
        ForEach-Object {
            $_.FullName.Substring($PluginDir.Length).TrimStart('\')
        } |
        Sort-Object
    )

    $CleanFiles = @(
        Get-ChildItem -LiteralPath $CleanDir -File -Recurse -Force |
        ForEach-Object {
            $_.FullName.Substring($CleanDir.Length).TrimStart('\')
        } |
        Sort-Object
    )

    $FileDifference = Compare-Object `
        -ReferenceObject $OriginalFiles `
        -DifferenceObject $CleanFiles `
        -CaseSensitive

    if ($FileDifference) {
        $FileDifference | Format-Table
        throw "File inventory changed during cleaning."
    }

    $OriginalDirs = @(
        Get-ChildItem -LiteralPath $PluginDir -Directory -Recurse -Force |
        ForEach-Object {
            $_.FullName.Substring($PluginDir.Length).TrimStart('\')
        } |
        Sort-Object
    )

    $CleanDirs = @(
        Get-ChildItem -LiteralPath $CleanDir -Directory -Recurse -Force |
        ForEach-Object {
            $_.FullName.Substring($CleanDir.Length).TrimStart('\')
        } |
        Sort-Object
    )

    $DirDifference = Compare-Object `
        -ReferenceObject $OriginalDirs `
        -DifferenceObject $CleanDirs `
        -CaseSensitive

    if ($DirDifference) {
        $DirDifference | Format-Table
        throw "Directory inventory changed during cleaning."
    }

    Write-Host "File inventory: OK ($($CleanFiles.Count) files)"
    Write-Host "Directory inventory: OK ($($CleanDirs.Count) directories)"

    # ----------------------------------------------
    # 7.4 PHP syntax validation
    # ----------------------------------------------

    Write-Host ""
    Write-Host "[4/5] Running PHP syntax checks..."

    $PhpFiles = Get-ChildItem -LiteralPath $CleanDir `
        -Filter "*.php" -File -Recurse

    foreach ($File in $PhpFiles) {

        $LintOutput = & $PhpExe -l $File.FullName 2>&1

        if ($LASTEXITCODE -ne 0) {

            Write-Host $LintOutput -ForegroundColor Red

            throw "PHP syntax check failed: $($File.FullName)"
        }
    }

    Write-Host "PHP syntax: OK ($($PhpFiles.Count) files)"

    # ----------------------------------------------
    # 7.5 Create cleaned ZIP
    # ----------------------------------------------

    Write-Host ""
    Write-Host "[5/5] Creating cleaned ZIP..."

    Add-Type -AssemblyName System.IO.Compression.FileSystem

    $Archive = $null
    $CreatedZip = $true

    try {

        $Archive = [System.IO.Compression.ZipFile]::Open(
            $ZipPath,
            [System.IO.Compression.ZipArchiveMode]::Create
        )

        $Files = Get-ChildItem -LiteralPath $CleanDir `
            -File -Recurse -Force

        foreach ($File in $Files) {

            $RelativePath = $File.FullName.Substring(
                $CleanDir.Length
            ).TrimStart('\')

            $EntryName = "$PluginSlug/" +
                ($RelativePath -replace '\\', '/')

            [System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile(
                $Archive,
                $File.FullName,
                $EntryName,
                [System.IO.Compression.CompressionLevel]::Optimal
            ) | Out-Null
        }
    }
    finally {

        if ($null -ne $Archive) {
            $Archive.Dispose()
        }
    }

    # ----------------------------------------------
    # 8. Validate ZIP entries
    # ----------------------------------------------

    Write-Host ""
    Write-Host "Validating generated ZIP..."

    $CheckArchive = [System.IO.Compression.ZipFile]::OpenRead($ZipPath)

    try {

        $Entries = @($CheckArchive.Entries)

        if ($Entries.Count -ne $CleanFiles.Count) {
            throw "ZIP entry count does not match package file count."
        }

        foreach ($Entry in $Entries) {

            $Name = $Entry.FullName

            if (
                !$Name.StartsWith("$PluginSlug/") -or
                $Name.StartsWith("/") -or
                $Name.Contains("../") -or
                $Name.Contains("\") -or
                $Name.Contains(":")
            ) {
                throw "Unsafe ZIP entry: $Name"
            }
        }

        $ExpectedEntries = @(
            $CleanFiles |
            ForEach-Object {
                "$PluginSlug/" + ($_ -replace '\\', '/')
            } |
            Sort-Object
        )

        $ActualEntries = @(
            $Entries |
            ForEach-Object { $_.FullName } |
            Sort-Object
        )

        $ZipDifference = Compare-Object `
            -ReferenceObject $ExpectedEntries `
            -DifferenceObject $ActualEntries `
            -CaseSensitive

        if ($ZipDifference) {
            throw "ZIP contents do not match cleaned package."
        }

        $MainEntry = $Entries |
            Where-Object {
                $_.FullName -eq "$PluginSlug/$MainFile"
            }

        if (!$MainEntry) {
            throw "Main plugin file is missing from ZIP."
        }
    }
    finally {
        $CheckArchive.Dispose()
    }

    # ----------------------------------------------
    # 9. Calculate SHA-256
    # ----------------------------------------------

    $Hash = (
        Get-FileHash -LiteralPath $ZipPath -Algorithm SHA256
    ).Hash

    $ZipSize = (Get-Item -LiteralPath $ZipPath).Length

    $Success = $true

    # ----------------------------------------------
    # 10. Final report
    # ----------------------------------------------

    Write-Host ""
    Write-Host "========================================" -ForegroundColor Green
    Write-Host " CLEANED RELEASE PACKAGE CREATED" -ForegroundColor Green
    Write-Host "========================================" -ForegroundColor Green

    Write-Host "Version : $Version"
    Write-Host "Folder  : $CleanDir"
    Write-Host "ZIP     : $ZipPath"
    Write-Host "Size    : $ZipSize bytes"
    Write-Host "SHA256  : $Hash"

    Write-Host "========================================" -ForegroundColor Green
}
catch {

    Write-Host ""
    Write-Host "ERROR: $($_.Exception.Message)" -ForegroundColor Red

    # Remove only outputs created by this execution.
    # Original package and original ZIP are never touched.

    if ($CreatedZip -and (Test-Path -LiteralPath $ZipPath)) {
        Remove-Item -LiteralPath $ZipPath -Force
    }

    if ($CreatedCleanDir -and (Test-Path -LiteralPath $CleanDir)) {
        Remove-Item -LiteralPath $CleanDir -Recurse -Force
    }

    throw
}
finally {

    if (
        $CleanerPath -and
        (Test-Path -LiteralPath $CleanerPath)
    ) {
        Remove-Item -LiteralPath $CleanerPath -Force
    }
}
