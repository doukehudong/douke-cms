<?php
// 前端入口（伪静态路由）：/{分站slug}/…  /a/{id}.html  /c/{slug}  /s/{slug}  / 首页
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/template.php';

// ===== 2026-12-10 页面缓存 + query 白名单归一 =====
// ① 无关 query 一律 301 到干净 URL：堵住 /?abc=xxx 这类无限 URL 空间（实测返回 200 且与首页同字节）。
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $dkUriRaw = (string)($_SERVER['REQUEST_URI'] ?? '/');
    $dkQsRaw  = (string)(parse_url($dkUriRaw, PHP_URL_QUERY) ?? '');
    if ($dkQsRaw !== '') {
        parse_str($dkQsRaw, $dkQa);
        $dkAllow = ['p', 'lang', 'site', 'slug', 'id', 'page', 's', 'mode'];
        $dkClean = [];
        foreach ($dkQa as $k => $v) { if (in_array($k, $dkAllow, true)) $dkClean[$k] = $v; }
        if (count($dkClean) !== count($dkQa)) {
            $dkPath0 = (string)(parse_url($dkUriRaw, PHP_URL_PATH) ?: '/');
            header('Location: ' . $dkPath0 . ($dkClean ? '?' . http_build_query($dkClean) : ''), true, 301);
            exit;
        }
    }
}

// ② 按页面类型分配 TTL；命中缓存直接输出，全程不连数据库。
//    旧版用 empty($_GET) 判断，但 .htaccess 把 / 重写成 index.php?p=home 导致永不命中，此处改为按白名单判断。
$dkCacheMode = '';
$dkCacheFile = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && empty($_COOKIE['cms_lang'])) {
    $dkCp = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
    $dkSkipCache = isset($_GET['s']) || isset($_GET['mode']) || preg_match('#^/(?:en/)?search/?$#', $dkCp);
    if (!$dkSkipCache) {
        if ($dkCp === '/' || $dkCp === '/en' || $dkCp === '/en/') {
            $dkCacheMode = 'home'; $dkCacheTtl = 300;
        } elseif (preg_match('#^/(?:en/)?(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+/\d+\.html$#', $dkCp)
               || preg_match('#^/(?:en/)?(?:[A-Za-z0-9_-]+/)?p/[A-Za-z0-9_-]+\.html$#', $dkCp)) {
            $dkCacheMode = 'art'; $dkCacheTtl = 300;
        } elseif (preg_match('#^/(?:en/)?[A-Za-z0-9_-]+/[A-Za-z0-9_-]+/?$#', $dkCp)) {
            $dkCacheMode = 'cat'; $dkCacheTtl = 120;
        } elseif (preg_match('#^/(?:en/)?[A-Za-z0-9_-]+/?$#', $dkCp)) {
            $dkCacheMode = 'site'; $dkCacheTtl = 300;
        }
    }
    if ($dkCacheMode !== '') {
        $dkCacheFile = cms_page_cache_file($dkCacheMode, $dkCp);
        cms_page_cache_serve($dkCacheFile, $dkCacheTtl, $dkCacheMode);
        header('Cache-Control: public, max-age=60');
        ob_start();
        register_shutdown_function(function () use ($dkCacheFile) {
            $code = function_exists('http_response_code') ? http_response_code() : 200;
            $html = ob_get_clean();
            if ($code === 200 && $html !== false) cms_page_cache_save($dkCacheFile, $html);
            echo $html;
        });
    }
}
$dkFinishHome = function ($html) { echo $html; exit; };

// ===== v2026.09.30 多语言：旧版 ?lang= 参数 301 归一到 /en/ 路径前缀 =====
// 搜索引擎对 query 参数识别差，统一改为路径前缀后必须把旧链接 301 过去，保住已有收录。
// 防死循环：.htaccess 已把 /en/xxx 重写为 index.php?...&lang=en，此时 REQUEST_URI 仍带 /en，目标形态一致 → 不再跳。
if (isset($_GET['lang'])) {
    $dkLq = strtolower(trim((string)$_GET['lang']));
    if ($dkLq === 'en' || $dkLq === 'zh') {
        $dkUri  = (string)($_SERVER['REQUEST_URI'] ?? '/');
        $dkPath = (string)(parse_url($dkUri, PHP_URL_PATH) ?: '/');
        $dkHas  = ($dkPath === '/en' || strpos($dkPath, '/en/') === 0);
        if (($dkLq === 'en' && !$dkHas) || ($dkLq === 'zh' && $dkHas)) {
            $dkNew = $dkPath;
            if ($dkLq === 'en') {
                $dkNew = '/en' . ($dkPath === '/' ? '' : $dkPath);
            } else {
                if ($dkNew === '/en') $dkNew = '/';
                elseif (strpos($dkNew, '/en/') === 0) $dkNew = substr($dkNew, 3);
                if ($dkNew === '' ) $dkNew = '/';
            }
            $dkTarget = rtrim(cms_base_url(), '/') . $dkNew;
            $dkQs = (string)(parse_url($dkUri, PHP_URL_QUERY) ?: '');
            if ($dkQs !== '') {
                parse_str($dkQs, $dkQa);
                unset($dkQa['lang']);
                $dkQ2 = http_build_query($dkQa);
                if ($dkQ2 !== '') $dkTarget .= (strpos($dkTarget, '?') === false ? '?' : '&') . $dkQ2;
            }
            header('Location: ' . $dkTarget, true, 301);
            exit;
        }
    }
}
// 首访按 cookie 偏好 / 浏览器 Accept-Language 自动跳转（后台开关控制；爬虫不跳，避免中文页被抓成英文）
cms_lang_auto_redirect();

$p = $_GET['p'] ?? 'home';
$pdo = cms_db();
$hostSite = cms_site_by_host();          // 泛域名 / 绑定域名访问命中的分站
// v2026.09.19：路径式分站（/{分站slug}/… 或 ?site=slug）——未绑定域名的分站也能有独立 URL
$pathSite = null;
if (!empty($_GET['site'])) $pathSite = cms_site_by_slug((string)$_GET['site']);
$curSite = $hostSite ?: $pathSite;       // 当前站点上下文（用于范围、渲染变量、链接改写）
$GLOBALS['_dk_cur_site'] = $curSite;     // v2026.09.19：告知 lib.php 层（导航/栏目/面包屑链接按当前站点改写，避免分站链接跳到主站）

// 统一改写：列表/详情链接都输出到「当前站点」的独立 URL（域名或路径前缀）
$dkLocal = function ($u) use ($curSite) { return $curSite ? cms_url_for_site($u, $curSite) : $u; };

// ===== 链接模式归一（v2026.09.19）：切换模式后，旧形式的链接自动 301 到当前模式 =====
$dkReqPath = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
$dkSegs = array_values(array_filter(explode('/', trim($dkReqPath, '/')), function ($s) { return $s !== ''; }));
if (cms_wildcard_on()) {
    // 泛域名模式：主域上的 /{分站slug}/… → 301 到 https://{slug}.{根域}/…
    if (!$hostSite && $dkSegs) {
        $maybe = cms_site_by_slug(urldecode($dkSegs[0]));
        if ($maybe && trim((string)($maybe['domain'] ?? '')) === '') {
            $rest = implode('/', array_slice($dkSegs, 1));
            $target = rtrim(cms_site_base_url($maybe), '/') . '/' . $rest;
            header('Location: ' . $target, true, 301);
            exit;
        }
    }
} else {
    // 路径模式：分站子域访问 → 301 到 主域/{slug}/…
    if ($hostSite && trim((string)($hostSite['domain'] ?? '')) === '') {
        $target = rtrim(cms_site_url($hostSite), '/') . '/' . implode('/', $dkSegs);
        header('Location: ' . $target, true, 301);
        exit;
    }
}

// ===== v2026.11.06 站内搜索：头部搜索条 GET ?p=search&s=关键词 =====
// 范围=当前站 + 可继承祖先站（与列表口径一致）；标题/摘要/关键词 LIKE，最多 50 条，noindex 不进搜索引擎
if ($p === 'search') {
    $kw = trim((string)($_GET['s'] ?? ''));
    if ($kw === '') { header('Location: ' . ($curSite ? cms_url_for_site(cms_site_url($curSite['slug']), $curSite) : cms_home_url()), true, 302); exit; }
    if (mb_strlen($kw) > 50) $kw = mb_substr($kw, 0, 50);
    $like = '%' . addcslashes($kw, '%_\\') . '%';
    $scope = $curSite ? cms_scope_ids($curSite) : [];
    $sql = "SELECT id,title,url,summary,cover,created_at,published_at,title_en,summary_en,SUBSTRING(content,1,20000) AS content_head FROM articles WHERE status='publish' AND type<>'page' AND (title LIKE ? OR summary LIKE ? OR keywords LIKE ?)";
    $args = [$like, $like, $like];
    if ($scope) { $sql .= " AND site_id IN (" . cms_scope_ph($scope) . ")"; $args = array_merge($args, $scope); }
    $sql .= " ORDER BY pinned DESC, COALESCE(published_at, created_at) DESC, id DESC LIMIT 50";
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $rows = $st->fetchAll();
    foreach ($rows as &$r) {
        cms_art_i18n($r);
        $r['url'] = $curSite ? cms_url_for_site($r['url'], $curSite) : cms_url_for_lang((string)$r['url'], cms_lang());
    }
    unset($r);
    if ($curSite) {
        cms_log_crawler(intval($curSite['id']));
        $vars = cms_vars($curSite);
    } else {
        $vars = ['site_name' => CMS_SITE_TITLE, 'site_id' => 0, 'base_url' => cms_base_url(), 'year' => date('Y'), 'province' => '', 'city' => '', 'district' => '', 'template' => CMS_DEFAULT_TEMPLATE];
    }
    echo cms_tpl('search', $vars, $rows, $kw);
    exit;
}

if ($p === 'home') {
    // v2026-12-10：命中页面缓存时输出 public,max-age=60，由写入口主动清缓存保证新鲜；
    // 仅未进入缓存逻辑的路径（带参/搜索等）才保留旧的 no-store。
    if ($dkCacheMode === '') {
        header('Cache-Control: no-cache, no-store, must-revalidate, max-age=0');
        header('Pragma: no-cache');
    }
    if ($curSite) {
        // 泛域名 / 绑定域名 / 分站路径：展示对应分站首页
        // v2026.09.18 站群继承：子站首页展示「本站 + 可继承祖先站」的内容（内容只在父站存一份）
        cms_log_crawler(intval($curSite['id']));
        $vars = cms_vars($curSite);
        $ch = $pdo->prepare("SELECT id,level,name,slug FROM sites WHERE parent_id=? ORDER BY id");
        $ch->execute([$curSite['id']]);
        $scope = cms_scope_ids($curSite);
        $arts = $pdo->prepare("SELECT id,title,url,summary,cover,created_at,published_at,title_en,summary_en,SUBSTRING(content,1,20000) AS content_head FROM articles WHERE site_id IN (" . cms_scope_ph($scope) . ") AND status='publish' AND type<>'page' ORDER BY pinned DESC, COALESCE(published_at, created_at) DESC, id DESC LIMIT " . cms_limit('site'));
        $arts->execute($scope);
        $artsRows = $arts->fetchAll();
        foreach ($artsRows as &$r) { cms_art_i18n($r); $r['url'] = $dkLocal($r['url']); }
        unset($r);
        $dkFinishHome(cms_tpl('site', $vars, $curSite, $ch->fetchAll(), $artsRows));
    }
    $sites = $pdo->query("SELECT id,parent_id,level,name,slug,domain FROM sites WHERE status=1 ORDER BY id")->fetchAll();
    // v2026.09.29：cms_art_i18n 第一个参数是引用，array_map 传值会报
    // "must be passed by reference" Warning（首页刷屏的根因），必须 foreach 引用遍历
    // v2026.11.14：首页「最新文章」只显示新闻/文章，不再带出问答（faq 无封面图，缩略位显示「无图」很难看）
    $arts = $pdo->query("SELECT id,title,url,summary,cover,created_at,published_at,title_en,summary_en,SUBSTRING(content,1,20000) AS content_head FROM articles WHERE status='publish' AND type NOT IN ('page','faq') ORDER BY pinned DESC, COALESCE(published_at, created_at) DESC, id DESC LIMIT " . cms_limit('home'))->fetchAll();
    // v2026.09.30：首页（主站，无分站上下文）的文章链接也要按语言加 /en 前缀
    foreach ($arts as &$r) { cms_art_i18n($r); $r['url'] = cms_url_for_lang((string)$r['url'], cms_lang()); }
    unset($r);
    $vars = ['site_name' => CMS_SITE_TITLE, 'site_id' => 0, 'base_url' => cms_base_url(), 'year' => date('Y'), 'province' => '', 'city' => '', 'district' => '', 'template' => CMS_DEFAULT_TEMPLATE];
    cms_log_crawler(0);
    $dkFinishHome(cms_tpl('home', $vars, cms_site_tree(), $arts));
}

if ($p === 'site') {
    $site = $curSite ?: cms_site_by_slug($_GET['slug'] ?? '');
    if (!$site) { echo cms_404_page(cms_t('站点不存在', 'Site not found')); exit; }
    cms_log_crawler(intval($site['id']));
    $vars = cms_vars($site);
    $ch = $pdo->prepare("SELECT id,level,name,slug FROM sites WHERE parent_id=? ORDER BY id");
    $ch->execute([$site['id']]);
    $scope = cms_scope_ids($site);
    $arts = $pdo->prepare("SELECT id,title,url,summary,cover,created_at,published_at,title_en,summary_en,SUBSTRING(content,1,20000) AS content_head FROM articles WHERE site_id IN (" . cms_scope_ph($scope) . ") AND status='publish' AND type<>'page' ORDER BY pinned DESC, COALESCE(published_at, created_at) DESC, id DESC LIMIT " . cms_limit('site'));
    $arts->execute($scope);
    $artsRows = $arts->fetchAll();
    foreach ($artsRows as &$r) { cms_art_i18n($r); $r['url'] = cms_url_for_site($r['url'], $site); }
    unset($r);
    echo cms_tpl('site', $vars, $site, $ch->fetchAll(), $artsRows);
    exit;
}

if ($p === 'category') {
    $slug = $_GET['slug'] ?? '';
    $cat = null;
    if ($curSite) {
        // v2026.09.18 站群继承：分站栏目优先命中本分站，其次回退到可继承的祖先站
        $st = $pdo->prepare("SELECT * FROM categories WHERE slug=? AND site_id=? LIMIT 1");
        $st->execute([$slug, $curSite['id']]);
        $cat = $st->fetch();
        if (!$cat) {
            $scope = cms_scope_ids($curSite);
            $st = $pdo->prepare("SELECT * FROM categories WHERE slug=? AND site_id IN (" . cms_scope_ph($scope) . ") ORDER BY FIELD(site_id," . implode(',', $scope) . ") LIMIT 1");
            $st->execute(array_merge([$slug], $scope));
            $cat = $st->fetch();
        }
    } else {
        $st = $pdo->prepare("SELECT * FROM categories WHERE slug=? LIMIT 1");
        $st->execute([$slug]);
        $cat = $st->fetch();
        if (!$cat) {
            // /{slug} 同时承载栏目页与分站页：先按栏目解析，不存在再按分站解析
            $site = cms_site_by_slug($slug);
            if (!$site) { http_response_code(404); echo cms_404_page(cms_t('页面不存在', 'Page not found')); exit; }
            $GLOBALS['_dk_cur_site'] = $site; // v2026.09.19：/{分站slug} 分站首页——导航/栏目/面包屑链接跟着本站走
            cms_log_crawler(intval($site['id']));
            $vars = cms_vars($site);
            $ch = $pdo->prepare("SELECT id,level,name,slug FROM sites WHERE parent_id=? ORDER BY id");
            $ch->execute([$site['id']]);
            $scope = cms_scope_ids($site);
            $arts = $pdo->prepare("SELECT id,title,url,summary,cover,created_at,published_at,title_en,summary_en,SUBSTRING(content,1,20000) AS content_head FROM articles WHERE site_id IN (" . cms_scope_ph($scope) . ") AND status='publish' AND type<>'page' ORDER BY pinned DESC, COALESCE(published_at, created_at) DESC, id DESC LIMIT " . cms_limit('site'));
            $arts->execute($scope);
            $artsRows = $arts->fetchAll();
            foreach ($artsRows as &$r) { cms_art_i18n($r); $r['url'] = cms_url_for_site($r['url'], $site); }
            unset($r);
            echo cms_tpl('site', $vars, $site, $ch->fetchAll(), $artsRows);
            exit;
        }
    }
    // 2026-12-11 根治 php-error.log 刷屏：分站路径下栏目不存在时 $cat 仍是 false，
    // 后续 $cat['site_id'] 等访问会产生成片 Warning（线上 26 万条，撑爆磁盘）。此处提前兜住。
    if (!$cat || !is_array($cat)) { http_response_code(404); echo cms_404_page(cms_t('栏目不存在', 'Category not found')); exit; }
    // v2026.09.18 站群继承：栏目页按「当前站点 + 可继承祖先站」取内容
    $site = $curSite ?: cms_site_by_id($cat['site_id']);
    $GLOBALS['_dk_cur_site'] = $site; // v2026.09.19：页面展示哪个站，导航/栏目链接就指向哪个站（防跳主站）
    cms_log_crawler(intval($site['id']));
    $vars = cms_vars($site);
    $scope = cms_scope_ids($site);
    $sql = "SELECT id,title,url,summary,cover,content,images,extra,keywords,created_at,published_at,pinned,title_en,summary_en FROM articles WHERE category_id=? AND status='publish'";
    $args = [$cat['id']];
    if ($scope) { $sql .= " AND site_id IN (" . cms_scope_ph($scope) . ")"; $args = array_merge($args, $scope); }
    // v2026.11.06 栏目列表真分页：原先是固定 LIMIT 截断（后面的内容永远看不到），
    // 现按 cms_limit('cat') 为每页条数，?page=N 翻页，紧凑分页条由模板输出
    $dkPer = max(1, cms_limit('cat'));
    $dkPage = max(1, intval($_GET['page'] ?? 1));
    try {
        $cst = $pdo->prepare("SELECT COUNT(*) FROM articles WHERE category_id=? AND status='publish'" . ($scope ? " AND site_id IN (" . cms_scope_ph($scope) . ")" : ""));
        $cst->execute($args);
        $dkTotal = intval($cst->fetchColumn());
    } catch (Exception $e) { $dkTotal = 0; }
    $dkPages = max(1, (int)ceil($dkTotal / $dkPer));
    if ($dkPage > $dkPages) $dkPage = $dkPages;
    $sql .= " ORDER BY pinned DESC, COALESCE(published_at, created_at) DESC, id DESC LIMIT " . $dkPer . " OFFSET " . (($dkPage - 1) * $dkPer);
    $arts = $pdo->prepare($sql);
    $arts->execute($args);
    $artsRows = $arts->fetchAll();
    $GLOBALS['_dk_front_pager'] = ($type0 = cms_content_type($cat['type'] ?? '', $cat['id'])) !== 'page'
        ? tpl_front_pager_html($dkPage, $dkPages, cms_url_for_site(cms_cat_url($cat['slug']), $site))
        : '';
    // v2026.09.30 容错：单页类型栏目若「一篇单页都没挂」，按「栏目 slug 与单页 slug 同名」自动回退。
    // 背景：导航里的单页（如「联系我们」）用的是 {栏目slug} 这个地址（/about-2），后台新建单页时
    // 很容易漏选「挂到栏目」——单页自身地址 /p/about-2.html 能访问，栏目地址却显示「该页面还没有内容」。
    if (!$artsRows && cms_content_type($cat['type'] ?? '', $cat['id']) === 'page') {
        try {
            $st2 = $pdo->prepare("SELECT * FROM articles WHERE type='page' AND status='publish' AND url IN (?,?) ORDER BY id DESC LIMIT 1");
            $st2->execute([cms_page_url($cat['slug']), rtrim(CMS_BASE_URL, '/') . '/p/' . rawurlencode($cat['slug']) . '.html']);
            $one = $st2->fetch();
            if ($one && (!$scope || in_array(intval($one['site_id']), $scope, true))) $artsRows = [$one];
        } catch (Exception $e) {}
    }
    foreach ($artsRows as &$r) { cms_art_i18n($r); $r['url'] = cms_url_for_site($r['url'], $site); }
    unset($r);
    cms_name_i18n($cat);   // v2026.09.30：栏目名英文回退（栏目页标题 / 面包屑取的都是 cat.name）
    $cat['type'] = cms_content_type($cat['type'] ?? '', $cat['id']);
    echo cms_tpl('category', $vars, $cat, $artsRows);
    exit;
}

if ($p === 'article') {
    $id = intval($_GET['id'] ?? 0);
    $st = $pdo->prepare("SELECT * FROM articles WHERE id=? AND status='publish' LIMIT 1");
    $st->execute([$id]);
    $art = $st->fetch();
    if (!$art) { http_response_code(404); echo cms_404_page(cms_t('内容不存在', 'Content not found')); exit; }
    cms_art_i18n($art); // v2026.09.29：英文模式优先取 title_en/summary_en/content_en，空回退中文
    // v2026.09.18 站群继承：允许访问「本站 + 可继承祖先站」的内容（父站内容在子站可直接访问）
    if ($curSite && !in_array(intval($art['site_id']), cms_scope_ids($curSite), true)) { http_response_code(404); echo cms_404_page(cms_t('内容不存在', 'Content not found')); exit; }
    // 用「当前站点」的变量渲染（{{city}} 等地区词按子站替换），内容正文只存一份
    $site = $curSite ?: cms_site_by_id($art['site_id']);
    $GLOBALS['_dk_cur_site'] = $site; // v2026.09.19：详情页导航/面包屑链接跟随本站
    cms_log_crawler(intval($site['id']));
    // 搜索引擎蜘蛛抓取详情页 → 自动标记该文章「已收录」（后台/插件收录列展示真实抓取数据）
    $dkUa = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    if ($dkUa !== '') {
        $dkBot = cms_crawler_identify($dkUa);
        if ($dkBot && $dkBot['kind'] === 'search') {
            // 只在未收录时写一次，避免蜘蛛每次抓取都产生一次写库
            try { $pdo->prepare('UPDATE articles SET indexed=1 WHERE id=? AND indexed=0')->execute([$art['id']]); } catch (Exception $e) {}
        }
    }
    $vars = cms_vars($site);
    $art['type'] = cms_content_type($art['type'] ?? '', $art['category_id']);
    $art['content'] = cms_render($art['content'], $vars);
    $art['content'] = cms_internal_links($art['content'], cms_scope_ids($site));
    $art['content'] = cms_img_lazy($art['content']);
    $art['title'] = cms_render($art['title'], $vars);
    $art['url'] = cms_url_for_site($art['url'], $site);
    echo cms_tpl('article', $vars, $art);
    exit;
}

// 单页：/p/{slug}.html（分站下为 /{分站slug}/p/{slug}.html）
if ($p === 'page') {
    $slug = trim((string)($_GET['slug'] ?? ''));
    if ($slug === '') { http_response_code(404); echo cms_404_page(cms_t('页面不存在', 'Page not found')); exit; }
    // v2026.09.18：单页 URL 按「当前访问站域名 + 主域」两种写法匹配
    $rootPageUrl = rtrim(CMS_BASE_URL, '/') . '/p/' . rawurlencode($slug) . '.html';
    // 注意：这里是字符串 URL 列表，不能用 cms_scope_ph()（它只处理整数 id）
    $urlList = array_values(array_unique([cms_page_url($slug), $rootPageUrl]));
    $st = $pdo->prepare("SELECT * FROM articles WHERE type='page' AND status='publish' AND url IN (" . implode(',', array_fill(0, count($urlList), '?')) . ") LIMIT 1");
    $st->execute($urlList);
    $pg = $st->fetch();
    if (!$pg) { http_response_code(404); echo cms_404_page(cms_t('页面不存在', 'Page not found')); exit; }
    cms_art_i18n($pg); // v2026.09.29：单页同样按语言回退
    if ($curSite && intval($pg['site_id']) !== 0 && !in_array(intval($pg['site_id']), cms_scope_ids($curSite), true)) { http_response_code(404); echo cms_404_page(cms_t('页面不存在', 'Page not found')); exit; }
    $site = $curSite ?: cms_site_by_id($pg['site_id']);
    cms_log_crawler(intval($site['id']));
    $vars = cms_vars($site);
    $pg['content'] = cms_render($pg['content'], $vars);
    $pg['content'] = cms_internal_links($pg['content'], cms_scope_ids($site));
    $pg['content'] = cms_img_lazy($pg['content']);
    $pg['title'] = cms_render($pg['title'], $vars);
    $pg['url'] = cms_url_for_site($pg['url'], $site);
    echo cms_tpl('page', $vars, $pg);
    exit;
}

echo cms_404_page(cms_t('页面不存在', 'Page not found'));
