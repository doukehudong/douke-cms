<?php
// 一次性迁移：给已安装的 geo-cms 增加 sites.template 列（支持多模板）。
// 用法：浏览器访问 https://你的域名/geo-cms/upgrade_templates.php 或 CLI 运行 php upgrade_templates.php
// 可重复执行（已存在则跳过）。执行完可删除本文件。
require_once __DIR__ . '/lib.php';
try {
    cms_db()->exec("ALTER TABLE sites ADD COLUMN template VARCHAR(40) NOT NULL DEFAULT 'default'");
    echo "OK: sites.template 已添加（默认 default）\n";
} catch (Exception $e) {
    $msg = $e->getMessage();
    if (stripos($msg, 'duplicate column') !== false || stripos($msg, '1060') !== false || stripos($msg, 'already exists') !== false) {
        echo "OK: sites.template 已存在，跳过\n";
    } else {
        echo "ERR: " . $msg . "\n";
    }
}
