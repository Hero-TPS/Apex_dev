-- migrations/20261201_1300_whatsapp_show_on_clients.sql
-- "Also show on the Clients pages" becomes a setting per message (show_on_clients) instead of a rule
-- worked out from the placeholders. Messages to the client that show on the Clients pages today
-- (every placeholder in the English text is a client placeholder) start ticked, so nothing changes there.
-- The pre-tick only runs while no message is ticked yet, so running this again never undoes your choices.
-- Safe to run more than once.

ALTER TABLE whatsapp_templates
    ADD COLUMN IF NOT EXISTS show_on_clients TINYINT(1) NOT NULL DEFAULT 0 AFTER recipient;

UPDATE whatsapp_templates
SET show_on_clients = 1
WHERE placement = 'booking_menu'
  AND recipient = 'client'
  AND REGEXP_REPLACE(body, '\\{(if\\s+!?)?(client_name|client_phone|business_owner|business_name|payment_details)\\}', '')
      NOT REGEXP '\\{(if\\s+!?)?[A-Za-z0-9_]+\\}'
  AND (SELECT COUNT(*) FROM (SELECT id FROM whatsapp_templates WHERE show_on_clients = 1) AS already_ticked) = 0;
