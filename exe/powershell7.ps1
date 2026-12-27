# Installe PowerShell 7 : le télécharge chez Microsoft (GitHub), vérifie sa signature, puis lance son installation.
# Tourne avec le PowerShell 5.1 de Windows. La 7.6 : version à support long, la dernière à avoir un installeur classique.
$ErrorActionPreference = "Stop"; $ProgressPreference = "SilentlyContinue"
[Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12
$dossier = Join-Path ([IO.Path]::GetTempPath()) ("acrsl-" + [Guid]::NewGuid().ToString("N"))
try {
    $version = "7.6.3"
    try {
        $sorties = Invoke-RestMethod -UseBasicParsing -TimeoutSec 20 "https://api.github.com/repos/PowerShell/PowerShell/releases?per_page=60"
        $v = $sorties | Where-Object { $_.tag_name -match '^v7\.6\.\d+$' } | ForEach-Object { [Version]$_.tag_name.Substring(1) } | Sort-Object -Descending | Select-Object -First 1
        if ($v -and $v -gt [Version]$version) { $version = "$v" }
    } catch { }   # GitHub limite ses réponses : la version connue suffit
    New-Item -ItemType Directory $dossier | Out-Null
    $msi = Join-Path $dossier "PowerShell-$version-win-x64.msi"
    Write-Output "Téléchargement de PowerShell $version (environ 110 Mo)..."
    Invoke-WebRequest -UseBasicParsing "https://github.com/PowerShell/PowerShell/releases/download/v$version/PowerShell-$version-win-x64.msi" -OutFile $msi
    $s = Get-AuthenticodeSignature -LiteralPath $msi
    if ($s.Status -ne "Valid" -or $s.SignerCertificate.Subject -notmatch '(^|, )O=Microsoft Corporation(,|$)') { throw "Le fichier reçu n'est pas signé par Microsoft." }
    Write-Output "Installation : Windows va demander votre accord."
    $p = Start-Process (Join-Path $env:SystemRoot "System32\msiexec.exe") -ArgumentList "/i `"$msi`" /passive /norestart ADD_PATH=1 USE_MU=1 ENABLE_MU=1" -Verb RunAs -Wait -PassThru
    if ($p.ExitCode -notin 0, 1641, 3010) { throw "L'installation de Microsoft s'est arrêtée (code $($p.ExitCode))." }
    Write-Output "PowerShell $version est installé."
}
catch { Write-Output "Échec : $($_.Exception.Message)"; exit 1 }
finally { Remove-Item -LiteralPath $dossier -Recurse -Force -ErrorAction SilentlyContinue }
