<?php
// 动态 sitemap（v2026.10.24b：单文件全量 + 文件缓存 + HTML 浏览页）
//   /sitemap.xml   → 一个 urlset 包含全部 URL（主站文章 + 各分站首页，中英双语 ≈ 1 万+ 条）
//                    结果缓存到 runtime/（被 .htaccess 禁外访），1 小时内命中缓存直接吐文件（毫秒级）；
//                    过期后首次访问重建（几秒），重建时顺带刷新 sitemap.html。
//   /sitemap.html  → 人工浏览页（带排版，按「首页/主站文章/分站首页」分组列出全部中文链接，只给人看）
//   /{分站slug}/sitemap.xml / 子域 sitemap → 该分站单个 urlset（数据量小，保持原样）
// .htaccess 需有两条规则（均已上线）：
//   RewriteRule ^sitemap\.xml$  sitemap.php [L,QSA]
//   RewriteRule ^sitemap\.html$ sitemap.php?mode=html [L,QSA]
require_once __DIR__ . '/lib.php';
while (ob_get_level()) { @ob_end_clean(); } // 清掉 lib.php 可能产生的任何输出，保证 XML/HTML 干净
header('Content-Type: application/xml; charset=utf-8');

$pdo = cms_db();
$site = cms_site_by_host();
if (!$site && !empty($_GET['site'])) $site = cms_site_by_slug((string)$_GET['site']);
$langOn = cms_lang_enabled() === 'both';
$mode = (isset($_GET['mode']) && $_GET['mode'] === 'html') ? 'html' : 'xml';

$loc = function ($u) use ($site) { return $site ? cms_url_for_site($u, $site) : (string)$u; };
$lastmod = function ($ts) { return $ts ? date('c', strtotime((string)$ts)) : date('c'); };

// 生成单个条目的 url 文本：双语开启时输出中/英两条，各带 xhtml:link 互指
$emitUrls = function ($u, $ts, $freq, $pri) use ($langOn, $loc, $lastmod) {
    $zh = trim((string)cms_url_for_lang($loc($u), 'zh'));
    if ($zh === '') return '';
    $lm = $lastmod($ts);
    $alt = '';
    if ($langOn) {
        $en = cms_url_for_lang($zh, 'en');
        $alt = '<xhtml:link rel="alternate" hreflang="zh-CN" href="' . htmlspecialchars($zh, ENT_XML1) . '"/>'
             . '<xhtml:link rel="alternate" hreflang="en" href="' . htmlspecialchars($en, ENT_XML1) . '"/>'
             . '<xhtml:link rel="alternate" hreflang="x-default" href="' . htmlspecialchars($zh, ENT_XML1) . '"/>';
    }
    $x = "  <url><loc>" . htmlspecialchars($zh, ENT_XML1) . "</loc>" . $alt . "<lastmod>" . $lm . "</lastmod><changefreq>" . $freq . "</changefreq><priority>" . $pri . "</priority></url>\n";
    if ($langOn) {
        $x .= "  <url><loc>" . htmlspecialchars(cms_url_for_lang($zh, 'en'), ENT_XML1) . "</loc>" . $alt . "<lastmod>" . $lm . "</lastmod><changefreq>" . $freq . "</changefreq><priority>" . $pri . "</priority></url>\n";
    }
    return $x;
};

// ---- 缓存：命中直接吐文件（runtime/ 被 .htaccess 禁外访） ----
$CACHE_DIR = __DIR__ . '/runtime';
$CACHE_TTL = 3600;
$cacheServe = function ($key) use ($CACHE_DIR, $CACHE_TTL) {
    $f = $CACHE_DIR . '/sitemap_' . md5($key) . '.xml';
    if (is_file($f) && (time() - filemtime($f)) < $CACHE_TTL) { readfile($f); exit; }
    return $f;
};
$cachePath = function ($key) use ($CACHE_DIR) { return $CACHE_DIR . '/sitemap_' . md5($key) . '.xml'; };
$cacheSave = function ($file, $content) {
    if ($file) { @file_put_contents($file, $content); }
};

if ($site) {
    // ---------- 分站 sitemap：单个 urlset（沿用旧逻辑 + 缓存） ----------
    $cf = $cacheServe('site_' . $site['id']);
    $scope = cms_scope_ids($site);
    ob_start();
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"' . ($langOn ? ' xmlns:xhtml="http://www.w3.org/1999/xhtml"' : '') . '>' . "\n";
    echo $emitUrls(cms_site_url($site) . '/', null, 'daily', '1.0');
    try {
        $st = $pdo->prepare('SELECT slug FROM categories WHERE site_id IN (' . cms_scope_ph($scope) . ') ORDER BY sort_order, id LIMIT 200');
        $st->execute($scope);
        foreach ($st->fetchAll() as $c) {
            if (trim((string)$c['slug']) === '') continue;
            echo $emitUrls(cms_cat_url($c['slug']), null, 'weekly', '0.8');
        }
    } catch (Exception $e) {}
    try {
        $st = $pdo->prepare('SELECT url, updated_at, created_at, published_at FROM articles WHERE status=\'publish\' AND site_id IN (' . cms_scope_ph($scope) . ') ORDER BY id DESC LIMIT 5000');
        $st->execute($scope);
        foreach ($st->fetchAll() as $r) {
            if (trim((string)$r['url']) === '') continue;
            echo $emitUrls($r['url'], $r['updated_at'] ?: cms_art_time($r), 'weekly', '0.7');
        }
    } catch (Exception $e) {}
    echo '</urlset>' . "\n";
    // v2026.10.29：子站 sitemap 不复写磁盘缓存（每个子站含继承的全量主站文章≈0.6MB，
    // 3398 子站会堆到 ~2GB 撑爆配额）；爬虫访问频率低，现生成即可。主站 full_xml/full_html 仍缓存。
    ob_end_flush();
    exit;
}

// ---------- 主站：条目列表（首页 + 主站文章 + 各分站首页） ----------
// v2026-12-10：此前主站分支只有 $cacheSave 写缓存、从不读缓存，导致 1.27MB 的
// sitemap 每次请求都全量查库重建（实测 1.1~1.3s）。现在命中 1 小时缓存直接吐文件。
$__ck = ($mode === 'html') ? 'full_html' : 'full_xml';
$__cf = $cachePath($__ck);
// 2026-12-10 真实静态文件：优先于 runtime 缓存；存在且未过期直接读盘，零查询零计算。
// 正常情况下 .htaccess 的 !-f 条件会让 Web 服务器直接吐这个文件、根本不进 PHP；
// 这里作为兜底（面板把 .htaccess 转 nginx 规则时条件可能丢失），保证即使进 PHP 也不查库。
$__staticXml = __DIR__ . '/sitemap.xml';
if ($mode === 'xml' && is_file($__staticXml) && filesize($__staticXml) > 0 && (time() - filemtime($__staticXml)) < $CACHE_TTL) {
    header('X-DK-Sitemap-Static: HIT');
    header('Cache-Control: public, max-age=300');
    cms_conditional_get($__staticXml, 'application/xml; charset=utf-8');
    readfile($__staticXml);
    exit;
}
if (is_file($__cf) && (time() - filemtime($__cf)) < $CACHE_TTL) {
    // 静态文件缺失/过期时，用 runtime 缓存补写一份，后续请求即可直接读盘
    if ($mode === 'xml') @file_put_contents($__staticXml, file_get_contents($__cf), LOCK_EX);
    header('X-DK-Sitemap-Cache: HIT');
    header('Cache-Control: public, max-age=300');
    cms_conditional_get($__cf, $mode === 'html' ? 'text/html; charset=utf-8' : 'application/xml; charset=utf-8');
    readfile($__cf);
    exit;
}
$listMain = array();  // 首页 + 主站文章
$listSub = array();   // 各分站首页
$listMain[] = array(rtrim(CMS_BASE_URL, '/') . '/', null, 'daily', '1.0');
try {
    $st = $pdo->query("SELECT slug, id, domain FROM sites WHERE status=1 AND parent_id=0 ORDER BY id LIMIT 1");
    $mainSite = $st ? $st->fetch() : null;
    if ($mainSite) {
        $mScope = cms_scope_ids($mainSite);
        $st = $pdo->prepare('SELECT url, updated_at, created_at, published_at FROM articles WHERE status=\'publish\' AND site_id IN (' . cms_scope_ph($mScope) . ') ORDER BY id DESC LIMIT 5000');
        $st->execute($mScope);
        foreach ($st->fetchAll() as $r) {
            if (trim((string)$r['url']) === '') continue;
            $listMain[] = array($r['url'], $r['updated_at'] ?: cms_art_time($r), 'weekly', '0.7');
        }
    }
    $st = $pdo->query("SELECT id, slug, domain FROM sites WHERE status=1 AND parent_id>0 ORDER BY id LIMIT 5000");
    foreach ($st->fetchAll() as $s2) {
        $listSub[] = array(rtrim(cms_site_url($s2), '/') . '/', null, 'weekly', '0.5');
    }
} catch (Exception $e) {}

// 一次遍历同时产出 XML 与 HTML（两个缓存一起保鲜，访问任意一个都会刷新另一个）
ob_start();
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"' . ($langOn ? ' xmlns:xhtml="http://www.w3.org/1999/xhtml"' : '') . '>' . "\n";
$zhMain = array(); $zhSub = array();
foreach ($listMain as $e2) {
    echo $emitUrls($e2[0], $e2[1], $e2[2], $e2[3]);
    $u = trim((string)cms_url_for_lang($loc($e2[0]), 'zh'));
    if ($u !== '') $zhMain[] = $u;
}
foreach ($listSub as $e2) {
    echo $emitUrls($e2[0], $e2[1], $e2[2], $e2[3]);
    $u = trim((string)cms_url_for_lang($loc($e2[0]), 'zh'));
    if ($u !== '') $zhSub[] = $u;
}
echo '</urlset>' . "\n";
$xml = ob_get_clean();
$cacheSave($cachePath('full_xml'), $xml);
// 2026-12-10：同步落盘真实静态文件 /sitemap.xml，Web 服务器直接命中，完全不进 PHP。
// 发布/更新时由 cms_home_cache_clear() 删除本文件，下次访问 sitemap.php 自动重建落盘。
@file_put_contents(__DIR__ . '/sitemap.xml', $xml, LOCK_EX);

if ($mode === 'xml') {
    header('Content-Type: application/xml; charset=utf-8');
    echo $xml;
    exit;
}

// ---------- sitemap.html：人工浏览页 ----------
header('Content-Type: text/html; charset=utf-8');
$cntMain = count($zhMain);
$cntSub = count($zhSub);
$h = '<!DOCTYPE html>' . "\n" . '<html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
   . '<meta name="robots" content="noindex">'
   . '<title>网站地图 - ' . htmlspecialchars(CMS_BASE_URL, ENT_QUOTES) . '</title><style>'
   . 'body{font-family:-apple-system,"Microsoft YaHei",sans-serif;margin:0;padding:24px;background:#f8fafc;color:#1e293b;font-size:13px}'
   . 'h1{font-size:20px;margin:0 0 6px}h2{font-size:15px;margin:22px 0 8px;color:#1e40af;border-left:4px solid #2563eb;padding-left:8px}'
   . '.meta{color:#64748b;font-size:12px;margin-bottom:4px}'
   . 'ol{margin:0;padding-left:22px;line-height:1.9;column-width:340px;column-gap:36px}'
   . 'ol a{color:#2563eb;text-decoration:none;word-break:break-all}ol a:hover{text-decoration:underline}'
   . '</style></head><body>'
   . '<h1>网站地图</h1>'
   . '<div class="meta">共 ' . ($cntMain + $cntSub) . ' 个页面（首页/文章 ' . $cntMain . ' · 分站首页 ' . $cntSub . '）· 搜索引擎用：'
   . '<a href="' . htmlspecialchars(CMS_BASE_URL, ENT_QUOTES) . '/sitemap.xml">sitemap.xml</a></div>'
   . '<h2>首页与主站文章（' . $cntMain . '）</h2><ol>';
foreach ($zhMain as $u) {
    $h .= '<li><a href="' . htmlspecialchars($u, ENT_QUOTES) . '">' . htmlspecialchars($u, ENT_QUOTES) . '</a></li>';
}
$h .= '</ol><h2>分站首页（' . $cntSub . '）</h2><ol>';
foreach ($zhSub as $u) {
    $h .= '<li><a href="' . htmlspecialchars($u, ENT_QUOTES) . '">' . htmlspecialchars($u, ENT_QUOTES) . '</a></li>';
}
$h .= '</ol></body></html>';
echo $h;
$cacheSave($cachePath('full_html'), $h);
exit;
