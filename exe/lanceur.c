// ACR Simple Launcher.exe : trouve PowerShell 7 et démarre launcher.ps1, sans fenêtre noire.
#include <windows.h>
#include <shellapi.h>
#include <shlwapi.h>
#include <stdio.h>
#define TITRE L"ACR Simple Launcher"
#define PLACE 2048
static BOOL la(const wchar_t *f) { return GetFileAttributesW(f) != INVALID_FILE_ATTRIBUTES; }
static BOOL variable(const wchar_t *nom, const wchar_t *suite, wchar_t *f)
{
    wchar_t v[PLACE]; DWORD n = GetEnvironmentVariableW(nom, v, PLACE); if (n == 0 || n >= PLACE) return FALSE;
    if (_snwprintf(f, PLACE, L"%ls%ls", v, suite) < 0) return FALSE;
    f[PLACE - 1] = 0; return la(f);
}
// jamais le dossier courant ni le PATH : un faux pwsh.exe pourrait y attendre
static BOOL trouver(wchar_t *f)
{
    if (variable(L"ProgramW6432", L"\\PowerShell\\7\\pwsh.exe", f) || variable(L"ProgramFiles", L"\\PowerShell\\7\\pwsh.exe", f)) return TRUE;
    DWORD n = PLACE * sizeof(wchar_t);
    if (RegGetValueW(HKEY_LOCAL_MACHINE, L"SOFTWARE\\Microsoft\\Windows\\CurrentVersion\\App Paths\\pwsh.exe", NULL, RRF_RT_REG_SZ | RRF_SUBKEY_WOW6464KEY, NULL, f, &n) == ERROR_SUCCESS && la(f)) return TRUE;
    return variable(L"LOCALAPPDATA", L"\\Microsoft\\WindowsApps\\pwsh.exe", f);   // celui du Microsoft Store
}
int WINAPI wWinMain(HINSTANCE i, HINSTANCE avant, PWSTR arguments, int montrer)
{
    static wchar_t ici[PLACE], script[PLACE], pwsh[PLACE], ligne[3 * PLACE];
    DWORD n = GetModuleFileNameW(NULL, ici, PLACE); if (n == 0 || n >= PLACE) return 1;
    PathRemoveFileSpecW(ici); _snwprintf(script, PLACE - 1, L"%ls\\launcher.ps1", ici);
    if (!la(script)) { MessageBoxW(NULL, L"Des fichiers du launcher manquent. Relancez son installation.", TITRE, MB_ICONWARNING); return 1; }
    if (!trouver(pwsh))
    {
        if (MessageBoxW(NULL, L"Il manque PowerShell 7, un composant gratuit de Microsoft.\n\nRelancez l'installation d'ACR Simple Launcher et laissez « PowerShell 7 » coché.\n\nOuvrir la page de téléchargement ?", TITRE, MB_YESNO | MB_ICONWARNING) == IDYES)
            ShellExecuteW(NULL, L"open", L"https://github.com/CaptainGrosCHEH/ACRSimpleLauncher#installer", NULL, NULL, SW_SHOWNORMAL);
        return 1;
    }
    _snwprintf(ligne, 3 * PLACE - 1, L"\"%ls\" -NoLogo -NoProfile -ExecutionPolicy Bypass -File \"%ls\"", pwsh, script);
    STARTUPINFOW s = { sizeof s }; PROCESS_INFORMATION p;
    if (!CreateProcessW(pwsh, ligne, NULL, NULL, FALSE, CREATE_NO_WINDOW, NULL, ici, &s, &p)) { MessageBoxW(NULL, L"PowerShell 7 n'a pas démarré. Réinstallez-le, puis réessayez.", TITRE, MB_ICONWARNING); return 1; }
    AllowSetForegroundWindow(p.dwProcessId); CloseHandle(p.hThread); CloseHandle(p.hProcess); return 0;
}
