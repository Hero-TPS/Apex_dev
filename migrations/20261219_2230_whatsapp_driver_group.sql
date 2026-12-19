-- migrations/20261219_2230_whatsapp_driver_group.sql
-- Combined bookings message to the driver: sent from "Assign driver" on a client's bookings page,
-- after the ticked bookings are given one driver. One block per trip (date, route, flight, cost,
-- driver notes). What the driver owes or gets is shown once, after the total. English only, like
-- the single driver message. Built-in, so it can be edited on WhatsApp Messages but not deleted.
-- Safe to run more than once: an existing row is left as it is.

INSERT INTO whatsapp_templates (template_key, label, placement, recipient, show_on_clients, body, body_af, active, sort_order, is_builtin)
SELECT 'driver_group', 'Combined bookings message to driver', 'driver_group', 'client', 0,
'Good day {driver_name}! 🚗

You have {booking_count} bookings allocated to you:

👤 Client: {client_name}
📱 Client phone: {client_phone}
👤 Picking up: {passenger_name}
📱 Passenger phone: {passenger_phone}

{trips}

💰 Total: {cost_total}

{if no_booking_fee}
✅ No booking fee — full amount goes to you.
{if paid_to_apex}
📲 These are {payment_method} bookings with no booking fee. Apex Transit will pay you {settlement_amount} once payment is received from the client.
{else}
💵 These are cash bookings with no booking fee. No payment due to Apex Transit.
{/if}
{else}
{if has_booking_fee}
💼 Apex Booking Fee: {booking_fee}
{if paid_to_apex}
📲 These are {payment_method} bookings. Apex Transit will pay you {settlement_amount} (after deducting the booking fee) once payment is received from the client.
{else}
💵 These are cash bookings. Please pay Apex Transit the booking fee of {settlement_amount}.
{/if}
{else}
{if paid_to_apex}
📲 These are {payment_method} bookings.
{else}
💵 These are cash bookings.
{/if}
{/if}
{/if}

Thank you! 🙏
Drive safe! 🚗', NULL, 1, 125, 1
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM whatsapp_templates x WHERE x.template_key = 'driver_group');
