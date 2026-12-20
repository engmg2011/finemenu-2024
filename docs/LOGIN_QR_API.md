# QR login: API guide

How a device signs in to a branch by scanning a QR code, and what changes for the dashboard and the apps.

Base URL: `https://api.menu-ai.net`

## What changed

| | Before | Now |
|---|---|---|
| App login | `GET` on the scanned URL | `POST` to the same URL |
| Opening the QR with a phone camera | Logged in and showed the token | Shows a "Scan this code from the app" page |
| Uses per QR | Unlimited | One |
| Lifetime | In practice, never expired | 15 minutes |
| Role (`type`) | Read from the URL | Chosen when the QR is created; ignored at login |
| Branch | Not checked | The QR only works for the branch it was created for |

The login response has the same fields as before.

## What each team needs to do

**Dashboard**
- Nothing is required for supervisor QR codes.
- To create a QR for another role, add `?type=` when creating it.
- Create a new QR for every device, because each one works once. A "New code" button is useful.

**Apps**
- Log in with `POST` instead of `GET`.
- Don't change `type` after scanning. It has no effect now.
- When login returns `400`, ask the user for a new QR code.
- Optional: let the app open the link from the phone camera ([see below](#opening-the-app-from-the-camera-optional)).

## 1. Create a QR code (dashboard)

```
GET /api/business/{businessId}/branches/{branchId}/create-login-qr
Authorization: Bearer <dashboard token>
Accept: application/json
```

| Query | Required | Values |
|---|---|---|
| `type` | No | `supervisor` (default), `cashier`, `kitchen`, `driver` |

**Response `200`:** the QR image as a data URI string, not JSON. Use it directly as an image source:

```
data:image/svg+xml;base64,PD94bWwg...
```

| Status | Meaning |
|---|---|
| `401` | Not logged in |
| `403` | The user isn't allowed to do this for the business |
| `404` | The branch doesn't belong to the business |
| `422` | Unknown `type` |

## 2. What the QR contains

A URL:

```
https://api.menu-ai.net/api/business/4/branches/7/login-qr?token=<token>&type=supervisor
```

Take the path and `token` from it. `type` is only there for old app versions.

## 3. Log in (app)

```
POST /api/business/{businessId}/branches/{branchId}/login-qr
Content-Type: application/json
Accept: application/json
```

```json
{
  "token": "<token from the QR>",
  "device_name": "front-desk-tablet",
  "onesignal_token": "<optional>"
}
```

| Field | Required | Notes |
|---|---|---|
| `token` | Yes | From the scanned URL |
| `device_name` | No | Use a unique name per device: logging in with a name already in use can replace that device's record. Generated when missing, and returned as `device.device_name` |
| `onesignal_token` | No | For push notifications |

Optional headers, saved with the device: `App-Version`, `App-Info`.

**Response `200`** (shortened):

```json
{
  "device": { "id": 10, "device_name": "front-desk-tablet", "type": "supervisor", "branch_id": 7 },
  "business": { "id": 4, "locales": [], "media": [], "branches": [] },
  "user": { "id": 20, "name": "main-supervisor", "type": "supervisor", "token": "<auth token>" },
  "branch_slug": "main",
  "message": "Logged in successfully"
}
```

Store `user.token` securely and send it as `Authorization: Bearer <token>` on later requests. Use `user.type` to know the device's role.

| Status | Message | What the app should do |
|---|---|---|
| `400` | `Invalid QR Login code` | The code is expired, already used, or for another branch. Ask for a new QR |
| `401` | `Invalid QR code` | `token` is missing. The scanned code isn't a login QR |
| `404` | | The business doesn't exist (some servers return `400`). Ask for a new QR |
| `429` | | More than 20 attempts in a minute from the same network. Wait and try again |

If the connection drops after sending, the code may already be used. If a retry returns `400`, ask for a new QR.

### Example (Flutter)

```dart
final scanned = Uri.parse(qrText);
final response = await http.post(
  scanned.replace(query: ''),
  headers: {'Content-Type': 'application/json', 'Accept': 'application/json'},
  body: jsonEncode({
    'token': scanned.queryParameters['token'],
    'device_name': deviceName,
  }),
);
```

Before sending, check that `scanned.host` is your API host and the path ends with `/login-qr`, so a different QR code can't send the app to another server.

## Old app versions

`GET` on the scanned URL still logs in for app versions that haven't been updated. The same rules apply: one use, 15 minutes, and the role set when the QR was created.

- These requests must **not** send `Accept: text/html`, or they get the browser page instead.
- Once every device is updated, the server sets `LOGIN_QR_ALLOW_GET=false`. After that, `GET` returns `405` with `Please update the app to log in`.

## Opening the app from the camera (optional)

With this set up, scanning with the phone camera opens the installed app instead of the browser page. The app then reads `token` from the link and sends the `POST` above. It only works for installed iOS and Android apps, not the web versions.

**The app team sends the backend:**
- iOS: Team ID and bundle ID, as `TEAMID.bundle.id`
- Android: package name and the SHA-256 fingerprint of the signing certificate
- App Store and Google Play links, shown as buttons on the browser page

**iOS:** add the Associated Domains entitlement `applinks:api.menu-ai.net`.

**Android:** add to the main activity:

```xml
<intent-filter android:autoVerify="true">
    <action android:name="android.intent.action.VIEW" />
    <category android:name="android.intent.category.DEFAULT" />
    <category android:name="android.intent.category.BROWSABLE" />
    <data android:scheme="https" android:host="api.menu-ai.net"
          android:pathPattern="/api/business/.*/branches/.*/login-qr" />
</intent-filter>
```

Once the server is configured, these URLs return the app IDs. Until then they return `404`:
- `https://api.menu-ai.net/.well-known/apple-app-site-association`
- `https://api.menu-ai.net/.well-known/assetlinks.json`

## Server setup

1. Run `php artisan migrate`. QR codes created before this stop working.
2. Set these in `.env`, then run `php artisan config:cache` if the config is cached:

| Variable | Default | Purpose |
|---|---|---|
| `LOGIN_QR_TTL_MINUTES` | `15` | How long a QR code works |
| `LOGIN_QR_ALLOW_GET` | `true` | Let old app versions log in with `GET` |
| `LOGIN_QR_IOS_STORE_URL` | empty | App Store button on the browser page |
| `LOGIN_QR_ANDROID_STORE_URL` | empty | Google Play button on the browser page |
| `LOGIN_QR_IOS_APP_IDS` | empty | `TEAMID.bundle.id`, comma separated |
| `LOGIN_QR_ANDROID_APPS` | empty | `package.name=SHA256`, comma separated. Repeat a package for more fingerprints |
