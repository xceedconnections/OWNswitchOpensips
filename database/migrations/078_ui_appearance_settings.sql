-- Settings → Font setting defaults (bluish theme + compact font).
INSERT INTO system_settings (setting_key, setting_value, updated_by)
SELECT 'ui_font_size', 'small', NULL
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM system_settings WHERE setting_key = 'ui_font_size'
);

INSERT INTO system_settings (setting_key, setting_value, updated_by)
SELECT 'ui_theme', 'light', NULL
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM system_settings WHERE setting_key = 'ui_theme'
);
