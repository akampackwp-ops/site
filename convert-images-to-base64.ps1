
param(
    [switch]$TestOnly
)

$repoRoot = Split-Path -Parent $MyInvocation.MyCommand.Path
$sourceRoot = Join-Path $repoRoot "img"
$outputRoot = Join-Path $repoRoot "img-base64"

if (!(Test-Path $sourceRoot)) {
    throw "img folder not found."
}

if ($TestOnly) {
    $testFile = Join-Path $sourceRoot "factory-environment\exterior-street\street-1.webp"
    if (!(Test-Path $testFile)) {
        throw "Test image not found."
    }
    $files = @(Get-Item $testFile)
}
else {
    $files = @(Get-ChildItem $sourceRoot -Recurse -File |
        Where-Object { $_.Extension -match '^\.(webp|png|jpg|jpeg|gif|avif)$' })
}

foreach ($file in $files) {
    $relative = $file.FullName.Substring($sourceRoot.Length).TrimStart('\','/')
    $relativeDir = Split-Path $relative -Parent
    $destDir = Join-Path $outputRoot $relativeDir

    New-Item -ItemType Directory -Force -Path $destDir | Out-Null

    $bytes = [System.IO.File]::ReadAllBytes($file.FullName)
    $base64 = [Convert]::ToBase64String($bytes)

    $destFile = Join-Path $destDir ($file.Name + ".txt")

    [System.IO.File]::WriteAllText(
        $destFile,
        $base64,
        [System.Text.UTF8Encoding]::new($false)
    )

    Write-Host "Converted: $relative"
}

Write-Host "Finished."
