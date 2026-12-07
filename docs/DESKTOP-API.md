# Ownswitch Desktop Softphone API

JSON API used by the **Ownswitch Softphone** (Windows). Base URL is your portal host over HTTPS.

Example: `https://opensips.vcdialler.com`

## Enable / disable

In the portal: **Settings → API**.

| State | Behaviour |
|---|---|
| **Enabled** (default) | Softphones can `POST /api/desktop/login` and use Bearer tokens |
| **Disabled** | Login returns HTTP 403; existing tokens are revoked and rejected |

When disabled, softphones cannot connect to this server until an admin enables the API again.

## Authentication

### Sign in

`POST /api/desktop/login`

```http
Content-Type: application/json
Accept: application/json

{
  "domain": "opensips.vcdialler.com",
  "login": "user@example.com",
  "password": "secret"
}
```

**Accepted credentials (either works):**

1. **Portal** username (`users.name`) or email + portal password  
2. **SIP user** username + SIP password (Dynamic account with saved password)

Success (`200`):

```json
{
  "ok": true,
  "token": "<hex bearer token>",
  "expires_days": 30,
  "domain": "opensips.vcdialler.com",
  "user": {
    "id": 1,
    "name": "…",
    "email": "…",
    "username": "…",
    "role": "customer_owner",
    "timezone": "system"
  },
  "menus": [{ "id": "dialer", "label": "Dialer" }],
  "sip_accounts": [{ "id": 9, "username": "1001" }],
  "preferred_sip_account_id": 9
}
```

Failure examples:

| HTTP | Meaning |
|---|---|
| 401 | Invalid login / password |
| 403 | API disabled in Settings → API |
| 422 | Missing domain / username / password |

### Authenticated calls

Send the token on every later request:

```http
Authorization: Bearer <token>
Accept: application/json
```

For the dialer engine page only, `?access_token=<token>` is also accepted (WebView).

`POST /api/desktop/logout` — revoke the current token.

## Endpoints

All paths are under `/api/desktop`. Unless noted, require Bearer auth and `desktop_api_enabled`.

| Method | Path | Description |
|---|---|---|
| POST | `/login` | Issue token (no Bearer) |
| POST | `/logout` | Revoke token |
| GET | `/me` | User, menus, SIP accounts, billing brief |
| GET | `/cdrs?page=1&per_page=50` | CDR list for the token’s tenant scope |
| GET | `/reports/summary` | Answered / ASR / ACD / charge summary |
| GET | `/billing` | Balance, credit limit, recent payments |
| POST | `/dialer/credentials` | Body: `{ "sip_account_id": 0 }` — SIP/WebRTC credentials for dialer |
| POST | `/dialer/history` | Recent dial destinations for an account |
| GET | `/dialer/engine` | HTML/JS dialer engine (WebView2); accepts `access_token` |

### Dialer credentials response (shape)

```json
{
  "ok": true,
  "sip_account_id": 9,
  "username": "1001",
  "password": "…",
  "domain": "opensips.vcdialler.com",
  "ws_url": "wss://opensips.vcdialler.com/sip-ws",
  "client_ip": "1.2.3.4",
  "webrtc_enabled": true,
  "caller_id_mode": "passthrough",
  "caller_id": "",
  "cli_forced": false
}
```

## Softphone client notes

- Domain field: hostname only (no `https://`).
- Use portal **or** SIP credentials as above.
- Keep the app updated; API errors are returned as JSON `{ "ok": false, "error": "…" }`.

## Security

- Tokens are random 32-byte hex values; only SHA-256 hashes are stored (`desktop_api_tokens`).
- Default lifetime: **30 days** (sliding last-used update).
- Disabling the API in Settings revokes **all** tokens immediately.
- CSRF does not apply to `/api/desktop/*` (Bearer auth, not cookie session).

## Related

- Windows build: `desktop/`
- Portal toggle: Settings → **API**
- In-portal help: Settings → Documentation → **Desktop Softphone API**
