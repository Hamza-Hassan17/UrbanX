# UrbanX | Flutter handoff

Scope: KYC, mid-trip taxi reassignment, Staff Chat, and customer-paid food delivery charges. API base: https://urban.hawkhorizon.com. Use the signed-in user's bearer token for mobile REST calls and private-channel authorization.

## 1. Mandatory license | Driver and Delivery Rider apps

Status: backend changes are local. Integrate and test after the release is deployed.

- Dono apps mein License step required rakhein. Existing form ko 'optional' na dikhayein. License number aur front/back images ke baghair KYC submit na karein.
- Upload: POST /api/driver/license/update, multipart/form-data. Required fields: name, license_number, front_picture, back_picture. address Taxi Driver ke liye required hai aur Delivery Rider ke liye optional hai.
- Existing document load: GET /api/driver/license. Submit KYC: POST /api/driver/verification/submit. Status: GET /api/driver/verification/status.
- HTTP 400 aur missing array mein license aaye to License step highlight karein. Example: {"missing":["license"]}. Successful submission returns HTTP 200 and status "submitted". Already approved accounts may return "approved". Existing approved accounts ko naya KYC flow force na karein.
- Device check: dono roles mein license ke baghair submission fail ho. Valid number aur dono photos upload karne aur baqi KYC complete karne ke baad status submitted aaye.

## 2. Mid-trip taxi reassignment | Customer and Driver apps

Status: backend and admin UI changes are local. Nearest selection admin dashboard mein hoti hai. Flutter mein nearest-driver selection UI required nahi hai.

- Admin customer ki current pickup location select karta hai, phir specific driver ya Nearest available driver choose karta hai. Nearest selection eligible same-vehicle drivers ke recent GPS par based hai.
- Customer: private-ride.{rideId} par ride.status.updated receive ho to isi ride ID ki new driver information aur pickup apply karein. Replacement ride status accepted par wapas aata hai. Map aur ride progress ko updated pickup se sync karein.
- Replacement Driver: private-driver.{userId} par ride.status.updated receive ho to GET /api/driver/get-rides aik dafa call karein. Response mein active_ride render karein. Existing fare preserve hoti hai.
- Previous Driver: private-driver.{userId} par ride.unavailable receive ho to matching active ride clear karein aur GET /api/driver/get-rides se state sync karein. Event example: {"ride_id":1013}. Kisi doosri ride ka event current ride ko clear na kare.
- Reconnect par current state aik dafa REST se fetch karein. Same ride ID ko nayi booking samajh kar duplicate card na banayein.
- Device check: started taxi ride par pickup location change karke nearest ya manual driver assign karein. Old Driver ka ride clear ho, replacement Driver ko updated pickup mile, Customer ko new driver nazar aaye aur fare same rahe.

## 3. Staff Chat | Admin web only

Status: local. Deployment requires the staff_chat_messages database migration.

- Dashboard > Staff Chat mein aik shared room hai. Admins, superadmins, operators, managers, dispatchers aur finance staff use kar sakte hain.
- Web uses private-staff-chat and staff.message. Flutter mein koi screen, channel subscription ya API integration required nahi hai.
- Device/browser check: do staff sessions open rakhein. Message bina page reload receive ho. Reconnect par missed messages load hon. Customer, driver aur rider accounts ko access na mile.

## 4. Customer-paid charges | Customer and Delivery Rider apps

Status: production on commit 4fa9269. Policy applies to new food delivery orders. Existing orders retain their original charge policy.

- Customer quote: GET /api/restaurant/customer/calculate-delivery-fare with restaurant_id, delivery_lat and delivery_lang. Use total_fare (same as customer_delivery_total) as the customer delivery total. delivery_fee is the rider's base fee. delivery_platform_share and delivery_sst are already included in total_fare.
- Customer order confirmation: POST /api/restaurant/customer/place-order ke response mein order.total_price authoritative hai. Existing checkout taxes, discounts, tips and small-order fees ko API ke saved total ke mutabiq render karein.
- Rider detail: GET /api/restaurant/delivery/my-deliveries/{ride_id}. Bill Summary mein bill.total aur COD ke liye cash_to_collect use karein. bill.platform_fee already includes bill.delivery_platform_share and bill.delivery_sst. Agar breakdown lines alag show karein to unko bill total mein dobara add na karein.
- Rider earnings: API ke earning fields se net aur completed earned value render karein. New order par platform_share aur tax zero hain. Tip rider ko milti hai. Purane order ki existing deductions API se dikhayein.
- Example: food Rs. 1,300.00 + delivery Rs. 195.00 + platform share Rs. 20.00 + delivery SST Rs. 9.29 = customer total Rs. 1,524.29 (no other fees, discount, or tip). Rider base earnings Rs. 195.00.
- Device check: fresh COD order place karein. Checkout total, order bill aur cash-to-collect match karein. Delivery complete hone ke baad rider ko full delivery fee plus tip show ho. Purana order open karke saved breakdown verify karein.

## Realtime configuration

Soketi: wss://ws.hawkhorizon.com:443 with the existing public Pusher app key. Authorize private channels via POST /api/broadcasting/auth with bearer token, socket_id and channel_name. Exact names above are raw Pusher names. Laravel Echo private() adds the private- prefix. FCM is used for background alerts.
