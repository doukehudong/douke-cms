-- 给 articles 表增加 author 列（第三方平台 webhook 的 author_id 作者）
-- 适用于已安装用户：手动执行本文件，或在 install.php 升级流程中调用。
ALTER TABLE articles
  ADD COLUMN author VARCHAR(120) NOT NULL DEFAULT ''
  COMMENT '作者（第三方平台 webhook 的 author_id）'
  AFTER summary;
