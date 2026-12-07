# Ownswitch Desktop (Windows)

Native Windows client for the Ownswitch portal. Embeds Dialer, CDR, Reports, and Billing in a desktop shell using Microsoft Edge WebView2.

## Requirements

- Windows 10/11 x64
- [.NET 8 SDK](https://dotnet.microsoft.com/download/dotnet/8.0) (to build)
- [WebView2 Runtime](https://developer.microsoft.com/microsoft-edge/webview2/) (usually already installed with Edge)

## Run (dev)

```powershell
cd desktop\OwnswitchDesktop
dotnet restore
dotnet run
```

Default portal URL: `https://opensips.vcdialler.com`  
Change it under **Settings** in the left rail (saved to `%AppData%\OwnswitchDesktop\settings.json`).

## Publish Release (self-contained)

```powershell
cd desktop
.\publish.ps1
```

Output folder: `desktop\dist\OwnswitchDesktop\`  
Zip (if created): `desktop\dist\OwnswitchDesktop-win-x64.zip`

Distribute the folder (or zip). Users run `OwnswitchDesktop.exe`, log in with their portal account, then use **Dialer** to place calls.

## Features

| Nav item | Portal path |
|----------|-------------|
| Dialer   | `/web-dialer` |
| CDR      | `/cdrs` |
| Reports  | `/reports/latest-cdr` |
| Billing  | `/billing/redeem-voucher` |
| Home     | `/` |

Login cookies persist in `%AppData%\OwnswitchDesktop\WebView2`. Microphone access is allowed automatically for the dialer (WebRTC).
