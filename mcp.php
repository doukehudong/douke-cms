<?php
// ============================================================
// 兜客AI CMS - MCP Streamable HTTP 端点（mcp.php）
// ------------------------------------------------------------
// 用途：把「AI 接口开放（MCP）」能力直接开在客户自己的兜客CMS 上——
//       AI Agent（CodeBuddy / WorkBuddy / Claude 等）配置本端点后，
//       写好的文章**直接入库到本站文章列表的指定栏目**，不再经过兜客AI授权后台中转。
//
// 协议：MCP Streamable HTTP（JSON-RPC 2.0，POST 一次一个 JSON-RPC 消息）
// 鉴权：API Key（api_keys 表），三种传法任选其一
//       ① URL 参数： ?key=<API_KEY>
//       ② 请求头：  Authorization: Bearer <API_KEY>
//       ③ 请求头：  X-API-KEY: <API_KEY>
//
// 工具：
//   add_article  把文章写入指定栏目（栏目不存在则自动新建；同名文章幂等，重复推送只更新）
//   get_status   查询导入统计与栏目清单
// ============================================================
require_once __DIR__ . '/lib.php';

// ---- 响应头：纯 JSON，绝不吐 HTML（PHP 报错会污染 JSON-RPC 响应）----
@ini_set('display_errors', '0');
@ini_set('log_errors', '1');
error_reporting(E_ALL);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// ---- CORS：插件（chrome-extension://）与后台同源调用放行；其它跨域来源不返回 CORS 头 ----
$__dkOrigin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
if ($__dkOrigin !== '' && (stripos($__dkOrigin, 'chrome-extension://') === 0 || stripos($__dkOrigin, 'http://localhost') === 0)) {
    header('Access-Control-Allow-Origin: ' . $__dkOrigin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Headers: Authorization, X-API-KEY, Content-Type');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

/** 输出 JSON-RPC 响应并结束 */
function dk_mcp_out($obj, $http = 200) {
    http_response_code($http);
    echo json_encode($obj, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
/** JSON-RPC 错误 */
function dk_mcp_err($id, $code, $message, $data = null) {
    $e = ['code' => intval($code), 'message' => (string)$message];
    if ($data !== null) $e['data'] = $data;
    dk_mcp_out(['jsonrpc' => '2.0', 'id' => $id, 'error' => $e]);
}
/** JSON-RPC 成功 */
function dk_mcp_ok($id, $result) {
    dk_mcp_out(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
}

// ---- 取 API Key ----
$key = '';
$keyFrom = '';
$h = trim((string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
if ($h !== '' && preg_match('/Bearer\s+(\S+)/i', $h, $m)) { $key = trim($m[1]); $keyFrom = 'Bearer'; }
if ($key === '') {
    foreach (['HTTP_X_API_KEY', 'HTTP_X_APIKEY', 'HTTP_API_KEY'] as $hk) {
        $v = trim((string)($_SERVER[$hk] ?? ''));
        if ($v !== '') { $key = preg_replace('/^Bearer\s+/i', '', $v); $keyFrom = $hk; break; }
    }
}
if ($key === '') {
    $k = trim((string)($_GET['key'] ?? ''));
    if ($k !== '') { $key = $k; $keyFrom = 'key(参数)'; }
}
if ($key === '' || !cms_auth_ok($key)) {
    dk_mcp_err(null, -32001, '鉴权失败：请在 URL 加 ?key=<API_KEY>，或用 Authorization: Bearer <API_KEY> 请求头');
}

// ---- 读请求体 ----
$raw = (string)@file_get_contents('php://input');
$req = json_decode($raw, true);
if (!is_array($req)) $req = $_POST; // 兼容表单提交
$method = isset($req['method']) ? trim((string)$req['method']) : '';
$id = array_key_exists('id', $req) ? $req['id'] : null;
$params = (isset($req['params']) && is_array($req['params'])) ? $req['params'] : [];

if ($method === '') {
    dk_mcp_err(null, -32600, 'JSON-RPC 2.0 over POST required'); // 连通性探测：GET 只回纯 JSON
}

switch ($method) {

    // ---- 握手 ----
    case 'initialize':
    {
        $pv = isset($params['protocolVersion']) ? (string)$params['protocolVersion'] : '2025-06-18';
        $ok = ['2025-06-18', '2025-03-26', '2024-11-05'];
        if (!in_array($pv, $ok, true)) $pv = '2025-06-18';
        dk_mcp_ok($id, [
            'protocolVersion' => $pv,
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => ['name' => '兜客AI CMS', 'version' => '1.0.0'],
            'instructions' => '把 AI 创作的文章写入本站文章列表的指定栏目（栏目不存在会自动新建）。只入库，不发布——发布请在兜客CMS后台操作。',
        ]);
        break;
    }
    case 'notifications/initialized':
    case 'initialized':
        http_response_code(202);
        exit;
    case 'ping':
        dk_mcp_ok($id, []);
        break;

    // ---- 工具清单 ----
    case 'tools/list':
    {
        dk_mcp_ok($id, ['tools' => [
            [
                'name' => 'add_article',
                'description' => '把 AI 创作的文章推送到兜客CMS 文章列表的指定栏目。栏目不存在会自动新建；同名同内容文章幂等（重复推送只更新不新增）。',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'category' => ['type' => 'string', 'description' => '栏目名称（必填）。对应CMS「导航栏目」；不存在则自动新建同名栏目。'],
                        'site_id' => ['type' => 'integer', 'description' => '站点ID（可选，默认取后台配置的默认站点）。'],
                        'status' => ['type' => 'string', 'enum' => ['draft', 'publish'], 'description' => '文章状态（可选）。不传时取后台「AI 接口开放 → 文章默认状态」配置。'],
                        'articles' => [
                            'type' => 'array',
                            'description' => '文章数组（可多篇）。',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'title' => ['type' => 'string', 'description' => '标题'],
                                    'content' => ['type' => 'string', 'description' => '正文（HTML 或纯文本均可，后台会自动清洗排版）'],
                                    'keyword' => ['type' => 'string', 'description' => '关键词（逗号分隔）'],
                                    'summary' => ['type' => 'string', 'description' => '摘要（留空自动截取正文前 150 字）'],
                                    'cover' => ['type' => 'string', 'description' => '封面图URL（留空自动取正文首图）'],
                                ],
                                'required' => ['title'],
                            ],
                        ],
                    ],
                    'required' => ['category', 'articles'],
                ],
            ],
            [
                'name' => 'get_status',
                'description' => '查询本 CMS 的 MCP 导入统计（累计/草稿/已发布/最近导入时间）与栏目清单。',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'site_id' => ['type' => 'integer', 'description' => '站点ID（可选，默认取后台配置的默认站点）。'],
                    ],
                ],
            ],
        ]]);
        break;
    }

    // ---- 工具调用 ----
    case 'tools/call':
    {
        $name = isset($params['name']) ? trim((string)$params['name']) : '';
        $args = (isset($params['arguments']) && is_array($params['arguments'])) ? $params['arguments'] : [];
        if ($name === '') dk_mcp_err($id, -32602, '缺少工具名');
        if ($name === 'add_article' || $name === 'get_status') {
            $r = ($name === 'add_article') ? dk_mcp_add_article($args) : dk_mcp_get_status($args);
            $text = json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            dk_mcp_ok($id, [
                'content' => [['type' => 'text', 'text' => $text]],
                'structuredContent' => $r,
                'isError' => empty($r['ok']),
            ]);
        }
        dk_mcp_err($id, -32601, '未知工具：' . $name);
        break;
    }

    default:
        dk_mcp_err($id, -32601, '未知方法：' . $method);
}

// ============================================================
// 工具实现
// ============================================================

/** 目标站点：入参 > 后台配置 > 主站 */
function dk_mcp_site_id($args) {
    $sid = intval($args['site_id'] ?? 0);
    if ($sid > 0) return $sid;
    $cfg = intval(cms_setting('mcp_site_id', '0'));
    if ($cfg > 0) return $cfg;
    $main = cms_main_site_id();
    if ($main > 0) return $main;
    try {
        $st = cms_db()->query('SELECT id FROM sites ORDER BY id LIMIT 1');
        return intval($st->fetchColumn());
    } catch (Exception $e) { return 0; }
}

/** 栏目 slug：优先取名称里的 ASCII 片段（如「通用文章-1101」→ 1101），无 ASCII 时用稳定哈希兜底
 *  （不能用 md5 直出——那是给 SEO/GEO 用的 URL 片段，应尽量可读；同栏目重复推送仍落到同一 slug） */
function dk_mcp_slug($name, $siteId) {
    $s = trim((string)$name);
    $base = '';
    if (preg_match_all('/[A-Za-z0-9]+/', $s, $m)) {
        foreach ($m[0] as $p) {
            if (strlen($p) >= 2) { $base = strtolower($p); break; }
        }
    }
    if ($base === '') $base = 'ai-' . substr(md5($siteId . '|' . $s), 0, 6);
    $base = trim(preg_replace('/[^a-z0-9\-_]+/', '-', $base), '-');
    if ($base === '') $base = 'ai-' . substr(md5($siteId . '|' . $s), 0, 6);
    return mb_substr($base, 0, 100);
}

/**
 * 解析栏目：同名存在则复用；不存在则降级到后台默认栏目（mcp_default_category）；
 * 再找不到 → 返回 [0,'',false]（文章不挂栏目）。
 * 严禁自动新建栏目：避免 MCP 推送擅自创建用户不知情的分类/导航。
 * 返回 [category_id, category_name, created]
 */
function dk_mcp_resolve_category($name, $siteId, $type = 'news') {
    $name = trim((string)$name);
    if ($name === '') $name = trim((string)cms_setting('mcp_default_category', ''));
    if ($name === '') return [0, '', false];
    $pdo = cms_db();
    $scope = cms_scope_ids_by_id($siteId);
    if (!$scope) $scope = [$siteId];
    $in = cms_scope_ph($scope);
    $find = function($nm) use ($pdo, $in, $scope) {
        $st = $pdo->prepare("SELECT id, site_id, name, type FROM categories WHERE name=? AND site_id IN ($in) ORDER BY site_id ASC, id ASC LIMIT 1");
        $st->execute(array_merge([$nm], $scope));
        return $st->fetch();
    };
    $row = $find($name);
    if ($row) return [intval($row['id']), $row['name'], false];
    // 显式栏目不存在 → 降级到后台默认栏目（若也不同）
    $def = trim((string)cms_setting('mcp_default_category', ''));
    if ($def !== '' && $def !== $name) {
        $row2 = $find($def);
        if ($row2) return [intval($row2['id']), $row2['name'], false];
    }
    // 找不到任何已有栏目 → 不挂栏目，绝不自动新建
    return [0, '', false];
}

/** add_article：把文章写入指定栏目 */
function dk_mcp_add_article($args) {
    $arts = isset($args['articles']) ? $args['articles'] : [];
    if (is_string($arts)) $arts = json_decode($arts, true);
    if (!is_array($arts) || count($arts) === 0) {
        return ['ok' => false, 'error' => 'no_articles', 'message' => 'articles 不能为空'];
    }
    $catName = trim((string)($args['category'] ?? ''));
    if ($catName === '') $catName = trim((string)cms_setting('mcp_default_category', ''));
    if ($catName === '') {
        return ['ok' => false, 'error' => 'missing_category', 'message' => '缺少 category（栏目名），且后台未配置默认栏目'];
    }
    $siteId = dk_mcp_site_id($args);
    if ($siteId <= 0) return ['ok' => false, 'error' => 'no_site', 'message' => '站点不存在，请先在兜客CMS后台创建站点'];

    $type = trim((string)($args['type'] ?? 'news'));
    if (!isset(cms_cat_types()[$type])) $type = 'news';
    list($catId, $catRealName, $catCreated) = dk_mcp_resolve_category($catName, $siteId, $type);
    // v2026.11.03：不再因栏目缺失而中断推送。解析失败（catId=0）时文章以「不挂栏目」写入，
    // 绝不会自动新建栏目（resolve_category 内部已禁用自动建栏目）。

    // v2026.11.02：未显式传 status 时，取后台「AI 接口开放 → 文章默认状态」（mcp_default_status），不再硬编码 draft
    $stRaw = (string)($args['status'] ?? '');
    $status = in_array($stRaw, ['draft', 'publish'], true) ? $stRaw : (string)cms_setting('mcp_default_status', 'draft');
    if (!in_array($status, ['draft', 'publish'], true)) $status = 'draft';
    $pdo = cms_db();
    $inserted = 0; $updated = 0; $skipped = 0;
    $pushUrls = []; // v2026.12.01：MCP 推文也要走主动 API 推送（此前只有 api.php 新建路径会推）
    foreach ($arts as $a) {
        if (!is_array($a)) { $skipped++; continue; }
        $title = trim((string)($a['title'] ?? ''));
        $content = (string)($a['content'] ?? '');
        if ($title === '' && trim(strip_tags($content)) === '') { $skipped++; continue; }
        if ($title === '') $title = mb_substr(trim(strip_tags($content)), 0, 60);
        // 外部内容统一清洗（只删可执行载荷，排版标签保留）
        $content = cms_clean_html($content);
        // v2026.11.10：默认配图（与 api.php /article 同一规则）；插图先于幂等键计算，
        // 按文章固定分配并优先取未用过的图，重复推送取回同一批图、命中更新分支不产生重复文章
        // v2026.11.14：问答（faq）不配图 —— 问答条目以纯文字展示，正文不插入任何素材图
        if ($type !== 'faq') {
            $content = cms_auto_match_images($content, intval(cms_setting('mcp_img_group', '0')), intval(cms_setting('mcp_img_count', '2')), $title);
        }
        $kw = trim((string)($a['keyword'] ?? ''));
        $keywords = $kw === '' ? '[]' : cms_json_enc(array_values(array_filter(array_map('trim', explode(',', $kw)))));
        $summary = trim((string)($a['summary'] ?? ''));
        if ($summary === '') $summary = mb_substr(trim(strip_tags($content)), 0, 150);
        $cover = trim((string)($a['cover'] ?? ''));
        if ($cover === '') $cover = cms_first_image($content);
        $images = (isset($a['images']) && is_array($a['images'])) ? cms_json_enc($a['images']) : '[]';
        // 幂等键：同站点+栏目+标题+内容 → 同一篇（重复推送只更新，不新增）
        $extId = 'mcp-' . substr(md5($siteId . '|' . $catId . '|' . $title . '|' . md5($content)), 0, 24);
        $st = $pdo->prepare('SELECT id FROM articles WHERE site_id=? AND ext_id=? LIMIT 1');
        $st->execute([$siteId, $extId]);
        $aid = intval($st->fetchColumn());
        if ($aid > 0) {
            $pdo->prepare('UPDATE articles SET category_id=?, type=?, title=?, content=?, summary=?, cover=?, keywords=?, images=?, status=? WHERE id=?')
                ->execute([$catId, $type, $title, $content, $summary, $cover, $keywords, $images, $status, $aid]);
            if ($status === 'publish') {
                $stUrl = $pdo->prepare('SELECT url FROM articles WHERE id=? LIMIT 1');
                $stUrl->execute([$aid]);
                $u = trim((string)$stUrl->fetchColumn());
                if ($u !== '') $pushUrls[] = $u;
            }
            $updated++;
        } else {
            // v2026.11.18：ID 保持数据库自增；删除后的 ID 作废不复用，旧链接走 404 页。
            $url = cms_content_url(0, $catId, $type, []);
            $pdo->prepare('INSERT INTO articles (site_id,category_id,type,extra,ext_id,title,content,summary,cover,keywords,tdk,images,status,url,published_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$siteId, $catId, $type, '{}', $extId, $title, $content, $summary, $cover, $keywords, '{}', $images, $status, $url, cms_pub_time()]);
            $aid = intval($pdo->lastInsertId());
            if ($aid > 0) {
                $url = cms_content_url($aid, $catId, $type, []);
                $pdo->prepare('UPDATE articles SET url=? WHERE id=?')->execute([$url, $aid]);
                if ($status === 'publish' && $url !== '') $pushUrls[] = $url;
                $inserted++;
            } else {
                $skipped++;
            }
        }
    }
    cms_home_cache_clear(); // 2026-12-09：MCP 推文后让首页静态缓存立即失效
    if ($pushUrls) {
        try { cms_push_urls(array_values(array_unique($pushUrls))); } catch (Exception $e) {}
    }
    return [
        'ok' => true,
        'inserted' => $inserted,
        'updated' => $updated,
        'skipped' => $skipped,
        'category' => $catRealName,
        'category_id' => $catId,
        'category_created' => $catCreated,
        'site_id' => $siteId,
        'status' => $status,
        'message' => ('已写入 ' . $inserted . ' 篇' . ($updated ? ('，更新 ' . $updated . ' 篇') : '') . ' 到栏目「' . ($catRealName !== '' ? $catRealName : '（不挂栏目）') . '」'),
    ];
}

/** get_status：导入统计 + 栏目清单 */
function dk_mcp_get_status($args) {
    $siteId = dk_mcp_site_id($args);
    $pdo = cms_db();
    $total = 0; $draft = 0; $publish = 0; $lastAt = '';
    try {
        $scope = cms_scope_ids_by_id($siteId);
        if (!$scope) $scope = [$siteId];
        $in = cms_scope_ph($scope);
        $st = $pdo->prepare("SELECT COUNT(*) c, SUM(status='draft') d, SUM(status='publish') p, MAX(created_at) la FROM articles WHERE site_id IN ($in) AND ext_id LIKE 'mcp-%'");
        $st->execute($scope);
        $row = $st->fetch();
        if ($row) {
            $total = intval($row['c']); $draft = intval($row['d']); $publish = intval($row['p']);
            $lastAt = (string)($row['la'] ?? '');
        }
    } catch (Exception $e) {}
    $cats = [];
    try {
        $stc = $pdo->prepare('SELECT id, name, type FROM categories WHERE site_id=? ORDER BY sort_order, id');
        $stc->execute([$siteId]);
        foreach ($stc->fetchAll() as $c) $cats[] = ['id' => intval($c['id']), 'name' => $c['name'], 'type' => $c['type']];
    } catch (Exception $e) {}
    return [
        'ok' => true,
        'site_id' => $siteId,
        'total' => $total,
        'draft' => $draft,
        'publish' => $publish,
        'last_import_at' => $lastAt,
        'default_category' => (string)cms_setting('mcp_default_category', ''),
        'categories' => $cats,
        'message' => ('本 CMS 已通过 MCP 导入 ' . $total . ' 篇（草稿 ' . $draft . ' / 已发布 ' . $publish . '）'),
    ];
}
