# UrbanX real-time changes for Flutter

## Connection

- Soketi WebSocket: `wss://ws.hawkhorizon.com:443`. Existing Pusher app key use karein.
- Private channel auth: `POST https://urban.hawkhorizon.com/api/broadcasting/auth`. Bearer token, `socket_id` aur `channel_name` bhejein. Neeche raw Pusher channel names hain. Laravel Echo use kar rahe hain to `private()` prefix khud lagata hai.
- Screen open par subscribe karke REST se current data aik dafa load karein. Reconnect ya app foreground mein wapas aane par aik dafa sync karein. Live screen updates Soketi se aur background alerts FCM se aayenge.

## Screen aur event

| Screen | Private channel | Event aur action |
|---|---|---|
| Driver support chat | `private-support-request.{id}` | `support.message` par reply add karein, `message_id` se duplicate rokain. `support.request.status` par request status update karein. Catch-up: `GET /api/driver/support/requests/{id}/messages`. |
| Driver available rides | `private-driver.{userId}` | `ride.requested` par `GET /api/driver/get-rides` aik dafa call karein. `ride.unavailable` par offer hata dein. `ride.status.updated` par active assignment sync karein. |
| Customer ride tracking | `private-ride.{rideId}` | `ride.offer.created`, `ride.status.updated` aur `driver.location` se offers, status aur map update karein. |
| Delivery Rider jobs | `private-driver.{userId}` | `delivery.offer.created` ya `ride.status.updated` par `GET /api/restaurant/delivery/get-rides` aik dafa call karein. Offer countdown ke liye server ka `offer_expires_at` use karein. |
| Customer aur assigned Rider food order | `private-restaurant-order.{orderId}` | `order.updated` par status aur `rider.location.updated` par map update karein. |
| Partner order inbox | `private-restaurant-orders.{restaurantId}` | `order.updated` par list update karein ya `GET /api/restaurant/orders` aik dafa call karein. ID `GET /api/restaurant/home` ke `restaurant.id` se lein. |

Delivery Rider online ho to location `POST /api/restaurant/delivery/update-location` par bhejte rahein. Waiting rider ke liye `order_id` optional hai. Dispatch recent location se rider ki availability check karta hai. `get-rides` sirf pehle se bheja gaya offer read karta hai. Location ke liye POST endpoint use karein.

## Phone par test

1. Driver chat **#18** khuli rakh kar admin reply bhejein. Reply foran aur sirf aik baar nazar aaye.
2. Nayi taxi ride request karein. Driver ko offer aur Customer ko status/location update live milay.
3. Do food riders online hon. Partner se order accept karein. Nearest rider ko offer milay. Reject ya expire hone par next rider ko mile. Expired offers server ke scheduled sweep par aagay jate hain.
4. Partner inbox khuli rakh kar Customer se naya order place karein. Order list mein khud aa jaye.
5. Connection band karke wapas connect karein. Missed data aik REST sync se aa jaye. App background mein ho to FCM alert check karein.

Har screen pass hone ke baad uska recurring GET timer aur Firebase Realtime Database listener hata dein. Network tab mein confirm karein ke initial load ke baad GET sirf event, reconnect ya user action par aa raha hai.
