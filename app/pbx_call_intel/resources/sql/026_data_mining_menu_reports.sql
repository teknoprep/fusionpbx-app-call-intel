-- Data Mining menu now opens the reports page; the questions editor lives under Questionnaire. Only our own menu row. Idempotent.
BEGIN;
UPDATE v_menu_items SET menu_item_link = '/app/pbx_call_intel/data_mining_reports.php'
 WHERE menu_item_uuid = '7e54e7f5-6a36-47b7-a197-e8e8b63bdd0a';
COMMIT;
