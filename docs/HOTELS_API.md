# Hotels: API guide

How to set up hotel rooms, show prices and free rooms, take orders, and change bookings.

Base URL: `https://api.menu-ai.net`

To try the requests, import [Hotels.postman_collection.json](../Hotels.postman_collection.json) into Postman. Use a test server, because it creates real records.

Unless noted, everything here applies only when the business `type` is `hotel`. Chalets and other businesses keep their pricing and booking rules.

## What changed

**New endpoints**

| Method | Path | Purpose |
|---|---|---|
| `GET` | `/api/webapp/business/{businessId}/branches/{branchId}/hotel-rooms/available` | [Free rooms for a stay](#free-rooms-for-a-stay) |
| `GET` | `/api/webapp/business/{businessId}/branches/{branchId}/hotel-rooms/{itemId}/quote` | [Price of a stay](#price-of-a-stay) |

**Existing endpoints that behave differently for hotels**

| Endpoint | Change |
|---|---|
| Create or update an item | Items of a `HotelRoom` category are rooms, with units, insurance and guests |
| Prices of an item | New `day_type` field: `weekday`, `weekend` or empty |
| Business config | New key `HOTEL_WEEKEND_NIGHTS` |
| Create an order | The server prices the nights, assigns the unit, and accepts rooms, services and meals together |
| Update a booking | The order and its invoices follow the new dates |
| Update an order | `refund_amount` and `refund_status` now work for hotels, as for chalets |
| Mark an invoice paid | Completes every booking of the order, not only the first |
| Open one order, booking or invoice | Returns the record in the URL. [Details](#open-one-record) |
| Invoice page and online payment | Now also work for orders without a booking, such as meals only |

## What each team needs to do

**Server**
- Run the migrations. They add the `hotel_rooms` table and the `day_type` column on `prices`.

**Dashboard**
- Create a category with `itemable_type: "HotelRoom"`, then add the rooms to it.
- Let staff set a weekday and a weekend price for each room.
- After changing the dates of a booking, reload its invoices. An invoice may have a new amount, or a new one may have been added.

**Guest app**
- Use `available` and `quote` to show rooms and prices. Don't calculate them in the app.
- Send one room per order.
- Pay soon after ordering: unpaid bookings [are canceled automatically](#unpaid-bookings).

## How a stay is priced

A stay is a list of **nights** in the business timezone. The check-out day is neither charged nor occupied, so another guest can check in that day.

The price of each night is the first of these that exists:

1. The holiday price, if the night is in one of the room's holidays.
2. The `weekday` or `weekend` price.
3. The price without a `day_type`.

If a night has no price, the room can't be booked for that stay.

Weekend nights are Thursday and Friday unless the business [changes them](#weekend-nights).

Example: Wednesday to Saturday, weekday 40, weekend 60, insurance 20.

| Night | Type | Price |
|---|---|---|
| Wed 6 Jan | weekday | 40 |
| Thu 7 Jan | weekend | 60 |
| Fri 8 Jan | weekend | 60 |
| Insurance | | 20 |
| **Total** | | **180** |

The insurance is added once per booking and is refundable. Coupons never apply to it.

## Dates

- Send dates in the **business timezone**, as `YYYY-MM-DD HH:mm:ss`. `available` and `quote` also accept `YYYY-MM-DD`.
- Booking dates in responses are in **UTC**. For a business in Kuwait, `2027-01-06 14:00:00` comes back as `2027-01-06 11:00:00`.
- The dates inside `nights` are in the business timezone.
- A stay is 1 to 365 nights.
- Guests can check in today or later, by the date in the business timezone. Staff can still record or change a stay that has already started, from the [bookings endpoints](#4-change-a-booking-dashboard).

## 1. Set up rooms (dashboard)

All requests in this section need `Authorization: Bearer <dashboard token>`.

### Weekend nights

```
POST /api/business/{businessId}/config
```

```json
{ "configurations": [{ "key": "HOTEL_WEEKEND_NIGHTS", "value": "4,5" }] }
```

Days of the week, starting from `0` = Sunday. `"4,5"` is the default.

### Rooms category

```
POST /api/business/{businessId}/categories
```

```json
{
  "menu_id": 1,
  "type": "product",
  "itemable_type": "HotelRoom",
  "locales": [{ "locale": "en", "name": "Rooms" }]
}
```

The category decides what its items are:

| Category | Items are |
|---|---|
| `itemable_type: "HotelRoom"` | Rooms |
| `type: "service"` | Services, such as cleaning |
| Anything else | Products, such as restaurant meals |

### Create a room

```
POST /api/business/{businessId}/items
```

```json
{
  "category_id": 1,
  "locales": [{ "locale": "en", "name": "Deluxe room" }],
  "itemable": {
    "units": 2,
    "unit_names": ["101", "102"],
    "insurance": 20,
    "bedrooms": 1,
    "max_guests": 2
  },
  "prices": [
    { "price": 40, "day_type": "weekday" },
    { "price": 60, "day_type": "weekend" }
  ]
}
```

| `itemable` field | Notes |
|---|---|
| `units` | How many identical rooms can be booked. Default and minimum: `1` |
| `unit_names` | Optional list of names, for display |
| `insurance` | Optional whole number |
| `bedrooms`, `max_guests` | Optional, for display. The number of guests isn't checked when booking |
| `featuresData` | Optional features, in the same format as other items |

### Limit a service

By default a service can be booked any number of times. To limit it, send both fields in `itemable` when you create or update the service:

```json
{ "itemable": { "max_bookings": 2, "duration": 60 } }
```

| `itemable` field | Notes |
|---|---|
| `max_bookings` | How many bookings can run at the same time. `null` or `0` removes the limit |
| `duration` | Length of one booking in minutes |

If either one is missing, the service has no limit. A limited service must be ordered with a `reservation`, and each booking goes on its own line with a `count` of 1. The server sets `to` from the duration.

### Update a room

```
POST /api/business/{businessId}/items/{itemId}
```

Send only what changes. To change a price, send its `id`; a price without an `id` is added as a new one.

```json
{
  "itemable": { "max_guests": 3 },
  "prices": [{ "id": 1, "price": 45, "day_type": "weekday", "locales": [] }]
}
```

A price with an `id` must include `locales`, even if empty. Without it the server answers `500`.

A text in `locales` with an `id` updates that text. Without an `id`, it replaces the price's text in the same language, or is added if there is none. An `id` that belongs to another record answers `400`, and nothing is saved.

New prices don't affect nights that are already booked.

### Holiday prices

Create the holiday:

```
POST /api/business/{businessId}/holidays
```

```json
{
  "from": "2027-01-20 00:00:00",
  "to": "2027-01-20 23:59:59",
  "locales": [{ "locale": "en", "name": "Special day" }]
}
```

Then set its price for a room:

```
POST /api/business/{businessId}/items/{itemId}/holidays/sync
```

```json
{ "holidays": [{ "holidayId": 1, "price": 100 }] }
```

This replaces all the holidays of the room, so always send the full list. A night belongs to the holiday if 23:59 of that day is inside it.

## 2. Search and price (guest app)

Both endpoints are public. `from` and `to` are required.

### Free rooms for a stay

```
GET /api/webapp/business/{businessId}/branches/{branchId}/hotel-rooms/available?from=2027-01-06&to=2027-01-09
```

Lists only the rooms that are free and priced for the whole stay.

**Response `200`:** `quote` has the same fields as [Price of a stay](#price-of-a-stay).

```json
{
  "data": [
    {
      "item": {
        "id": 1,
        "locales": [{ "id": 3, "name": "Deluxe room", "description": null, "locale": "en" }],
        "media": [],
        "itemable": {
          "id": 1, "units": 2, "unit_names": ["101", "102"], "insurance": 20,
          "bedrooms": 1, "max_guests": 2, "item_id": 1, "featuresData": []
        }
      },
      "quote": { "item_id": 1, "available": true, "total": 180 }
    }
  ]
}
```

### Price of a stay

```
GET /api/webapp/business/{businessId}/branches/{branchId}/hotel-rooms/{itemId}/quote?from=2027-01-06&to=2027-01-09
```

**Response `200`:**

```json
{
  "item_id": 1,
  "available": true,
  "free_units": [1, 2],
  "nights": [
    { "date": "2027-01-06", "type": "weekday", "price": 40 },
    { "date": "2027-01-07", "type": "weekend", "price": 60 },
    { "date": "2027-01-08", "type": "weekend", "price": 60 }
  ],
  "nights_total": 160,
  "insurance": 20,
  "total": 180
}
```

| Field | Notes |
|---|---|
| `available` | `false` when no unit is free or a night has no price |
| `free_units` | Unit numbers, from 1 to the room's `units` |
| `nights[].type` | `weekday`, `weekend` or `holiday` |
| `nights[].price` | `null` when the night has no price |
| `nights_total`, `total` | `null` when a night has no price |

The quote doesn't include discounts or coupons, and it doesn't hold the room.

| Status | Meaning |
|---|---|
| `404` | The item isn't a room of this branch, or it is hidden |
| `422` | Dates are missing, check-out isn't at least one day after check-in, the check-in date has passed, or the stay is too long |

**Don't use `reservables/filter` for hotel rooms:** it never lists them.

### Check a room or a service

```
POST /api/webapp/business/{businessId}/branches/{branchId}/reservations/check
Authorization: Bearer <guest token>
```

```json
{ "reservable_id": 1, "from": "2027-01-27 14:00:00", "to": "2027-01-29 12:00:00" }
```

For a room, add `"unit": 2` to check one unit. `to` is required, but a limited service always ends after its `duration`.

| Status | Meaning |
|---|---|
| `200` | `true`: it can be booked. Services without a limit, meals and products always answer this |
| `400` | The room, the chosen unit or the service isn't free |
| `404` | The item isn't in this branch, or it is hidden |
| `422` | Dates are missing, or they aren't a valid stay for a room |

The check doesn't hold the place.

## 3. Order (guest app)

```
POST /api/webapp/business/{businessId}/branches/{branchId}/orders
Authorization: Bearer <guest token>
```

A room, a cleaning visit and two meals in one order:

```json
{
  "order_lines": [
    {
      "item_id": 1,
      "reservation": { "from": "2027-01-27 14:00:00", "to": "2027-01-29 12:00:00", "unit": 2 }
    },
    {
      "item_id": 2,
      "price_id": 3,
      "reservation": { "from": "2027-01-27 14:00:00", "to": "2027-01-29 12:00:00" }
    },
    { "item_id": 3, "price_id": 4, "count": 2 }
  ],
  "invoice": { "payment_type": "cash" },
  "coupon_code": "TEN"
}
```

| Field | Notes |
|---|---|
| `reservation` | Required for a room and for a limited service. Not used for meals and products |
| `reservation.unit` | Optional. Without it the first free unit is assigned |
| `price_id` | Required for services and meals. Ignored for rooms |
| `count` | For services and meals. A room always counts as 1 |
| `invoice` | Send it so the order gets invoices. Use `online` for online payment |
| `coupon_code` | Optional |

- Services and meals can also be ordered alone, without a room.
- The server ignores any prices or totals the app sends.
- An order can have **one room**. Use a separate order for each room.

**Response `200`:** the order. The main fields for a room of 160 with insurance 20:

| Field | Example | Notes |
|---|---|---|
| `id` | `1` | |
| `total_price` | `180` | Includes the insurance |
| `refund_amount` | `20` | Insurance to give back after check-out |
| `orderlines[].reservation.id` | `1` | The booking. The room is always the first line |
| `orderlines[].reservation.unit` | `1` | |
| `orderlines[].reservation.data.nights` | | The agreed price of each night |
| `invoices` | | `credit` 180 to pay, and `debit` 20 for the insurance refund |

| Status | Meaning |
|---|---|
| `400` | The room, the chosen unit or the limited service isn't free |
| `401` | Not signed in |
| `422` | No dates for the room or limited service, a limited service with a `count` above 1, a check-in date that has passed, more than one room, or a night without a price |

If an order is refused, nothing is saved.

### Open one record

```
GET /api/webapp/business/{businessId}/branches/{branchId}/orders/{orderId}
GET /api/webapp/business/{businessId}/branches/{branchId}/reservations/{reservationId}
GET /api/webapp/business/{businessId}/branches/{branchId}/invoices/{invoiceId}
```

These return the record in the URL if it belongs to the signed-in guest. Otherwise they answer `404`. This applies to every business type, not only hotels.

Before, the server used the business id instead of the record id, so they returned the wrong record or `401`. The dashboard's `orders/{orderId}` and `invoices/{invoiceId}` had the same problem. They now return the record if it belongs to the branch in the URL, otherwise `404`.

### Unpaid bookings

A booking that is still `pending` after 5 minutes is canceled automatically, with its unpaid invoices, and its unit becomes free. This is the same rule as for other businesses, and it includes cash orders and bookings made by staff.

## 4. Change a booking (dashboard)

```
POST /api/business/{businessId}/branches/{branchId}/reservations/{reservationId}
Authorization: Bearer <dashboard token>
```

```json
{ "from": "2027-01-06 14:00:00", "to": "2027-01-10 12:00:00" }
```

Always send `from` and `to` together: if only one is sent, it is read as UTC instead of the business timezone. You can also send `unit`, `status`, `notes` or `invoices`.

When the nights change:

- Nights that were already booked keep their agreed price. New nights get today's price.
- The order total, discounts and coupon are recalculated.
- The insurance doesn't change.
- The invoices follow this table:

| Main invoice | Nights added | Nights removed |
|---|---|---|
| Unpaid | Its amount goes up | Its amount goes down |
| Paid | Stays as it is. A new unpaid `credit` invoice is added | Stays as it is. A pending `debit` invoice (refund) is added |

Invoices added this way have the description `Booking dates changed`. If nights are removed and then added back, the pending refund is used up first, then canceled when it reaches 0.

The invoices are **not** changed when:

- Only the hours change and the nights stay the same.
- Staff send a new invoice amount in the same request. Their amount is kept.
- The booking was made by staff without an order.
- The booking is canceled. If it is restored later, any date change is charged then.

| Status | Meaning |
|---|---|
| `400` | The new dates or unit aren't free. Also when restoring a canceled booking whose unit was taken |
| `403` | The user can't change bookings of this branch |
| `422` | Invalid dates, or a night without a price |

### Booking made by staff

```
POST /api/business/{businessId}/branches/{branchId}/reservations
```

```json
{
  "reservable_id": 1,
  "reservable_type": "App\\Models\\Item",
  "from": "2027-02-01 14:00:00",
  "to": "2027-02-03 12:00:00",
  "invoices": [{ "amount": 70, "type": "credit", "status": "pending", "payment_type": "cash" }]
}
```

The server checks that the room is free and assigns a unit. Staff set the invoice amounts themselves.

### Return the insurance

```
POST /api/business/{businessId}/branches/{branchId}/orders/{orderId}
```

```json
{ "refund_status": "full" }
```

`full` marks the refund as paid and `none` marks it as pending. Send `refund_amount` to change the amount.

This works only when the order has exactly one refund invoice. If removed nights added a second one, the server answers `422`; update each invoice instead.

## 5. Invoice pages

```
GET /invoices/{referenceId}
GET /invoices/{referenceId}?lang=ar
GET /invoices/{referenceId}/pdf
```

`referenceId` is the `reference_id` of an invoice. The page shows refunds for removed nights on their own line, apart from the insurance. Orders without a booking have their own page.

## Known limits

- The stock of hotel products isn't checked.
- An order for a service or a meal alone doesn't say which room the guest is in. Ask for it and send it in the order's `note`.
