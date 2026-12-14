<?php
// 文章详情页（走模板分发器，与 index.php 文章路由共用同一套模板，保证样式一致）
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/template.php';
$id = isset($_GET['id']) ? intval($_GET['id']) : 0;
$st = cms_db()->prepare('SELECT * FROM articles WHERE id=? AND status=\'publish\' LIMIT 1');
$st->execute([$id]);
$art = $st->fetch();
if (!$art) { http_response_code(404); echo cms_t('文章不存在', 'Article not found'); exit; }
// v2026.09.30 修：这里漏了语言回退——从 /article.php?id=N 进入的详情页，标题与正文一直是中文
cms_art_i18n($art);
// v2026.09.18 站群继承：允许访问「本站 + 可继承祖先站」的内容，并按当前访问站变量渲染
$hostSite = cms_site_by_host();
if ($hostSite && !in_array(intval($art['site_id']), cms_scope_ids($hostSite), true)) { http_response_code(404); echo cms_t('文章不存在', 'Article not found'); exit; }
$site = $hostSite ?: cms_site_by_id($art['site_id']);
$GLOBALS['_dk_cur_site'] = $site; // v2026.09.19：导航/栏目/面包屑链接跟随当前站点
// 与 index.php 的详情路由保持一致：记录访问日志（统计/蜘蛛识别）
cms_log_crawler(intval($site['id']));
$vars = cms_vars($site);
$art['content'] = cms_render($art['content'], $vars);
$art['content'] = cms_internal_links($art['content'], cms_scope_ids($site));
$art['title'] = cms_render($art['title'], $vars);
if ($hostSite) $art['url'] = cms_url_local($art['url']);
header('Content-Type: text/html; charset=utf-8');
echo cms_tpl('article', $vars, $art);
