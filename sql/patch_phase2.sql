-- Phase2 补丁：给 sites 增加 GEO 模板变量字典
ALTER TABLE sites ADD COLUMN vars JSON AFTER tdk_description COMMENT 'GEO 模板变量字典（JSON，如 {"城市":"北京","电话":"010-123"}）';
