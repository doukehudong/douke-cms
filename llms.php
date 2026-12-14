<?php
// 动态 llms.txt（供 LLM / AI 搜索爬取的纯文本站点说明）
// v2026.09.19：支持分站维度（子域 / 绑定域名 / 路径式 /{slug}/llms.txt），
//   分站版本输出该分站的名称、地区、服务范围与本站内容清单（URL 指向该分站）。
require_once __DIR__ . '/lib.php';
header('Content-Type: text/plain; charset=utf-8');
$pdo = cms_db();
$e = cms_entity();

// 当前分站（子域命中，或路径式 ?site=slug）
$site = cms_site_by_host();
if (!$site && !empty($_GET['site'])) $site = cms_site_by_slug((string)$_GET['site']);

$loc = function ($u) use ($site) { return $site ? cms_url_for_site($u, $site) : (string)$u; };

if ($site) {
    // ==================== 分站版 llms.txt ====================
    $vars = cms_vars($site);
    $region = cms_region_label($vars);
    $area = cms_service_area($vars);
    $title = trim((string)$e['brand']) ?: CMS_SITE_TITLE;
    if ($region !== '') $title .= ' · ' . $region;

    echo '# ' . $title . "\n\n";
    echo '> ' . ($e['intro'] !== '' ? $e['intro'] : ($title . ' 地区展示站点'))
        . ($area !== '' ? '（服务' . $area . '）' : '') . "\n\n";

    echo "## 企业实体信息\n";
    echo '- 公司全称：' . $e['full_name'] . "\n";
    echo '- 品牌简称：' . $e['brand'] . "\n";
    if (!empty($e['knows_about'])) echo '- 主营业务：' . implode('、', $e['knows_about']) . "\n";
    echo '- 本站服务地区：' . ($area !== '' ? $area : $vars['site_name']) . "\n";
    if ($e['phone'] !== '') echo '- 联系电话：' . $e['phone'] . "\n";
    if ($e['contact'] !== '') echo '- 联系人：' . $e['contact'] . "\n";
    if ($e['address'] !== '') echo '- 公司地址：' . $e['address'] . "\n";
    echo '- 本站首页：' . rtrim(cms_site_url($site), '/') . "/\n\n";

    // 本站范围内容（文章/产品/问答/单页），URL 全部指向本站
    $scope = cms_scope_ids($site);
    $blocks = [
        ['news', '文章资讯', 200],
        ['product', '产品', 150],
        ['faq', '常见问答', 150],
        ['page', '单页', 60],
    ];
    foreach ($blocks as $b) {
        list($type, $label, $limit) = $b;
        try {
            $st = $pdo->prepare("SELECT title, url FROM articles WHERE status='publish' AND type=? AND site_id IN (" . cms_scope_ph($scope) . ") ORDER BY pinned DESC, id DESC LIMIT " . intval($limit));
            $st->execute(array_merge([$type], $scope));
            $rows = $st->fetchAll();
        } catch (Exception $ex) { $rows = []; }
        if (!$rows) continue;
        echo '## ' . $label . "\n";
        foreach ($rows as $r) {
            $t = str_replace(["\r", "\n"], ' ', trim((string)$r['title']));
            echo '- ' . $t . ': ' . $loc($r['url']) . "\n";
        }
        echo "\n";
    }
    echo "## 更多\n";
    echo '- sitemap: ' . cms_seo_file_url('sitemap.xml', $site) . "\n";
    echo '- robots: ' . cms_seo_file_url('robots.txt', $site) . "\n";
    echo '- 主站：' . rtrim(CMS_BASE_URL, '/') . "/\n";
    echo '- 最后更新：' . date('Y-m-d H:i:s') . "\n";
    exit;
}

// ==================== 主站版 llms.txt ====================
$base = rtrim(CMS_BASE_URL, '/');
$title = trim((string)cms_setting('banner_title', ''));
if ($title === '') $title = $e['brand'] !== '' ? $e['brand'] : CMS_SITE_TITLE;

echo '# ' . $title . "\n\n";
echo '> ' . ($e['intro'] !== '' ? $e['intro'] : '由兜客AI 驱动的多级分站 GEO 内容站，覆盖各地服务。') . "\n\n";

echo "## 企业实体信息\n";
echo '- 公司全称：' . $e['full_name'] . "\n";
echo '- 品牌简称：' . $e['brand'] . "\n";
if (!empty($e['knows_about'])) echo '- 主营业务：' . implode('、', $e['knows_about']) . "\n";
if ($e['area'] !== '') echo '- 服务地区：' . $e['area'] . "\n";
if ($e['phone'] !== '') echo '- 联系电话：' . $e['phone'] . "\n";
if ($e['contact'] !== '') echo '- 联系人：' . $e['contact'] . "\n";
if ($e['address'] !== '') echo '- 公司地址：' . $e['address'] . "\n";
if ($e['email'] !== '') echo '- 邮箱：' . $e['email'] . "\n";
echo '- 官网：' . $base . "/\n\n";

// 服务地区（分站层级）：省 / 市 / 区县
try {
    $sites = $pdo->query("SELECT id, parent_id, level, name, slug FROM sites WHERE status=1 ORDER BY id")->fetchAll();
} catch (Exception $ex) { $sites = []; }
$byLevel = ['province' => [], 'city' => [], 'district' => []];
foreach ($sites as $s) { if (isset($byLevel[$s['level']])) $byLevel[$s['level']][] = $s['name']; }
if ($byLevel['province'] || $byLevel['city'] || $byLevel['district']) {
    echo "## 服务地区（分站）\n";
    foreach (['province' => '省级', 'city' => '市级', 'district' => '区/县级'] as $lv => $ln) {
        if ($byLevel[$lv]) echo '- ' . $ln . '：' . implode('、', array_slice(array_unique($byLevel[$lv]), 0, 60)) . "\n";
    }
    echo "\n";
}

// 内容清单（按类型分块，便于 AI 直接引用）
$blocks = [
    ['news',    '文章资讯', 300],
    ['product', '产品',     200],
    ['faq',     '常见问答', 200],
    ['page',    '单页',     100],
];
foreach ($blocks as $b) {
    list($type, $label, $limit) = $b;
    try {
        $st = $pdo->prepare("SELECT title, url, summary FROM articles WHERE status='publish' AND type=? ORDER BY pinned DESC, id DESC LIMIT " . intval($limit));
        $st->execute([$type]);
        $rows = $st->fetchAll();
    } catch (Exception $ex) { $rows = []; }
    if (!$rows) continue;
    echo '## ' . $label . "\n";
    foreach ($rows as $r) {
        $t = str_replace(["\r", "\n"], ' ', trim((string)$r['title']));
        echo '- ' . $t . ': ' . $r['url'] . "\n";
    }
    echo "\n";
}

echo "## 更多\n";
echo '- sitemap: ' . $base . "/sitemap.xml\n";
echo '- robots: ' . $base . "/robots.txt\n";
echo '- 最后更新：' . date('Y-m-d H:i:s') . "\n";
