-- 询盘(leads)/投诉(complaints) 表增加 page_url 列（记录提交来源页面链接）
-- 适用于已安装用户：手动执行本文件即可。旧数据 page_url 为空，后台显示「—」。
ALTER TABLE leads
  ADD COLUMN page_url VARCHAR(500) NOT NULL DEFAULT ''
  COMMENT '提交来源页面链接' AFTER ip;

ALTER TABLE complaints
  ADD COLUMN page_url VARCHAR(500) NOT NULL DEFAULT ''
  COMMENT '提交来源页面链接' AFTER ip;
