; Inno Setup script — Ownswitch Softphone
; Compile with: ISCC.exe Ownswitch.iss
; Expects published files in ..\dist\OwnswitchSoftphone\

#define MyAppName "Ownswitch Softphone"
#define MyAppVersion "1.0.0"
#define MyAppPublisher "Ownswitch"
#define MyAppExeName "OwnswitchSoftphone.exe"

[Setup]
AppId={{A7C3E2B1-9F44-4D18-9C2E-OWN SWITCHSOFT01}
AppName={#MyAppName}
AppVersion={#MyAppVersion}
AppPublisher={#MyAppPublisher}
DefaultDirName={autopf}\Ownswitch Softphone
DefaultGroupName={#MyAppName}
DisableProgramGroupPage=yes
OutputDir=..\dist
OutputBaseFilename=OwnswitchSetup
Compression=lzma
SolidCompression=yes
WizardStyle=modern
PrivilegesRequired=admin
ArchitecturesInstallIn64BitMode=x64compatible
SetupIconFile=
UninstallDisplayIcon={app}\{#MyAppExeName}

[Languages]
Name: "english"; MessagesFile: "compiler:Default.isl"

[Tasks]
Name: "desktopicon"; Description: "Create a &desktop shortcut"; GroupDescription: "Additional icons:"
Name: "startup"; Description: "Start with Windows"; GroupDescription: "Startup:"; Flags: unchecked

[Files]
Source: "..\dist\OwnswitchSoftphone\*"; DestDir: "{app}"; Flags: ignoreversion recursesubdirs createallsubdirs

[Icons]
Name: "{group}\{#MyAppName}"; Filename: "{app}\{#MyAppExeName}"
Name: "{autodesktop}\{#MyAppName}"; Filename: "{app}\{#MyAppExeName}"; Tasks: desktopicon
Name: "{userstartup}\{#MyAppName}"; Filename: "{app}\{#MyAppExeName}"; Tasks: startup

[Run]
Filename: "{app}\{#MyAppExeName}"; Description: "Launch Ownswitch Softphone"; Flags: nowait postinstall skipifsilent

[Code]
function InitializeSetup(): Boolean;
begin
  Result := True;
  MsgBox('Ownswitch Softphone requires Microsoft Edge WebView2 Runtime (usually already installed on Windows 10/11).', mbInformation, MB_OK);
end;
