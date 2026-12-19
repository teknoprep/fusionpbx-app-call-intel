-- "Data Mining" tab: menu item under AI Call Analysis (superadmin + admin) and its menu-language rows. Only our own menu rows. Idempotent.
BEGIN;
INSERT INTO v_menu_items (menu_item_uuid,menu_uuid,menu_item_parent_uuid,menu_item_title,menu_item_link,menu_item_category,menu_item_protected,menu_item_order,uuid,insert_date) SELECT '7e54e7f5-6a36-47b7-a197-e8e8b63bdd0a','b4750c3f-2a86-b00d-b7d0-345c14eca286','618c5efa-01a9-466c-b9fd-e4de9291308d','Data Mining','/app/pbx_call_intel/data_mining.php','internal','false',NULL,'ac8190df-5513-4dc8-84b1-76c2c7af2070',now() WHERE NOT EXISTS (SELECT 1 FROM v_menu_items WHERE menu_item_uuid='7e54e7f5-6a36-47b7-a197-e8e8b63bdd0a');
INSERT INTO v_menu_item_groups (menu_item_group_uuid,menu_uuid,menu_item_uuid,group_name,group_uuid,insert_date) SELECT 'e0444662-9152-40ec-9686-e35f4f004449','b4750c3f-2a86-b00d-b7d0-345c14eca286','7e54e7f5-6a36-47b7-a197-e8e8b63bdd0a','superadmin','70e83df3-101f-4736-89a8-85b08c7d1e34',now() WHERE NOT EXISTS (SELECT 1 FROM v_menu_item_groups WHERE menu_item_group_uuid='e0444662-9152-40ec-9686-e35f4f004449');
INSERT INTO v_menu_item_groups (menu_item_group_uuid,menu_uuid,menu_item_uuid,group_name,group_uuid,insert_date) SELECT 'f1a7c3d8-2b64-4e19-9d05-6c8a3e7b2f41','b4750c3f-2a86-b00d-b7d0-345c14eca286','7e54e7f5-6a36-47b7-a197-e8e8b63bdd0a','admin','7eca2311-759f-4529-8582-31b82cc1c498',now() WHERE NOT EXISTS (SELECT 1 FROM v_menu_item_groups WHERE menu_item_group_uuid='f1a7c3d8-2b64-4e19-9d05-6c8a3e7b2f41');
-- one title row per existing menu language (FusionPBX skips items without one), for this item only
INSERT INTO v_menu_languages (menu_language_uuid, menu_uuid, menu_item_uuid, menu_language, menu_item_title, insert_date)
SELECT md5(i.menu_item_uuid::text || '|' || l.menu_language)::uuid, i.menu_uuid, i.menu_item_uuid, l.menu_language, i.menu_item_title, now()
FROM v_menu_items i
JOIN (SELECT DISTINCT menu_uuid, menu_language FROM v_menu_languages) l ON l.menu_uuid = i.menu_uuid
WHERE i.menu_item_uuid = '7e54e7f5-6a36-47b7-a197-e8e8b63bdd0a'
  AND NOT EXISTS (SELECT 1 FROM v_menu_languages x WHERE x.menu_uuid = i.menu_uuid AND x.menu_item_uuid = i.menu_item_uuid AND x.menu_language = l.menu_language);
COMMIT;
