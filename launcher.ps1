# ACR Simple Launcher : compile le programme (une fois par version), le démarre et ouvre sa fenêtre.
$ErrorActionPreference = 'Stop'
function Dire([string]$m) { if ($IsWindows) { (New-Object -ComObject WScript.Shell).Popup($m, 0, 'ACR Simple Launcher', 48) | Out-Null } else { Write-Host $m } }
try {
    $donnees = if ($env:ACRSL_DONNEES) { $env:ACRSL_DONNEES } else { Join-Path $env:LOCALAPPDATA 'ACR Simple Launcher' }
    New-Item -ItemType Directory -Force $donnees | Out-Null
    $instance = Join-Path $donnees 'instance.txt'; $arreter = Join-Path $donnees 'arreter'
    function Ouvrir([string]$page) {
        if ($env:ACRSL_TEST) { return }
        $edge = @((Get-ItemProperty 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\App Paths\msedge.exe' -ErrorAction SilentlyContinue).'(default)', "${env:ProgramFiles(x86)}\Microsoft\Edge\Application\msedge.exe") | Where-Object { $_ -and (Test-Path $_) } | Select-Object -First 1
        if ($edge) { Start-Process $edge -ArgumentList "--app=$page", '--window-size=1440,900', '--no-first-run', "--user-data-dir=`"$(Join-Path $donnees 'fenetre')`"" } else { Start-Process $page }
    }
    $neuf = $false
    $seul = [Threading.Mutex]::new($true, 'ACRSimpleLauncher', [ref]$neuf)
    if (-not $neuf) { if (Test-Path $instance) { Ouvrir ([IO.File]::ReadAllText($instance)) }; return }   # déjà ouvert : sa fenêtre

    $source = Join-Path $PSScriptRoot 'launcher.cs'
    $dll = Join-Path $donnees "launcher-$((Get-FileHash $source).Hash.Substring(0, 12))-$($PSVersionTable.PSVersion).dll"
    if (-not (Test-Path $dll)) {
        Get-ChildItem $donnees -Filter 'launcher-*.dll' | Remove-Item -Force -ErrorAction SilentlyContinue
        Add-Type -Path $source -OutputAssembly $dll -WarningAction SilentlyContinue -IgnoreWarnings
    }
    Add-Type -Path $dll
    $l = [AcrLauncher.Launcher]::new($PSScriptRoot, $donnees)
    Remove-Item $arreter -Force -ErrorAction SilentlyContinue
    $l.Demarrer()
    [IO.File]::WriteAllText($instance, $l.Page)
    try { Ouvrir $l.Page; while ($l.Vivant() -and -not (Test-Path $arreter)) { Start-Sleep -Milliseconds 500 } }
    finally { $l.Arreter(); Remove-Item $instance -Force -ErrorAction SilentlyContinue }
}
catch { Dire "Le launcher n'a pas pu démarrer.`n`n$($_.Exception.Message)"; exit 1 }
