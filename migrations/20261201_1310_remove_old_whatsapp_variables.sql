-- migrations/20261201_1310_remove_old_whatsapp_variables.sql
-- Removes the old WhatsApp notice system variables. Their text was copied into the WhatsApp snippets by
-- migration 20261130_2300_whatsapp_snippets.sql, and nothing reads them any more. Only runs when all four
-- snippets exist, so the text is never lost. Their entries in system_variable_history (if any) are kept.
-- Safe to run more than once.

DELETE FROM system_variables
WHERE name IN (
        'airport_pickup_notice',
        'airport_pickup_notice_af',
        'after_hours_notice_af',
        'return_trip_line_af',
        'return_trip_tbc_line_af'
    )
  AND (SELECT COUNT(*) FROM whatsapp_templates
       WHERE placement = 'snippet'
         AND template_key IN ('airport_pickup_notice', 'after_hours_notice', 'return_trip_line', 'return_trip_tbc_line')) = 4;
