# Meezan EPG sandbox integration

This document describes the backend sandbox flow and the API contract for mobile clients. Merchant credentials are server-only and must never be embedded in any APK.

## Scope

- Food checkout: customer card payment through Meezan; restaurant is notified only after server verification.
- Taxi and parcel fares: remain driver-collected. Drivers and delivery riders can pay an existing outstanding ledger balance through a Meezan wallet-top-up flow.
- Rentals: rental charges and the refundable security deposit are cash-only for now. The deposit is separate, configured per vehicle, and copied onto the booking.
- This backend does not save card data or trust app screenshots/redirect success as proof of payment.

## Configure sandbox on the Laravel server

Set these in the server `.env` (do not add values to Git or mobile build files):

```dotenv
MEEZAN_ENABLED=true
MEEZAN_BASE_URL=https://test-securepayment.meezanbank.com:9716/payment/rest
MEEZAN_USERNAME=<sandbox username>
MEEZAN_PASSWORD=<sandbox password>
MEEZAN_CURRENCY=586
MEEZAN_RETURN_URL=https://<your-domain>/payments/meezan/return
MEEZAN_SESSION_TIMEOUT=1200
```

For cPanel MariaDB staging environments whose default table engine is MyISAM, also set `DB_ENGINE=InnoDB` in the staging `.env`. Leave it unset in other environments to preserve their configured default.

Apply the `meezan_payment_attempts` and rental security-deposit migrations before enabling the feature. Keep production credentials separate; production settings are not part of this sandbox configuration.

On the Laravel host, add the sandbox values to `.env`, then run the four migrations in this branch and refresh Laravel's config cache. Leave `MEEZAN_ENABLED=false` until the credentials and return URL are configured.

## Food checkout

1. Place an order with `payment_method: "card"` using the existing customer endpoint `POST /api/restaurant/customer/place-order`.
2. The response includes the created order. It remains unpaid and is not shown to the restaurant.
3. Start hosted checkout:

```http
POST /api/payments/meezan/start
Authorization: Bearer <customer token>
Content-Type: application/json
```

```json
{
  "purpose": "food_order",
  "reference_id": 123
}
```

The amount is read from the saved order on the server. Do not send a client-computed amount.

Example response:

```json
{
  "payment": {
    "id": 501,
    "purpose": "food_order",
    "status": "pending",
    "amount": "1532.86",
    "currency": "586",
    "merchant_order_number": "UX...",
    "gateway_order_id": "...",
    "form_url": "https://test-securepayment.meezanbank.com/..."
  }
}
```

Open `form_url` in a secure browser/custom tab or supported WebView. When the app resumes, verify with the authenticated API:

```http
POST /api/payments/meezan/501/verify
Authorization: Bearer <customer token>
```

HTTP `200` with `payment.status: "succeeded"` means the backend has verified the bank status, amount, and currency and released the order to the restaurant. HTTP `202` means the bank has not confirmed it yet; show a pending state and allow the customer to retry verification. Never mark the order paid based only on the redirect or an image of a receipt.

If a paid food order is subsequently cancelled through an allowed cancellation path, the backend requests a full Meezan refund before completing the cancellation. The order carries `refund_status: "pending"` while that bank call is in progress and `"refunded"` after confirmation. If the bank response is lost or unclear, cancellation is held for reconciliation so the app must not automatically retry a refund and risk charging the bank twice.

## Rentals

For now, create rental transactions with `payment_method: "cash"` through `POST /api/chauffeurs/transaction`. Meezan checkout does not accept rental transactions in this sandbox build. The booking response includes `security_deposit_amount` and `security_deposit_status`; the deposit is separate from the rental charge and cash-only. Admin records collection and later marks it refunded or withheld with a reason. Card support and cancellation/refund policy can be added after the client confirms the rental payment rules.

Example transaction request:

```json
{
  "booking_id": 902,
  "payment_method": "cash"
}
```

The booking response includes fields like:

```json
{
  "booking": {
    "id": 902,
    "total_amount": "25000.00",
    "security_deposit_amount": "5000.00",
    "security_deposit_status": "cash_due"
  }
}
```

## Driver and delivery-rider balance settlement

Both taxi drivers (`driver` role) and delivery riders (`rider` role) use their authenticated app token. The amount is capped by the current outstanding ledger balance; this endpoint settles that amount and does not create a positive stored wallet credit.

```json
{
  "purpose": "wallet_topup",
  "reference_id": <authenticated user id>,
  "amount": 2500.00
}
```

Start the payment, open `form_url`, and call the same verify endpoint using the returned payment ID. The ledger is reduced only after bank confirmation. The driver app must not show a top-up as complete before `payment.status` is `succeeded`.

Example verified response:

```json
{
  "payment": {
    "id": 502,
    "purpose": "wallet_topup",
    "status": "succeeded",
    "amount": "2500.00",
    "currency": "586",
    "merchant_order_number": "UX...",
    "gateway_order_id": "...",
    "verified_at": "2026-12-11T08:30:00.000000Z"
  }
}
```

## Rental cash security deposit

- Admin configures `security_deposit_amount` on each vehicle.
- New bookings copy the current vehicle deposit amount into the booking; later vehicle edits do not change that booking’s snapshot.
- Booking payload status starts as `cash_due` (or `not_required` if the amount is zero).
- Admin can record `cash_collected`, then later record `refunded` or `withheld`. A reason is required for `withheld`.
- Do not add the security deposit to the Meezan rental-charge amount.

## Failure handling and security

- The app supplies only a service reference; the backend calculates/loads the payable amount and owns all Meezan credentials.
- The app must authenticate both start and verify requests. Users can only pay their own order, booking transaction, or driver balance.
- `orderStatus == 2`, the expected amount in minor units, expected currency, and matching bank order references are required before success is recorded.
- Repeated checkout starts reuse the active attempt for the same user and payable item. Repeated verification is idempotent. A bank-confirmed response with mismatched details returns HTTP `409` and requires support reconciliation; do not ask the customer to pay again blindly. A temporary bank lookup failure returns HTTP `502`; retry verification.
- If the bank confirms payment but the backend can no longer apply it (for example, the order was cancelled or the outstanding balance changed), the backend attempts a full refund. The API returns `409` with `payment.status: "refunded"` if the refund is confirmed. If refund confirmation is uncertain, status becomes `reconciliation_required`; the app must stop retries and show the merchant reference to support.
- Do not log card numbers or credentials. The backend stores an allowlisted subset of bank response fields only.
- Rental charges and deposits are cash-only for now, per the current decision. No rental cancellation/refund policy is implemented in Meezan because rentals are outside this card sandbox scope.
