#!/bin/bash
# Fabrique les programmes, sous Linux : apt install nsis gcc-mingw-w64-x86-64
set -e; cd "$(dirname "$0")"; V=$(tr -d '\r\n ' < ../version.txt); T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
x86_64-w64-mingw32-windres -DV1=${V%%.*} -DV2=${V##*.} -DVTEXTE="\\\"$V\\\"" lanceur.rc -o "$T/r.o"
x86_64-w64-mingw32-gcc -Os -s -Wall -municode -mwindows -static -finput-charset=UTF-8 lanceur.c "$T/r.o" -o "../ACR Simple Launcher.exe" -lshlwapi -lshell32 -ladvapi32
makensis -V2 -INPUTCHARSET UTF8 -DVERSION="$V" -DSORTIE="../ACR-Simple-Launcher-Installation.exe" "-X!uninstfinalize 'cp \"%1\" ../Desinstaller.exe'" installation.nsi
ls -l ../*.exe
