# Publish Ownswitch Desktop as a self-contained win-x64 app.
$ErrorActionPreference = "Stop"
$Root = Split-Path -Parent $MyInvocation.MyCommand.Path
$Proj = Join-Path $Root "OwnswitchDesktop\OwnswitchDesktop.csproj"
$Out = Join-Path $Root "dist\OwnswitchDesktop"
$Zip = Join-Path $Root "dist\OwnswitchDesktop-win-x64.zip"

Write-Host "Publishing OwnswitchDesktop (win-x64, self-contained)..." -ForegroundColor Cyan
if (Test-Path $Out) {
    Remove-Item -Recurse -Force $Out
}
New-Item -ItemType Directory -Path $Out -Force | Out-Null

dotnet publish $Proj `
    -c Release `
    -r win-x64 `
    --self-contained true `
    -p:PublishSingleFile=false `
    -p:IncludeNativeLibrariesForSelfExtract=true `
    -o $Out

if ($LASTEXITCODE -ne 0) {
    throw "dotnet publish failed with exit code $LASTEXITCODE"
}

if (Test-Path $Zip) {
    Remove-Item -Force $Zip
}
Compress-Archive -Path (Join-Path $Out "*") -DestinationPath $Zip -Force

Write-Host "OK: $Out" -ForegroundColor Green
Write-Host "ZIP: $Zip" -ForegroundColor Green
Get-ChildItem $Out | Select-Object -First 15 Name, Length
