-- 给 categories 表增加 sort_order 列（导航栏目自定义排序）
-- 适用于已安装用户：手动执行本文件即可。
ALTER TABLE categories
  ADD COLUMN sort_order INT NOT NULL DEFAULT 0
  COMMENT '导航排序（数字越小越靠前）'
  AFTER slug;
