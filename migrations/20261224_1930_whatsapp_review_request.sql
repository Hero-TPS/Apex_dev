-- migrations/20261224_1930_whatsapp_review_request.sql
-- Review request: a WhatsApp message asking the client for a Google and / or Facebook review, and two
-- snippets that hold the links. It is in the WhatsApp menu of a booking, and offered in a popup when
-- a trip is marked done (until it has been sent once to that client).
-- The links start empty: a line with an empty link is left out, and with both empty the message is
-- not offered at all. Fill them in under WhatsApp Messages.
-- Built-in, so they can be edited but not deleted.
-- Safe to run more than once: existing rows are left as they are.

INSERT INTO whatsapp_templates (template_key, label, placement, recipient, show_on_clients, body, body_af, active, sort_order, is_builtin)
SELECT 'review_request', 'Review request', 'booking_menu', 'client', 0,
'Hi {client_name} 👋

Thank you for travelling with {business_name}!

A short review of your trip would help me a lot. It only takes a minute:

⭐ Google: {google_review_link}
👍 Facebook: {facebook_review_link}

Thank you! 🙏
{business_owner}',
'Hallo {client_name} 👋

Dankie dat jy saam met {business_name} gery het!

''n Kort resensie oor jou rit sal my baie help. Dit vat net ''n minuut:

⭐ Google: {google_review_link}
👍 Facebook: {facebook_review_link}

Baie dankie! 🙏
{business_owner}',
1,
(SELECT COALESCE(MAX(t.sort_order), 0) + 10 FROM whatsapp_templates t WHERE t.placement = 'booking_menu'),
1
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM whatsapp_templates x WHERE x.template_key = 'review_request');

INSERT INTO whatsapp_templates (template_key, label, placement, recipient, body, body_af, active, sort_order, is_builtin)
SELECT 'google_review_link', 'Google review link', 'snippet', 'client', '', NULL, 1, 940, 1
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM whatsapp_templates x WHERE x.template_key = 'google_review_link');

INSERT INTO whatsapp_templates (template_key, label, placement, recipient, body, body_af, active, sort_order, is_builtin)
SELECT 'facebook_review_link', 'Facebook review link', 'snippet', 'client', '', NULL, 1, 950, 1
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM whatsapp_templates x WHERE x.template_key = 'facebook_review_link');
