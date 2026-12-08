; Builds Telemetry-Setup.exe from the packaged app (Inno Setup 6).
; Used by .github/workflows/desktop-release.yml:  iscc /DAppVersion=10.7.0 desktop\build\installer.iss
#ifndef AppVersion
  #define AppVersion "0.0.0"
#endif

[Setup]
AppId={{6F0B6C1E-6C0B-4E2B-9A53-3C7E2B1D7A10}
AppName=Telemetry
AppVersion={#AppVersion}
AppPublisher=Kenneth Erickson
DefaultDirName={autopf}\Telemetry
DefaultGroupName=Telemetry
DisableProgramGroupPage=yes
; Installs for the current user without asking for an administrator password; the first screen offers "for all users" instead.
PrivilegesRequired=lowest
PrivilegesRequiredOverridesAllowed=dialog
ArchitecturesAllowed=x64compatible
ArchitecturesInstallIn64BitMode=x64compatible
OutputDir=..\dist
OutputBaseFilename=Telemetry-Setup
SetupIconFile=icon.ico
UninstallDisplayIcon={app}\Telemetry.exe
UninstallDisplayName=Telemetry
Compression=lzma2
SolidCompression=yes
WizardStyle=modern
CloseApplications=yes

[Tasks]
Name: "desktopicon"; Description: "Put a shortcut on the Desktop"; GroupDescription: "Shortcuts:"

[Files]
Source: "..\dist\Telemetry-win32-x64\*"; DestDir: "{app}"; Flags: recursesubdirs createallsubdirs ignoreversion

[Icons]
Name: "{autoprograms}\Telemetry"; Filename: "{app}\Telemetry.exe"
Name: "{autodesktop}\Telemetry"; Filename: "{app}\Telemetry.exe"; Tasks: desktopicon

[Run]
Filename: "{app}\Telemetry.exe"; Description: "Open Telemetry"; Flags: nowait postinstall skipifsilent
; The app's own updater runs this installer silently with /relaunch=1, and wants the new copy opened afterwards.
Filename: "{app}\Telemetry.exe"; Flags: nowait; Check: RelaunchAsked

; Schedules and the library live in %APPDATA%\Telemetry and are left alone on uninstall.

[Code]
function RelaunchAsked: Boolean;
begin
  Result := ExpandConstant('{param:relaunch|0}') = '1';
end;
