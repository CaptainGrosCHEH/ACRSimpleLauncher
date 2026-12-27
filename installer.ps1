# Installe ACR Simple Launcher pour ce compte Windows : ses fichiers et deux raccourcis. Ne touche pas au jeu.
# Le launcher s'en sert aussi pour se mettre à jour : -Cible, le dossier à remplacer ; -Attendre, le programme à laisser finir.
param([string]$Cible = "", [int]$Attendre = 0)
$ErrorActionPreference = "Stop"
if ($Cible) {
    $avant = Join-Path $PSScriptRoot "avant"
    $pieces = @("launcher.ps1", "launcher.cs", "voitures.json", "speciales-jeu.json", "launcher.ico", "version.txt", "web")
    $soi = (Get-Process -Id $PID).Path
    try {
        Wait-Process -Id $Attendre -Timeout 60 -ErrorAction SilentlyContinue
        if (Get-Process -Id $Attendre -ErrorAction SilentlyContinue) { throw "L'ancien launcher ne s'est pas fermé." }
        New-Item -ItemType Directory -Force $avant | Out-Null
        foreach ($f in $pieces) { if (Test-Path (Join-Path $Cible $f)) { Copy-Item (Join-Path $Cible $f) $avant -Recurse -Force } }
        try { foreach ($f in $pieces) { Copy-Item (Join-Path $PSScriptRoot $f) $Cible -Recurse -Force } }
        catch { foreach ($f in $pieces) { if (Test-Path (Join-Path $avant $f)) { Copy-Item (Join-Path $avant $f) $Cible -Recurse -Force -ErrorAction SilentlyContinue } }; throw }
    }
    catch { [IO.File]::WriteAllText((Join-Path $PSScriptRoot "echec.txt"), $_.Exception.Message) }
    # réussi ou non, le launcher se rouvre
    if ($IsWindows -or $env:OS -eq "Windows_NT") { Start-Process $soi -WindowStyle Hidden -ArgumentList "-NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File `"$(Join-Path $Cible 'launcher.ps1')`"" }
    else { Start-Process $soi -ArgumentList "-NoProfile -File `"$(Join-Path $Cible 'launcher.ps1')`"" }
    exit 0
}
try {
    $fichiers = @("launcher.ps1", "launcher.cs", "voitures.json", "speciales-jeu.json", "launcher.ico", "version.txt", "web")
    foreach ($f in $fichiers) { if (-not (Test-Path (Join-Path $PSScriptRoot $f))) { throw "Il manque $f. Décompressez d'abord tout le zip, puis relancez." } }
    $pwsh = (Get-Command pwsh.exe -ErrorAction SilentlyContinue | Select-Object -First 1).Source
    if (-not $pwsh) { $p = Join-Path $env:ProgramFiles "PowerShell\7\pwsh.exe"; if (Test-Path $p) { $pwsh = $p } }
    if (-not $pwsh) { throw "PowerShell 7 manque (gratuit, de Microsoft). Dans un terminal : winget install --id Microsoft.PowerShell --source winget   puis relancez." }
    $cible = Join-Path $env:LOCALAPPDATA "Programs\ACR Simple Launcher"
    New-Item -ItemType Directory -Force $cible | Out-Null
    foreach ($f in $fichiers) { Copy-Item (Join-Path $PSScriptRoot $f) $cible -Recurse -Force }
    Get-ChildItem $cible -Recurse -File | Unblock-File
    foreach ($lieu in @("Desktop", "Programs")) {
        $r = (New-Object -ComObject WScript.Shell).CreateShortcut((Join-Path ([Environment]::GetFolderPath($lieu)) "ACR Simple Launcher.lnk"))
        $r.TargetPath = $pwsh; $r.Arguments = "-NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File `"$(Join-Path $cible 'launcher.ps1')`""
        $r.WorkingDirectory = $cible; $r.IconLocation = Join-Path $cible "launcher.ico"; $r.WindowStyle = 7; $r.Save()
    }
    Write-Host "ACR Simple Launcher est installé." -ForegroundColor Green
    Write-Host "S'il était ouvert, fermez sa fenêtre et attendez 3 minutes, ou redémarrez Windows, avant de le rouvrir."
    Write-Host "Ouvrez-le avec son raccourci, sur le bureau ou dans le menu Démarrer."
}
catch { Write-Host "Échec : $($_.Exception.Message)" -ForegroundColor Red; exit 1 }
