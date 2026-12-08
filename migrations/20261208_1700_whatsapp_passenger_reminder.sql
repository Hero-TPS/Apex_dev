-- migrations/20261208_1700_whatsapp_passenger_reminder.sql
-- Passenger version of the tomorrow reminder: shows as "⏰ Tomorrow reminder" under "To passenger"
-- in the WhatsApp menu of a booking whose trip is tomorrow (the client gets the existing
-- evening_confirmation text). English only, like every passenger message. Built-in, so it can be
-- edited on WhatsApp Messages but not deleted. Safe to run more than once: an existing row is left
-- as it is.

INSERT INTO whatsapp_templates (template_key, label, placement, recipient, show_on_clients, body, body_af, active, sort_order, is_builtin)
SELECT 'passenger_reminder', 'Passenger reminder (tomorrow)', 'evening', 'passenger', 0,
'Hi {passenger_name} 👋
Just a reminder of your trip tomorrow with {business_name}.

📅 {date} at {time}
📍 From: {pickup}
🏁 To: {destination}
✈️ Flight: {flight_number}

🚗 Driver: {driver_name}
📞 Driver phone: {driver_phone}

Please reply here if anything changes.
{business_owner}', NULL, 1, 105, 1
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM whatsapp_templates x WHERE x.template_key = 'passenger_reminder');
