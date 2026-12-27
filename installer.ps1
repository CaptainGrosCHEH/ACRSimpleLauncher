# La mise à jour en un clic : le launcher télécharge la nouvelle version, puis lance ce script depuis elle.
# -Cible, le dossier à remplacer ; -Attendre, le programme à laisser finir. Pour installer : ACR-Simple-Launcher-Installation.exe
param([Parameter(Mandatory)][string]$Cible, [int]$Attendre = 0)
$ErrorActionPreference = "Stop"
$nom = "ACR Simple Launcher"; $windows = $IsWindows -or $env:OS -eq "Windows_NT"
$avant = Join-Path $PSScriptRoot "avant"
$pieces = @("launcher.ps1", "launcher.cs", "voitures.json", "speciales-jeu.json", "launcher.ico", "version.txt", "LISEZ-MOI.txt", "LICENCES-TIERCES.txt", "$nom.exe", "Desinstaller.exe", "web")
$soi = (Get-Process -Id $PID).Path
try {
    Wait-Process -Id $Attendre -Timeout 60 -ErrorAction SilentlyContinue
    if (Get-Process -Id $Attendre -ErrorAction SilentlyContinue) { throw "L'ancien launcher ne s'est pas fermé." }
    foreach ($f in $pieces) { if (-not (Test-Path (Join-Path $PSScriptRoot $f))) { throw "Il manque $f dans la nouvelle version." } }
    New-Item -ItemType Directory -Force $avant | Out-Null
    foreach ($f in $pieces) { if (Test-Path (Join-Path $Cible $f)) { Copy-Item (Join-Path $Cible $f) $avant -Recurse -Force } }
    try { foreach ($f in $pieces) { Copy-Item (Join-Path $PSScriptRoot $f) $Cible -Recurse -Force } }
    catch { foreach ($f in $pieces) { if (Test-Path (Join-Path $avant $f)) { Copy-Item (Join-Path $avant $f) $Cible -Recurse -Force -ErrorAction SilentlyContinue } }; throw }
}
catch { [IO.File]::WriteAllText((Join-Path $PSScriptRoot "echec.txt"), $_.Exception.Message) }
$exe = Join-Path $Cible "$nom.exe"
# la liste des applications de Windows et les raccourcis suivent ; les installations d'avant la 0.12 n'y étaient pas
if ($windows -and (Test-Path $exe) -and (Test-Path (Join-Path $Cible "Desinstaller.exe"))) {
    try {
        $cle = "HKCU:\Software\Microsoft\Windows\CurrentVersion\Uninstall\ACRSimpleLauncher"; $d = Join-Path $Cible "Desinstaller.exe"
        New-Item $cle -Force | Out-Null
        $textes = @{ DisplayName = $nom; DisplayVersion = ([IO.File]::ReadAllText((Join-Path $Cible "version.txt"))).Trim(); Publisher = "CaptainGrosCHEH"; DisplayIcon = $exe; InstallLocation = $Cible; URLInfoAbout = "https://github.com/CaptainGrosCHEH/ACRSimpleLauncher"; UninstallString = "`"$d`""; QuietUninstallString = "`"$d`" /S" }
        foreach ($t in $textes.GetEnumerator()) { New-ItemProperty $cle -Name $t.Key -Value $t.Value -PropertyType String -Force | Out-Null }
        $taille = [int]((Get-ChildItem $Cible -Recurse -File | Measure-Object Length -Sum).Sum / 1KB)
        foreach ($t in @{ NoModify = 1; NoRepair = 1; EstimatedSize = $taille }.GetEnumerator()) { New-ItemProperty $cle -Name $t.Key -Value $t.Value -PropertyType DWord -Force | Out-Null }
        foreach ($lieu in "Desktop", "Programs") {
            $l = Join-Path ([Environment]::GetFolderPath($lieu)) "$nom.lnk"; if ($lieu -eq "Desktop" -and -not (Test-Path $l)) { continue }   # celui du bureau, seulement s'il y est encore
            $r = (New-Object -ComObject WScript.Shell).CreateShortcut($l); $r.TargetPath = $exe; $r.Arguments = ""; $r.WorkingDirectory = $Cible; $r.IconLocation = "$exe,0"; $r.WindowStyle = 1; $r.Save()
        }
    }
    catch { }   # le launcher marche sans
}
# réussi ou non, le launcher se rouvre
if ($windows -and (Test-Path $exe)) { Start-Process $exe }
elseif ($windows) { Start-Process $soi -WindowStyle Hidden -ArgumentList "-NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File `"$(Join-Path $Cible 'launcher.ps1')`"" }
else { Start-Process $soi -ArgumentList "-NoProfile -File `"$(Join-Path $Cible 'launcher.ps1')`"" }
