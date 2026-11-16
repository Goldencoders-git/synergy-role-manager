
$ErrorActionPreference = 'Stop'

$projectRoot = $PSScriptRoot
$testSource = Join-Path $projectRoot 'tests'
$phpunitPath = Join-Path $projectRoot 'vendor\phpunit\phpunit\phpunit'

$releaseRoot = $null
$releaseTests = $null
$configPath = $null
$backupRoot = $null
$assetsParentCreated = $false
$exitCode = 0

# Track temporary files and folders.
$temporaryTargets = New-Object 'System.Collections.Generic.List[string]'

# Helper function for temporary copies.
function Add-TemporaryCopy {
    param(
        [string]$Source,
        [string]$Destination
    )

    if (-not (Test-Path -LiteralPath $Source)) {
        throw "Source not found: $Source"
    }

    if (Test-Path -LiteralPath $Destination) {
        throw "Temporary destination already exists: $Destination"
    }

    $parent = Split-Path $Destination -Parent

    if (-not (Test-Path -LiteralPath $parent)) {
        New-Item -ItemType Directory -Path $parent -Force | Out-Null
    }

    Copy-Item -LiteralPath $Source -Destination $Destination -Recurse -Force
    $temporaryTargets.Add($Destination)
}

try {
    Write-Host ''
    Write-Host '=== Release Package Tests ===' -ForegroundColor Cyan

    $version = (Read-Host 'Enter release version (example: 1.0.0)').Trim()

    if ($version -notmatch '^\d+\.\d+\.\d+$') {
        throw "Invalid version format: $version"
    }

    $releaseRoot = Join-Path $projectRoot "publishPackages\v$version\synergy-role-manager-no-comments"
    $releaseTests = Join-Path $releaseRoot 'tests'

    if (-not (Test-Path -LiteralPath $releaseRoot -PathType Container)) {
        throw "Cleaned release package not found: $releaseRoot"
    }

    if (-not (Test-Path -LiteralPath $testSource -PathType Container)) {
        throw "Source tests folder not found: $testSource"
    }

    if (-not (Test-Path -LiteralPath $phpunitPath -PathType Leaf)) {
        throw "PHPUnit executable not found: $phpunitPath"
    }

    $phpCommand = Get-Command php -ErrorAction Stop
    $phpPath = $phpCommand.Source

    if ([string]::IsNullOrWhiteSpace($phpPath)) {
        $phpPath = $phpCommand.Path
    }

    if ([string]::IsNullOrWhiteSpace($phpPath)) {
        throw 'PHP executable path could not be resolved.'
    }

    # Temporary backup location outside the release package.
    $backupRoot = Join-Path $env:TEMP "SynergyRoleManager-ReleaseTest-$PID"
    New-Item -ItemType Directory -Path $backupRoot -Force | Out-Null

    Write-Host ''
    Write-Host '=== Preparing Temporary Test Files ===' -ForegroundColor Cyan

    # Never overwrite existing package files.
    if (Test-Path -LiteralPath $releaseTests) {
        throw "Tests folder already exists in release package: $releaseTests"
    }

    # Copy tests temporarily.
    Copy-Item -LiteralPath $testSource -Destination $releaseTests -Recurse -Force
    $temporaryTargets.Add($releaseTests)

    # Copy metadata required by contract tests.
    foreach ($metadataFile in @('composer.json', 'package.json')) {
        $sourceFile = Join-Path $projectRoot $metadataFile
        $targetFile = Join-Path $releaseRoot $metadataFile

        Add-TemporaryCopy -Source $sourceFile -Destination $targetFile
    }

    # Copy frontend source required by translation contract tests.
    $assetsSource = Join-Path $projectRoot 'assets\src'
    $assetsTarget = Join-Path $releaseRoot 'assets\src'
    $assetsParent = Split-Path $assetsTarget -Parent

    if (-not (Test-Path -LiteralPath $assetsSource -PathType Container)) {
        throw "Frontend source folder not found: $assetsSource"
    }

    if (Test-Path -LiteralPath $assetsTarget) {
        throw "Assets source already exists in release package: $assetsTarget"
    }

    if (-not (Test-Path -LiteralPath $assetsParent)) {
        $assetsParentCreated = $true
    }

    Add-TemporaryCopy -Source $assetsSource -Destination $assetsTarget

    Write-Host 'Temporary test files prepared.' -ForegroundColor Green

    Write-Host ''
    Write-Host '=== PHP Lint ===' -ForegroundColor Cyan

    $phpFiles = @(
        Get-ChildItem -LiteralPath $releaseRoot -Recurse -File -Filter '*.php'
    )

    if ($phpFiles.Count -eq 0) {
        throw 'No PHP files found in the cleaned package.'
    }

    Write-Host "PHP files found: $($phpFiles.Count)"

    foreach ($file in $phpFiles) {
        Write-Host "Lint: $($file.FullName)"

        & $phpPath -l $file.FullName

        if ($LASTEXITCODE -ne 0) {
            throw "PHP Lint failed: $($file.FullName)"
        }
    }

    Write-Host ''
    Write-Host 'PHP Lint passed.' -ForegroundColor Green

    # Temporary PHPUnit configuration.
    $configPath = Join-Path $releaseRoot "phpunit.release.$PID.xml"

    $config = @'
<?xml version="1.0" encoding="UTF-8"?>
<phpunit bootstrap="tests/phpunit/bootstrap.php"
         colors="true"
         failOnRisky="true"
         failOnWarning="true">
    <testsuites>
        <testsuite name="release">
            <directory>tests/phpunit</directory>
        </testsuite>
    </testsuites>
</phpunit>
'@

    Set-Content -LiteralPath $configPath -Value $config -Encoding UTF8

    Write-Host ''
    Write-Host '=== PHPUnit: Cleaned Release Package ===' -ForegroundColor Cyan
    Write-Host "Package: $releaseRoot"

    & $phpPath $phpunitPath --configuration $configPath --do-not-cache-result

    if ($LASTEXITCODE -ne 0) {
        throw "PHPUnit failed with exit code $LASTEXITCODE"
    }

    Write-Host ''
    Write-Host '========================================' -ForegroundColor Green
    Write-Host "RELEASE TESTS PASSED - Version $version" -ForegroundColor Green
    Write-Host '========================================' -ForegroundColor Green
}
catch {
    $exitCode = 1

    Write-Host ''
    Write-Host 'RELEASE TESTS FAILED' -ForegroundColor Red
    Write-Host $_.Exception.Message -ForegroundColor Red
}
finally {
    Write-Host ''
    Write-Host '=== Cleaning Temporary Test Files ===' -ForegroundColor Cyan

    # Remove temporary PHPUnit configuration.
    if ($configPath -and (Test-Path -LiteralPath $configPath)) {
        Remove-Item -LiteralPath $configPath -Force
        Write-Host "Removed: $configPath"
    }

    # Remove all registered temporary copies.
    foreach ($target in $temporaryTargets) {
        if (Test-Path -LiteralPath $target) {
            Remove-Item -LiteralPath $target -Recurse -Force
            Write-Host "Removed: $target"
        }
    }

    # Remove assets parent only if this script created it and it is empty.
    if ($assetsParentCreated -and $releaseRoot) {
        $assetsParent = Join-Path $releaseRoot 'assets'

        if ((Test-Path -LiteralPath $assetsParent) -and
            -not (Get-ChildItem -LiteralPath $assetsParent -Force)) {
            Remove-Item -LiteralPath $assetsParent -Force
            Write-Host "Removed empty: $assetsParent"
        }
    }

    # Remove temporary backup directory.
    if ($backupRoot -and (Test-Path -LiteralPath $backupRoot)) {
        Remove-Item -LiteralPath $backupRoot -Recurse -Force
    }

    Write-Host 'Temporary test cleanup completed.' -ForegroundColor Green
}

exit $exitCode
