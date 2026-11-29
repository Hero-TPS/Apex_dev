-- migrations/20261129_2100_remove_budgeting.sql
-- The Budgeting module (Weekly Budget Plan / AI budget advisor) has been removed from the code.
-- This removes what only it used: its AI cache table, its four System Variables with their history, and the
-- rent/debt earmark amounts stored on bookings (bookings.earmarked_rent, bookings.earmarked_debt).
-- car_rental_price is NOT touched: Uber and the balance sheet still use it.
-- Deletes data. Take a backup first (Services → Database Updates → Backup). Safe to run twice.

DROP TABLE IF EXISTS ai_recommendations;

DELETE FROM system_variables
WHERE name IN ('rent', 'debt_payment', 'living_expenses_daily', 'ai_prompt_template');

DELETE FROM system_variable_history
WHERE variable_name IN ('rent', 'debt_payment', 'living_expenses_daily', 'ai_prompt_template');

ALTER TABLE bookings
    DROP COLUMN IF EXISTS earmarked_rent,
    DROP COLUMN IF EXISTS earmarked_debt;
