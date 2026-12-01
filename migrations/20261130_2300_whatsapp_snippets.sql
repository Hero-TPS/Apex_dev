-- migrations/20261130_2300_whatsapp_snippets.sql
-- Moves the WhatsApp notices out of System Variables into WhatsApp Messages, as built-in snippets
-- (placement 'snippet'): the airport pickup notice, the after-hours notice and the two same-day
-- return lines, each with an English and an Afrikaans text (empty Afrikaans = send the English).
-- The text you have now is copied over:
--   - airport pickup notice (English) from the airport_pickup_notice system variable
--   - the Afrikaans texts from the *_af system variables, as the code used them until now
--     (a variable never saved keeps its built-in default; an empty one means "send the English")
--   - the English after-hours notice and English return lines, which were fixed in the code
-- The old system variable rows are left in the database for now and no longer used; a later
-- migration removes them once this has been tested.
-- Safe to run more than once.

INSERT INTO whatsapp_templates (template_key, label, placement, recipient, body, body_af, active, sort_order, is_builtin)
SELECT 'airport_pickup_notice', 'Cape Town Airport pickup notice', 'snippet', 'client',
    COALESCE(
        (SELECT NULLIF(TRIM(sv.value), '') FROM system_variables sv WHERE sv.name = 'airport_pickup_notice'),
        'Please ensure that your phone is on and connected after you''ve landed.'
    ),
    IF(
        EXISTS (SELECT 1 FROM system_variables sv WHERE sv.name = 'airport_pickup_notice_af'),
        (SELECT NULLIF(TRIM(sv.value), '') FROM system_variables sv WHERE sv.name = 'airport_pickup_notice_af'),
        'Maak asseblief seker dat u foon aan en gekoppel is nadat u geland het.'
    ),
    1, 900, 1
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM whatsapp_templates x WHERE x.template_key = 'airport_pickup_notice');

-- The Afrikaans after-hours notice only counted when it held {amount}; otherwise the default was sent.
INSERT INTO whatsapp_templates (template_key, label, placement, recipient, body, body_af, active, sort_order, is_builtin)
SELECT 'after_hours_notice', 'After-hours notice', 'snippet', 'client',
    'This is an after-hours trip — a R{amount} after-hours surcharge is included in the cost.',
    COALESCE(
        (SELECT TRIM(sv.value) FROM system_variables sv
         WHERE sv.name = 'after_hours_notice_af' AND sv.value LIKE '%{amount}%'),
        'Dit is ''n na-ure rit — ''n na-ure toeslag van R{amount} is by die koste ingesluit.'
    ),
    1, 910, 1
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM whatsapp_templates x WHERE x.template_key = 'after_hours_notice');

INSERT INTO whatsapp_templates (template_key, label, placement, recipient, body, body_af, active, sort_order, is_builtin)
SELECT 'return_trip_line', 'Same-day return line', 'snippet', 'client',
    'Return pick-up at {time} from {place}',
    (SELECT NULLIF(TRIM(sv.value), '') FROM system_variables sv WHERE sv.name = 'return_trip_line_af'),
    1, 920, 1
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM whatsapp_templates x WHERE x.template_key = 'return_trip_line');

INSERT INTO whatsapp_templates (template_key, label, placement, recipient, body, body_af, active, sort_order, is_builtin)
SELECT 'return_trip_tbc_line', 'Same-day return line, time not yet known', 'snippet', 'client',
    'Return pick-up from {place}: time to be confirmed',
    (SELECT NULLIF(TRIM(sv.value), '') FROM system_variables sv WHERE sv.name = 'return_trip_tbc_line_af'),
    1, 930, 1
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM whatsapp_templates x WHERE x.template_key = 'return_trip_tbc_line');
