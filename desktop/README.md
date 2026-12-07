# Ownswitch Softphone (Windows)

Installable Windows softphone for Ownswitch — **not a browser wrapper**.

## What users get

1. Install on their PC (`OwnswitchSetup.exe` or PowerShell installer)
2. **Sign-in screen**: Domain + Username/Email + Password
3. Native menus after login: **Dialer**, **CDR**, **Reports**, **Billing**, **Settings**
4. Softphone dial pad with WebRTC calling (same OpenSIPS/WSS stack as the webphone)
5. System tray, minimize-to-tray, Windows balloon notifications (incoming / registration)

## Requirements

- Windows 10/11 x64
- [.NET 8 SDK](https://dotnet.microsoft.com/download/dotnet/8.0) (developers)
- [WebView2 Runtime](https://developer.microsoft.com/microsoft-edge/webview2/) (usually preinstalled)
- Optional: [Inno Setup 6](https://jrsoftware.org/isinfo.php) to build `OwnswitchSetup.exe`

## Portal APIs (server)

The softphone talks to:

| Method | Path |
|--------|------|
| POST | `/api/desktop/login` |
| POST | `/api/desktop/logout` |
| GET  | `/api/desktop/me` |
| GET  | `/api/desktop/cdrs` |
| GET  | `/api/desktop/reports/summary` |
| GET  | `/api/desktop/billing` |
| POST | `/api/desktop/dialer/credentials` |
| GET  | `/api/desktop/dialer/engine` |

Auth: `Authorization: Bearer <token>` (issued at login). Migration: `database/migrations/079_desktop_api_tokens.sql`.

## Build / publish

```powershell
cd desktop
.\publish.ps1
```

Outputs under `desktop/dist/`:

- `OwnswitchSoftphone\` — runnable app folder (`OwnswitchSoftphone.exe`)
- `OwnswitchSoftphone-win-x64.zip` — portable zip
- `OwnswitchSetup.exe` — if Inno Setup is installed
- otherwise `Install-OwnswitchSoftphone.ps1` — run as Administrator next to the extracted folder

## Dev run

```powershell
cd desktop\OwnswitchDesktop
dotnet run -c Release
```

Default domain suggestion: `opensips.vcdialler.com`
