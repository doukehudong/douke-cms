<?php
// 兜客AI 对接开放 API（入口：api.php）
// 路由：PATH_INFO（如 api.php/article）或 ?path=/article
require_once __DIR__ . '/lib.php';

// v2026.10.01：接口响应必须是纯 JSON——任何 PHP Warning/Notice/Fatal 都不允许混进响应体。
// 此前虚拟主机 display_errors=On，PHP 报错以「<br /><b>Warning/Fatal ...」的 HTML 形式
// 混在 JSON 前面，插件端 JSON.parse 直接失败，报「Unexpected token '<' ... is not valid JSON」。
// 报错仍会写进服务器 PHP 错误日志（log_errors=1），只是不再污染接口响应。
@ini_set('display_errors', '0');
@ini_set('log_errors', '1');
error_reporting(E_ALL);
// 兜底：即使发生 Fatal（无法 try/catch），也以 JSON 形式返回，绝不吐 HTML
register_shutdown_function(function () {
    $e = error_get_last();
    if ($e && in_array(intval($e['type']), [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(['code' => 500, 'msg' => '服务端错误：' . $e['message'] . '（' . basename($e['file']) . ':' . $e['line'] . '）'], JSON_UNESCAPED_UNICODE);
    }
});

// v5.28.77 安全加固：**移除 `Access-Control-Allow-Origin: *`**。
// 原来这行注释写着"开发期允许跨域（浏览器手测用）；生产可删"，但它一直留在线上——
// 等于**任意第三方网页都能跨域读你的接口响应**（探到 key 就能拖走全站数据）。现在改成白名单：
//   ·无 Origin（服务端到服务端 curl / 插件 background fetch）→ 不加 CORS 头，正常返回；
//   · Origin 以 chrome-extension:// 开头（插件自身）→ 回显该 Origin；
//   · 其他来源一律**不加 CORS 头** → 浏览器会拦下跨站脚本读取响应。
// 为什么不影响插件发布：MV3 扩展的 background fetch 因 manifest 已声明 host_permissions
// 本来就不受同源策略限制，这一改动只是堵住了外部网页的跨域读取面。
$__dkOrigin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
if ($__dkOrigin !== '' && stripos($__dkOrigin, 'chrome-extension://') === 0) {
    header('Access-Control-Allow-Origin: ' . $__dkOrigin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Headers: Authorization, X-API-KEY, Content-Type');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

// v5.28.77：请求体大小上限。此前 php://input 无限读取，content 字段又是 MEDIUMTEXT，
// 单个请求就能写入数百 MB 打满虚拟主机磁盘。
if (intval($_SERVER['CONTENT_LENGTH'] ?? 0) > 20 * 1024 * 1024) {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(413);
    echo json_encode(['code' => 413, 'msg' => '请求体过大（上限 20MB）'], JSON_UNESCAPED_UNICODE);
    exit;
}

// 记录 API 访问（排查第三方平台对接问题）。日志存为 .php 文件，直接访问会被 exit，避免泄露。
function dk_api_log($method, $path, $keyFrom, $key, $authed) {
    try {
        $dir = __DIR__ . '/runtime';
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $f = $dir . '/api_access.php';
        if (is_file($f) && filesize($f) > 262144) @unlink($f); // 超 256KB 重开，避免无限增长
        // v5.28.77 安全加固：① mask 只留**后 4 位**（原来留前 6 位，等于把密钥熵砍掉一半）；
        // ② 请求体**只记字段名不记值** —— 第三方常在 JSON 里带登录口令、签名原文、用户隐私，
        //    原来明文落盘保存前 300 字符，且可经 /requests 读回，属于长期泄露。
        $mask = $key === '' ? '(未收到)' : ('***' . mb_substr($key, -4) . '(' . strlen($key) . '位)');
        $__dkFields = '';
        try {
            $__dkRaw = (string)(@file_get_contents('php://input') ?: '');
            if ($__dkRaw !== '') {
                $__dkJson = json_decode($__dkRaw, true);
                $__dkKeys = is_array($__dkJson) ? array_keys($__dkJson) : [];
                $__dkFields = $__dkKeys ? ('字段:' . implode(',', array_slice($__dkKeys, 0, 20))) : ('非JSON/' . strlen($__dkRaw) . '字节');
            } else {
                $__dkFields = ($method === 'GET') ? '(query)' : '(空)';
            }
        } catch (Exception $e) {}
        $line = sprintf("[%s] %s %s | key来源=%s 值=%s | 鉴权=%s | ip=%s | ua=%s | %s\n",
            date('Y-m-d H:i:s'), $method, (string)($_SERVER['REQUEST_URI'] ?? ''),
            $keyFrom === '' ? '(无)' : $keyFrom, $mask, $authed ? 'OK' : 'FAIL',
            (string)($_SERVER['REMOTE_ADDR'] ?? ''), mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 100),
            $__dkFields);
        if (!is_file($f)) @file_put_contents($f, "<?php exit; ?>\n");
        @file_put_contents($f, $line, FILE_APPEND);
    } catch (Exception $e) {}
}

$method = $_SERVER['REQUEST_METHOD'];
$reqPath = '';
if (!empty($_SERVER['PATH_INFO'])) {
    $reqPath = $_SERVER['PATH_INFO'];
} elseif (!empty($_GET['path'])) {
    $reqPath = '/' . ltrim($_GET['path'], '/');
}
$reqPath = '/' . trim((string)$reqPath, '/');  // 归一化：去掉尾部斜杠；空路径 → '/'
if ($reqPath === '//') $reqPath = '/';
// 路由别名：兼容第三方平台可能的单/复数写法
$dkAlias = ['/site' => '/sites', '/category' => '/categories', '/article/list' => '/articles',
    '/lead' => '/leads', '/complaint' => '/complaints', '/material' => '/materials', '/crawler' => '/crawlers'];
if (isset($dkAlias[$reqPath])) $reqPath = $dkAlias[$reqPath];

// 取 Key：兼容 Authorization: Bearer / 多种自定义请求头 / 查询参数 / 表单字段 / JSON 体
$keyFrom = '';
$bodyArr = null;
$key = cms_bearer();
if ($key !== '') $keyFrom = 'Authorization: Bearer';
if ($key === '') {
    foreach (['HTTP_X_API_KEY', 'HTTP_X_APIKEY', 'HTTP_API_KEY', 'HTTP_APIKEY', 'HTTP_TOKEN', 'HTTP_X_DK_KEY', 'HTTP_X_API_TOKEN'] as $h) {
        $v = trim((string)($_SERVER[$h] ?? ''));
        if ($v !== '') { $key = preg_replace('/^Bearer\s+/i', '', $v); $keyFrom = $h; break; }
    }
}
if ($key === '') {
    // sign / secret 是第三方平台（自定义开发框架 Webhook）常用的签名字段名
    foreach (['key', 'api_key', 'apikey', 'apiKey', 'sign', 'secret', 'token', 'access_key', 'accessKey'] as $p) {
        $v = trim((string)($_GET[$p] ?? $_POST[$p] ?? ''));
        if ($v !== '') { $key = $v; $keyFrom = $p . '(参数)'; break; }
    }
}
if ($key === '') {
    $bodyArr = cms_input();
    foreach (['key', 'api_key', 'apikey', 'apiKey', 'sign', 'secret', 'token'] as $p) {
        $v = trim((string)($bodyArr[$p] ?? ''));
        if ($v !== '') { $key = $v; $keyFrom = $p . '(body)'; break; }
    }
}
$authed = cms_auth_ok($key);

// 图床契约兼容入口：插件「存储接口配置 → 兜客图床」类型直连本 CMS 素材库时走这里，插件零改动零发版。
// 契约对齐兜客图床 v2.0：POST /api.php?action=upload，鉴权 X-API-Token（CMS 已接受该请求头），返回 {code:1, data:{url, thumb, name}}。
// 必须在「连通性探测」之前处理：本请求经路由归一化后 $reqPath='/'，会被下面的 ping 探测直接 exit。
if ($method === 'POST' && ($_GET['action'] ?? '') === 'upload') {
    $pdo = cms_db();
    if (function_exists('dk_mat_ensure_cols')) dk_mat_ensure_cols();
    if (!$authed) { cms_json(0, ['code' => 0, 'msg' => 'unauthorized'], 401); exit; }
    if (!function_exists('dk_mat_do_upload')) { cms_json(0, ['code' => 0, 'msg' => 'upload 不可用'], 500); exit; }
    $gid = isset($_POST['group_id']) ? intval($_POST['group_id']) : 0;
    $files = [];
    if (isset($_FILES['file']) && is_array($_FILES['file']) && isset($_FILES['file']['name'])) {
        if (is_array($_FILES['file']['name'])) {
            $n = count($_FILES['file']['name']);
            for ($i = 0; $i < $n; $i++) {
                $files[] = ['name' => $_FILES['file']['name'][$i], 'type' => $_FILES['file']['type'][$i], 'tmp_name' => $_FILES['file']['tmp_name'][$i], 'error' => $_FILES['file']['error'][$i], 'size' => $_FILES['file']['size'][$i]];
            }
        } else { $files[] = $_FILES['file']; }
    }
    if (empty($files)) { cms_json(0, ['code' => 0, 'msg' => '缺少文件（字段名 file）'], 400); exit; }
    $res = dk_mat_do_upload($files[0], $gid);
    if (isset($res['error'])) { cms_json(0, ['code' => 0, 'msg' => $res['error']], 200); exit; }
    $ins = $pdo->prepare('INSERT INTO materials (group_id,name,url,source,size,mime,ext,original_name) VALUES (?,?,?,?,?,?,?,?)');
    $ins->execute([$gid, mb_substr($res['name'], 0, 200), $res['url'], 'api', $res['size'], mb_substr($res['mime'], 0, 64), mb_substr($res['ext'], 0, 10), mb_substr($res['original_name'], 0, 255)]);
    if (function_exists('dk_mat_quota_check')) { try { dk_mat_quota_check(); } catch (Exception $e) {} }
    cms_json(0, ['code' => 1, 'msg' => 'ok', 'data' => ['url' => $res['url'], 'thumb' => '', 'name' => $res['name']]]);
}

// 连通性探测：第三方平台「验证网站」常只 ping 根路径，这里一律返回 200 + code 0，无需鉴权
if (in_array($reqPath, ['/', '/ping', '/verify', '/check', '/test', '/health', '/status'], true)) {
    dk_api_log($method, $reqPath, $keyFrom, $key, $authed);
    // v5.28.77 安全加固：这里原来会回 `authed`（**密钥有效性 oracle**：拿它逐个试 key 就能
    // 把 api_keys 表里的有效密钥全试出来，401 根本拦不住）、`base_url` 与完整路由表。
    // 现在只回最基本的就绪标识，不泄露任何可用于攻击的信息。
    cms_json(0, [
        'msg'  => '兜客AI CMS API 已就绪',
        'pong' => 1,
        'time' => date('c'),
    ], 200);
}

// v2026.10.19：GET /settings（只读公开配置：备案号/公司名/横幅等）放行，供官网与教程页脚同域读取；写操作仍需鉴权
$__publicRead = ($method === 'GET' && $reqPath === '/settings');
if (!$authed && !$__publicRead) {
    dk_api_log($method, $reqPath, $keyFrom, $key, false);
    cms_json(401, ['msg' => '鉴权失败：请在请求头带 Authorization: Bearer <API_KEY>，或用 ?key=<API_KEY> 传'], 401);
}

$pdo = cms_db();

// POST /article —— 创建/发布（ext_id 幂等）
if ($reqPath === '/article' && $method === 'POST') {
    $d = cms_input();
    if (empty($d['title']) || empty($d['content']) || !isset($d['site_id'])) {
        cms_json(422, ['msg' => 'title/content/site_id 必填'], 422);
    }
    $siteId = intval($d['site_id']);
    $extId = isset($d['ext_id']) ? substr(trim(strval($d['ext_id'])), 0, 120) : '';
    // v5.28.77 安全加固：**ext_id 缺省时改为「确定性」派生，不再用随机数**。
    // 原来缺省会生成 `api-<md5(标题+microtime+mt_rand)>`，于是「接口超时重试 / 调度链重叠 /
    // Webhook 重复投递」每来一次就在库里各建一篇新文章（用户侧表现为"同一篇文章发了两遍"）。
    // 改为按 站点+标题+内容摘要 派生：同一篇内容永远命中同一条记录，天然幂等。
    // 注意：确实需要"同一标题发布多篇不同内容"的场景，请由调用方显式传 ext_id 区分。
    if ($extId === '') $extId = 'api-' . substr(md5($siteId . '|' . strval($d['title'] ?? '') . '|' . md5(strval($d['content'] ?? ''))), 0, 24);
    $articleId = null;
    if ($extId !== '') {
        $st = $pdo->prepare('SELECT id FROM articles WHERE site_id=? AND ext_id=? LIMIT 1');
        $st->execute([$siteId, $extId]);
        $row = $st->fetch();
        if ($row) $articleId = intval($row['id']);
    }
    $categoryId = isset($d['category_id']) ? intval($d['category_id']) : 0;
    // v2026.09.22：category_id=0（插件端的「默认（不选）」）时自动落到该站点的默认栏目——
    // 优先 slug='news' 的栏目，其次该站点（含可继承祖先站）下排序最靠前的栏目；都找不到才保持 0。
    // 此前 0 会原样入库，文章不属于任何栏目、栏目标签页里看不到（客户问「默认栏目在哪设置」）。
    if ($categoryId <= 0 && $siteId > 0) {
        try {
            $scope = cms_scope_ids_by_id($siteId);
            if (!$scope) $scope = [$siteId];
            $sqlC = "SELECT id FROM categories WHERE site_id IN (" . cms_scope_ph($scope) . ") ORDER BY (slug='news') DESC, sort_order, id LIMIT 1";
            $stc = $pdo->prepare($sqlC);
            $stc->execute($scope);
            $rc = $stc->fetch();
            if ($rc) $categoryId = intval($rc['id']);
        } catch (Exception $e) {}
    }
    // 注意：不能写成 in_array($d['status'] ?? 'publish', ...) ? $d['status'] : ...，未传时会取到 null 导致 status 为空
    $statRaw = isset($d['status']) ? $d['status'] : 'publish';
    $status = in_array($statRaw, ['draft', 'publish'], true) ? $statRaw : 'publish';
    $title = $d['title'];
    $content = $d['content'];
    // 内容类型：显式传入优先，否则按所选栏目推断（插件选到「产品」栏目即发布为产品）
    // v2026.11.14：类型判定提前到配图之前 —— 问答（faq）不配图，正文保持纯文字
    $type = isset($d['type']) ? trim(strval($d['type'])) : '';
    if (!isset(cms_cat_types()[$type])) $type = cms_cat_type($categoryId);
    if (!isset(cms_cat_types()[$type])) $type = 'news';
    // v2026.11.10：默认配图——正文不带图时按后台「AI 接口开放」配置自动插图（优先未使用素材）。
    // 此处已在 ext_id 派生（按原始 content 摘要）之后，幂等键不受插图影响；自动取封面在后面会拿到插图首图。
    if ($type !== 'faq') {
        $content = cms_auto_match_images($content, intval(cms_setting('mcp_img_group', '0')), intval(cms_setting('mcp_img_count', '2')), strval($title));
    }
    $summary = isset($d['summary']) ? $d['summary'] : '';
    $cover = isset($d['cover']) ? $d['cover'] : '';
    // v2026.09.29：多语言英文字段（可选；空 = 前台英文模式回退中文）
    $titleEn = isset($d['title_en']) ? mb_substr(trim(strval($d['title_en'])), 0, 500) : '';
    $summaryEn = isset($d['summary_en']) ? strval($d['summary_en']) : '';
    $contentEn = isset($d['content_en']) ? strval($d['content_en']) : '';
    // v2026.09.29：英文字段留空时自动机翻（百度翻译，结果入库持久；限流失败则留空回退中文）
    if (cms_fanyi_enabled()) {
        $__row = ['title' => $title, 'summary' => $summary, 'content' => $content,
                  'title_en' => $titleEn, 'summary_en' => $summaryEn, 'content_en' => $contentEn];
        if (cms_fanyi_fill_en($__row)) {
            $titleEn = (string)$__row['title_en'];
            $summaryEn = (string)$__row['summary_en'];
            $contentEn = (string)$__row['content_en'];
        }
    }
    // v2026.09.22：没传封面时自动取正文首图当封面（列表缩略图/产品墙直接可用）
    if (trim((string)$cover) === '') $cover = cms_first_image((string)$content);
    $author = isset($d['author']) ? mb_substr(trim(strval($d['author'])), 0, 120) : '';
    $keywords = isset($d['keywords']) ? cms_json_enc($d['keywords']) : '[]';
    $tdk = isset($d['tdk']) ? cms_json_enc($d['tdk']) : '{}';
    $images = isset($d['images']) ? cms_json_enc($d['images']) : '[]';
    // 类型专属字段（产品价格/规格、单页路径）
    $extra = [];
    if (isset($d['extra']) && is_array($d['extra'])) {
        foreach ($d['extra'] as $k => $v) $extra[trim((string)$k)] = is_array($v) ? cms_json_enc($v) : trim((string)$v);
    }
    if ($type === 'page') {
        $slug = preg_replace('/[^A-Za-z0-9\-_]+/', '-', trim((string)($extra['slug'] ?? '')));
        $slug = trim((string)$slug, '-');
        if ($slug === '') $slug = 'p' . substr(md5($title . $extId . microtime()), 0, 8);
        $extra = ['slug' => $slug];
    }
    $extraJson = cms_json_enc($extra);
    $url = cms_content_url($articleId ?: 0, $categoryId, $type, $extra);

    // v2026.10.01：改为「原子 upsert」（不存在即插入 / 已存在即更新）。
    // 此前是先 SELECT 再 INSERT/UPDATE 两步：两个请求并发写同一篇（插件调度链重叠、失败重试）时，
    // 后到的 INSERT 撞 UNIQUE(site_id, ext_id) 抛 1062 → PHP Fatal 的 HTML 混进响应体，
    // 插件端报「Unexpected token '<' ... is not valid JSON」。upsert 后并发/重试都只会成功。
    // v2026.11.18：ID 保持数据库自增；删除后的 ID 作废不复用，旧链接走 404 页。
    try {
        $pdo->prepare('INSERT INTO articles (site_id,category_id,type,extra,ext_id,title,content,summary,cover,title_en,summary_en,content_en,author,keywords,tdk,images,status,url,published_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE category_id=VALUES(category_id), type=VALUES(type), extra=VALUES(extra), title=VALUES(title), content=VALUES(content), summary=VALUES(summary), cover=VALUES(cover), title_en=VALUES(title_en), summary_en=VALUES(summary_en), content_en=VALUES(content_en), author=VALUES(author), keywords=VALUES(keywords), tdk=VALUES(tdk), images=VALUES(images), status=VALUES(status), url=VALUES(url)')
            ->execute([$siteId, $categoryId, $type, $extraJson, $extId, $title, $content, $summary, $cover, $titleEn, $summaryEn, $contentEn, $author, $keywords, $tdk, $images, $status, $url, cms_pub_time()]);
        $articleId = intval($pdo->lastInsertId());
        if ($articleId <= 0) {
            // 命中更新分支时 lastInsertId 不可靠：按唯一键取回真实 id
            $r = $pdo->prepare('SELECT id FROM articles WHERE site_id=? AND ext_id=? LIMIT 1');
            $r->execute([$siteId, $extId]);
            $row = $r->fetch();
            $articleId = $row ? intval($row['id']) : 0;
        }
    } catch (Exception $e) {
        cms_json(500, ['msg' => '写入失败：' . $e->getMessage()], 500);
    }
    if ($articleId <= 0) cms_json(500, ['msg' => '写入失败：未取得文章ID'], 500);
    $url = cms_content_url($articleId, $categoryId, $type, $extra);
    try { $pdo->prepare('UPDATE articles SET url=? WHERE id=?')->execute([$url, $articleId]); } catch (Exception $e) {}
    cms_home_cache_clear(); // 2026-12-09：发布/更新后让首页静态缓存立即失效
    // v2026.09.19：发布/更新后主动把 URL 推给搜索平台（百度/头条/自定义）；草稿不推，省百度每日额度
    try { if ($status === 'publish' && $url !== '') cms_push_urls([$url]); } catch (Exception $e) {}
    cms_json(0, ['article_id' => $articleId, 'type' => $type, 'url' => $url, 'status' => $status]);
}

// PUT /article/{id} —— 更新
if (preg_match('#^/article/(\d+)$#', $reqPath, $m) && $method === 'PUT') {
    $id = intval($m[1]);
    $d = cms_input();
    $sets = [];
    $params = [];
    $simple = ['title' => 'title', 'content' => 'content', 'summary' => 'summary', 'cover' => 'cover', 'author' => 'author',
               'title_en' => 'title_en', 'summary_en' => 'summary_en', 'content_en' => 'content_en'];
    foreach ($simple as $k => $col) {
        if (isset($d[$k])) { $sets[] = "$col=?"; $params[] = $d[$k]; }
    }
    if (isset($d['category_id'])) { $sets[] = 'category_id=?'; $params[] = intval($d['category_id']); }
    if (isset($d['status'])) { $sets[] = 'status=?'; $params[] = in_array($d['status'], ['draft', 'publish']) ? $d['status'] : 'publish'; }
    if (isset($d['keywords'])) { $sets[] = 'keywords=?'; $params[] = cms_json_enc($d['keywords']); }
    if (isset($d['tdk'])) { $sets[] = 'tdk=?'; $params[] = cms_json_enc($d['tdk']); }
    if (isset($d['images'])) { $sets[] = 'images=?'; $params[] = cms_json_enc($d['images']); }
    if (empty($sets)) cms_json(422, ['msg' => '无更新字段'], 422);
    $params[] = $id;
    $pdo->prepare('UPDATE articles SET ' . implode(',', $sets) . ' WHERE id=?')->execute($params);
    cms_home_cache_clear(); // 2026-12-09：PUT 更新后让首页静态缓存立即失效
    // v2026.12.01：PUT 更新此前完全不推送（只有 POST 新建会推），插件/AI 改稿后百度一直不知道链接有更新
    try {
        $stPush = $pdo->prepare('SELECT status,url FROM articles WHERE id=? LIMIT 1');
        $stPush->execute([$id]);
        $rPush = $stPush->fetch();
        if ($rPush && $rPush['status'] === 'publish' && trim((string)$rPush['url']) !== '') {
            cms_push_urls([trim((string)$rPush['url'])]);
        }
    } catch (Exception $e) {}
    cms_json(0, ['article_id' => $id]);
}

// DELETE /article/{id}
if (preg_match('#^/article/(\d+)$#', $reqPath, $m) && $method === 'DELETE') {
    $id = intval($m[1]);
    $pdo->prepare('DELETE FROM articles WHERE id=?')->execute([$id]);
    cms_home_cache_clear(); // 2026-12-09：删除后让首页静态缓存立即失效
    cms_json(0, ['article_id' => $id]);
}

// GET /sites —— 供插件选择分站
if ($reqPath === '/sites' && $method === 'GET') {
    $rows = $pdo->query('SELECT id, parent_id, level, name, slug, domain, status, template FROM sites ORDER BY id')->fetchAll();
    cms_json(0, ['sites' => $rows]);
}

// GET /categories?site_id= —— 供插件选择栏目
if ($reqPath === '/categories' && $method === 'GET') {
    $siteId = isset($_GET['site_id']) ? intval($_GET['site_id']) : 0;
    // v2026.09.18 站群继承：子站可返回「本站 + 可继承祖先站」的栏目（内容只在父站存一份）
    $scope = $siteId > 0 ? cms_scope_ids_by_id($siteId) : [];
    if ($scope && count($scope) > 1) {
        $st = $pdo->prepare('SELECT id, site_id, parent_id, type, name, slug, sort_order FROM categories WHERE site_id IN (' . cms_scope_ph($scope) . ') ORDER BY sort_order, id');
        $st->execute($scope);
    } else {
        $st = $pdo->prepare('SELECT id, site_id, parent_id, type, name, slug, sort_order FROM categories WHERE site_id=? ORDER BY sort_order, id');
        $st->execute([$siteId]);
    }
    cms_json(0, ['categories' => $st->fetchAll()]);
}

// GET /articles?site_id=&limit=&page=&q=&date_from=&date_to=&with_content=1 —— 文章分页列表（插件「我的CMS」数据面板，page 从 1 开始，返回 total 总数；v2026.09.26 支持 q 按标题搜索）
if ($reqPath === '/articles' && $method === 'GET') {
    $siteId = isset($_GET['site_id']) ? intval($_GET['site_id']) : 0;
    // v2026.11.01：with_content=1 时连正文一起返回（插件「文章导入」需要正文才能进写作任务），条数上限放宽到 200
    $withContent = (!empty($_GET['with_content']) && $_GET['with_content'] !== '0') ? 1 : 0;
    $limit = $withContent ? min(200, max(1, intval($_GET['limit'] ?? 50))) : min(100, max(1, intval($_GET['limit'] ?? 10)));
    $page = max(1, intval($_GET['page'] ?? 1));
    $offset = ($page - 1) * $limit;
    $cols = 'id, site_id, category_id, type, title, status, url, indexed, author, created_at';
    if ($withContent) $cols .= ', summary, cover, keywords, images, content';
    // v2026.09.26：q 按标题模糊搜索
    $q = trim((string)($_GET['q'] ?? ''));
    $qWhere = $q !== '' ? ' AND title LIKE ' . $pdo->quote('%' . $q . '%') : '';
    // v2026.11.01：时间范围筛选（插件「文章导入」按时间段批量勾选用）
    $dArgs = []; $dWhere = '';
    $dateFrom = trim((string)($_GET['date_from'] ?? ''));
    $dateTo = trim((string)($_GET['date_to'] ?? ''));
    if ($dateFrom !== '') { $dWhere .= ' AND created_at >= ?'; $dArgs[] = substr($dateFrom, 0, 10) . ' 00:00:00'; }
    if ($dateTo !== '') { $dWhere .= ' AND created_at < DATE_ADD(?, INTERVAL 1 DAY)'; $dArgs[] = substr($dateTo, 0, 10); }
    if ($siteId > 0) {
        // v2026.09.18 站群继承：返回「本站 + 可继承祖先站」的内容（子站共享父站内容）
        $scope = cms_scope_ids_by_id($siteId);
        if (!$scope) $scope = [$siteId];
        $ph = cms_scope_ph($scope);
        $st = $pdo->prepare('SELECT COUNT(*) FROM articles WHERE site_id IN (' . $ph . ')' . $qWhere . $dWhere);
        $st->execute(array_merge($scope, $dArgs));
        $total = intval($st->fetchColumn());
        $st = $pdo->prepare("SELECT $cols FROM articles WHERE site_id IN ($ph)" . $qWhere . $dWhere . " ORDER BY pinned DESC, COALESCE(published_at, created_at) DESC, id DESC LIMIT $limit OFFSET $offset");
        $st->execute(array_merge($scope, $dArgs));
    } else {
        $st = $pdo->prepare('SELECT COUNT(*) FROM articles WHERE 1=1' . $qWhere . $dWhere);
        $st->execute($dArgs);
        $total = intval($st->fetchColumn());
        $st = $pdo->prepare("SELECT $cols FROM articles WHERE 1=1" . $qWhere . $dWhere . " ORDER BY pinned DESC, COALESCE(published_at, created_at) DESC, id DESC LIMIT $limit OFFSET $offset");
        $st->execute($dArgs);
    }
    cms_json(0, ['articles' => $st->fetchAll(), 'total' => $total, 'page' => $page, 'limit' => $limit]);
}

// GET /leads?limit=&page=&q= —— 询盘分页列表（v2026.09.26 支持 q 按留言/姓名/手机号搜索）
if ($reqPath === '/leads' && $method === 'GET') {
    $limit = min(100, max(1, intval($_GET['limit'] ?? 10)));
    $page = max(1, intval($_GET['page'] ?? 1));
    $offset = ($page - 1) * $limit;
    $q = trim((string)($_GET['q'] ?? ''));
    // v5.28.17【修复】：原来为了把同一段条件复用到 COUNT 查询，用 str_replace('l.', '', $qWhere) 去掉表别名，
    // 这会**无差别替换搜索词内部**的 "l."（例如搜 http://l.example.com 会变成 http://example.com），
    // 于是 COUNT 用的条件和列表用的条件不一致 —— 表现为「总数 5 条，但翻到第 2 页是空的」。
    // 正确做法：两套条件各自显式书写（不能靠字符串替换），并且改回真正的参数绑定。
    //   列表查询带 JOIN，列名必须加别名限定（sites 表也有 name 列，不限定会 ambiguous）；
    //   COUNT 是单表查询，不能带别名。
    $qArgs = []; $qCondJoin = ''; $qCondSolo = '';
    if ($q !== '') {
        $lk = '%' . $q . '%';
        $qArgs = [$lk, $lk, $lk];
        $qCondJoin = ' WHERE (l.message LIKE ? OR l.name LIKE ? OR l.phone LIKE ?)';
        $qCondSolo = ' WHERE (message LIKE ? OR name LIKE ? OR phone LIKE ?)';
    }
    $st = $pdo->prepare('SELECT COUNT(*) FROM leads' . $qCondSolo);
    $st->execute($qArgs);
    $total = intval($st->fetchColumn());
    $st = $pdo->prepare("SELECT l.id, l.site_id, l.name, l.phone, l.email, l.message, l.ip, l.page_url, l.created_at, s.name AS site_name FROM leads l LEFT JOIN sites s ON s.id=l.site_id" . $qCondJoin . " ORDER BY l.id DESC LIMIT $limit OFFSET $offset");
    $st->execute($qArgs);
    // 启用的询盘字段（k/label），供插件按后台「询盘设置」渲染同款列
    $leadFieldsApi = [];
    foreach (cms_inquiry_config() as $f) {
        if (empty($f['enabled'])) continue;
        if (!in_array($f['k'], ['name', 'phone', 'email', 'message'], true)) continue;
        $leadFieldsApi[] = ['k' => $f['k'], 'label' => $f['label']];
    }
    cms_json(0, ['leads' => $st->fetchAll(), 'fields' => $leadFieldsApi, 'total' => $total, 'page' => $page, 'limit' => $limit]);
}

// GET /complaints?limit=&page=&q= —— 投诉分页列表（v2026.09.26 支持 q 按类型/内容/联系方式搜索）
if ($reqPath === '/complaints' && $method === 'GET') {
    $limit = min(100, max(1, intval($_GET['limit'] ?? 10)));
    $page = max(1, intval($_GET['page'] ?? 1));
    $offset = ($page - 1) * $limit;
    $q = trim((string)($_GET['q'] ?? ''));
    // v5.28.17【修复】：同 /leads —— 原来用 str_replace('c.', '') 去掉别名，会污染搜索词内部的内容，
    // 导致 COUNT 与列表条件不一致。改为两套条件显式书写 + 参数绑定。
    $qArgs = []; $qCondJoin = ''; $qCondSolo = '';
    if ($q !== '') {
        $lk = '%' . $q . '%';
        $qArgs = [$lk, $lk, $lk];
        $qCondJoin = ' WHERE (c.type LIKE ? OR c.content LIKE ? OR c.contact LIKE ?)';
        $qCondSolo = ' WHERE (type LIKE ? OR content LIKE ? OR contact LIKE ?)';
    }
    $st = $pdo->prepare('SELECT COUNT(*) FROM complaints' . $qCondSolo);
    $st->execute($qArgs);
    $total = intval($st->fetchColumn());
    $st = $pdo->prepare("SELECT c.id, c.site_id, c.type, c.content, c.contact, c.status, c.ip, c.page_url, c.created_at, s.name AS site_name FROM complaints c LEFT JOIN sites s ON s.id=c.site_id" . $qCondJoin . " ORDER BY c.id DESC LIMIT $limit OFFSET $offset");
    $st->execute($qArgs);
    cms_json(0, ['complaints' => $st->fetchAll(), 'total' => $total, 'page' => $page, 'limit' => $limit]);
}

// DELETE /lead/{id} —— 删除询盘（与后台删除同效）
if (preg_match('#^/lead/(\d+)$#', $reqPath, $m) && $method === 'DELETE') {
    $id = intval($m[1]);
    $pdo->prepare('DELETE FROM leads WHERE id=?')->execute([$id]);
    cms_json(0, ['lead_id' => $id]);
}

// DELETE /complaint/{id} —— 删除投诉
if (preg_match('#^/complaint/(\d+)$#', $reqPath, $m) && $method === 'DELETE') {
    $id = intval($m[1]);
    $pdo->prepare('DELETE FROM complaints WHERE id=?')->execute([$id]);
    cms_json(0, ['complaint_id' => $id]);
}

// POST /complaint/{id}/handle —— 标记投诉为已处理
if (preg_match('#^/complaint/(\d+)/handle$#', $reqPath, $m) && $method === 'POST') {
    $id = intval($m[1]);
    $pdo->prepare('UPDATE complaints SET status=1 WHERE id=?')->execute([$id]);
    cms_json(0, ['complaint_id' => $id, 'status' => 1]);
}

// GET /article/{id} —— 查询状态/收录
if (preg_match('#^/article/(\d+)$#', $reqPath, $m) && $method === 'GET') {
    $id = intval($m[1]);
    $st = $pdo->prepare('SELECT id, site_id, category_id, title, status, url, indexed FROM articles WHERE id=?');
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) cms_json(404, ['msg' => 'not found'], 404);
    cms_json(0, $row);
}

// POST /materials —— 批量同步素材（插件素材库 → CMS，只存 URL，不搬文件）
// 请求体两种形式皆可：
//   多分组：{ "groups": [ { "name":"组名", "items":[ {"name":"图1","url":"https://..."} ] } ] }
//   单分组：{ "group":"组名", "items":[ "https://..." 或 {"name":"","url":""} ] }
if ($reqPath === '/materials' && $method === 'POST') {
    $d = cms_input();
    $groupList = [];
    if (isset($d['groups']) && is_array($d['groups'])) {
        foreach ($d['groups'] as $g) {
            if (!is_array($g)) continue;
            $groupList[] = ['name' => trim((string)($g['name'] ?? '')), 'items' => (isset($g['items']) && is_array($g['items'])) ? $g['items'] : []];
        }
    } else {
        $groupList[] = ['name' => trim((string)($d['group'] ?? '未分组')), 'items' => (isset($d['items']) && is_array($d['items'])) ? $d['items'] : []];
    }
    $createdGroups = 0; $created = 0; $skipped = 0; $bad = 0;
    $findGroup = $pdo->prepare('SELECT id FROM material_groups WHERE name=? LIMIT 1');
    $insGroup  = $pdo->prepare('INSERT INTO material_groups (name) VALUES (?)');
    $existingMat = [];
    $insMat    = $pdo->prepare('INSERT INTO materials (group_id,name,url,source) VALUES (?,?,?,?)');
    $loadExistingMat = function ($gid) use ($pdo, &$existingMat) {
        if (!isset($existingMat[$gid])) {
            $existingMat[$gid] = [];
            $st = $pdo->prepare('SELECT url FROM materials WHERE group_id=?');
            $st->execute([$gid]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $oldUrl) {
                $k = dk_mat_url_key($oldUrl);
                if ($k !== '') $existingMat[$gid][$k] = 1;
            }
        }
        return $existingMat[$gid];
    };
    foreach ($groupList as $g) {
        $gid = 0;
        if ($g['name'] !== '') {
            $findGroup->execute([$g['name']]);
            $r = $findGroup->fetch();
            if ($r) { $gid = intval($r['id']); }
            else { $insGroup->execute([$g['name']]); $gid = intval($pdo->lastInsertId()); $createdGroups++; }
        }
        foreach ((array)$g['items'] as $it) {
            if (is_array($it)) { $url = trim((string)($it['url'] ?? $it['src'] ?? '')); $name = trim((string)($it['name'] ?? '')); }
            else { $url = trim((string)$it); $name = ''; }
            if ($url === '' || !preg_match('#^https?://#i', $url)) { $bad++; continue; }
            if ($name === '') { $pp = parse_url($url, PHP_URL_PATH); $name = $pp ? basename($pp) : $url; }
            $existing = $loadExistingMat($gid);
            $matKey = dk_mat_url_key($url);
            if ($matKey !== '' && isset($existing[$matKey])) { $skipped++; continue; }
            $insMat->execute([$gid, mb_substr($name, 0, 200), $url, 'plugin']);
            if ($matKey !== '') $existingMat[$gid][$matKey] = 1;
            $created++;
        }
    }
    cms_json(0, ['groups_created' => $createdGroups, 'materials_created' => $created, 'skipped' => $skipped, 'invalid' => $bad]);
}

// GET /materials?group_id= —— 素材列表（分组 + 素材），供插件/后台查看
if ($reqPath === '/materials' && $method === 'GET') {
    $gid = isset($_GET['group_id']) ? intval($_GET['group_id']) : 0;
    $groups = $pdo->query('SELECT id, name, sort_order FROM material_groups ORDER BY sort_order, id')->fetchAll();
    if ($gid > 0) {
        $st = $pdo->prepare('SELECT id, group_id, name, url, source, created_at FROM materials WHERE group_id=? ORDER BY id DESC LIMIT 1000');
        $st->execute([$gid]);
        $mats = $st->fetchAll();
    } else {
        $mats = $pdo->query('SELECT id, group_id, name, url, source, created_at FROM materials ORDER BY id DESC LIMIT 1000')->fetchAll();
    }
    cms_json(0, ['groups' => $groups, 'materials' => $mats]);
}

// ===== 话术库 API（CMS 自带 huashu.php 同源，dk_hs_* 表；需 CMS API Key）=====
// 自愈建表（与 huashu.php 同结构；新装/老站都能用）
function dk_hs_api_ensure($pdo) {
    try { $pdo->query('SELECT id FROM dk_hs_libs LIMIT 1'); }
    catch (Exception $e) {
        try { $pdo->exec("CREATE TABLE IF NOT EXISTS dk_hs_libs (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL DEFAULT '', type VARCHAR(20) NOT NULL DEFAULT 'text', token VARCHAR(40) NOT NULL DEFAULT '', enabled TINYINT NOT NULL DEFAULT 1, created_at DATETIME DEFAULT NULL, KEY token (token)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Exception $e2) {}
    }
    try { $pdo->query('SELECT id FROM dk_hs_groups LIMIT 1'); }
    catch (Exception $e) {
        try { $pdo->exec("CREATE TABLE IF NOT EXISTS dk_hs_groups (id INT AUTO_INCREMENT PRIMARY KEY, lib_id INT NOT NULL DEFAULT 0, parent_id INT NOT NULL DEFAULT 0, name VARCHAR(100) NOT NULL DEFAULT '', sort INT NOT NULL DEFAULT 0, created_at DATETIME DEFAULT NULL, KEY lib (lib_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Exception $e2) {}
    }
    try { $pdo->query('SELECT id FROM dk_hs_items LIMIT 1'); }
    catch (Exception $e) {
        try { $pdo->exec("CREATE TABLE IF NOT EXISTS dk_hs_items (id INT AUTO_INCREMENT PRIMARY KEY, lib_id INT NOT NULL DEFAULT 0, group_id INT NOT NULL DEFAULT 0, title VARCHAR(200) NOT NULL DEFAULT '', type VARCHAR(20) NOT NULL DEFAULT 'text', content MEDIUMTEXT, file_url VARCHAR(600) DEFAULT '', tags VARCHAR(300) DEFAULT '', color VARCHAR(20) NOT NULL DEFAULT '', bgcol VARCHAR(20) NOT NULL DEFAULT '', py VARCHAR(100) DEFAULT '', sort INT NOT NULL DEFAULT 0, created_at DATETIME DEFAULT NULL, updated_at DATETIME DEFAULT NULL, KEY lib (lib_id), KEY grp (group_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Exception $e2) {}
    }
}
function dk_hs_api_url($token) {
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? '';
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/api.php')), '/');
    return $scheme . '://' . $host . ($dir ? $dir : '') . '/huashu.php?k=' . $token;
}
// GET /hslibs —— 列出本站全部话术库（含分享链接），供插件端展示
if ($reqPath === '/hslibs' && $method === 'GET') {
    dk_hs_api_ensure($pdo);
    $libs = $pdo->query('SELECT id, name, type, token, enabled, created_at FROM dk_hs_libs ORDER BY id DESC')->fetchAll();
    $gc = []; $ic = [];
    foreach ($pdo->query('SELECT lib_id, COUNT(*) c FROM dk_hs_groups GROUP BY lib_id')->fetchAll() as $r) $gc[intval($r['lib_id'])] = intval($r['c']);
    foreach ($pdo->query('SELECT lib_id, COUNT(*) c FROM dk_hs_items GROUP BY lib_id')->fetchAll() as $r) $ic[intval($r['lib_id'])] = intval($r['c']);
    foreach ($libs as &$l) {
        $lid = intval($l['id']);
        $l['id'] = $lid; $l['enabled'] = intval($l['enabled']);
        $l['groups'] = isset($gc[$lid]) ? $gc[$lid] : 0;
        $l['items'] = isset($ic[$lid]) ? $ic[$lid] : 0;
        $l['url'] = dk_hs_api_url($l['token']);
    }
    cms_json(0, ['libs' => $libs]);
}
// POST /hslib-create —— 创建话术库（CMS 自带，数据落本站）
if ($reqPath === '/hslib-create' && $method === 'POST') {
    dk_hs_api_ensure($pdo);
    $in = cms_input(); if (!is_array($in)) $in = $_POST;
    $name = trim((string)($in['name'] ?? ''));
    $type = (string)($in['type'] ?? 'text');
    if (!in_array($type, ['text','image','video'], true)) $type = 'text';
    if ($name === '' || mb_strlen($name) > 100) cms_json(400, ['msg' => '话术库名称不能为空且不超过100字'], 400);
    $token = bin2hex(random_bytes(16));
    $st = $pdo->prepare('INSERT INTO dk_hs_libs (name,type,token,enabled,created_at) VALUES (?,?,?,1,NOW())');
    $st->execute([$name, $type, $token]);
    $nid = intval($pdo->lastInsertId());
    cms_json(0, ['id' => $nid, 'token' => $token, 'url' => dk_hs_api_url($token)]);
}
// GET /hslibdata?token= —— 单个库的分组+条目（JSON，备用：插件知识库也可直接用分享链接 &a=data）
if ($reqPath === '/hslibdata' && $method === 'GET') {
    dk_hs_api_ensure($pdo);
    $tk = trim((string)($_GET['token'] ?? ''));
    $st = $pdo->prepare('SELECT id,name,type,token FROM dk_hs_libs WHERE token=? LIMIT 1'); $st->execute([$tk]);
    $lib = $st->fetch();
    if (!$lib) cms_json(404, ['msg' => '话术库不存在'], 404);
    $groups = $pdo->query('SELECT id,parent_id,name,sort FROM dk_hs_groups WHERE lib_id=' . intval($lib['id']) . ' ORDER BY parent_id,sort,id')->fetchAll();
    $items = $pdo->query('SELECT id,group_id,type,title,content,file_url,tags,sort FROM dk_hs_items WHERE lib_id=' . intval($lib['id']) . ' ORDER BY group_id,sort,id')->fetchAll();
    cms_json(0, ['lib' => $lib, 'groups' => $groups, 'items' => $items]);
}
// POST /materials-upload —— 图床能力：上传图片到 CMS 素材库（落盘 + 写 materials 表），需鉴权
// 表单字段：file（单张）或 files[]（多张）；可选 group_id（默认 0=未分组）
if ($reqPath === '/materials-upload' && $method === 'POST') {
    if (function_exists('dk_mat_ensure_cols')) dk_mat_ensure_cols();
    if (!$authed) { cms_json(401, ['msg' => 'unauthorized'], 401); exit; }
    if (!function_exists('dk_mat_do_upload')) { cms_json(500, ['msg' => 'upload 不可用'], 500); exit; }
    $gid = isset($_POST['group_id']) ? intval($_POST['group_id']) : 0;
    // 归一化文件数组（支持 file 单张 与 files[] 多张）
    $files = [];
    if (isset($_FILES['file']) && is_array($_FILES['file']) && isset($_FILES['file']['name'])) {
        if (is_array($_FILES['file']['name'])) {
            $n = count($_FILES['file']['name']);
            for ($i = 0; $i < $n; $i++) {
                $files[] = [
                    'name' => $_FILES['file']['name'][$i], 'type' => $_FILES['file']['type'][$i],
                    'tmp_name' => $_FILES['file']['tmp_name'][$i], 'error' => $_FILES['file']['error'][$i],
                    'size' => $_FILES['file']['size'][$i],
                ];
            }
        } else { $files[] = $_FILES['file']; }
    }
    if (isset($_FILES['files']) && is_array($_FILES['files']) && isset($_FILES['files']['name'])) {
        $n = count($_FILES['files']['name']);
        for ($i = 0; $i < $n; $i++) {
            $files[] = [
                'name' => $_FILES['files']['name'][$i], 'type' => $_FILES['files']['type'][$i],
                'tmp_name' => $_FILES['files']['tmp_name'][$i], 'error' => $_FILES['files']['error'][$i],
                'size' => $_FILES['files']['size'][$i],
            ];
        }
    }
    if (empty($files)) { cms_json(400, ['msg' => '缺少文件（字段名 file 或 files[]）'], 400); exit; }
    $uploaded = []; $failed = [];
    $ins = $pdo->prepare('INSERT INTO materials (group_id,name,url,source,size,mime,ext,original_name) VALUES (?,?,?,?,?,?,?,?)');
    foreach ($files as $f) {
        $res = dk_mat_do_upload($f, $gid);
        if (isset($res['error'])) { $failed[] = ['name' => $res['name'] ?? ($f['name'] ?? ''), 'error' => $res['error']]; continue; }
        $ins->execute([$gid, mb_substr($res['name'], 0, 200), $res['url'], 'api', $res['size'], mb_substr($res['mime'], 0, 64), mb_substr($res['ext'], 0, 10), mb_substr($res['original_name'], 0, 255)]);
        $uploaded[] = [
            'id' => intval($pdo->lastInsertId()),
            'url' => $res['url'], 'name' => $res['name'], 'original_name' => $res['original_name'],
            'size' => $res['size'], 'ext' => $res['ext'], 'mime' => $res['mime'], 'group_id' => $gid,
        ];
    }
    // 有图上传成功 → 检查素材库容量（超阈值推送 Webhook 告警，内部带冷却）
    if (!empty($uploaded) && function_exists('dk_mat_quota_check')) { try { dk_mat_quota_check(); } catch (Exception $e) {} }
    cms_json(0, ['uploaded' => $uploaded, 'failed' => $failed, 'count' => count($uploaded)]);
}

// GET /crawlers?kind=ai|search&days=&limit=&page= —— 爬虫抓取日志与统计（供插件评估 AI 收录效果）
if ($reqPath === '/crawlers' && $method === 'GET') {
    $kv = (string)($_GET['kind'] ?? 'ai');
    $kind = in_array($kv, ['search', 'human'], true) ? $kv : 'ai';
    $days = min(365, max(1, intval($_GET['days'] ?? 30)));
    $limit = min(200, max(1, intval($_GET['limit'] ?? 50)));
    $page = max(1, intval($_GET['page'] ?? 1));
    $offset = ($page - 1) * $limit;
    $since = 'DATE_SUB(NOW(), INTERVAL ' . $days . ' DAY)';
    $total = intval($pdo->query("SELECT COUNT(*) FROM crawler_logs WHERE kind='" . $kind . "'")->fetchColumn());
    // 归档总数（后台口径：明细 + 归档），老站函数不存在则退回明细
    if (function_exists('cms_crawler_arch')) { try { $total += intval(cms_crawler_arch($pdo, $kind)); } catch (Exception $e) {} }
    $today = intval($pdo->query("SELECT COUNT(*) FROM crawler_logs WHERE kind='" . $kind . "' AND created_at>=CURDATE()")->fetchColumn());
    $yesterday = intval($pdo->query("SELECT COUNT(*) FROM crawler_logs WHERE kind='" . $kind . "' AND created_at>=DATE_SUB(CURDATE(),INTERVAL 1 DAY) AND created_at<CURDATE()")->fetchColumn());
    $week = intval($pdo->query("SELECT COUNT(*) FROM crawler_logs WHERE kind='" . $kind . "' AND created_at>=DATE_SUB(CURDATE(),INTERVAL 6 DAY)")->fetchColumn());
    $month30 = intval($pdo->query("SELECT COUNT(*) FROM crawler_logs WHERE kind='" . $kind . "' AND created_at>=DATE_SUB(CURDATE(),INTERVAL 29 DAY)")->fetchColumn());
    $recent = intval($pdo->query("SELECT COUNT(*) FROM crawler_logs WHERE kind='" . $kind . "' AND created_at>=$since")->fetchColumn());
    $st = $pdo->query("SELECT engine, COUNT(*) c FROM crawler_logs WHERE kind='" . $kind . "' AND created_at>=$since GROUP BY engine ORDER BY c DESC");
    $stats = $st->fetchAll();
    // 今日来源分布
    $todayStats = $pdo->query("SELECT engine, COUNT(*) c FROM crawler_logs WHERE kind='" . $kind . "' AND created_at>=CURDATE() GROUP BY engine ORDER BY c DESC")->fetchAll();
    // 来源链接排名（近 30 天 / 今日）
    $refTop = $pdo->query("SELECT ref_host AS name, COUNT(*) c FROM crawler_logs WHERE kind='" . $kind . "' AND created_at>=$since AND ref_host<>'' GROUP BY ref_host ORDER BY c DESC LIMIT 12")->fetchAll();
    $refTopToday = $pdo->query("SELECT ref_host AS name, COUNT(*) c FROM crawler_logs WHERE kind='" . $kind . "' AND created_at>=CURDATE() AND ref_host<>'' GROUP BY ref_host ORDER BY c DESC LIMIT 12")->fetchAll();
    // 设备 / 系统 / 浏览器分布（近 30 天）
    $devDist = $pdo->query("SELECT device AS name, COUNT(*) c FROM crawler_logs WHERE kind='" . $kind . "' AND created_at>=$since AND device<>'' GROUP BY device ORDER BY c DESC LIMIT 8")->fetchAll();
    $osDist = $pdo->query("SELECT os AS name, COUNT(*) c FROM crawler_logs WHERE kind='" . $kind . "' AND created_at>=$since AND os<>'' GROUP BY os ORDER BY c DESC LIMIT 8")->fetchAll();
    $brDist = $pdo->query("SELECT browser AS name, COUNT(*) c FROM crawler_logs WHERE kind='" . $kind . "' AND created_at>=$since AND browser<>'' GROUP BY browser ORDER BY c DESC LIMIT 8")->fetchAll();
    // 今日设备三块
    $devToday = $pdo->query("SELECT device AS name, COUNT(*) c FROM crawler_logs WHERE kind='" . $kind . "' AND created_at>=CURDATE() AND device<>'' GROUP BY device ORDER BY c DESC LIMIT 8")->fetchAll();
    $osToday = $pdo->query("SELECT os AS name, COUNT(*) c FROM crawler_logs WHERE kind='" . $kind . "' AND created_at>=CURDATE() AND os<>'' GROUP BY os ORDER BY c DESC LIMIT 8")->fetchAll();
    $brToday = $pdo->query("SELECT browser AS name, COUNT(*) c FROM crawler_logs WHERE kind='" . $kind . "' AND created_at>=CURDATE() AND browser<>'' GROUP BY browser ORDER BY c DESC LIMIT 8")->fetchAll();
    $st = $pdo->query("SELECT id, kind, engine, site_id, ip, referer, url, device, os, browser, ref_host, created_at FROM crawler_logs WHERE kind='" . $kind . "' ORDER BY id DESC LIMIT $limit OFFSET $offset");
    $items = $st->fetchAll();
    cms_json(0, ['kind' => $kind, 'days' => $days, 'total' => $total, 'today' => $today, 'yesterday' => $yesterday, 'week' => $week, 'month30' => $month30,
        'recent' => $recent, 'stats' => $stats, 'todayStats' => $todayStats,
        'refTop' => $refTop, 'refTopToday' => $refTopToday,
        'devDist' => $devDist, 'osDist' => $osDist, 'brDist' => $brDist,
        'devToday' => $devToday, 'osToday' => $osToday, 'brToday' => $brToday,
        'items' => $items, 'page' => $page, 'limit' => $limit]);
}

// ---- 第三方平台「自定义开发框架 Webhook」对接 ----
// 契约：POST 到本 API 地址（路径任意，用 ?path=/webhook 更清晰），表单字段：
//   sign=API_KEY ｜ class_id=分类ID ｜ title=标题 ｜ content=正文 ｜ image_url=配图 ｜ author_id=作者
// 平台「验证网站」时会发 title=API测试标题&content=API测试内容；此处用固定 ext_id 保证幂等，不会堆垃圾数据。
$hook = $_POST;
if (!$hook) { $hj = cms_input(); if (is_array($hj)) $hook = $hj; }
if ($method === 'POST' && (isset($hook['sign']) || isset($hook['class_id']) || isset($hook['title']) || isset($hook['content']))) {
    dk_api_log($method, '/webhook', $keyFrom, $key, $authed);
    // 安全：必须有正确秘钥（第三方平台契约 sign=秘钥；错误返回 code:0 秘钥错误）
    if (!$authed) {
        cms_json(0, ['code' => 0, 'msg' => '秘钥错误'], 200);
    }
    // 栏目解析：平台传来的 class_id 是「它自己系统」的栏目号，几乎不可能与本站 categories 对应，
    // 故采用「存在即用、不存在回退默认栏目」策略，保证文章一定能落库（避免返回 code:1 却没插入）。
    $rawCid = intval($hook['class_id'] ?? $hook['category_id'] ?? 0);
    $cat = null;
    if ($rawCid > 0) {
        $st = $pdo->prepare('SELECT id, site_id, type FROM categories WHERE id=? LIMIT 1');
        $st->execute([$rawCid]);
        $cat = $st->fetch();
    }
    if (!$cat) {
        $defCid = intval($_GET['cat'] ?? 1);           // 可用 ?cat=N 指定默认落库栏目
        $st = $pdo->prepare('SELECT id, site_id, type FROM categories WHERE id=? LIMIT 1');
        $st->execute([$defCid]);
        $cat = $st->fetch();
    }
    if (!$cat) {
        $cat = $pdo->query('SELECT id, site_id, type FROM categories ORDER BY id ASC LIMIT 1')->fetch();
    }
    if (!$cat) {
        cms_json(0, ['code' => 0, 'msg' => '本站无可用栏目，请先在后台创建'], 200);
    }
    $cid    = intval($cat['id']);                       // 实际落库栏目（已校验存在）
    $siteId = intval($cat['site_id']);
    $ctype  = trim((string)$cat['type']) !== '' ? (string)$cat['type'] : 'news';
    $title  = trim((string)($hook['title'] ?? ''));
    $body   = (string)($hook['content'] ?? '');
    $img    = trim((string)($hook['image_url'] ?? ''));
    if ($img !== '') $body = '<p><img src="' . htmlspecialchars($img, ENT_QUOTES, 'UTF-8') . '" alt=""></p>' . $body;
    $author = trim((string)($hook['author_id'] ?? ''));
    if ($title === '' && trim(strip_tags($body)) === '') {
        cms_json(0, ['code' => 0, 'msg' => 'title 与 content 不能同时为空'], 200);
    }
    if ($title === '') $title = mb_substr(trim(strip_tags($body)), 0, 40);
    // v5.28.77 安全加固：Webhook 正文来自外部系统，而前台渲染正文是刻意不转义的富文本，
    // 任何持有 key 的第三方都能向前台注入任意 <script> 打掉所有访客。
    // 这里在入库前统一做一次「只删可执行载荷」的保守清洗（见 lib.php cms_clean_html）：
    // 排版标签（section/span/p/表格…）全部保留，脚本/事件属性、伪协议被剥掉。
    // 注意：插件自己发布（走 /article + key 鉴权）的正文不经过这里，排版零影响。
    $body = cms_clean_html($body);
    // 幂等：验证请求用固定 ext_id；正式内容按 标题+正文+分类 去重，重复推送只更新不新增
    $extId = ($title === 'API测试标题') ? 'dk-verify-test' : ('hook-' . md5($title . '|' . $body . '|' . $cid));
    $st = $pdo->prepare('SELECT id FROM articles WHERE site_id=? AND ext_id=? LIMIT 1');
    $st->execute([$siteId, $extId]);
    $aid = intval($st->fetchColumn());
    $summary = mb_substr(trim(strip_tags($body)), 0, 150);
    if ($aid > 0) {
        $pdo->prepare('UPDATE articles SET category_id=?, type=?, title=?, content=?, author=?, status=? WHERE id=?')
            ->execute([$cid, $ctype, $title, $body, $author, 'publish', $aid]);
    } else {
        $pdo->prepare('INSERT INTO articles (site_id,category_id,type,ext_id,title,content,summary,author,status,url,published_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$siteId, $cid, $ctype, $extId, $title, $body, $summary, $author, 'publish', '', cms_pub_time()]);
        $aid = intval($pdo->lastInsertId());
    }
    $url = cms_content_url($aid, $cid, $ctype, []);
    $pdo->prepare('UPDATE articles SET url=? WHERE id=?')->execute([$url, $aid]);
    cms_home_cache_clear(); // 2026-12-09：Webhook 发布后让首页静态缓存立即失效
    // v5.28.77 安全加固：Webhook 正文来自**外部系统**，而前台渲染正文是刻意不转义的富文本，
    // 于是任何持有 key 的第三方都能向前台注入任意 <script> 打掉所有访客。
    // 入库前统一做一次「只删可执行载荷」的保守清洗（lib.php cms_clean_html）：
    // 排版标签（section/span/p/表格…）全部保留，脚本/事件属性、伪协议被剥掉。
    if ($body !== cms_clean_html($body)) {
        $body = cms_clean_html($body);
        $pdo->prepare('UPDATE articles SET content=? WHERE id=?')->execute([$body, $aid]);
    }
    // 第三方平台「自定义开发框架Webhook」普遍以 code=1 判定成功（苹果CMS 风格），故默认 1。
    // 仍保留 ?fmt= 开关以便其它约定：200=HTTP风格 / str=字符串"0" / 0=本CMS/插件约定(code:0)
    $fmt = trim((string)($_GET['fmt'] ?? ''));
    if ($fmt === 'text') { header('Content-Type: text/plain; charset=utf-8'); echo 'ok'; exit; }
    $okData = [
        'status' => 1, 'success' => true, 'errno' => 0, 'error' => 0, 'result' => 'success',
        'msg' => '发布成功', 'message' => '发布成功', 'info' => '发布成功',
        'article_id' => $aid, 'id' => $aid, 'url' => $url, 'site_id' => $siteId, 'class_id' => $cid,
        'data' => ['id' => $aid, 'article_id' => $aid, 'url' => $url, 'site_id' => $siteId,
                   'class_id' => $cid, 'title' => $title, 'status' => 1, 'success' => true],
    ];
    $codeVal = 1;                                   // 默认：第三方平台约定 1=成功
    if ($fmt === '200')       $codeVal = 200;
    elseif ($fmt === 'str')   $codeVal = '0';
    elseif ($fmt === '0')     $codeVal = 0;
    cms_json($codeVal, $okData, 200);
}

// ===== v2026.10.08：基本设置读写（供兜客AI插件「基本设置」面板）=====
// 只暴露白名单字段，按 3 个分组（与后台一致：basic / seo / sys）读写。
if (!function_exists('dk_settings_whitelist')) {
function dk_settings_whitelist() {
    return [
        'basic' => [
            'company_name' => '', 'contact_name' => '', 'contact_phone' => '',
            'banner_title' => '', 'banner_sub' => '', 'favicon' => '',
            'banner_images' => '', 'disclaimer' => '', 'disclaimer_pages' => 'none',
            'icp_beian' => '',   // v2026.10.19：网站备案号（官网/教程页脚展示，点击跳工信部备案系统）
        ],
        'seo' => [
            'entity_full_name' => '', 'entity_brand' => '', 'entity_business' => '',
            'entity_area' => '', 'entity_email' => '', 'entity_address' => '', 'entity_intro' => '',
            'seo_title_suffix_on' => '0', 'seo_title_suffix_tpl' => '',
            'push_baidu' => '', 'push_toutiao' => '', 'push_other' => '',
            'home_title' => '', 'home_desc' => '', 'home_kw' => '',   // v2026.10.20：官网首页 TDK
            'jc_title' => '', 'jc_desc' => '', 'jc_kw' => '',         // v2026.10.20：教程页 TDK（教程页前台脚本拉取）
            'push_baidu_site' => '', 'push_baidu_token' => '', 'push_toutiao_api' => '',
            'push_toutiao_token' => '', 'push_custom_api' => '', 'push_custom_token' => '',
            'seo_show_updatetime' => '0',
        ],
        'sys' => [
            'site_lang_enabled' => 'zh', 'site_lang_default' => 'zh', 'lang_auto_redirect' => '0',
            'product_param_names' => '', 'product_units' => '', 'db_quota_mb' => '',
            'crawler_keep_days' => '7', 'crawler_sample_rate' => '10', 'crawler_max_mb' => '25',
            'wildcard_on' => '0', 'wildcard_root' => '',
            'limit_home' => '20', 'limit_site' => '30', 'limit_cat' => '60',
            'list_style' => 'classic', 'list_cols' => '1',
            'pub_gap_min' => '3', 'pub_gap_max' => '20',
        ],
    ];
}
}

// GET /settings —— 读取全部三组基本设置（白名单）
if ($reqPath === '/settings' && $method === 'GET') {
    $wl = dk_settings_whitelist();
    $out = [];
    foreach ($wl as $g => $ks) {
        $out[$g] = [];
        foreach ($ks as $k => $def) {
            $out[$g][$k] = (string)cms_setting($k, $def);
        }
    }
    cms_json(0, ['settings' => $out]);
}

// POST /settings —— 按分组保存（只写白名单内、且本次提交了的字段）
if ($reqPath === '/settings' && $method === 'POST') {
    $d = cms_input();
    $g = trim((string)($d['group'] ?? ''));
    $wl = dk_settings_whitelist();
    if (!isset($wl[$g])) cms_json(422, ['msg' => '未知分组'], 422);
    $vals = (isset($d['values']) && is_array($d['values'])) ? $d['values'] : [];
    $n = 0;
    foreach ($wl[$g] as $k => $def) {
        if (!array_key_exists($k, $vals)) continue;
        $v = $vals[$k];
        if (is_array($v)) { $v = implode(',', array_map('strval', $v)); }
        elseif (is_bool($v)) { $v = $v ? '1' : '0'; }
        cms_setting_save($k, is_string($v) ? trim($v) : (string)$v);
        $n++;
    }
    cms_json(0, ['msg' => '已保存 ' . $n . ' 项', 'saved' => $n]);
}

// ===== v2026.10.15：Webhook 机器人通知配置（供兜客AI插件「Webhook 通知」面板）=====
// 新询盘 / 新投诉推送到企业微信 / 飞书 / 钉钉 / 自定义机器人，配置存 cms_webhooks 表。
// GET  /webhooks        读取全部机器人配置
// POST /webhooks        op=save 保存（id 省略=新增） / op=del 删除 / op=test 测试发送
if (is_file(__DIR__ . '/webhook_lib.php')) require_once __DIR__ . '/webhook_lib.php';
if (function_exists('dk_wh_list')) {
if ($reqPath === '/webhooks' && $method === 'GET') {
    $list = dk_wh_list();
    foreach ($list as &$whRow) {
        $ev = !empty($whRow['events']) ? @json_decode((string)$whRow['events'], true) : null;
        $whRow['events'] = is_array($ev) ? $ev : new stdClass();
    }
    unset($whRow);
    cms_json(0, ['list' => $list]);
}
if ($reqPath === '/webhooks' && $method === 'POST') {
    $d = cms_input();
    $op = trim((string)($d['op'] ?? 'save'));
    if ($op === 'save') {
        // events 兼容两种传法：{lead_new:true,...}（映射）或 ["lead_new",...]（数组）
        $evin = isset($d['events']) && is_array($d['events']) ? $d['events'] : [];
        $evIsMap = false;
        foreach ($evin as $evk => $evv) { if (!is_int($evk)) { $evIsMap = true; break; } }
        $evs = [];
        foreach (['lead_new', 'complaint_new', 'material_quota'] as $evk) {
            $evs[$evk] = $evIsMap ? (!empty($evin[$evk]) ? 1 : 0) : (in_array($evk, $evin, true) ? 1 : 0);
        }
        $wid = dk_wh_save([
            'id' => intval($d['id'] ?? 0),
            'name' => trim((string)($d['name'] ?? '')),
            'type' => trim((string)($d['type'] ?? 'wecom')),
            'url' => trim((string)($d['url'] ?? '')),
            'secret' => trim((string)($d['secret'] ?? '')),
            'enabled' => !empty($d['enabled']) ? 1 : 0,
            'events' => $evs,
        ]);
        cms_json(0, ['msg' => '已保存', 'id' => $wid]);
    }
    if ($op === 'del') {
        dk_wh_del(intval($d['id'] ?? 0));
        cms_json(0, ['msg' => '已删除']);
    }
    if ($op === 'test') {
        $wh = !empty($d['id']) ? dk_wh_get(intval($d['id'])) : null;
        if (!$wh) {
            $wh = [
                'type' => trim((string)($d['type'] ?? 'wecom')),
                'url' => trim((string)($d['url'] ?? '')),
                'secret' => trim((string)($d['secret'] ?? '')),
                'enabled' => 1,
            ];
        }
        if (!$wh || trim((string)($wh['url'] ?? '')) === '') {
            cms_json(422, ['msg' => '请先填写 Webhook 地址'], 422);
        }
        $r = dk_wh_test($wh);
        cms_json(0, ['ok' => !empty($r['ok']), 'code' => intval($r['code'] ?? 0), 'resp' => (string)($r['resp'] ?? ''), 'err' => (string)($r['err'] ?? '')]);
    }
    cms_json(422, ['msg' => '未知 op，支持 save/del/test'], 422);
}
}

// ===== v2026.11.01：AI 接口开放（MCP）配置（供兜客AI插件「兜客CMS管理 → AI接口(MCP)」面板）=====
// 插件端展示的是**客户自己 CMS** 的 MCP 端点（{baseUrl}/mcp.php），不再指向兜客AI授权后台，
// 于是 AI 写的文章直接落进本站文章列表的指定栏目，无需中转。
// GET  /mcp_config   读取默认栏目 / 默认站点 / 栏目清单 / MCP 导入统计
// POST /mcp_config   保存默认栏目、默认站点、默认状态
if ($reqPath === '/mcp_config' && $method === 'GET') {
    $siteId = intval($_GET['site_id'] ?? cms_setting('mcp_site_id', '0'));
    if ($siteId <= 0) { try { $siteId = cms_main_site_id(); } catch (Exception $e) {} }
    $cats = [];
    try {
        $scope = cms_scope_ids_by_id($siteId);
        if (!$scope) $scope = [$siteId];
        $st = $pdo->prepare('SELECT id, name, type FROM categories WHERE site_id IN (' . cms_scope_ph($scope) . ') ORDER BY sort_order, id');
        $st->execute($scope);
        foreach ($st->fetchAll() as $c) $cats[] = ['id' => intval($c['id']), 'name' => $c['name'], 'type' => $c['type']];
    } catch (Exception $e) {}
    $stat = ['total' => 0, 'draft' => 0, 'publish' => 0, 'last_at' => ''];
    try {
        $scope = cms_scope_ids_by_id($siteId);
        if (!$scope) $scope = [$siteId];
        $st = $pdo->prepare("SELECT COUNT(*) c, SUM(status='draft') d, SUM(status='publish') p, MAX(created_at) la FROM articles WHERE site_id IN (" . cms_scope_ph($scope) . ") AND ext_id LIKE 'mcp-%'");
        $st->execute($scope);
        $row = $st->fetch();
        if ($row) $stat = ['total' => intval($row['c']), 'draft' => intval($row['d']), 'publish' => intval($row['p']), 'last_at' => (string)($row['la'] ?? '')];
    } catch (Exception $e) {}
    cms_json(0, [
        'mcp' => [
            'mcp_url' => rtrim((string)cms_base_url(), '/') . '/mcp.php',
            'default_category' => (string)cms_setting('mcp_default_category', ''),
            'default_status' => (string)cms_setting('mcp_default_status', 'draft'),
            'site_id' => $siteId,
        ],
        'categories' => $cats,
        'imported' => $stat,
    ]);
}
if ($reqPath === '/mcp_config' && $method === 'POST') {
    $d = cms_input();
    if (array_key_exists('default_category', $d)) cms_setting_save('mcp_default_category', trim((string)$d['default_category']));
    if (array_key_exists('site_id', $d)) cms_setting_save('mcp_site_id', intval($d['site_id']));
    if (array_key_exists('default_status', $d)) {
        $ds = in_array($d['default_status'], ['draft', 'publish'], true) ? (string)$d['default_status'] : 'draft';
        cms_setting_save('mcp_default_status', $ds);
    }
    cms_json(0, ['msg' => '已保存']);
}

// GET /requests —— 最近 API 访问记录（排查第三方平台对接问题用）
if ($reqPath === '/requests' && $method === 'GET') {
    $f = __DIR__ . '/runtime/api_access.php';
    $raw = is_file($f) ? (string)@file_get_contents($f) : '';
    $lines = array_values(array_filter(array_map('rtrim', explode("\n", $raw)), function ($l) {
        return $l !== '' && strpos($l, '<?php') !== 0;
    }));
    cms_json(0, ['total' => count($lines), 'log' => array_slice($lines, -80)]);
}

dk_api_log($method, $reqPath, $keyFrom, $key, $authed);
cms_json(404, ['msg' => 'unknown route ' . $reqPath], 404);
