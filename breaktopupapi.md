# BreakTopup Reseller API

Sell our catalogue from your own site or bot.

**Base URL:** `https://breaktopup.com/api/v1`

## Contents

- [Quick start](#quick-start)
- [Basics](#basics)
- [Endpoints](#endpoints)
- [Order statuses](#order-statuses)
- [Webhooks](#webhooks)
- [Safe retries](#safe-retries)
- [Name check](#name-check)
- [Errors](#errors)
- [Code examples](#code-examples)
- [Before you go live](#before-you-go-live)

---

## Quick start

From key to first order:

1. Sign in, generate an API key on the developer page and store it on your server.
2. Add your server's public IP to the whitelist (recommended).
3. Top up your wallet. Every order is paid from your wallet balance, in USD.
4. Call `GET /products`: every pack with its short `productId` (like `K7M2Q`), your price and the player fields it needs.
5. Optionally call `POST /check-player`, then call `POST /order` with your own unique `orderid`.
6. Get the result by webhook, or check `GET /order/:orderid` until the status is `success`, `partial` or `failed`.

---

## Basics

Applies to every request.

| Topic | Details |
|---|---|
| **Base URL** | `https://breaktopup.com/api/v1` |
| **Authentication** | Send the header `x-api-key: YOUR_KEY` on every request. Keys in the URL or body are not accepted. |
| **Format** | Send JSON with `Content-Type: application/json`. Form bodies are not accepted. The API answers in JSON; only a gateway error (502 / 504) may not be JSON. |
| **Money** | All prices and balances are USD, with up to 4 decimals. |
| **Your prices** | Prices follow the account that owns the key: reseller accounts get reseller prices, customer accounts get retail. |
| **Times** | ISO 8601, UTC. |
| **Server-side only** | Never put the key in a website, app or anything your customers can download. |
| **No sandbox** | Every successful call to `POST /order` is a real order that spends your wallet. Test with the cheapest pack. |
| **Order results** | Set up a webhook to be told when an order changes. `GET /order/:orderid` always has the current state. |

### Rate limits

| Limit | Counts |
|---|---|
| `60 a minute` | All requests from one account. |
| `120 a minute` | All requests from one IP. |
| `20 a minute` | `POST /check-player` for one account. |

---

## Endpoints

Paths are relative to the base URL.

### GET `/balance`

Your wallet balance.

**Response 200:**

```json
{
  "success": true,
  "balance": 100,
  "currency": "USD"
}
```

---

### GET `/products`

Every pack on sale in one list, each with its product ID. The easiest way to start.

| Field | Type | Meaning |
|---|---|---|
| `productId` | string | 5 letters and digits, like `K7M2Q`. It never changes. Send it to `/order` and `/check-player`. |
| `gameId`, `game` | string | The game ID and name. |
| `name` | string | The pack's name. |
| `price` | number | Your price for one. Up to a minute old: send `expectedPrice` when ordering. |
| `delivery`, `requires…`, `userIdLabel`, `maxQuantity` | | The same as in `GET /games`: which player fields to send. |

**Response 200:**

```json
{
  "success": true,
  "products": [
    {
      "productId": "K7M2Q",
      "gameId": "mobilelegends-br",
      "game": "mobilelegends",
      "name": "86 Diamonds",
      "price": 1.5,
      "delivery": "userid_zoneid",
      "requiresUserId": true,
      "requiresZoneId": true,
      "requiresCharName": false,
      "requiresPlayerEmail": false,
      "userIdLabel": null,
      "maxQuantity": 1
    }
  ]
}
```

---

### GET `/games`

Every game on sale and what each one needs.

| Field | Type | Meaning |
|---|---|---|
| `id` | string | The game ID. Send it as `game`. |
| `name` | string | Display name. |
| `tag` | string | Optional badge such as `HOT`. May be empty. |
| `region` | string or null | Region code, when the game has one. |
| `delivery` | string | `userid`, `userid_zoneid`, `voucher` (you receive codes) or `email` (loaded to the player's email). |
| `requiresUserId` | boolean | Send `userid`. |
| `requiresZoneId` | boolean | Send `zoneid`. |
| `requiresCharName` | boolean | Send `charname`. |
| `userIdLabel` | string or null | What `userid` is for this game, when it isn't a numeric player ID, e.g. "Roblox username". Send that value as `userid`. |
| `requiresPlayerEmail` | boolean | Send `playerEmail`. |
| `maxQuantity` | number | Largest quantity allowed in one order. |
| `image` | string or null | URL of the product's picture (PNG, JPEG or WebP), or null when there is none. The URL changes when the picture changes, so it can be cached. |
| `fromPrice` | number or null | Cheapest pack. Only in `GET /games`; null when the live price can't be read right now. |

**Response 200:**

```json
{
  "success": true,
  "games": [
    {
      "id": "mobilelegends-br",
      "name": "mobilelegends",
      "tag": "",
      "region": "br",
      "delivery": "userid_zoneid",
      "requiresUserId": true,
      "requiresZoneId": true,
      "requiresPlayerEmail": false,
      "requiresCharName": false,
      "userIdLabel": null,
      "maxQuantity": 1,
      "image": null,
      "fromPrice": 1.5
    }
  ]
}
```

---

### GET `/games/:id`

One game with its packs and your current prices. It has the game fields above, plus these:

| Field | Type | Meaning |
|---|---|---|
| `packs[].productId` | string | The pack's short product ID, like `K7M2Q`. The same as in `GET /products`. |
| `packs[].id` | string | The pack ID. Send it as `packId` (with `game`), as a string. |
| `packs[].name` | string | Display name. |
| `packs[].tag` | string | Optional badge. May be empty. |
| `packs[].price` | number | Your price for one. |
| `servers` | array, optional | Items of `{ value, label }`. When it isn't empty, send one `value` as `zoneid`. |
| `pricesAt` | string or null | When live prices were read. null for fixed prices. |
| `stale` | boolean | true: live prices are busy and these are up to 10 minutes old. The order re-checks the price. |

**Response 200:**

```json
{
  "success": true,
  "game": {
    "id": "mobilelegends-br",
    "name": "mobilelegends",
    "tag": "",
    "region": "br",
    "delivery": "userid_zoneid",
    "requiresUserId": true,
    "requiresZoneId": true,
    "requiresPlayerEmail": false,
    "requiresCharName": false,
    "userIdLabel": null,
    "maxQuantity": 1,
    "image": null,
    "packs": [
      {
        "productId": "K7M2Q",
        "id": "PACK_ID",
        "name": "86 Diamonds",
        "tag": "",
        "price": 1.5
      }
    ],
    "pricesAt": null,
    "stale": false
  }
}
```

---

### POST `/check-player`

Optional name lookup before ordering, for games that need a user ID. It costs nothing.

| Field | Required | Meaning |
|---|---|---|
| `productId` | recommended | The pack's product ID, like `K7M2Q`. Or send `game` (and `packId`) instead. |
| `game` | if no productId | The game ID. |
| `packId` | optional | A pack ID, with `game`. Some games can't be looked up without a pack. |
| `userid` | required | The player ID. |
| `zoneid` | if required | Zone ID, or a value from `servers`. |
| `charname` | if required | Character name. |

**Request:**

```json
{
  "productId": "K7M2Q",
  "userid": "12345678",
  "zoneid": "1234"
}
```

**Response 200: found:**

```json
{
  "success": true,
  "username": "PlayerName",
  "message": "Player found"
}
```

**Response 200: not found:**

```json
{
  "success": false,
  "username": "",
  "message": "Player not found — please check the ID and try again."
}
```

**Response 200: lookup not possible (you may still order):**

```json
{
  "success": false,
  "unavailable": true,
  "message": "This game has no player lookup — double-check the ID before ordering."
}
```

---

### POST `/order`

Places an order and charges your wallet. It can take up to 3 minutes to answer, so use a timeout of at least 190 seconds.

| Field | Required | Meaning |
|---|---|---|
| `orderid` | required | Your unique ID, 1–64 characters, case-sensitive. Use letters, digits, `-` and `_`. |
| `productId` | required\* | The pack's product ID from `GET /products`, like `K7M2Q`. Capital or small letters both work. |
| `game` + `packId` | required\*\* | Or, instead of `productId`: the game id and the pack id from `GET /games/:id`, as strings. |
| `quantity` | optional | Whole number from 1 to the game's `maxQuantity`. Default 1. |
| `userid` | if required | Player ID as shown in the game, up to 60 characters. Spaces, symbols and any alphabet are allowed; `\|` and invisible characters are not. BGMI IDs are 8–12 digits. |
| `zoneid` | if required | Zone ID. When the game lists servers, send the chosen value exactly. |
| `charname` | if required | Character name, up to 60 characters. |
| `playerEmail` | if required | The player's account email. |
| `expectedPrice` | recommended | The price of ONE, as you read it. If it changed, the order is refused and nothing is charged. |

**Request: top-up:**

```json
{
  "orderid": "A1001",
  "productId": "K7M2Q",
  "userid": "12345678",
  "zoneid": "1234",
  "expectedPrice": 1.5
}
```

**Request: several voucher codes:**

```json
{
  "orderid": "A1002",
  "productId": "VOUCHER_PRODUCT_ID",
  "quantity": 3
}
```

**Request: with game and packId instead of productId:**

```json
{
  "orderid": "A1003",
  "game": "mobilelegends-br",
  "packId": "PACK_ID",
  "userid": "12345678",
  "zoneid": "1234"
}
```

**Response 201: order created:**

```json
{
  "success": true,
  "order": {
    "id": "6b0352d9e9752a0e842d851e",
    "reference": "BTMWSAURRH7B8470",
    "partnerOrderId": "A1001",
    "source": "api",
    "gameId": "mobilelegends-br",
    "productId": "K7M2Q",
    "game": "mobilelegends",
    "region": "br",
    "productName": "86 Diamonds",
    "quantity": 1,
    "userid": "12345678",
    "zoneid": "1234",
    "playerEmail": "",
    "charname": "",
    "username": "PlayerName",
    "amount": 1.5,
    "refundedAmount": 0,
    "status": "success",
    "message": "Delivered",
    "codes": [],
    "createdAt": "2026-11-23T08:15:02.620Z",
    "updatedAt": "2026-11-23T08:15:06.632Z"
  }
}
```

**Response 200: this orderid was already used:**

```json
{
  "success": true,
  "duplicate": true,
  "order": {
    "id": "6b0352d9e9752a0e842d851e",
    "reference": "BTMWSAURRH7B8470",
    "partnerOrderId": "A1001",
    "source": "api",
    "gameId": "mobilelegends-br",
    "productId": "K7M2Q",
    "game": "mobilelegends",
    "region": "br",
    "productName": "86 Diamonds",
    "quantity": 1,
    "userid": "12345678",
    "zoneid": "1234",
    "playerEmail": "",
    "charname": "",
    "username": "PlayerName",
    "amount": 1.5,
    "refundedAmount": 0,
    "status": "success",
    "message": "Delivered",
    "codes": [],
    "createdAt": "2026-11-23T08:15:02.620Z",
    "updatedAt": "2026-11-23T08:15:06.632Z"
  }
}
```

> **`success` is not the delivery result:** it is also true for `processing` and `review`, and when a repeated `orderid` returns a failed order. A new order that failed returns HTTP 201 with `success: false`. Always decide on **`order.status`**.

#### The order object

| Field | Type | Meaning |
|---|---|---|
| `id`, `reference` | string | Our IDs. Quote `reference` when you contact support. |
| `partnerOrderId` | string | Your `orderid`. |
| `gameId` | string | The game ID you ordered. |
| `productId` | string or null | The pack's product ID, like `K7M2Q`. |
| `game`, `region` | string | The same game, split into name code and region. Match on `gameId`. |
| `source` | string | `api`. |
| `productName` | string | The pack's name. |
| `quantity` | number | How many were ordered. |
| `userid`, `zoneid` | string | As ordered. Empty when not needed. |
| `charname`, `playerEmail` | string | As ordered. Empty when not needed. |
| `username` | string | The player's name, when it could be looked up. |
| `amount` | number | Order total: price × quantity. |
| `refundedAmount` | number | How much went back to your wallet. |
| `status` | string | See [Order statuses](#order-statuses). Decide only on this field. |
| `message` | string | Text for people. Wording may change, so don't match on it. |
| `codes` | string[] | Voucher codes. Show each string whole: some include a PIN or serial number. |
| `createdAt`, `updatedAt` | string | ISO 8601, UTC. |

---

### GET `/order/:orderid`

The current state of one order, by your `orderid` (URL-encode it). Returns `{ success: true, order }`. Check every 10–15 seconds for the first few minutes, then about once a minute.

**Response 200:**

```json
{
  "success": true,
  "order": {
    "id": "6b0352d9e9752a0e842d851e",
    "reference": "BTMWSAURRH7B8470",
    "partnerOrderId": "A1001",
    "source": "api",
    "gameId": "mobilelegends-br",
    "productId": "K7M2Q",
    "game": "mobilelegends",
    "region": "br",
    "productName": "86 Diamonds",
    "quantity": 1,
    "userid": "12345678",
    "zoneid": "1234",
    "playerEmail": "",
    "charname": "",
    "username": "PlayerName",
    "amount": 1.5,
    "refundedAmount": 0,
    "status": "success",
    "message": "Delivered",
    "codes": [],
    "createdAt": "2026-11-23T08:15:02.620Z",
    "updatedAt": "2026-11-23T08:15:06.632Z"
  }
}
```

---

## Order statuses

Stop checking only at a final status.

| Status | Final? | Meaning |
|---|---|---|
| `success` | Final | Delivered. Any codes are in `codes`. |
| `partial` | Final | Partly delivered. `refundedAmount` is what came back to your wallet. |
| `failed` | Final | Not delivered. `refundedAmount` is what was refunded; it is 0 when nothing was charged, e.g. not enough balance. |
| `pending` | Not final | Just created and being charged. Keep checking. |
| `processing` | Not final | Being delivered, usually within minutes. Never treat it as failed. |
| `review` | Not final | Delivery unconfirmed or codes missing; our team checks it. It is not refunded automatically and may already hold some codes. It ends as `success` or `failed`. |

---

## Webhooks

Get order results without polling.

Sign in, save your URL under **Order webhook** on the developer page and copy the signing secret. We then send your server a POST with this JSON. `order` is the same object `GET /order/:orderid` returns, including any codes.

**What we send:**

```json
{
  "id": "evt_6b0352d9e9752a0e842d85f0",
  "event": "order.updated",
  "createdAt": "2026-11-23T08:15:08.000Z",
  "order": {
    "id": "6b0352d9e9752a0e842d851e",
    "reference": "BTMWSAURRH7B8470",
    "partnerOrderId": "A1001",
    "source": "api",
    "gameId": "mobilelegends-br",
    "productId": "K7M2Q",
    "game": "mobilelegends",
    "region": "br",
    "productName": "86 Diamonds",
    "quantity": 1,
    "userid": "12345678",
    "zoneid": "1234",
    "playerEmail": "",
    "charname": "",
    "username": "PlayerName",
    "amount": 1.5,
    "refundedAmount": 0,
    "status": "success",
    "message": "Delivered",
    "codes": [],
    "createdAt": "2026-11-23T08:15:02.620Z",
    "updatedAt": "2026-11-23T08:15:06.632Z"
  }
}
```

**Headers:**

| Header | Meaning |
|---|---|
| `X-BreakTopup-Event-Id` | The event's id. It stays the same on every retry. |
| `X-ZepTopup-*` | The same three headers under our previous name, still sent so older integrations keep working. Use the `X-BreakTopup-*` names. |
| `X-BreakTopup-Timestamp` | Unix seconds when this attempt was sent. New on every retry. |
| `X-BreakTopup-Signature` | `sha256=` followed by the hex HMAC-SHA256 of `timestamp + "." + raw body`, keyed with your whole secret, including `whsec_`. |

| Topic | Details |
|---|---|
| **When we send** | An order placed through the API becomes `success`, `partial`, `failed` (refunded) or `review`, or changes again later. Usually within 10 seconds. |
| **Not sent** | Orders placed on the website, pending and processing, changes from before you set up the webhook, and orders refused without a charge (the API response already told you). |
| **Your answer** | Any 2xx within 10 seconds. Do slow work afterwards. Anything else, including a redirect, counts as failed. |
| **Retries** | After 30 seconds, 2, 10 and 30 minutes, then 1, 3, 6 and 10 hours: 9 attempts over about 21 hours. Then resend it from the developer page, or use `GET /order/:orderid`. |
| **Duplicates** | The same event can arrive more than once. Ignore an id you already handled. |
| **Order of events** | Not guaranteed. Keep the order with the newest `order.updatedAt`. `review` can later become `success` or `failed`. |
| **Verify** | Use the raw body, before parsing it. Reject a timestamp more than 5 minutes from your clock. |
| **URL** | HTTPS on port 443, with a valid certificate and a public domain that has an IPv4 address. |
| **Test event** | Send test event posts `event: webhook.test` with `order: null`, signed the same way. |

**Receive and verify: Node.js** (Node.js 18 or newer; put it behind your HTTPS proxy such as nginx):

```js
const http = require("http");
const crypto = require("crypto");
const SECRET = "YOUR_WEBHOOK_SECRET";

http.createServer((req, res) => {
  const chunks = [];
  req.on("data", (c) => chunks.push(c));
  req.on("end", () => {
    const raw = Buffer.concat(chunks);
    const ts = String(req.headers["x-breaktopup-timestamp"] || "");
    const sent = Buffer.from(String(req.headers["x-breaktopup-signature"] || ""));
    const hmac = crypto.createHmac("sha256", SECRET).update(ts + ".").update(raw).digest("hex");
    const expected = Buffer.from("sha256=" + hmac);
    const fresh = Math.abs(Date.now() / 1000 - Number(ts)) <= 300;

    if (!fresh || sent.length !== expected.length || !crypto.timingSafeEqual(sent, expected)) {
      res.writeHead(401);
      return res.end();
    }
    const event = JSON.parse(raw.toString("utf8"));
    res.writeHead(200);
    res.end(); // answer first, then work

    if (event.event === "order.updated") {
      // Skip an event.id you already handled, then update event.order.partnerOrderId
      console.log(event.id, event.order.partnerOrderId, event.order.status);
    }
  });
}).listen(3001);
```

---

## Safe retries

How to never pay twice.

**One purchase = one `orderid`.** Repeating the same `orderid` never charges twice; a new `orderid` is always a new purchase.

| Situation | What to do |
|---|---|
| Timeout, no answer, 500, 502, 504 | The order may exist. Call `GET /order/:orderid`. |
| `GET` says 404 after such an error | Wait at least 3 minutes and check again. If it is still 404, send the same body with the SAME `orderid`. |
| A retry returns an error | The first attempt may still have worked. Call `GET /order/:orderid` before doing anything else. |
| Same `orderid` sent again | You get the first order back with HTTP 200 and `duplicate: true`, even if the new body is different. |
| `402 insufficient_balance` | That `orderid` is now a failed order. Top up, then use a NEW `orderid`. |
| Order status is `failed` | It is closed. To try again, use a NEW `orderid`. |
| `pending`, `processing` or `review` | Never order again with a new `orderid`: the player could get it twice and you would pay twice. |

---

## Name check

Look up player names for many games, with a daily allowance by level.

| Endpoint | Cost | What it does |
|---|---|---|
| `GET /name-check` | free | Your level, today's checks used and left, and the levels you can buy. |
| `POST /name-check/buy` | wallet | Buy level 2–4 with `{ level }`. The same level again adds its days; another level starts now. |
| `GET /name-check/games` | free | Games that can be checked: id and name. Then `GET /name-check/fields` for what each needs. |
| `GET /name-check/fields?game=` | free | What a game's check needs, e.g. `userid` and `serverid`. |
| `GET /name-check/servers?game=` | free | Server list for games that need one. Send the chosen value as `zoneid`. |
| `POST /name-check/validate` | 1 check | `{ game, userid, zoneid?, charname? }`: the player's name for any game in `/games`. |
| `POST /name-check/mlbb-region` | 1 check | `{ userid, zoneid }`: Mobile Legends name and account region. |
| `POST /name-check/mlbb-double-diamonds` | 1 check | `{ userid, zoneid }`: Mobile Legends name and which first-top-up bonus packs are still available. |
| `POST /name-check/roblox` | 1 check | `{ username }`: Roblox user ID, display name, avatar and status. |

**Details:**

- **Levels:** Level 1 is free for every API user. Levels 2–4 give more checks a day; buy them on the Reseller API page or with `POST /name-check/buy`.
- **What counts:** One check per lookup. A player that isn't found counts on `mlbb-region`, `mlbb-double-diamonds` and `roblox`; on `validate` it doesn't. Free: `/games`, `/fields`, `/servers` and the status. When the check can't be made (503), it is not counted.
- **Daily reset:** 00:00 India time (`Asia/Kolkata`). Every lookup returns `quota` and `X-Daily-Limit`, `X-Daily-Used` and `X-Daily-Remaining` headers.
- **Same key:** Uses your API key, IP whitelist and rate limits, like every other endpoint.

**cURL: try it**

```bash
# Your level and today's checks (free)
curl "https://breaktopup.com/api/v1/name-check" -H "x-api-key: YOUR_KEY"

# Games, and what one of them needs (free)
curl "https://breaktopup.com/api/v1/name-check/games" -H "x-api-key: YOUR_KEY"
curl "https://breaktopup.com/api/v1/name-check/fields?game=mlbb" -H "x-api-key: YOUR_KEY"

# Check a player (1 check)
curl -X POST "https://breaktopup.com/api/v1/name-check/validate" \
  -H "x-api-key: YOUR_KEY" -H "Content-Type: application/json" \
  -d '{"game":"mlbb","userid":"211326009","zoneid":"9112"}'

# Mobile Legends region (1 check)
curl -X POST "https://breaktopup.com/api/v1/name-check/mlbb-region" \
  -H "x-api-key: YOUR_KEY" -H "Content-Type: application/json" \
  -d '{"userid":"211326009","zoneid":"9112"}'

# Roblox username (1 check)
curl -X POST "https://breaktopup.com/api/v1/name-check/roblox" \
  -H "x-api-key: YOUR_KEY" -H "Content-Type: application/json" \
  -d '{"username":"builderman"}'

# Buy Level 2 from your wallet
curl -X POST "https://breaktopup.com/api/v1/name-check/buy" \
  -H "x-api-key: YOUR_KEY" -H "Content-Type: application/json" \
  -d '{"level":2}'
```

### GET `/name-check`

Your level and today's usage. Free.

**Response 200:**

```json
{
  "success": true,
  "level": 2,
  "levelName": "Level 2",
  "subscribedUntil": "2027-01-12T08:15:02.620Z",
  "dailyLimit": 200,
  "usedToday": 12,
  "remainingToday": 188,
  "resetsAt": "00:00",
  "resetTimezone": "Asia/Kolkata",
  "levels": [
    {
      "level": 1,
      "name": "Level 1",
      "dailyLimit": 30,
      "price": 0,
      "days": 0
    },
    {
      "level": 2,
      "name": "Level 2",
      "dailyLimit": 200,
      "price": 3,
      "days": 30
    }
  ]
}
```

---

### POST `/name-check/buy`

Buy a level from your wallet.

**Request:**

```json
{
  "level": 2
}
```

**Response 200:**

```json
{
  "success": true,
  "level": 2,
  "levelName": "Level 2",
  "subscribedUntil": "2027-01-12T08:15:02.620Z",
  "paid": 3
}
```

---

### GET `/name-check/games`

Games that can be checked. Free, and cached for hours: you don't need to call it often.

**Response 200:**

```json
{
  "success": true,
  "games": [
    { "id": "mlbb", "name": "Mobile Legends" },
    { "id": "mlbb_ph", "name": "Mobile Legends PH" }
  ]
}
```

---

### GET `/name-check/fields?game=mlbb`

What a game's check needs. Free.

**Response 200:**

```json
{
  "success": true,
  "game": "mlbb",
  "fields": ["userid", "serverid"],
  "notes": ""
}
```

---

### GET `/name-check/servers?game=honkai_star_rail`

Server choices for games that need one. Free.

**Response 200:**

```json
{
  "success": true,
  "game": "honkai_star_rail",
  "required": true,
  "servers": [
    { "value": "Asia", "label": "Asia" },
    { "value": "Europe", "label": "Europe" }
  ]
}
```

---

### POST `/name-check/validate`

The player's name for any game in `/name-check/games`. 1 check.

**Request:**

```json
{
  "game": "mlbb",
  "userid": "123456789",
  "zoneid": "1234"
}
```

**Response 200: found:**

```json
{
  "success": true,
  "found": true,
  "username": "PlayerName",
  "game": "mlbb",
  "userid": "123456789",
  "zoneid": "1234",
  "quota": {
    "level": 2,
    "levelName": "Level 2",
    "dailyLimit": 200,
    "usedToday": 13,
    "remainingToday": 187
  }
}
```

**Response 200: not found (a missing player isn't counted on this endpoint):**

```json
{
  "success": true,
  "found": false,
  "message": "Player not found, or this game's check didn't answer — please check the details and try again.",
  "quota": {
    "level": 2,
    "levelName": "Level 2",
    "dailyLimit": 200,
    "usedToday": 13,
    "remainingToday": 187
  }
}
```

---

### POST `/name-check/mlbb-region`

Mobile Legends name and account region. 1 check.

**Request:**

```json
{
  "userid": "211326009",
  "zoneid": "9112"
}
```

**Response 200:**

```json
{
  "success": true,
  "found": true,
  "username": "PlayerName",
  "userid": "211326009",
  "zoneid": "9112",
  "region": "INDIA",
  "quota": {
    "level": 2,
    "levelName": "Level 2",
    "dailyLimit": 200,
    "usedToday": 13,
    "remainingToday": 187
  }
}
```

---

### POST `/name-check/mlbb-double-diamonds`

Mobile Legends name and which first-top-up bonus packs are still available. 1 check.

**Request:**

```json
{
  "userid": "211326009",
  "zoneid": "9112"
}
```

**Response 200:**

```json
{
  "success": true,
  "found": true,
  "username": "PlayerName",
  "userid": "211326009",
  "zoneid": "9112",
  "products": [
    {
      "title": "50+50",
      "sku": "com.moonton.diamond_mt_ru_50",
      "available": false
    },
    {
      "title": "150+150",
      "sku": "com.moonton.diamond_mt_ru_150",
      "available": true
    }
  ],
  "quota": {
    "level": 2,
    "levelName": "Level 2",
    "dailyLimit": 200,
    "usedToday": 13,
    "remainingToday": 187
  }
}
```

---

### POST `/name-check/roblox`

Roblox user by username. 1 check.

**Request:**

```json
{
  "username": "builderman"
}
```

**Response 200:**

```json
{
  "success": true,
  "found": true,
  "username": "builderman",
  "displayName": "builderman",
  "userId": "156",
  "created": "2006-02-27T21:06:40.300Z",
  "isBanned": false,
  "hasVerifiedBadge": true,
  "avatarUrl": "https://tr.rbxcdn.com/avatar.png",
  "quota": {
    "level": 2,
    "levelName": "Level 2",
    "dailyLimit": 200,
    "usedToday": 13,
    "remainingToday": 187
  }
}
```

**Response 429: daily checks used up:**

```json
{
  "success": false,
  "code": "daily_limit_reached",
  "message": "Daily name-check limit reached (200 on Level 2). It resets at 00:00 India time."
}
```

---

## Errors

Match on `code` and HTTP status, never on `message`.

**Error response:**

```json
{
  "success": false,
  "code": "insufficient_balance",
  "message": "Insufficient balance"
}
```

> On a first attempt, every 4xx and every 503 that has a code means nothing was charged. Apart from 402 and blocked, they don't use up the `orderid`.

| `code` | HTTP | Meaning |
|---|---|---|
| `bad_request` | 400 | A field is missing or invalid. `message` says which. |
| `invalid_player` | 400 | The player wasn't found. |
| *(no code)* | 400 | Missing `orderid` or invalid JSON. |
| *(no code)* | 401 | API key missing or invalid. |
| `insufficient_balance` | 402 | Not enough balance for the order. |
| *(no code)* | 403 | IP not allowed (message shows the IP we saw) or account blocked. |
| `blocked` | 403 | The account was blocked while ordering. |
| `not_found` | 404 | Unknown `productId`, `game` or `pack`. |
| *(no code)* | 404 | Order not found, or unknown endpoint. |
| `price_changed` | 409 | The price differs from `expectedPrice`. Read the game again. |
| `out_of_stock` | 409 | The pack is out of stock. |
| `duplicate_order` | 409 | The same `orderid` arrived twice at the same moment. Nothing extra was charged: call `GET /order/:orderid` for the order. |
| `delisted` | 409 | The pack is no longer sold. Read the game again. |
| `not_available` | 409 | The game or pack is switched off. |
| `unpriced` | 409 | The pack has no price right now. |
| *(no code)* | 413 | The request body is over 100 KB. |
| `rate_limited` | 429 | Too many requests. Wait for the seconds in `Retry-After`. |
| `prices_unavailable` | 503 | The live price couldn't be confirmed. Try again shortly. |
| `daily_limit_reached` | 429 | Name check: today's checks for your level are used up. Resets at 00:00 India time. |
| `name_check_not_included` | 403 | Name check: your level has no checks. Buy a higher level. |
| `name_check_unavailable` | 503 | Name check couldn't be made right now. The check was not counted. Try again shortly. |
| `not_supported` | 404 | Name check: this game has no name lookup. |
| `player_check_unavailable` | 503 | The player name couldn't be verified (Roblox). No order was made and nothing was charged. Try again shortly. |
| `unavailable` | 503 | Temporarily unavailable. Try again shortly. |
| `restarting` | 503 | We're restarting. Try again in a minute. |
| *(no code)* | 500, 502, 504 | Result unknown. Follow [Safe retries](#safe-retries). |

---

## Code examples

Order, then wait safely for the result.

**cURL:**

```bash
# 1. Your balance
curl "https://breaktopup.com/api/v1/balance" -H "x-api-key: YOUR_KEY"

# 2. Every pack with its product ID, price and the player fields it needs
curl "https://breaktopup.com/api/v1/products" -H "x-api-key: YOUR_KEY"

# 3. Check the player (optional)
curl -X POST "https://breaktopup.com/api/v1/check-player" \
  -H "x-api-key: YOUR_KEY" -H "Content-Type: application/json" \
  -d '{"productId":"K7M2Q","userid":"12345678","zoneid":"1234"}'

# 4. Place the order (this spends your wallet)
curl --max-time 190 -X POST "https://breaktopup.com/api/v1/order" \
  -H "x-api-key: YOUR_KEY" -H "Content-Type: application/json" \
  -d '{"orderid":"A1001","productId":"K7M2Q","userid":"12345678","zoneid":"1234","expectedPrice":1.5}'

# 5. Its status
curl "https://breaktopup.com/api/v1/order/A1001" -H "x-api-key: YOUR_KEY"
```

Replace `YOUR_KEY`, `PACK_ID`, the player details and `expectedPrice` with real values, and use a new `orderid` for each purchase. The examples place a real order.

---

## Before you go live

- Your HTTP timeout for `POST /order` is at least 190 seconds.
- You save the `orderid` before sending, and never reuse it for a different purchase.
- You decide on `order.status`, not on `success` or the HTTP status.
- You keep checking `pending`, `processing` and `review` orders, without ordering again.
- You send `expectedPrice` and handle `price_changed`.
- You read games and packs from the API instead of hard-coding prices.
- You deliver codes only to the buyer and keep them out of logs.
- Your key is only on your server, with the IP whitelist set.
- Your webhook checks the signature, ignores repeated event ids, and you still check orders that stay open.
