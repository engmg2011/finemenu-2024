# FineMenu SaaS — Front-end guide

What changed in the API for the SaaS release (branch `saas`): self-service sign-up with a trial,
plans and PayPal billing, plan limits, business suspension, safer business configuration, and
stricter access between businesses.

Import **`FineMenu-SaaS.postman_collection.json`** (same folder) into Postman. Every request has a
description and real example responses recorded from the backend.

---

## 1. Basics

| | |
|---|---|
| Base URL | `https://<api-host>/api` |
| Auth | `Authorization: Bearer <token>` (Sanctum token from login / register) |
| Always send | `Accept: application/json` (otherwise errors may come back as HTML redirects) |
| Dates | ISO 8601, UTC: `2026-12-22T10:00:00.000000Z` |
| Money | `price` is a **string** with 3 decimals (`"19.000"`) plus `currency` (`USD`) |
| Validation errors | `422 {message, errors: {field: [..]}}`; **sign-up routes use 400** with the same shape |

Postman variables: `base_url`, `token` (owner/staff), `admin_token` (platform admin), `business_id`,
`branch_id`, `plan_id`.

---

## 2. Error codes to handle globally

Add one response interceptor for these. All are HTTP **403** with a JSON `code`:

| `code` | Extra fields | Meaning | Suggested UI |
|---|---|---|---|
| `plan_limit_reached` | `limit_key`, `limit`, `used` | Adding one more branch / staff / item is over the plan | "Your plan allows 3 branches. Upgrade" → billing page |
| `plan_feature_unavailable` | `feature` | The module isn't in the plan | Hide the module in the menu; on hit show "Not in your plan. Upgrade" |
| `business_suspended` | — | The business is suspended (by an admin or for not paying) | Dashboard: banner + link to billing. Customer apps: "This business is currently unavailable" |
| `business_closed` | — | The business is closed (staff routes) | Dashboard: "This business is closed", sign out |

Also:

* **404** on a public / customer route = the business is closed or doesn't exist.
* **404** for any record id that belongs to another business. Before this release some of these
  returned **500** or, worse, the other business's data.

---

## 3. Sign-up (business owner)

1. `POST /auth/send-code` `{phone}` or `{email}` sends a code.
2. `POST /auth/register`:

```json
{
  "name": "Ahmed Ali", "phone": "96550001001", "code": "123456",
  "password": "secret-123", "password_confirmation": "secret-123",
  "businessName": "Sea View", "businessType": "chalet"
}
```

* `businessName` + `businessType` together create an **owner with a business**. Send neither for a
  customer account. Sending only one is now an error (it used to create a plain user silently).
* `businessType` must be one of `GET /business-types`.
* `businessName`: 2–100 characters, with at least one letter or digit.
* Everything is created in one go (user, business, first menu and branch, permissions, token). A
  failure leaves no half-created account, so the user can simply retry.
* The response is the user plus `token` and `business_id`. The business starts on a **14-day
  trial** (`business_status: "trial"`).
* Slugs are unique: a second "Sea View" becomes `sea-view-2`. The first menu and branch use the
  same slug as the business.
* Phone-only users get a placeholder email `{phone}@{APP_DOMAIN}`. **Don't show it** as the
  user's email.

---

## 4. Billing page (owner dashboard)

### 4.1 Pricing table — `GET /plans` (public)

```json
[{ "id": 2, "slug": "pro", "name": "Pro", "price": "19.000", "currency": "USD", "interval": "month",
   "limits": { "branches": 3, "staff": 10, "items": 500 },
   "features": ["orders", "reservations", "coupons"], "is_public": true, "is_active": true }]
```

* `limits`: a missing key or `null` = unlimited.
* `features`: `null` = all modules. Modules: `reservations`, `orders`, `coupons`,
  `landing_pages`, `diet_plans`.
* Use `slug` (not `id`) when buying.

### 4.2 Current plan — `GET /business/{id}/subscription`

Needs Business → Read. Drives the billing page, the warning banner and the "Add" buttons.

```json
{
  "business_status": "active",
  "subscription": {
    "status": "canceled",
    "plan": { "slug": "pro", "name": "Pro", "...": "..." },
    "trial_ends_at": null,
    "current_period_end": "2027-01-08T10:00:00.000000Z",
    "ends_at": "2027-01-08T10:00:00.000000Z",
    "canceled_at": "2026-12-08T10:00:00.000000Z",
    "past_due_at": null
  },
  "coverage": { "state": "grace", "lapses_at": "2027-01-08T10:00:00.000000Z", "suspends_at": "2027-01-15T10:00:00.000000Z" },
  "usage": { "branches": { "limit": 3, "used": 3 }, "staff": { "limit": 10, "used": 0 }, "items": { "limit": 500, "used": 0 } }
}
```

| Field | Values / meaning |
|---|---|
| `business_status` | `trial`, `active`, `suspended`, `closed` |
| `subscription.status` | `trialing`, `active`, `past_due` (a payment failed), `canceled` (won't renew) |
| `subscription.plan` | `null` on a trial without a trial plan: no limits |
| `subscription.ends_at` | When the trial or paid period ends. `null` = renews automatically or never ends |
| `coverage.state` | `covered`, `grace`, `lapsed` (see 4.5) |
| `coverage.suspends_at` | When the business will be suspended if nothing is paid |
| `usage.*` | `{limit, used}`. Disable "Add branch / item / staff" when `used >= limit` (`limit: null` = unlimited) |

`subscription` is `null` only for businesses that billing doesn't manage.

What to show:

| Situation | How to detect | Show |
|---|---|---|
| On trial | `subscription.status == "trialing"` | "Trial ends on `ends_at`" + Choose a plan |
| Paying | `status == "active"` | Plan, next renewal `ends_at`, **Cancel** button |
| Payment failed | `status == "past_due"` | "Your last payment failed": Pay / choose a plan |
| Cancelled | `status == "canceled"` and `coverage.state == "covered"` | "Your plan ends on `ends_at`": Choose a plan |
| Grace period | `coverage.state == "grace"` | **Warning banner on every page**: "Will be suspended on `suspends_at`" |
| Suspended for not paying | `coverage.state == "lapsed"` / `business_status == "suspended"` | Blocking banner: Pay to restore |

### 4.3 Pay — `POST /business/{id}/subscription/checkout`

Needs Business → Update (owner). Body: `{"plan": "pro"}` (optional `"provider": "paypal"`).

```json
{ "approve_url": "https://www.sandbox.paypal.com/webapps/billing/subscriptions?ba_token=..." }
```

1. Redirect the browser (same tab) to `approve_url`.
2. The owner approves at PayPal. PayPal sends them to the backend, which redirects to the
   dashboard billing page set in `SAAS_BILLING_RETURN_URL`, with `?billing=`:
   * `success`: paid, the new plan is active.
   * `pending`: PayPal hasn't confirmed yet. Show "Processing…" and poll
     `GET /subscription` every few seconds (up to ~1 minute).
   * `canceled`: the owner backed out at PayPal.
   * `unknown`: no matching checkout. Re-fetch the subscription.
3. Always re-read `GET /subscription` on that page. Don't trust the query string alone.

Notes:

* The current plan doesn't change until PayPal confirms. An abandoned checkout changes nothing.
* To change plans, call checkout with the new plan. Once it's paid, the old PayPal subscription is
  cancelled automatically.
* Errors:
  * `422`: plan not available or not payable with PayPal.
  * `403`: not allowed.
  * `502`: PayPal is unreachable. Show "Try again later".
* Checkout works while the business is suspended.

### 4.4 Cancel — `POST /business/{id}/subscription/cancel`

Body (optional): `{"reason": "Too expensive"}`. Response: `{"status": "canceled", "ends_at": "..."}`.
The plan stays until `ends_at`. Confirm with the user first ("Your plan stays active until …").
`422` = there's no paid subscription to cancel.

### 4.5 What happens when coverage ends

```
trial / paid period ──► ends_at ──► grace (7 days) ──► suspends_at ──► suspended
        covered                       grace                             lapsed
```

* Coverage ends when a trial ends, a payment fails, or a cancelled period runs out.
* The business keeps working for **7 days** (`coverage.state = "grace"`).
* After that, a daily job suspends it:
  * public and customer pages return 403 `business_suspended`;
  * staff can still **read**, and can **pay**;
  * all other writes are blocked.
* Paying lifts the suspension **immediately**: on return from PayPal, or when an admin adds a plan.
* The owner gets reminders by email, or by SMS when they have no email:
  * 3 days before the end;
  * when the grace period starts;
  * 1 day before suspension;
  * on suspension.

  Every link points to the billing page.
* PayPal renews paying subscriptions automatically, so they never get "ending" reminders.

---

## 5. Plan limits and modules

| Route | Limit |
|---|---|
| `POST /business/{id}/branches` | `branches` |
| `POST /business/{id}/items` | `items` |
| `POST /business/{id}/users` with `is_employee` or `dashboard_access` | `staff` |
| `POST /business/{id}/users/{userId}` with `is_employee: true` (customer → staff) | `staff` |

* The owner and customers don't count as staff. Edits are never limited.
* Modules outside the plan return `plan_feature_unavailable` on **every** route of that module,
  staff and public alike. The module is the URL segment:

  | URL segment | Module |
  |---|---|
  | `reservations` | `reservations` |
  | `orders` | `orders` |
  | `coupons` | `coupons` |
  | `landing-pages` | `landing_pages` |
  | `diet-plans`, `diet-plan-subscriptions` | `diet_plans` |

* Use `plan.features` from `GET /subscription` to hide menu entries up front. `null` = all
  modules.
* Platform admins are never limited.

---

## 6. Business configuration — `GET` / `POST /business/{id}/config`

**Before:** this route was public and returned **every** key, including OneSignal secret keys.

**Now:**

* **Without a token**, or without Settings → Read: only the public keys.
* **Staff with Settings → Read**: all keys. Secrets are masked as `********` + the last 4
  characters.
* **Writing** needs Settings → Update. Only these keys are accepted, each validated:

| Key | Public | Value |
|---|---|---|
| `timezone` | yes | Timezone (`Asia/Kuwait`) |
| `RESERVATIONS_MARGIN` | yes | Seconds, 0–604800 |
| `ALLOW_RESERVATION_MARGIN`, `is24Mode` | yes | `true` / `false`, returned as `"1"` / `"0"` |
| `check_in_at`, `check_out_at` | yes | Time, 24-hour (`14:00`) |
| `HOTEL_WEEKEND_NIGHTS` | yes | Days of the week, 0 = Sunday (`4,5`) |
| `QR_ONESIGNAL_APP_ID`, `ORDERS_ONESIGNAL_APP_ID` | yes | String ≤ 64 |
| `QR_ONESIGNAL_REST_API_KEY`, `QR_ONESIGNAL_USER_AUTH_KEY`, `ORDERS_ONESIGNAL_REST_API_KEY`, `ORDERS_ONESIGNAL_USER_AUTH_KEY` | no (secret, masked) | String ≤ 255 |

```json
{ "configurations": [ { "key": "timezone", "value": "Asia/Kuwait" },
                      { "key": "QR_ONESIGNAL_REST_API_KEY", "value": "********1234" },
                      { "key": "ORDERS_ONESIGNAL_APP_ID", "value": null } ] }
```

* `null` removes a key.
* Posting a **masked value back unchanged keeps the stored secret**. A settings form can post all
  fields; only re-typed secrets change.
* One invalid item rejects the whole request: `422` with `errors["configurations.N.key|value"]`.
* Values come back as strings (`"3600"`).
* The QR and orders apps must read secrets from the staff view. Public pages only get app ids and
  timezone.

---

## 7. Business status (admin and billing)

| Status | Public / customer routes | Staff dashboard |
|---|---|---|
| `trial`, `active` | normal | normal |
| `suspended` | 403 `business_suspended` | Reads OK. Writes 403 `business_suspended`. Billing routes OK |
| `closed` | 404 | 403 `business_closed` |

Suspended and closed businesses are no longer in the public business list
(`GET /webapp/business`).

---

## 8. Platform admin panel

All routes need the platform **admin** role. Others get 403. The role is granted on the server only:
`php artisan app:grant-platform-admin user@example.com` (add `--revoke` to remove it). There is no API for it.

**Is the logged-in user an admin?** Read `is_admin` (`true` / `false`). It is in the response of:

* `POST /auth/login`
* `GET /user`
* `GET /users/info`
* `POST /auth/register` (always `false`)

Use it to show or hide the admin panel. It is a UI hint only: every admin route checks the role on
the server. A user who is made admin while logged in sees `is_admin: true` on the next
`GET /user`, with no need to log in again.

| Method & path | Purpose |
|---|---|
| `GET /admin/plans` | All plans (including private / inactive, with `provider_ids`) |
| `POST /admin/plans` | Create a plan |
| `POST /admin/plans/{id}` | Update a plan (send only changed fields). Plans are never deleted: set `is_active: false` |
| `GET /admin/businesses/{id}/status` | `{status, reason, changed_at, by_billing}` |
| `POST /admin/businesses/{id}/status` | `{status: trial\|active\|suspended\|closed, reason}` |
| `GET /admin/businesses/{id}/subscriptions` | Subscription history, newest first |
| `POST /admin/businesses/{id}/subscriptions` | Give a plan by hand: `{plan, status, trial_ends_at?, current_period_end?}` |
| `GET /business` | **Every** business, newest first, paginated (`?per-page=` up to 100). Filters: `?status=`, `?type=`, `?search=` (name or slug) |
| `GET /business/{id}` | One business |
| `POST /business` | Create a business |
| `POST /business/{id}` | Update a business (its owner `user_id` can't be changed) |
| `POST /business/{id}/delete` | Delete a business |
| `GET /purge-cache` | Clear all cached public pages |

Plan fields:

* `slug`: `a-z0-9-`.
* `limits`: keys `branches`, `staff`, `items`.
* `features`: from the module list.
* `is_public`: shown on the pricing page.
* `is_active`: can be bought.
* `provider_ids.paypal`: the PayPal billing plan id.

Business status:

* `by_billing: true` means billing suspended the business and will lift the suspension when it pays.
* When an admin sets the status, the admin owns it. Billing never lifts it.
* Giving a plan by hand reactivates a billing-suspended business immediately.

---

## 9. Changes to existing endpoints (check your app)

**Removed**

| Route | Use instead |
|---|---|
| `GET /business/{id}/` (public list of a business's users, with emails and phones) | `GET /business/{id}/employees` (id, name, photo only) |
| `GET /business/{id}/branches/{branchId}/` (public user list) | That path now reaches the authenticated **branch details** route again, which the old public route had been hiding |
| `GET /business/{id}/branches/{branchId}/kitchen/orders` and `.../kitchen/business/{id}` | — (both were broken) |

**Now admin-only** (were open to owners or to everyone):

* `GET /business`, `GET /business/{id}`, `POST /business`, `POST /business/{id}`, `POST /business/{id}/delete`
  and `GET /business/{id}/delete`. Owners and staff get **403**: they can no longer list, create, show,
  edit or delete businesses through these routes. Their own business still comes with login and
  `GET /users/info`, and all `/business/{id}/...` dashboard routes (menus, branches, items, ...) work
  as before. Customer apps keep using the public `GET /webapp/business`.
  Before, `GET /business` listed the caller's own businesses; for admins it now lists all of them.
* `/packages/*` and `/subscriptions/*` (old platform packages, unrelated to the new plans)
* `/settings` (generic)
* `/send`, `/sendOS`
* `/purge-cache`

**Stricter**

| Area | Change |
|---|---|
| Records of another business | **404** everywhere (by id, in lists, on update and delete) |
| User update | Users edit their own name, email, phone, currency and password. Managers can also set `is_employee`. `business_id`, `dashboard_access`, verification dates and `registration_source` are ignored in the request. Only the owner edits the owner's or an admin's account. Users of another business → 404 |
| QR login (`POST /business/{id}/branches/{branchId}/login-qr`) | Apps now log in with a **POST**; `GET` only works for old app versions. A QR works **once**, for **15 minutes**, for its own branch and role. Rate-limited to **20/minute**. Generating one needs permission to create users on that branch. See [LOGIN_QR_API.md](../LOGIN_QR_API.md). |
| QR sub-users | Get per-type branch permissions instead of a branch wildcard |
| Devices | `/devices` and `/users/{id}/devices` only show the caller's own devices |
| Orders, invoices, reservations | Showing one needs branch read permission and must belong to the URL's branch. The customer "my order / invoice / reservation" routes return 404 instead of 500 |
| Invoices | Can't be moved to another business or branch. References are 16 random characters |
| Contacts | Users only see and change their own |
| Pages (`/business/{id}/branches/{branchId}/pages/{pageId}`) | A page is only reachable through its own business and branch (others → 404). Updating no longer changes its business, branch or author |
| Media, settings, locales, coupon codes, landing-page widgets | Only reachable through a parent record of your business |
| Public branch menu (`/webapp/branches/{slug}`) | Still cached for 24h. The cache is now per business and cleared when the menu or status changes |

**Fixed**

| Area | Fix |
|---|---|
| `GET /features/categories/{id}/settings` | Used to always return 400. Now works |
| `GET /user` | Always returned 500. Now returns the logged-in user, with `is_admin` |
| OTP by SMS (Twilio) | The text used to read "Your OTP code is Your OTP is 123456". It now reads "Your OTP code is 123456. Do not share it." |
| OTP by SMS (kwtSMS) | A refused SMS is now reported as a failed send instead of a success |

---

## 10. Testing tips

* **PayPal sandbox:**
  * use the sandbox `approve_url` and a sandbox *personal* account from the PayPal developer dashboard;
  * the backend must have `PAYPAL_MODE=sandbox` and a webhook pointing to
    `{base_url}/billing/paypal/webhook`.
* **Trial-only states without waiting:** an admin can set dates by hand.
  * Grace: `POST /admin/businesses/{id}/subscriptions` with
    `{"plan":"pro","status":"trialing","trial_ends_at":"<3 days ago>"}`.
  * Suspension: set `trial_ends_at` to 8+ days ago, then run
    `php artisan saas:enforce-billing` on the server.
* **Limits:** create a plan with `"limits": {"branches": 1}` and give it to a test business.
