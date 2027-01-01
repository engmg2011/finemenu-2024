# API changes, January 1, 2027

What changed today for the dashboard and the guest app. None of it is live until the server is deployed.

| # | Change | `saas` | `hotels` | `main` |
|---|---|---|---|---|
| 1 | [New business settings](#1-business-settings) | Yes | Not needed | Not needed |
| 2 | [Availability check for hotels](#2-availability-check-for-hotels) | Yes | Yes | No |
| 3 | [Booking limit for hotel services](#3-booking-limit-for-hotel-services) | Yes | Yes | No |
| 4 | [Saving texts and prices](#4-saving-texts-and-prices) | Yes | Yes | Yes |

All paths start with `/api`. Staff requests need `Authorization: Bearer <staff token>` and guest requests `Authorization: Bearer <guest token>`. Times are in the business timezone.

## What the apps need to change

**Dashboard**

- Read `is24Mode` and `ALLOW_RESERVATION_MARGIN` as `"1"` or `"0"`. In JavaScript the text `"0"` counts as true, so use `value === "1"`.
- Add `max_bookings` and `duration` fields to the hotel service form.
- When copying an item or a price, remove the `id` of every copied text. Otherwise the server answers `400`.
- Always send `locales` with a price that has an `id`, even if it is empty.

**Guest app**

- For hotels, call `reservations/check` before ordering a room or a limited service.
- Order a limited service with a time, and put each booking on its own line.

## 1. Business settings

**`saas` only;** `main` and `hotels` accept any key. The settings page was refused with `422` because four of its keys weren't accepted.

```
POST /business/{businessId}/config
Authorization: Bearer <staff token>
```

| New key | Send | Returned as |
|---|---|---|
| `check_in_at` | 24-hour time, such as `"14:00"` | `"14:00"` |
| `check_out_at` | 24-hour time, such as `"12:00"` | `"12:00"` |
| `is24Mode` | `true` or `false` | `"1"` or `"0"` |
| `ALLOW_RESERVATION_MARGIN` | `true` or `false` | `"1"` or `"0"` |

```json
{
  "configurations": [
    { "key": "check_in_at", "value": "14:00" },
    { "key": "check_out_at", "value": "12:00" },
    { "key": "is24Mode", "value": false },
    { "key": "ALLOW_RESERVATION_MARGIN", "value": true }
  ]
}
```

**Response `200`:** all the settings of the business.

```json
[
  { "id": 5, "key": "ALLOW_RESERVATION_MARGIN", "value": "1" },
  { "id": 2, "key": "check_in_at", "value": "14:00" },
  { "id": 3, "key": "check_out_at", "value": "12:00" },
  { "id": 4, "key": "is24Mode", "value": "0" },
  { "id": 1, "key": "timezone", "value": "Asia/Kuwait" }
]
```

**Response `422`:** one wrong key or value refuses the whole request, and nothing is saved.

```json
{
  "message": "The value field must match the format H:i. (and 2 more errors)",
  "errors": {
    "configurations.0.value": ["The value field must match the format H:i."],
    "configurations.1.value": ["The value field must be true or false."],
    "configurations.2.key": ["Unknown configuration key: other"]
  }
}
```

- Send `null` as the value to remove a setting.
- `GET /business/{businessId}/config` returns these four keys to everyone, signed in or not.
- **These settings are only stored.** The server doesn't use them yet: `RESERVATIONS_MARGIN` still applies to chalet bookings when `ALLOW_RESERVATION_MARGIN` is off.

## 2. Availability check for hotels

`saas` and `hotels`. The existing endpoint now follows the hotel rules when the business is a hotel.

```
POST /webapp/business/{businessId}/branches/{branchId}/reservations/check
Authorization: Bearer <guest token>
```

```json
{
  "reservable_id": 1,
  "from": "2027-01-27 14:00:00",
  "to": "2027-01-29 12:00:00",
  "unit": 2
}
```

| Field | Notes |
|---|---|
| `reservable_id` | The item: a room, a service, a meal or a product |
| `from`, `to` | Required. For a limited service only `from` counts; it ends after its `duration` |
| `unit` | Optional, for rooms. Checks that unit only |

| Status | Body | Meaning |
|---|---|---|
| `200` | `true` | It can be booked |
| `400` | `{"message": "Not available, please choose different dates or try again later"}` | The room, the unit or the service is taken, or the room has no price for a night |
| `404` | | The item isn't in this branch, is hidden, or can't be ordered |
| `422` | `{"message": "The check-in date has passed"}` | The dates aren't a valid stay for a room, or `from` or `to` is missing |

- Services without a limit, meals and products always answer `true`.
- The check doesn't hold the place. Ordering checks again and can still answer `400`.
- To show prices too, use `hotel-rooms/available` or `hotel-rooms/{itemId}/quote`. They didn't change.
- **Chalets didn't change:** this endpoint still answers `500` for them.

## 3. Booking limit for hotel services

`saas` and `hotels`. A service can now be limited to a number of bookings at the same time.

### Set the limit

```
POST /business/{businessId}/items
POST /business/{businessId}/items/{itemId}
Authorization: Bearer <staff token>
```

```json
{ "itemable": { "max_bookings": 2, "duration": 60 } }
```

| `itemable` field | Notes |
|---|---|
| `max_bookings` | New. How many bookings can run at the same time. `null` or `0` removes the limit |
| `duration` | Length of one booking, in minutes |

**The limit applies only when both are set.** Otherwise the service can always be booked, as before. The item in the response includes both fields in `itemable`.

An update changes only the `itemable` fields it sends, and doesn't need the `itemable` id. Before, leaving out the id lost the service's other settings.

### Order a limited service

```
POST /webapp/business/{businessId}/branches/{branchId}/orders
Authorization: Bearer <guest token>
```

```json
{
  "order_lines": [
    {
      "item_id": 2,
      "price_id": 3,
      "reservation": { "from": "2027-01-27 16:00:00", "to": "2027-01-27 17:00:00" }
    }
  ],
  "invoice": { "payment_type": "cash" }
}
```

The server sets `to` from the `duration`, whatever the app sends.

| Status | `message` | Meaning |
|---|---|---|
| `400` | `Not available, please choose different dates or try again later` | No free place at that time |
| `422` | `Please choose the time of the service` | The line has no `reservation.from` |
| `422` | `Please add each booking of this service on its own line` | `count` is above 1 |

If an order is refused, nothing is saved.

### Bookings by staff

```
POST /business/{businessId}/branches/{branchId}/reservations
POST /business/{businessId}/branches/{branchId}/reservations/{reservationId}
```

- The limit applies to staff too: a new booking, or a new time, answers `400` when there is no free place.
- Canceling a booking frees its place. Restoring it needs a free place.
- Other changes, such as the status or notes, aren't refused, even if the limit was lowered since.

## 4. Saving texts and prices

All three branches.

### Texts (`locales`)

Applies when saving the `locales` of any record: items, categories, menus, prices and others.

| Text sent | Before | Now |
|---|---|---|
| With an `id` of the same record | Updated | Updated |
| With an `id` of another record, or an unknown one | Added as a new text | **`400`**, no text is saved |
| Without an `id` | Added as a new text | Added as a new text, except on prices (below) |

```json
{ "message": "Wrong Data, these locale ids don't belong to this record: 3" }
```

Some new records, such as discounts and addons, are the exception: an `id` sent with their texts is ignored.

### Prices

Editing a price used to return its old and new texts together. A price now has **one text per language**: a text without an `id` replaces the saved one in the same language.

```
POST /business/{businessId}/items/{itemId}
Authorization: Bearer <staff token>
```

```json
{
  "prices": [
    { "id": 1, "price": 46, "locales": [{ "locale": "en", "name": "Weekday night" }] }
  ]
}
```

The price in the response:

```json
{
  "id": 1,
  "price": 46,
  "user_id": 1,
  "day_type": "weekday",
  "locales": [{ "id": 2, "name": "Weekday night", "description": "", "locale": "en" }]
}
```

- `day_type` isn't returned on `main`.
- Languages you don't send stay as they are.
- Old duplicates are removed the next time the price is saved with its texts and no text ids.
- A price without an `id` is added as a new price.
- **Known issue:** a price with an `id` but no `locales` answers `500`. Send `"locales": []` if there are none.

### Items are saved all or nothing

If creating or updating an item is refused, none of it is saved. Before, part of it could be. Other records can still be partly saved when a text `id` is wrong.

## For the deploy

- `saas` and `hotels` have one new migration today: `2027_01_01_000001_add_max_bookings_to_hotel_services_table`. Changes 1 and 4 don't need one.
- Run any earlier migrations the server doesn't have yet.

More detail: [hotels guide](HOTELS_API.md) on `saas` and `hotels`, and the [frontend guide](saas/FRONTEND_GUIDE.md) on `saas`.
