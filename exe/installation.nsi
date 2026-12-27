; L'installation et la désinstallation d'ACR Simple Launcher, pour ce compte Windows seulement (pas de droits administrateur).
Unicode true
!include MUI2.nsh
!include x64.nsh
!include LogicLib.nsh
!include Sections.nsh
!include FileFunc.nsh
!define NOM "ACR Simple Launcher"
!define EXE "ACR Simple Launcher.exe"
!define CLE "Software\Microsoft\Windows\CurrentVersion\Uninstall\ACRSimpleLauncher"
!define PAGE "https://github.com/CaptainGrosCHEH/ACRSimpleLauncher"
!define DOSSIER "$LOCALAPPDATA\Programs\ACR Simple Launcher"
!define DONNEES "$LOCALAPPDATA\ACR Simple Launcher"
Name "${NOM}"
OutFile "${SORTIE}"
BrandingText "${NOM} ${VERSION}, non officiel"
RequestExecutionLevel user
SetCompressor /SOLID lzma
InstallDir "${DOSSIER}"
ManifestDPIAware true
VIProductVersion "${VERSION}.0.0"
VIAddVersionKey /LANG=1036 "ProductName" "${NOM}"
VIAddVersionKey /LANG=1036 "ProductVersion" "${VERSION}"
VIAddVersionKey /LANG=1036 "FileVersion" "${VERSION}"
VIAddVersionKey /LANG=1036 "CompanyName" "CaptainGrosCHEH"
VIAddVersionKey /LANG=1036 "FileDescription" "Installation d'${NOM}"
VIAddVersionKey /LANG=1036 "LegalCopyright" "Licence MIT"

!define MUI_ICON "..\launcher.ico"
!define MUI_UNICON "..\launcher.ico"
!define MUI_WELCOMEFINISHPAGE_BITMAP "cote.bmp"
!define MUI_ABORTWARNING
!define MUI_COMPONENTSPAGE_SMALLDESC
!define MUI_PAGE_HEADER_TEXT "Installer ${NOM} ${VERSION}"
!define MUI_PAGE_HEADER_SUBTEXT "Choisissez, puis cliquez sur Installer."
!define MUI_COMPONENTSPAGE_TEXT_TOP "Vos chronos et vos réglages sont gardés si le launcher est déjà installé."
!insertmacro MUI_PAGE_COMPONENTS
!insertmacro MUI_PAGE_INSTFILES
!define MUI_FINISHPAGE_TITLE "C'est installé"
!define MUI_FINISHPAGE_TEXT "Le launcher est dans le menu Démarrer."
!define MUI_FINISHPAGE_RUN "$INSTDIR\${EXE}"
!define MUI_FINISHPAGE_RUN_TEXT "Ouvrir ${NOM}"
!define MUI_PAGE_CUSTOMFUNCTION_SHOW MontrerFin
!insertmacro MUI_PAGE_FINISH
!insertmacro MUI_UNPAGE_CONFIRM
!insertmacro MUI_UNPAGE_INSTFILES
!insertmacro MUI_LANGUAGE "French"

Var Pwsh

!macro CHERCHER_PWSH
  StrCpy $Pwsh ""
  ${If} ${FileExists} "$PROGRAMFILES64\PowerShell\7\pwsh.exe"
    StrCpy $Pwsh "$PROGRAMFILES64\PowerShell\7\pwsh.exe"
  ${Else}
    SetRegView 64
    ReadRegStr $0 HKLM "SOFTWARE\Microsoft\Windows\CurrentVersion\App Paths\pwsh.exe" ""
    SetRegView lastused
    ${If} $0 != ""
    ${AndIf} ${FileExists} "$0"
      StrCpy $Pwsh $0
    ${ElseIf} ${FileExists} "$LOCALAPPDATA\Microsoft\WindowsApps\pwsh.exe"
      StrCpy $Pwsh "$LOCALAPPDATA\Microsoft\WindowsApps\pwsh.exe"
    ${EndIf}
  ${EndIf}
!macroend

; Le launcher ouvert : on lui demande de finir, sans jamais le couper de force. $1 = 1 : il est fermé
!macro FERMER un
Function ${un}Ouvert
  System::Call 'kernel32::OpenMutexW(i 0x100000, i 0, w "ACRSimpleLauncher") p .r0'
  StrCpy $1 1
  ${If} $0 P<> 0
    System::Call 'kernel32::CloseHandle(p r0)'
    StrCpy $1 0
  ${EndIf}
FunctionEnd
Function ${un}Fermer
  Call ${un}Ouvert
  ${If} $1 == 1
    Return
  ${EndIf}
  MessageBox MB_OKCANCEL|MB_ICONINFORMATION "Le launcher est ouvert : il va être fermé.$\n$\nSi vous êtes en pleine spéciale, terminez-la d'abord : son temps serait perdu." /SD IDOK IDOK +2
  Abort "Annulé : rien n'a été changé."
  encore:
  FileOpen $2 "${DONNEES}\arreter" w
  FileClose $2
  StrCpy $3 0
  ${Do}
    Sleep 500
    Call ${un}Ouvert
    IntOp $3 $3 + 1
    ${If} $1 == 1
    ${OrIf} $3 > 30
      ${ExitDo}
    ${EndIf}
  ${Loop}
  Delete "${DONNEES}\arreter"
  ${If} $1 == 0
    MessageBox MB_RETRYCANCEL|MB_ICONEXCLAMATION "Le launcher tourne encore.$\n$\nFermez sa fenêtre et le jeu, attendez 3 minutes, puis réessayez." /SD IDCANCEL IDRETRY encore
    Abort "Le launcher tourne encore : rien n'a été changé."
  ${EndIf}
FunctionEnd
!macroend
!insertmacro FERMER ""
!insertmacro FERMER "un."

Section "${NOM}" SecLauncher
  SectionIn RO
  Call Fermer
  CreateDirectory "$INSTDIR"
  SetOutPath "$INSTDIR"
  File "..\${EXE}"
  File "..\launcher.ps1"
  File "..\launcher.cs"
  File "..\launcher.ico"
  File "..\voitures.json"
  File "..\speciales-jeu.json"
  File "..\version.txt"
  File "..\LISEZ-MOI.txt"
  File "..\LICENCES-TIERCES.txt"
  SetOutPath "$INSTDIR\web"
  File "..\web\*.*"
  SetOutPath "$INSTDIR"
  WriteUninstaller "$INSTDIR\Desinstaller.exe"
  CreateShortcut "$SMPROGRAMS\${NOM}.lnk" "$INSTDIR\${EXE}"
  WriteRegStr HKCU "${CLE}" "DisplayName" "${NOM}"
  WriteRegStr HKCU "${CLE}" "DisplayVersion" "${VERSION}"
  WriteRegStr HKCU "${CLE}" "Publisher" "CaptainGrosCHEH"
  WriteRegStr HKCU "${CLE}" "DisplayIcon" "$INSTDIR\${EXE}"
  WriteRegStr HKCU "${CLE}" "InstallLocation" "$INSTDIR"
  WriteRegStr HKCU "${CLE}" "URLInfoAbout" "${PAGE}"
  WriteRegStr HKCU "${CLE}" "UninstallString" '"$INSTDIR\Desinstaller.exe"'
  WriteRegStr HKCU "${CLE}" "QuietUninstallString" '"$INSTDIR\Desinstaller.exe" /S'
  WriteRegDWORD HKCU "${CLE}" "NoModify" 1
  WriteRegDWORD HKCU "${CLE}" "NoRepair" 1
  ${GetSize} "$INSTDIR" "/S=0K" $0 $1 $2
  WriteRegDWORD HKCU "${CLE}" "EstimatedSize" $0
SectionEnd

Section "Raccourci sur le bureau" SecBureau
  CreateShortcut "$DESKTOP\${NOM}.lnk" "$INSTDIR\${EXE}"
SectionEnd

Section "PowerShell 7" SecPwsh
  InitPluginsDir
  SetOutPath "$PLUGINSDIR"
  File "powershell7.ps1"
  SetOutPath "$INSTDIR"
  DetailPrint "PowerShell 7 : cela peut prendre quelques minutes."
  ${DisableX64FSRedirection}
  nsExec::ExecToLog '"$WINDIR\System32\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -ExecutionPolicy Bypass -File "$PLUGINSDIR\powershell7.ps1"'
  Pop $0
  ${EnableX64FSRedirection}
SectionEnd

LangString DescLauncher ${LANG_FRENCH} "Le launcher, avec son raccourci dans le menu Démarrer. Il se retire depuis les applications de Windows."
LangString DescBureau ${LANG_FRENCH} "Un raccourci sur le bureau."
LangString DescPwsh ${LANG_FRENCH} "Nécessaire au launcher et au générateur. Gratuit, téléchargé chez Microsoft (environ 110 Mo). Windows demandera votre accord."
!insertmacro MUI_FUNCTION_DESCRIPTION_BEGIN
  !insertmacro MUI_DESCRIPTION_TEXT ${SecLauncher} $(DescLauncher)
  !insertmacro MUI_DESCRIPTION_TEXT ${SecBureau} $(DescBureau)
  !insertmacro MUI_DESCRIPTION_TEXT ${SecPwsh} $(DescPwsh)
!insertmacro MUI_FUNCTION_DESCRIPTION_END

Function .onInit
  ${IfNot} ${RunningX64}
    MessageBox MB_ICONSTOP "Il faut un Windows 64 bits." /SD IDOK
    Abort
  ${EndIf}
  !insertmacro CHERCHER_PWSH
  ${If} $Pwsh != ""   ; déjà là : rien à cocher
    !insertmacro UnselectSection ${SecPwsh}
    !insertmacro SetSectionFlag ${SecPwsh} ${SF_RO}
    SectionSetText ${SecPwsh} "PowerShell 7 (déjà installé)"
  ${EndIf}
FunctionEnd
Function MontrerFin
  !insertmacro CHERCHER_PWSH
  ${If} $Pwsh == ""
    ${NSD_SetText} $mui.FinishPage.Title "Il manque PowerShell 7"
    ${NSD_SetText} $mui.FinishPage.Text "Le launcher est en place, mais il ne s'ouvrira pas sans PowerShell 7.$\r$\n$\r$\nRelancez cette installation avec « PowerShell 7 » coché et acceptez la demande de Windows."
    ${NSD_Uncheck} $mui.FinishPage.Run
    ShowWindow $mui.FinishPage.Run ${SW_HIDE}
  ${Else}
    ${NSD_SetText} $mui.FinishPage.Text "Le launcher est dans le menu Démarrer. Sa première ouverture prend quelques secondes."
  ${EndIf}
FunctionEnd

Section "Uninstall"
  Call un.Fermer
  ; seulement nos fichiers, un par un : jamais un dossier entier choisi à l'aveugle
  Delete "$INSTDIR\${EXE}"
  Delete "$INSTDIR\launcher.ps1"
  Delete "$INSTDIR\launcher.cs"
  Delete "$INSTDIR\launcher.ico"
  Delete "$INSTDIR\voitures.json"
  Delete "$INSTDIR\speciales-jeu.json"
  Delete "$INSTDIR\version.txt"
  Delete "$INSTDIR\LISEZ-MOI.txt"
  Delete "$INSTDIR\LICENCES-TIERCES.txt"
  Delete "$INSTDIR\web\index.html"
  Delete "$INSTDIR\web\app.js"
  Delete "$INSTDIR\web\style.css"
  Delete "$INSTDIR\web\icone.svg"
  RMDir "$INSTDIR\web"
  Delete "$INSTDIR\Desinstaller.exe"
  RMDir "$INSTDIR"
  Delete "$SMPROGRAMS\${NOM}.lnk"
  Delete "$DESKTOP\${NOM}.lnk"
  DeleteRegKey HKCU "${CLE}"
  ; ce qui se refait tout seul
  Delete "${DONNEES}\launcher-*.dll"
  Delete "${DONNEES}\instance.txt"
  RMDir /r "${DONNEES}\fenetre"
  RMDir /r "${DONNEES}\reception"
  RMDir /r "${DONNEES}\maj"
  ${If} ${FileExists} "${DONNEES}\*.*"
    MessageBox MB_YESNO|MB_ICONQUESTION|MB_DEFBUTTON2 "Garder ou effacer vos données ?$\n$\nOui : effacer aussi vos chronos, vos réglages et les copies de vos sauvegardes du jeu. C'est définitif.$\nNon : les garder, pour une prochaine installation." /SD IDNO IDNO garder
    RMDir /r "${DONNEES}"
    garder:
  ${EndIf}
SectionEnd
