<?php
// 基础库：DB 连接 / 鉴权 / JSON 输出
require_once __DIR__ . '/config.php';

function dk_mat_url_key($url) {
    $raw = trim((string)$url);
    if ($raw === '' || stripos($raw, 'data:') === 0 || stripos($raw, 'blob:') === 0) return '';
    $parts = @parse_url($raw);
    if (empty($parts['host'])) return strtolower(preg_replace('/[?#].*$/', '', $raw));
    $host = strtolower(preg_replace('/^www\./', '', $parts['host']));
    $path = isset($parts['path']) && $parts['path'] !== '' ? $parts['path'] : '/';
    $path = preg_replace('/@\d+w(?:_\d+h)?(\.[a-z0-9]+)?/i', '$1', $path);
    $path = preg_replace('/!(\d+)x(\d+)(\.[a-z0-9]+)?/i', '$3', $path);
    $path = preg_replace('/(_\d+x\d+|@[\w-]+)$/i', '', $path);
    $path = rtrim($path, '/');
    return strtolower($host . '|' . $path);
}

// v2026.09.23：屏蔽海外 AI 爬虫（Amazon AI 等抓取量过大，30 天 1.4 万次）——只放行国内 AI 抓取。
// 在连库/渲染前直接 403，成本最低；robots.txt（robots.php）同步声明，双保险。
// 国内放行：豆包·字节(Bytespider)、文心一言、通义千问、Kimi、盘古、DeepSeek、混元等不在名单内即不受影响。
if (PHP_SAPI !== 'cli') {
    $_dkUa = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    $dkBlockAiBots = [
        'amazonbot',            // Amazon AI
        'gptbot', 'oai-searchbot', 'chatgpt-user',   // OpenAI / ChatGPT
        'claudebot', 'claude-web', 'anthropic-ai',   // Claude
        'perplexitybot', 'perplexity-user',          // Perplexity
        'ccbot',                // Common Crawl
        'meta-externalagent', 'facebookbot',         // Meta AI
        'youbot', 'cohere-ai', 'diffbot', 'imagesiftbot',
        'applebot-extended',    // Apple 智能（训练抓取）
    ];
    foreach ($dkBlockAiBots as $dkb) {
        if (stripos($_dkUa, $dkb) !== false) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            header('X-Robots-Tag: noindex');
            echo 'Forbidden: this site only allows domestic (CN) AI crawlers.';
            exit;
        }
    }
    unset($_dkUa, $dkBlockAiBots);
}

// 未安装时跳转安装向导（CLI 或安装向导自身除外）
if (!defined('CMS_INSTALLING') && PHP_SAPI !== 'cli' && !file_exists(__DIR__ . '/install.lock')) {
    header('Location: install.php');
    exit;
}

function cms_db() {
    static $pdo = null;
    if ($pdo) return $pdo;
    $dsn = 'mysql:host=' . CMS_DB_HOST . ';port=' . CMS_DB_PORT . ';dbname=' . CMS_DB_NAME . ';charset=utf8mb4';
    // v2026.09.23：云库域名偶发 DNS 解析失败（getaddrinfo failed）会让整站白屏并把连接信息暴露给访客。
    // 现在：①连接超时 5s + 失败重试 3 次（抖动通常几百毫秒内自愈）；②仍失败则记录日志并输出友好维护页。
    $lastErr = null;
    // v2026-12-10：原为 3 次 × 5s = 15s，数据库抖动时每个请求占着 PHP 进程 15 秒，
    // 进程池会瞬间见底。收敛为 2 次 × 3s = 6s，快速失败让进程尽早释放。
    for ($i = 0; $i < 2; $i++) {
        try {
            $pdo = new PDO($dsn, CMS_DB_USER, CMS_DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT => 3,
                // v5.28.15【根因修复】：关闭 PDO 的「模拟预处理」（PHP 默认开启）。
                // 开启时 MySQL 取出的**整型列会统一变成字符串**，于是
                // `intval($x) === $row['id']` 这类严格比较恒为 false —— 曾导致后台内容编辑页
                // 的「栏目下拉」回填不上当前栏目，用户一保存就把 category_id 静默写 0，
                // 内容与栏目的关联被清空（前台表现为栏目页空、文章从列表消失）。
                // 此前只把 5 处症状改成了两端 intval 比较，根因仍在，任何人再写一句就会重演。
                // 关闭后整型列返回真正的 int（配合下面的 STRINGIFY_FETCHES）。
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            // PHP 8.1+ 才有 ATTR_STRINGIFY_FETCHES：false = 整型列返回真正的 int 而非字符串化的数字。
            // 用 defined() 守卫——在低于 8.1 的 PHP 上引用该常量会致命错误（站点直接白屏），
            // 而老版本下仅靠上面的 EMULATE_PREPARES=false 就已经能拿到原生类型了。
            if (defined('PDO::ATTR_STRINGIFY_FETCHES')) {
                $pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, false);
            }
            break;
        } catch (PDOException $e) {
            $lastErr = $e;
            $pdo = null;
            if ($i < 1) usleep(200000);
        }
    }
    if (!$pdo) {
        if (PHP_SAPI === 'cli') throw $lastErr;
        $msg = '数据库连接失败：' . ($lastErr ? $lastErr->getMessage() : 'unknown');
        error_log('[cms_db] ' . $msg);
        http_response_code(503);
        $isJson = (stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false)
            || !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
            || basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === 'api.php'
            || isset($_REQUEST['action']);
        if ($isJson) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['code' => 1, 'msg' => '服务暂时不可用（数据库连接失败），请稍后重试'], JSON_UNESCAPED_UNICODE);
        } else {
            header('Content-Type: text/html; charset=utf-8');
            echo '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>服务维护中</title></head>'
               . '<body style="font-family:-apple-system,PingFang SC,Microsoft YaHei,sans-serif;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;background:#f9fafb;color:#111">'
               . '<div style="text-align:center;max-width:420px;padding:32px"><h2 style="margin:0 0 10px">服务维护中</h2>'
               . '<p style="color:#6b7280;font-size:14px;line-height:1.8;margin:0 0 16px">数据库连接暂时不可用，请稍后刷新重试。若持续出现，请联系主机商检查云数据库域名解析。</p>'
               . '<button onclick="location.reload()" style="padding:9px 20px;border:0;border-radius:8px;background:#2563eb;color:#fff;font-size:14px;cursor:pointer">刷新重试</button></div></body></html>';
        }
        exit;
    }
    // 轻量迁移（幂等）：articles.pinned 置顶标记
    try { $pdo->query('SELECT pinned FROM articles LIMIT 1'); }
    catch (Exception $e) {
        try { $pdo->exec("ALTER TABLE articles ADD COLUMN pinned TINYINT NOT NULL DEFAULT 0 COMMENT '1=置顶'"); }
        catch (Exception $e2) {}
    }
    // 轻量迁移（幂等）：articles.type 内容类型（news/product/faq/page）
    try { $pdo->query('SELECT type FROM articles LIMIT 1'); }
    catch (Exception $e) {
        try { $pdo->exec("ALTER TABLE articles ADD COLUMN type VARCHAR(20) NOT NULL DEFAULT 'news' COMMENT '内容类型：news/product/faq/page'"); }
        catch (Exception $e2) {}
        try { $pdo->exec('ALTER TABLE articles ADD INDEX idx_type (type)'); } catch (Exception $e2) {}
    }
    // 轻量迁移（幂等）：articles.extra 类型专属字段（产品价格/规格、单页路径等）JSON
    try { $pdo->query('SELECT extra FROM articles LIMIT 1'); }
    catch (Exception $e) {
        try { $pdo->exec("ALTER TABLE articles ADD COLUMN extra TEXT NULL COMMENT '类型专属字段 JSON'"); }
        catch (Exception $e2) {}
    }
    // 一次性迁移：统一内容类型为 news（「文章(article)」与「新闻(news)」合并，此后一律使用 news）
    try {
        if (cms_setting('type_unify_news', '') !== '1') {
            // 老版 categories.type 可能是 ENUM('article','product','faq','page')（不含 news），
            // 先放宽为 VARCHAR(20)（保留原值），避免 UPDATE 被 ENUM 截断或报错
            try { $pdo->exec("ALTER TABLE categories MODIFY COLUMN type VARCHAR(20) NOT NULL DEFAULT 'news'"); } catch (Exception $e2) {}
            try { $pdo->exec("ALTER TABLE articles MODIFY COLUMN type VARCHAR(20) NOT NULL DEFAULT 'news'"); } catch (Exception $e2) {}
            $pdo->exec("UPDATE categories SET type='news' WHERE type='article'");
            $pdo->exec("UPDATE articles SET type='news' WHERE type='article'");
            cms_setting_save('type_unify_news', '1');
        }
    } catch (Exception $e) {}
    // 一次性回填：老数据按所属栏目类型补 type（只执行一次）
    try {
        if (cms_setting('content_type_backfill', '') !== '1') {
            $pdo->exec("UPDATE articles a JOIN categories c ON c.id=a.category_id SET a.type=c.type WHERE a.type='news' AND c.type<>'news'");
            cms_setting_save('content_type_backfill', '1');
        }
    } catch (Exception $e) {}
    // 轻量迁移（幂等）：complaints.type 问题类型（与内容描述分离存储，不再把类型拼进 content）
    try { $pdo->query('SELECT type FROM complaints LIMIT 1'); }
    catch (Exception $e) {
        try { $pdo->exec("ALTER TABLE complaints ADD COLUMN type VARCHAR(100) NOT NULL DEFAULT '' COMMENT '问题类型（与内容描述分离）'"); }
        catch (Exception $e2) {}
    }
    // 轻量迁移（幂等）：complaints.ip 客户端 IP（老版建表缺失，补齐以保证新装可用）
    try { $pdo->query('SELECT ip FROM complaints LIMIT 1'); }
    catch (Exception $e) {
        try { $pdo->exec("ALTER TABLE complaints ADD COLUMN ip VARCHAR(64) NOT NULL DEFAULT '' COMMENT '客户端IP'"); }
        catch (Exception $e2) {}
    }
    // 一次性回填：老数据把 content 里的「【类型】」前缀拆到 type 列（只执行一次）
    try {
        if (cms_setting('complaint_type_backfill', '') !== '1') {
            foreach ($pdo->query("SELECT id,type,content FROM complaints WHERE content LIKE '【%'")->fetchAll() as $r) {
                if (trim((string)$r['type']) === '' && preg_match('/^\s*【(.+?)】/', $r['content'], $m)) {
                    $body = trim(preg_replace('/^\s*【.+?】\s*/', '', $r['content']));
                    $pdo->prepare('UPDATE complaints SET type=?, content=? WHERE id=?')->execute([$m[1], $body, $r['id']]);
                }
            }
            cms_setting_save('complaint_type_backfill', '1');
        }
    } catch (Exception $e) {}
    // 轻量迁移（幂等）：素材库表（分组 material_groups / 素材 materials），仅存图片 URL 不存文件
    try { $pdo->query('SELECT id FROM material_groups LIMIT 1'); }
    catch (Exception $e) {
        try { $pdo->exec("CREATE TABLE IF NOT EXISTS material_groups (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL DEFAULT '', sort_order INT NOT NULL DEFAULT 0, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Exception $e2) {}
    }
    try { $pdo->query('SELECT id FROM materials LIMIT 1'); }
    catch (Exception $e) {
        try { $pdo->exec("CREATE TABLE IF NOT EXISTS materials (id INT AUTO_INCREMENT PRIMARY KEY, group_id INT NOT NULL DEFAULT 0, name VARCHAR(200) NOT NULL DEFAULT '', url VARCHAR(1000) NOT NULL DEFAULT '', source VARCHAR(20) NOT NULL DEFAULT 'cms', created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_group (group_id), KEY idx_url (url(191))) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Exception $e2) {}
    }
    // 轻量迁移（幂等）：访问日志（搜索引擎 / AI 来源 / 真实访客 human）
    try { $pdo->query('SELECT id FROM crawler_logs LIMIT 1'); }
    catch (Exception $e) {
        try { $pdo->exec("CREATE TABLE IF NOT EXISTS crawler_logs (id BIGINT AUTO_INCREMENT PRIMARY KEY, kind VARCHAR(10) NOT NULL DEFAULT 'search', engine VARCHAR(60) NOT NULL DEFAULT '', key_name VARCHAR(40) NOT NULL DEFAULT '', site_id INT NOT NULL DEFAULT 0, ip VARCHAR(64) NOT NULL DEFAULT '', ua VARCHAR(500) NOT NULL DEFAULT '', referer VARCHAR(500) NOT NULL DEFAULT '', url VARCHAR(500) NOT NULL DEFAULT '', device VARCHAR(20) NOT NULL DEFAULT '', os VARCHAR(30) NOT NULL DEFAULT '', browser VARCHAR(40) NOT NULL DEFAULT '', ref_host VARCHAR(120) NOT NULL DEFAULT '', created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_kind_time (kind, created_at), KEY idx_engine (engine), KEY idx_site (site_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Exception $e2) {}
    }
    // 轻量迁移（幂等）：补齐 install.php 早期版本漏建的列（新装直接建、老库自动补）
    // categories.sort_order：后台栏目排序（admin.php 首屏查询即用到，缺失会直接 500）
    try { $pdo->query('SELECT sort_order FROM categories LIMIT 1'); }
    catch (Exception $e) {
        try { $pdo->exec('ALTER TABLE categories ADD COLUMN sort_order INT NOT NULL DEFAULT 0'); } catch (Exception $e2) {}
    }
    // articles.author：API 发布/更新、前台署名用到
    try { $pdo->query('SELECT author FROM articles LIMIT 1'); }
    catch (Exception $e) {
        try { $pdo->exec("ALTER TABLE articles ADD COLUMN author VARCHAR(60) NOT NULL DEFAULT ''"); } catch (Exception $e2) {}
    }
    // leads.ip / leads.page_url：询盘记录客户端 IP 与来源页（后台询盘列表直接查询）
    try { $pdo->query('SELECT ip FROM leads LIMIT 1'); }
    catch (Exception $e) {
        try { $pdo->exec("ALTER TABLE leads ADD COLUMN ip VARCHAR(64) NOT NULL DEFAULT ''"); } catch (Exception $e2) {}
    }
    try { $pdo->query('SELECT page_url FROM leads LIMIT 1'); }
    catch (Exception $e) {
        try { $pdo->exec("ALTER TABLE leads ADD COLUMN page_url VARCHAR(500) NOT NULL DEFAULT ''"); } catch (Exception $e2) {}
    }
    // complaints.page_url：投诉来源页
    try { $pdo->query('SELECT page_url FROM complaints LIMIT 1'); }
    catch (Exception $e) {
        try { $pdo->exec("ALTER TABLE complaints ADD COLUMN page_url VARCHAR(500) NOT NULL DEFAULT ''"); } catch (Exception $e2) {}
    }
    // 轻量迁移（幂等）：sites.inherit 站群内容继承开关（1=继承父站内容，0=本站独立内容）
    try { $pdo->query('SELECT inherit FROM sites LIMIT 1'); }
    catch (Exception $e) {
        try { $pdo->exec("ALTER TABLE sites ADD COLUMN inherit TINYINT NOT NULL DEFAULT 1 COMMENT '1=继承父站内容（站群公用），0=本站独立内容'"); }
        catch (Exception $e2) {}
    }
    // 轻量迁移（幂等）：老表补充 设备/系统/浏览器/来源 字段（访客统计用）
    try { $pdo->query('SELECT device FROM crawler_logs LIMIT 1'); }
    catch (Exception $e) {
        foreach ([
            "device VARCHAR(20) NOT NULL DEFAULT ''",
            "os VARCHAR(30) NOT NULL DEFAULT ''",
            "browser VARCHAR(40) NOT NULL DEFAULT ''",
            "ref_host VARCHAR(120) NOT NULL DEFAULT ''",
        ] as $col) {
            try { $pdo->exec('ALTER TABLE crawler_logs ADD COLUMN ' . $col); } catch (Exception $e2) {}
        }
    }
    // v2026.09.30：crawler_logs.ip 索引 —— 真实访问记录要用「该 IP 是否也出现在蜘蛛日志」做交叉判定，
    // 没索引时会退化成全表扫描。
    try {
        $hasIpIdx = $pdo->query("SHOW INDEX FROM crawler_logs WHERE Key_name='idx_ip'")->fetch();
        if (!$hasIpIdx) { try { $pdo->exec('ALTER TABLE crawler_logs ADD INDEX idx_ip (ip)'); } catch (Exception $e2) {} }
    } catch (Exception $e) {}
    // 轻量迁移（幂等）：多语言英文字段（v2026.09.29 中英文切换；空值 = 前台英文模式回退中文）
    try { $pdo->query('SELECT title_en FROM articles LIMIT 1'); }
    catch (Exception $e) {
        try { $pdo->exec("ALTER TABLE articles ADD COLUMN title_en VARCHAR(500) NOT NULL DEFAULT '' COMMENT '英文标题（空=回退中文）'"); } catch (Exception $e2) {}
    }
    try { $pdo->query('SELECT summary_en FROM articles LIMIT 1'); }
    catch (Exception $e) {
        try { $pdo->exec("ALTER TABLE articles ADD COLUMN summary_en TEXT NULL COMMENT '英文摘要（空=回退中文）'"); } catch (Exception $e2) {}
    }
    try { $pdo->query('SELECT content_en FROM articles LIMIT 1'); }
    catch (Exception $e) {
        try { $pdo->exec("ALTER TABLE articles ADD COLUMN content_en MEDIUMTEXT NULL COMMENT '英文正文（空=回退中文）'"); } catch (Exception $e2) {}
    }
    // v2026.09.30 多语言补全：栏目名 / 站点名 / 友链名的英文列（此前只有文章有英文，
    // 导致导航、面包屑、站点名、页脚友链切到英文后仍是中文）
    try { $pdo->query('SELECT name_en FROM categories LIMIT 1'); }
    catch (Exception $e) {
        try { $pdo->exec("ALTER TABLE categories ADD COLUMN name_en VARCHAR(200) NOT NULL DEFAULT '' COMMENT '英文栏目名（空=回退中文）'"); } catch (Exception $e2) {}
    }
    try { $pdo->query('SELECT name_en FROM sites LIMIT 1'); }
    catch (Exception $e) {
        try { $pdo->exec("ALTER TABLE sites ADD COLUMN name_en VARCHAR(200) NOT NULL DEFAULT '' COMMENT '英文站点名（空=回退中文）'"); } catch (Exception $e2) {}
    }
    try { $pdo->query('SELECT name_en FROM friend_links LIMIT 1'); }
    catch (Exception $e) {
        try { $pdo->exec("ALTER TABLE friend_links ADD COLUMN name_en VARCHAR(200) NOT NULL DEFAULT '' COMMENT '英文友链名（空=回退中文）'"); } catch (Exception $e2) {}
    }
    // 轻量迁移（幂等）：机器翻译结果缓存（md5(语言|原文) → 译文，同一内容永不重复计费）
    try { $pdo->query('SELECT hash FROM cms_trans_cache LIMIT 1'); }
    catch (Exception $e) {
        try { $pdo->exec("CREATE TABLE IF NOT EXISTS cms_trans_cache (hash CHAR(32) NOT NULL PRIMARY KEY, txt MEDIUMTEXT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Exception $e2) {}
    }
    // v2026.11.06：分离「真实入库时间」与「前台展示时间」。created_at 由数据库默认值写入真实时间，
    // 发布时间节律只写 published_at（前台展示用）；NULL 表示历史数据，前台回退 created_at。
    try { $pdo->query('SELECT published_at FROM articles LIMIT 1'); }
    catch (Exception $e) {
        try { $pdo->exec("ALTER TABLE articles ADD COLUMN published_at DATETIME NULL DEFAULT NULL COMMENT '前台展示用发布时间（节律）；NULL=历史数据回退 created_at'"); } catch (Exception $e2) {}
    }
    return $pdo;
}

// ===== CSRF 防护（v2026.09.19）=====
// 后台所有写操作（含 GET 触发的删除/清理）都必须带 token；POST 表单未带 token 时退回同源校验。
function csrf_token() {
    if (empty($_SESSION['csrf_token'])) {
        try { $_SESSION['csrf_token'] = bin2hex(random_bytes(32)); }
        catch (Exception $e) { $_SESSION['csrf_token'] = md5(uniqid((string)mt_rand(), true)); }
    }
    return $_SESSION['csrf_token'];
}
function csrf_field() {
    return '<input type="hidden" name="csrf" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES) . '">';
}
// 同源判断（Origin 优先，其次 Referer）
function cms_same_origin() {
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    if ($host === '') return false;
    foreach (['HTTP_ORIGIN', 'HTTP_REFERER'] as $k) {
        $v = strtolower(trim((string)($_SERVER[$k] ?? '')));
        if ($v === '') continue;
        $p = @parse_url($v);
        $h = strtolower((string)($p['host'] ?? ''));
        if ($h === '') continue;
        // 端口也要一致（parse_url 带 port）
        $port = isset($p['port']) ? (int)$p['port'] : 0;
        $cur = @parse_url('http://' . $host);
        $curPort = isset($cur['port']) ? (int)$cur['port'] : 0;
        return ($h === ($cur['host'] ?? $host)) && ($port === $curPort);
    }
    return false;
}
function csrf_check() {
    $tok = (string)($_POST['csrf'] ?? ($_GET['csrf'] ?? ''));
    if ($tok !== '' && hash_equals(csrf_token(), $tok)) return true;
    // 未带 token 的表单：要求请求来自本站（防跨站伪造提交）
    if (cms_same_origin()) return true;
    http_response_code(403);
    echo '<!meta charset="utf-8"><div style="font-family:sans-serif;max-width:560px;margin:80px auto;padding:24px;border:1px solid #ddd;border-radius:8px">'
        . '<h3>请求已拒绝（CSRF 校验未通过）</h3><p>请从后台页面正常操作后重试。</p>'
        . '<p><a href="admin.php">返回后台</a></p></div>';
    exit;
}

function cms_bearer() {
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (preg_match('/Bearer\s+(\S+)/i', $h, $m)) return trim($m[1]);
    return '';
}

function cms_auth_ok($key) {
    if ($key === '') return false;
    // v5.28.77 安全加固：dev key 为空时必须拒绝（空值不得成为合法凭证）
    if (defined('CMS_DEV_API_KEY') && CMS_DEV_API_KEY !== '' && $key === CMS_DEV_API_KEY) return true;
    try {
        $pdo = cms_db();
        $st = $pdo->prepare('SELECT * FROM api_keys WHERE key_value=? AND status=1 LIMIT 1');
        $st->execute([$key]);
        $row = $st->fetch();
        if (!$row) return false;
        if (!empty($row['expires_at']) && strtotime($row['expires_at']) < time()) return false;
        return true;
    } catch (Exception $e) {
        return false;
    }
}

// ---------------- 后台管理员账号（账号+密码登录，区别于 API Key） ----------------
function cms_ensure_admin_table() {
    try {
        $pdo = cms_db();
        $pdo->exec("CREATE TABLE IF NOT EXISTS admin_users (
          id INT AUTO_INCREMENT PRIMARY KEY,
          username VARCHAR(60) NOT NULL,
          password VARCHAR(255) NOT NULL,
          status TINYINT NOT NULL DEFAULT 1,
          created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          UNIQUE KEY (username)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // 老站点升级兼容：若表为空且旧配置 CMS_ADMIN_PASS 存在，则用默认账号 admin 接管
        $n = intval($pdo->query('SELECT COUNT(*) FROM admin_users')->fetchColumn());
        if ($n === 0 && defined('CMS_ADMIN_PASS') && CMS_ADMIN_PASS !== '') {
            $pdo->prepare('INSERT IGNORE INTO admin_users (username,password) VALUES (?,?)')
                ->execute(['admin', password_hash(CMS_ADMIN_PASS, PASSWORD_DEFAULT)]);
        }
    } catch (Exception $e) {}
}
function admin_login_ok($user, $pass) {
    $GLOBALS['admin_login_db_error'] = '';
    $user = trim((string)$user);
    if ($user === '' || (string)$pass === '') return false;
    try {
        cms_ensure_admin_table();
        $pdo = cms_db();
        $st = $pdo->prepare('SELECT id,username,password,status FROM admin_users WHERE username=? LIMIT 1');
        $st->execute([$user]);
        $row = $st->fetch();
        if (!$row || intval($row['status']) !== 1) return false;
        return password_verify((string)$pass, $row['password']);
    } catch (Exception $e) {
        $GLOBALS['admin_login_db_error'] = $e->getMessage();
        return false;
    }
}
function admin_change_password($user, $newPass) {
    $user = trim((string)$user);
    if ($user === '' || (string)$newPass === '' || strlen($newPass) < 6) return false;
    try {
        cms_ensure_admin_table();
        $pdo = cms_db();
        $st = $pdo->prepare('UPDATE admin_users SET password=? WHERE username=?');
        $st->execute([password_hash($newPass, PASSWORD_DEFAULT), $user]);
        return $st->rowCount() > 0;
    } catch (Exception $e) {
        return false;
    }
}
// 修改管理员登录账号（v2026.09.18）：新账号必须是 11 位手机号，需校验当前密码且不能与已有账号重复。
// 返回 true=成功，字符串=错误原因
function admin_change_username($user, $newUser, $curPass) {
    $user = trim((string)$user);
    $newUser = trim((string)$newUser);
    if ($user === '') return '会话已失效，请重新登录';
    if (!preg_match('/^1[3-9]\d{9}$/', $newUser)) return '新账号必须是 11 位手机号（建议与插件登录账号一致）';
    try {
        cms_ensure_admin_table();
        $pdo = cms_db();
        $st = $pdo->prepare('SELECT id,password,status FROM admin_users WHERE username=? LIMIT 1');
        $st->execute([$user]);
        $row = $st->fetch();
        if (!$row || intval($row['status']) !== 1) return '当前账号不存在或已停用';
        if (!password_verify((string)$curPass, $row['password'])) return '当前密码不正确';
        $st = $pdo->prepare('SELECT id FROM admin_users WHERE username=? AND id<>? LIMIT 1');
        $st->execute([$newUser, intval($row['id'])]);
        if ($st->fetch()) return '该手机号已被使用，请更换';
        $pdo->prepare('UPDATE admin_users SET username=? WHERE id=?')->execute([$newUser, intval($row['id'])]);
        return true;
    } catch (Exception $e) {
        return '修改失败：' . $e->getMessage();
    }
}

function cms_json($code, $data = [], $http = 200) {
    http_response_code($http);
    header('Content-Type: application/json; charset=utf-8');
    $out = ['code' => $code];
    foreach ($data as $k => $v) $out[$k] = $v;
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function cms_input() {
    $raw = file_get_contents('php://input');
    $d = json_decode($raw, true);
    return is_array($d) ? $d : [];
}

function cms_json_enc($v) {
    return json_encode($v, JSON_UNESCAPED_UNICODE);
}

// ---- Phase2: 模板变量 / 三级分站 / 渲染 ----

function cms_site_by_slug($slug) {
    $st = cms_db()->prepare('SELECT * FROM sites WHERE slug=? LIMIT 1');
    $st->execute([$slug]);
    return $st->fetch();
}

function cms_site_by_id($id) {
    $st = cms_db()->prepare('SELECT * FROM sites WHERE id=? LIMIT 1');
    $st->execute([intval($id)]);
    return $st->fetch();
}

// 按访问域名解析当前分站：支持两种绑定方式
//  1) 精确绑定域名：分站「绑定域名」字段填了完整域名（可为任意独立域名，不限于根域之下）
//  2) 泛域名前缀：host 是根域（CMS_ROOT_DOMAIN 或 CMS_BASE_URL 域名）的子域时，
//     取子域前缀按 slug（优先）再按 name 匹配，使 wuhan.vdouke.com → slug/name 为 wuhan 的分站
// 根域本身与 www.根域 → 返回 null（走全局首页 / 主站）
function cms_site_by_host($host = null) {
    static $cache = null;
    if ($host === null && $cache !== null) return $cache;
    $r = null;
    $h = $host !== null ? $host : ($_SERVER['HTTP_HOST'] ?? '');
    $h = strtolower(preg_replace('/:\d+$/', '', $h));
    if ($h !== '') {
        $root = defined('CMS_ROOT_DOMAIN') ? CMS_ROOT_DOMAIN : '';
        $root = strtolower(trim($root ?: (parse_url(cms_config_base_url(), PHP_URL_HOST) ?: ''), '/'));
        if (substr($root, 0, 4) === 'www.') $root = substr($root, 4);
        if ($root !== '' && $h !== $root && $h !== 'www.' . $root) {
            $pdo = cms_db();
            // 1) 精确绑定域名
            $st = $pdo->prepare('SELECT * FROM sites WHERE domain=? AND status=1 LIMIT 1');
            $st->execute([$h]);
            $r = $st->fetch();
            // 2) 泛域名前缀
            if (!$r) {
                $suffix = '.' . $root;
                if (substr($h, -strlen($suffix)) === $suffix) {
                    $sub = rtrim(substr($h, 0, -strlen($suffix)), '.');
                    if ($sub !== '' && $sub !== 'www') {
                        $st = $pdo->prepare('SELECT * FROM sites WHERE slug=? AND status=1 LIMIT 1');
                        $st->execute([$sub]);
                        $r = $st->fetch();
                        if (!$r) {
                            $st = $pdo->prepare('SELECT * FROM sites WHERE name=? AND status=1 LIMIT 1');
                            $st->execute([$sub]);
                            $r = $st->fetch();
                        }
                    }
                }
            }
        }
    }
    if ($host === null) $cache = $r;
    return $r;
}

// 站点基础地址（v2026.10.14）：优先取后台「基础信息 → 站点地址」（settings.base_url，支持自助换域名），
// 未设置时回退安装时写入 config.php 的 CMS_BASE_URL。返回 scheme://host[:port]（不带路径）。
function cms_config_base_url() {
    static $c = null;
    if ($c !== null) return $c;
    $u = trim((string)cms_setting('base_url', ''));
    if ($u !== '' && !preg_match('#^https?://#i', $u)) $u = 'https://' . $u;
    $host = '';
    $scheme = 'https';
    $port = '';
    if ($u !== '') {
        $p = @parse_url($u);
        $host = strtolower((string)($p['host'] ?? ''));
        $scheme = strtolower((string)($p['scheme'] ?? 'https'));
        $port = isset($p['port']) ? ':' . $p['port'] : '';
    }
    if ($host === '' || !preg_match('/^[a-z0-9.\-]+$/i', $host)) {
        $c = rtrim(CMS_BASE_URL, '/');
        return $c;
    }
    $c = $scheme . '://' . $host . $port;
    return $c;
}

// 前台基础 URL：泛域名 / 绑定域名访问时返回当前 host，使站内链接保持在该子域名下（粘性），
// 否则返回配置的站点基础地址（后台可改，回退 CMS_BASE_URL）
function cms_base_url() {
    static $b = null;
    if ($b !== null) return $b;
    $b = cms_config_base_url();
    if (cms_site_by_host()) {
        $host = $_SERVER['HTTP_HOST'] ?? '';
        if ($host !== '') {
            $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || ($_SERVER['SERVER_PORT'] ?? '') == '443'
                || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
            $b = ($https ? 'https' : 'http') . '://' . $host;
        }
    }
    return $b;
}

// 当前访问的站点上下文（v2026.09.19 修复「分站导航跳到主站」）：
//   ① index.php 解析出的当前站点（显式写入 $GLOBALS['_dk_cur_site']）
//   ② 泛域名 / 绑定域名命中
//   ③ 路径式分站：?site={slug}（如 /{slug}/news/1.html 经伪静态转成 site=slug）
// 前台所有「首页 / 栏目」链接都按它改写，避免路径式分站链接丢前缀跳到主站。
function cms_current_site() {
    if (isset($GLOBALS['_dk_cur_site']) && is_array($GLOBALS['_dk_cur_site'])) return $GLOBALS['_dk_cur_site'];
    static $s = null;
    if ($s !== null) return $s;
    $s = cms_site_by_host();
    if (!$s && !empty($_GET['site'])) $s = cms_site_by_slug((string)$_GET['site']);
    return $s;
}
// 当前站点首页地址（主站 → 主域/；路径式分站 → 主域/{slug}/；泛域名 → 子域/；绑定域名 → 该域名/）
function cms_home_url($site = null) {
    if ($site === null) $site = cms_current_site();
    if (!$site) return rtrim(cms_base_url(), '/') . '/';
    return rtrim(cms_site_url($site), '/') . '/';
}

function cms_site_tree() {
    $rows = cms_db()->query('SELECT id, parent_id, level, name, slug, domain FROM sites ORDER BY id')->fetchAll();
    $tree = [];
    foreach ($rows as $r) $tree[$r['id']] = $r;
    foreach ($rows as $r) {
        if ($r['parent_id'] && isset($tree[$r['parent_id']])) {
            if (!isset($tree[$r['parent_id']]['children'])) $tree[$r['parent_id']]['children'] = [];
            $tree[$r['parent_id']]['children'][] = &$tree[$r['id']];
        }
    }
    $out = [];
    foreach ($tree as $node) {
        if (empty($node['parent_id'])) $out[] = $node;
    }
    return $out;
}

function cms_ancestors($site) {
    $chain = [];
    $cur = $site;
    $pdo = cms_db();
    while ($cur && $cur['parent_id']) {
        $st = $pdo->prepare('SELECT * FROM sites WHERE id=? LIMIT 1');
        $st->execute([intval($cur['parent_id'])]);
        $p = $st->fetch();
        if (!$p) break;
        array_unshift($chain, $p);
        $cur = $p;
    }
    return $chain;
}

// ===== 站群内容继承（v2026.09.18）=====
// 城市分站/子站不再各存一份内容：内容只在父站（乃至主站）存一份，子站前台按「内容范围」回退读取。
// 范围 = 本站 id + 逐级向上可继承的祖先站 id（任一站 inherit=0 则在那一层截断）。
function cms_scope_ids($site) {
    static $cache = [];
    $id = intval(is_array($site) ? ($site['id'] ?? 0) : $site);
    if ($id <= 0) return [];
    if (isset($cache[$id])) return $cache[$id];
    $cur = is_array($site) ? $site : cms_site_by_id($id);
    if (!$cur) return [];
    $ids = [$id];
    $guard = 0;
    while ($cur && intval($cur['inherit'] ?? 1) !== 0 && intval($cur['parent_id'] ?? 0) > 0 && $guard++ < 16) {
        $p = cms_site_by_id($cur['parent_id']);
        if (!$p) break;
        $ids[] = intval($p['id']);
        $cur = $p;
    }
    $cache[$id] = $ids;
    return $ids;
}
// 按站点 id 取内容范围（前台/API/后台统一入口）
function cms_scope_ids_by_id($siteId) {
    $siteId = intval($siteId);
    if ($siteId <= 0) return [];
    return cms_scope_ids($siteId);
}
// 生成 SQL 占位符：IN (?,?,?)
function cms_scope_ph($ids) {
    $ids = array_values(array_filter(array_map('intval', (array)$ids)));
    if (!$ids) return '0';
    return implode(',', array_fill(0, count($ids), '?'));
}
// 主站（内容源站）id：parent_id=0 且 level=main 的最小 id 站点；取不到则退化为 parent_id=0 的最小 id
function cms_main_site_id() {
    static $mid = null;
    if ($mid !== null) return $mid;
    $mid = 0;
    try {
        $pdo = cms_db();
        $st = $pdo->query("SELECT id FROM sites WHERE parent_id=0 AND level='main' ORDER BY id LIMIT 1");
        $row = $st->fetch();
        if (!$row) {
            $st = $pdo->query('SELECT id FROM sites WHERE parent_id=0 ORDER BY id LIMIT 1');
            $row = $st->fetch();
        }
        if ($row) $mid = intval($row['id']);
    } catch (Exception $e) {}
    return $mid;
}
// ===== 企业实体信息（v2026.09.19）=====
// 站群通用的一份「企业实体」资料，供 标题增强 / JSON-LD(Organization) / llms.txt / 页面展示统一调用。
// 后台「基本设置 → 企业实体信息（AI/GEO）」维护；未填时回退到已有的 企业名称/联系人/电话。
function cms_entity() {
    static $e = null;
    if ($e !== null) return $e;
    // 注意：lib.php 会被 llms.php / api.php 等单独引入，这里不能使用仅定义在 template.php 的函数
    $company = trim((string)cms_setting('company_name', '')) ?: CMS_SITE_TITLE;
    $e = [
        'full_name'   => trim((string)cms_setting('entity_full_name', '')) ?: $company,
        'brand'       => trim((string)cms_setting('entity_brand', '')) ?: $company,
        'business'    => trim((string)cms_setting('entity_business', '')) ?: trim((string)cms_setting('banner_sub', '')),
        'area'        => trim((string)cms_setting('entity_area', '')),
        'intro'       => trim((string)cms_setting('entity_intro', '')),
        'address'     => trim((string)cms_setting('entity_address', '')),
        'contact'     => trim((string)cms_setting('contact_name', '')),
        'phone'       => trim((string)cms_setting('contact_phone', '')),
        'email'       => trim((string)cms_setting('entity_email', '')),
    ];
    // 主营拆成数组（支持 中英文逗号、顿号、斜杠 分隔）
    // 必须带 /u：不带时 PCRE 按字节处理，中文分隔符的 UTF-8 字节会命中字符类，把中文主营词随机切碎
    // （线上实测「主营业务」被切成『短视频推广』->『短视频』+ 乱码片段）。非 UTF-8 源用 @ 抑制告警并兜底。
    $biz = @preg_split('/[,，、\/|]+/u', $e['business']);
    if (!is_array($biz)) $biz = [$e['business']];
    $e['knows_about'] = cms_utf8_chunks($biz);
    return $e;
}

// ===== AI / 搜索优化增强（v2026.09.18）=====
// ===== AI / 搜索优化增强（v2026.09.18 / v2026.10.20 重构）=====
// ===== AI / 搜索优化增强（v2026.09.18 / v2026.10.20 重构）=====
// 标题模板支持「完整模板」模式：模板即整段标题（不再自动追加原标题）。
//   主页/栏目/详情 三套模板分别取 seo_title_tpl / seo_title_tpl_cat / seo_title_tpl_art；
//   为空时回退到通用 seo_title_tpl；再空回退旧键 seo_title_suffix_tpl（旧模板无 {{title}} 时按后缀模式追加原标题）；
//   仍空则使用下方按页面类型的内置默认模板。
// 新增变量：area/area_path/prov/city/district/biz1-3/type/brand/subs/subs5/time/time_d/tel/con 等。
// 站点名形如「吉林省 白山市 靖宇县」时：area=靖宇县、city=白山市、prov=吉林省、area_path=白山靖宇县；
// subs=同「省 市」前缀的其他站点末级地名（如 |抚松|长白|临江），最多 5 个，自动带 | 前缀。
// 若站点 vars 里存了 province/city/district（清理分站名时写入），则优先用存储值（清理后站名变短仍能覆盖）。
// $hv：page_title / page_keywords / page_description / canonical / updated_at / site_vars
function cms_site_name_parts($name) {
    $t = array_values(array_filter(array_map('trim', explode(' ', (string)$name))));
    $n = count($t);
    $dist = $n >= 1 ? $t[$n - 1] : '';
    $city = $n >= 2 ? $t[$n - 2] : '';
    $prov = $n >= 3 ? $t[0] : ($n === 2 ? $t[0] : '');
    return ['prov' => $prov, 'city' => $city, 'dist' => $dist];
}
// 行政区划名去通名：长白朝鲜族自治县 -> 长白；内蒙古自治区 -> 内蒙古；靖宇县 -> 靖宇
// 用后缀白名单逐层剥离而非正则回溯：PCRE 对「(xx族)*(行政通名)$」这类模式的回溯不可靠，
// 实测「广西壮族自治区」「恩施土家族苗族自治州」会整体漏削，故改为确定性匹配。
// 过滤掉非合法 UTF-8 / 空的片段：历史数据里主营词被按字节切碎后残留乱码，绝不能再进 TDK 标题
function cms_utf8_chunks($arr) {
    $out = [];
    foreach ((array)$arr as $x) {
        $x = trim((string)$x);
        if ($x === '') continue;
        if (function_exists('mb_check_encoding') && !mb_check_encoding($x, 'UTF-8')) continue;
        $out[] = $x;
    }
    return $out;
}

function cms_geo_strip($s) {
    $s = trim((string)$s);
    if ($s === '') return $s;
    static $adminSfx = null, $ethSfx = null;
    if ($adminSfx === null) {
        // 行政通名，必须长名在前（自治县 优先于 县）
        $adminSfx = ['特别行政区', '自治区', '自治州', '自治县', '自治旗', '地区', '林区', '新区', '矿区', '省', '市', '区', '县', '旗', '盟'];
        // 县级以上自治地方用到的族名词干（拼接 '族' 后匹配）
        $ethSfx = ['维吾尔', '哈萨克', '柯尔克孜', '乌孜别克', '塔吉克', '土家', '撒拉', '仡佬', '傈僳', '布依',
                   '哈尼', '俄罗斯', '鄂温克', '鄂伦春', '塔塔尔', '达斡尔', '德昂', '布朗', '基诺', '保安',
                   '裕固', '毛南', '仫佬', '阿昌', '普米', '纳西', '景颇', '朝鲜', '蒙古', '满', '回', '藏',
                   '壮', '苗', '彝', '侗', '白', '瑶', '黎', '畲', '水', '羌', '土', '傣', '佤', '拉祜', '怒',
                   '京', '高山', '门巴', '珞巴', '独龙', '赫哲', '锡伯'];
    }
    $out = $s;
    foreach ($adminSfx as $x) {
        $xn = mb_strlen($x, 'UTF-8');
        if (mb_strlen($out, 'UTF-8') > $xn && mb_substr($out, -$xn, null, 'UTF-8') === $x) {
            $out = mb_substr($out, 0, mb_strlen($out, 'UTF-8') - $xn, 'UTF-8');
            break;
        }
    }
    $loop = true;
    while ($loop) {
        $loop = false;
        foreach ($ethSfx as $x) {
            $need = $x . '族';
            $nn = mb_strlen($need, 'UTF-8');
            if (mb_strlen($out, 'UTF-8') > $nn && mb_substr($out, -$nn, null, 'UTF-8') === $need) {
                $out = mb_substr($out, 0, mb_strlen($out, 'UTF-8') - $nn, 'UTF-8');
                $loop = true;
                break;
            }
        }
    }
    $out = trim($out);
    return $out === '' ? $s : $out;
}
// 取地区分量：站点本级的 vars 里若存了独立省市区（清理分站名时写入）且不等于完整站名，则优先；
// 否则从站名（如「吉林省 白山市 靖宇县」）按空格解析。注意 cms_vars 会把 $vars['city'] 设成完整站名（因 level=city），必须排除。
function cms_seo_geo_val($vars, $key, $p, $name) {
    $v = trim((string)($vars[$key] ?? ''));
    if ($v !== '' && $v !== $name) return $v;
    $k = $key === 'province' ? 'prov' : ($key === 'district' ? 'dist' : 'city');
    return $p[$k];
}

function cms_seo_map($title, $hv) {
    $vars = (isset($hv['site_vars']) && is_array($hv['site_vars'])) ? $hv['site_vars'] : [];
    $name = trim((string)($vars['site_name'] ?? ''));
    $p = cms_site_name_parts($name);
    $prov = cms_seo_geo_val($vars, 'province', $p, $name);
    $city = cms_seo_geo_val($vars, 'city', $p, $name);
    $dist = cms_seo_geo_val($vars, 'district', $p, $name);
    $area = $dist !== '' ? $dist : ($city !== '' ? $city : $prov);
    // 地名过长（多为民族自治县，如「秀山土家族苗族自治县」）时改用去通名短名，避免标题被地名吃满
    if (function_exists('cms_geo_strip') && mb_strlen($area, 'UTF-8') > 6) {
        $areaShort = cms_geo_strip($area);
        if ($areaShort !== '' && mb_strlen($areaShort, 'UTF-8') >= 2) $area = $areaShort;
    }
    $region = trim($prov . $city . $dist);
    $areaPath = trim(cms_geo_strip($city) . cms_geo_strip($dist));
    if ($areaPath === '') $areaPath = cms_geo_strip($prov);
    $m = function_exists('cms_site_meta') ? cms_site_meta()
        : ['company' => trim((string)cms_setting('company_name', '')) ?: CMS_SITE_TITLE, 'phone' => trim((string)cms_setting('contact_phone', ''))];
    // 主营词：站点 vars 的 biz 优先，否则取企业实体「主营业务」拆词
    $bizRaw = trim((string)($vars['biz'] ?? ''));
    if ($bizRaw !== '') {
        $__bz = @preg_split('/[,，、\/|]+/u', $bizRaw);
        $bizArr = cms_utf8_chunks(is_array($__bz) ? $__bz : [$bizRaw]);
    } else {
        $ent = function_exists('cms_entity') ? cms_entity() : ['knows_about' => []];
        $bizArr = $ent['knows_about'] ?? [];
    }
    $biz1 = $bizArr[0] ?? '';
    $biz2 = $bizArr[1] ?? '';
    $biz3 = $bizArr[2] ?? '';
    $type = trim((string)cms_setting('seo_entity_type', ''));
    if ($type === '') $type = trim((string)($vars['type'] ?? ''));
    if ($type === '') $type = '厂家';
    $brand = trim((string)cms_setting('entity_brand', ''));
    if ($brand === '') $brand = (string)($m['company'] ?? '');
    // 把解析出的省市区回写，供 cms_site_siblings 复用（清理后用存储的 vars 也走此路）
    $vars['province'] = $prov; $vars['city'] = $city; $vars['district'] = $dist;
    $subs = cms_site_siblings($vars, 5);
    $upd = trim((string)($hv['updated_at'] ?? ''));
    if ($upd === '') $upd = date('Y-m-d H:i:s');
    $time = $upd; $time_d = $upd;
    if (preg_match('/^\d{4}-\d{2}-\d{2}/', $upd, $mm)) $time_d = $mm[0];
    return [
        '{{title}}'     => $title,
        '{{site_name}}' => (string)($vars['site_name'] ?? ($m['company'] ?? '')),
        '{{company}}'   => (string)($m['company'] ?? ''),
        '{{keywords}}'  => trim((string)($hv['page_keywords'] ?? '')),
        '{{region}}'    => $region,
        '{{prov}}'      => $prov,
        '{{city}}'      => $city,
        '{{district}}'  => $dist,
        '{{area}}'      => $area,
        '{{area_path}}' => $areaPath,
        '{{biz}}'       => $biz1,
        '{{biz1}}'      => $biz1,
        '{{biz2}}'      => $biz2,
        '{{biz3}}'      => $biz3,
        '{{type}}'      => $type,
        '{{brand}}'     => $brand,
        '{{subs}}'      => $subs,
        '{{subs5}}'     => $subs,
        '{{time}}'      => $time,
        '{{time_d}}'    => $time_d,
        '{{updatetime}}'=> $time,
        '{{phone}}'     => (string)($m['phone'] ?? ''),
        '{{tel}}'       => (string)($m['phone'] ?? ''),
        '{{con}}'       => trim((string)cms_setting('contact_name', '')),
    ];
}

function cms_seo_title_full($title, $hv = []) {
    $title = trim((string)$title);
    if ($title === '' || cms_setting('seo_title_suffix_on', '0') !== '1') return $title;
    $pt = function_exists('cms_page_type') ? cms_page_type() : '';
    $typeKey = $pt === 'category' ? 'cat' : ($pt === 'article' ? 'art' : 'home');
    $defaults = [
        'home' => '{{area}}{{biz1}}{{type}}_{{area}}{{biz2}}/{{biz3}}/{{biz1}}{{type}}_{{brand}}服务{{area_path}}{{subs}}(更新时间：{{time_d}})',
        'cat'  => '{{area}}{{title}}_{{biz1}}价格/{{biz2}}/{{biz1}}{{type}}_{{brand}}(更新时间：{{time_d}})',
        'art'  => '{{title}}_{{area}}{{biz1}}_{{brand}}服务{{area_path}}(更新时间：{{time_d}})',
    ];
    $tpl = '';
    $isLegacy = false;
    if ($typeKey === 'cat') $tpl = trim((string)cms_setting('seo_title_tpl_cat', ''));
    elseif ($typeKey === 'art') $tpl = trim((string)cms_setting('seo_title_tpl_art', ''));
    else $tpl = trim((string)cms_setting('seo_title_tpl', ''));
    if ($tpl === '') $tpl = trim((string)cms_setting('seo_title_tpl', '')); // 栏目/详情空时复用通用模板
    // v2026.10.20：旧版遗留键 seo_title_suffix_tpl 不再参与回退。
    // 它此前排在内置新模板之前，导致即使新模板已就绪、首页仍渲染成旧的
    // 「站名-站名_服务站名品牌（更新时间：...）」这类无业务词、多次重复地名的垃圾标题。
    // 旧键若仍需留作存证，可在后台 TDK 页面查看「迁移」提示并保存一次即被清空。
    if ($tpl === '') $tpl = $defaults[$typeKey];
    $map = cms_seo_map($title, $hv);
    $out = str_replace(array_keys($map), array_values($map), $tpl);
    $out = cms_seo_title_clean($out);
    if ($isLegacy) $out = $title . $out; // 旧模板无 {{title}}，按原逻辑追加原标题
    $max = intval(cms_setting('seo_title_maxlen', '80'));
    if ($max > 0 && mb_strlen($out, 'UTF-8') > $max) {
        // 先把尾部的（更新时间：...）摘出来保护，避免超长时被切掉半截
        $tail = '';
        if (preg_match('/（[^（）]*）\s*$/u', $out, $t1) || preg_match('/\([^()]*\)\s*$/u', $out, $t1)) {
            $tail = $t1[0];
            $out = mb_substr($out, 0, mb_strlen($out, 'UTF-8') - mb_strlen($tail, 'UTF-8'), 'UTF-8');
        }
        $budget = $max - mb_strlen($tail, 'UTF-8');
        if ($budget > 0 && mb_strlen($out, 'UTF-8') > $budget) {
            $sub = mb_substr($out, 0, $budget, 'UTF-8');
            // 对齐到最后一个分隔符：避免把兄弟地区词切成半个（如「|沙坪坝」被截成「|沙」）
            $pipe = mb_strrpos($sub, '|', 0, 'UTF-8');
            if ($pipe !== false && $pipe >= $budget - 6) $sub = mb_substr($sub, 0, $pipe, 'UTF-8');
            else {
                $und = mb_strrpos($sub, '_', 0, 'UTF-8');
                if ($und !== false && $und >= $budget - 6) $sub = mb_substr($sub, 0, $und, 'UTF-8');
            }
            if (preg_match('/^(.*)(?:_|\|)$/u', $sub, $mm)) $sub = $mm[1];
            $out = $sub;
        }
        $out .= $tail;
    }
    if (trim($out) === '') return $title;
    return $out;
}

function cms_seo_desc_full($title, $hv = []) {
    if (cms_setting('seo_desc_on', '0') !== '1') return '';
    $tpl = trim((string)cms_setting('seo_desc_tpl', ''));
    if ($tpl === '') return '';
    $map = cms_seo_map($title, $hv);
    return cms_seo_title_clean(str_replace(array_keys($map), array_values($map), $tpl));
}

// 标题/描述清洗：去中文间空格、合并连续分隔符、清空括号、去首尾分隔符
function cms_seo_title_clean($s) {
    $s = (string)$s;
    $s = preg_replace('/(\p{Han})\s+(\p{Han})/u', '$1$2', $s);
    $s = preg_replace('/\s+/u', ' ', $s);
    $s = preg_replace('/_{2,}/u', '_', $s);
    $s = preg_replace('/\|{2,}/u', '|', $s);
    $s = preg_replace('/\/{2,}/u', '/', $s);
    $s = ltrim($s, '_|/');
    $s = rtrim($s, '_|/');
    $s = preg_replace('/（\s*）/u', '', $s);
    $s = preg_replace('/\(\s*\)/u', '', $s);
    return trim($s);
}

// 兄弟「服务范围」：取与本站同「省 市」前缀的其他站点末级地名（如 |抚松|长白|临江），最多 $limit 个，自动带 | 前缀。
// 清理分站名后站名变短，故同时兼容 site.vars 里存储的 province/city（清理时写入）做分组。
function cms_site_siblings($vars, $limit = 5) {
    static $c = [];
    $prov = trim((string)($vars['province'] ?? ''));
    $city = trim((string)($vars['city'] ?? ''));
    $me = intval($vars['site_id'] ?? 0);
    $key = $prov . '|' . $city . '|' . $me . '|' . intval($limit);
    if (isset($c[$key])) return $c[$key];
    $out = '';
    $geo = trim(($prov !== '' ? $prov . ' ' : '') . $city);
    if ($geo !== '') {
        try {
            $pdo = cms_db();
            $esc = str_replace(['%', '_'], ['\\%', '\\_'], $geo);
            $st = $pdo->prepare('SELECT name, vars FROM sites WHERE id<>? AND (vars LIKE ? OR name LIKE ?) ORDER BY id ASC LIMIT ' . (intval($limit) * 3 + 12));
            $st->execute([$me, '%' . $esc . '%', $geo . ' %']);
            $seen = []; $names = [];
            while ($r = $st->fetch()) {
                $sv = json_decode((string)($r['vars'] ?? ''), true);
                $sv = is_array($sv) ? $sv : [];
                $sp = cms_site_name_parts((string)($r['name'] ?? ''));
                $sgeo = trim((($sv['province'] ?? '') !== '' ? ($sv['province'] . ' ') : '') . ($sv['city'] ?? ''));
                if ($sgeo !== $geo) {
                    $sgeo2 = trim((($sp['prov'] !== '' ? $sp['prov'] . ' ' : '') . $sp['city']));
                    if ($sgeo2 !== $geo) continue;
                }
                $tok = $sp['dist'] !== '' ? $sp['dist'] : (($sv['district'] ?? '') !== '' ? $sv['district'] : ($sp['city'] !== '' ? $sp['city'] : ''));
                $tok = cms_geo_strip($tok);
                if ($tok !== '' && !isset($seen[$tok])) { $seen[$tok] = 1; $names[] = $tok; }
                if (count($names) >= intval($limit)) break;
            }
            if ($names) $out = '|' . implode('|', array_slice($names, 0, intval($limit)));
        } catch (Exception $e) {}
    }
    $c[$key] = $out;
    return $out;
}

// 列表/首页等非详情页的「稳定」更新时间：取本站+继承范围内最新内容时间，兜底当天日期（避免每次刷新都变）
function cms_latest_content_time($scopeIds = []) {
    static $c = [];
    if (!is_array($scopeIds)) $scopeIds = [];
    $key = implode(',', $scopeIds);
    if (isset($c[$key])) return $c[$key];
    $t = '';
    try {
        $pdo = cms_db();
        if (empty($scopeIds)) {
            $st = $pdo->query('SELECT MAX(COALESCE(published_at, created_at)) FROM articles');
        } else {
            $ph = implode(',', array_fill(0, count($scopeIds), '?'));
            $st = $pdo->prepare('SELECT MAX(COALESCE(published_at, created_at)) FROM articles WHERE site_id IN (' . $ph . ')');
            $st->execute($scopeIds);
        }
        $t = (string)$st->fetchColumn();
    } catch (Exception $e) {}
    if ($t === '') $t = date('Y-m-d');
    $c[$key] = $t;
    return $t;
}

// ===== 发布后主动 API 推送（v2026.09.19）=====
// 比页面里的 JS 被动推送收录快得多：内容一发布/更新，服务端直接把 URL 提交给搜索平台。
// 配置：百度(site+token) / 头条(接口地址+token) / 自定义(接口地址+token)，均在后台「基本设置」维护。
function cms_push_urls($urls) {
    $urls = array_values(array_filter(array_map('trim', (array)$urls)));
    if (!$urls) return ['count' => 0, 'detail' => []];
    $body = implode("\n", $urls);
    $tasks = [];
    $bdSite = trim((string)cms_setting('push_baidu_site', ''));
    $bdToken = trim((string)cms_setting('push_baidu_token', ''));
    if ($bdSite !== '' && $bdToken !== '') {
        // v2026.11.17 修复：百度按后台登记的站点地址精确匹配 site，不能编码。
        // rawurlencode 会把 https:// 变成 https%3A%2F%2F，接口返回 400 site init fail（推送全部失败、站长统计为 0）。
        $tasks[] = ['百度主动推送', 'http://data.zz.baidu.com/urls?site=' . $bdSite . '&token=' . rawurlencode($bdToken)];
    }
    foreach ([['头条', 'push_toutiao_api', 'push_toutiao_token'], ['自定义', 'push_custom_api', 'push_custom_token']] as $cfg) {
        $api = trim((string)cms_setting($cfg[1], ''));
        $tok = trim((string)cms_setting($cfg[2], ''));
        if ($api === '') continue;
        $u = $api;
        if ($tok !== '' && stripos($u, 'token=') === false) $u .= (strpos($u, '?') === false ? '?' : '&') . 'token=' . rawurlencode($tok);
        $tasks[] = [$cfg[0] . '主动推送', $u];
    }
    $detail = [];
    foreach ($tasks as $t) {
        list($name, $url) = $t;
        $ok = false; $msg = '';
        try {
            if (function_exists('curl_init')) {
                $ch = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => $body,
                    CURLOPT_HTTPHEADER => ['Content-Type: text/plain'],
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => 8,
                    CURLOPT_CONNECTTIMEOUT => 5,
                ]);
                $resp = curl_exec($ch);
                $code = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
                curl_close($ch);
                $ok = ($resp !== false && $code >= 200 && $code < 300);
                $msg = 'HTTP ' . $code . ' ' . mb_substr((string)$resp, 0, 120);
            } else {
                $ctx = stream_context_create(['http' => [
                    'method' => 'POST',
                    'header' => "Content-Type: text/plain\r\n",
                    'content' => $body,
                    'timeout' => 8,
                ]]);
                $resp = @file_get_contents($url, false, $ctx);
                $ok = ($resp !== false);
                $msg = mb_substr((string)$resp, 0, 120);
            }
        } catch (Exception $e) { $msg = $e->getMessage(); }
        $detail[] = ['name' => $name, 'ok' => $ok, 'msg' => $msg];
    }
    if ($detail) {
        try {
            cms_setting_save('push_last_time', date('Y-m-d H:i:s'));
            cms_setting_save('push_last_result', json_encode(['count' => count($urls), 'detail' => $detail], JSON_UNESCAPED_UNICODE));
        } catch (Exception $e) {}
    }
    return ['count' => count($urls), 'detail' => $detail];
}

// ===== 正文 SEO/AI 增强（v2026.09.19）：图片 alt 补全 + 可见更新时间 + FAQ 结构化 =====
function cms_auto_alt($html, $alt) {
    if (!is_string($html) || $html === '' || $alt === '') return $html;
    return preg_replace_callback('/<img\b(?![^>]*\balt=)[^>]*>/i', function ($m) use ($alt) {
        return rtrim(rtrim($m[0]), '/>') . ' alt="' . htmlspecialchars($alt, ENT_QUOTES) . '">';
    }, $html);
}
function cms_seo_content($html, $title = '', $updatedAt = '') {
    $html = cms_auto_alt($html, $title);
    if (cms_setting('seo_show_updatetime', '0') === '1') {
        $t = trim((string)$updatedAt) ?: date('Y-m-d H:i:s');
        $html .= "\n" . '<p class="dk-updatetime" style="margin-top:14px;color:#64748b;font-size:13px">更新时间：' . cms_e($t) . '</p>';
    }
    return $html;
}
// 从正文里识别「小标题提问 + 正文作答」的结构，生成 FAQPage 结构化数据（AI 问答最爱引用）
function cms_faq_jsonld_from_html($html) {
    if (!is_string($html) || $html === '') return '';
    if (!preg_match_all('/<h([23])[^>]*>(.*?)<\/h\1>(.*?)(?=<h[23]|$)/is', $html, $m)) return '';
    $qa = [];
    foreach ($m[2] as $i => $qRaw) {
        $q = trim(strip_tags($qRaw));
        if ($q === '' || mb_strlen($q) > 60) continue;
        $isQ = preg_match('/[?？]$/u', $q) || preg_match('/(吗|如何|怎样|怎么|什么|为什么|多久|多少|是否)/u', $q);
        if (!$isQ) continue;
        $a = trim(strip_tags($m[3][$i] ?? ''));
        $a = trim(preg_replace('/\s+/u', ' ', $a));
        if ($a === '') continue;
        $qa[] = [
            '@type' => 'Question',
            'name' => $q,
            'acceptedAnswer' => ['@type' => 'Answer', 'text' => mb_substr($a, 0, 500)],
        ];
        if (count($qa) >= 10) break;
    }
    if (!$qa) return '';
    $json = ['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $qa];
    return '<script type="application/ld+json">' . json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . '</script>' . "\n";
}

// ===== 全站结构化数据（v2026.09.19）：Organization + WebSite + BreadcrumbList =====
function cms_set_crumb($list) { $GLOBALS['_dk_crumb'] = $list; }
// 按内容自动拼面包屑：首页 > 所属栏目 > 标题
function cms_set_crumb_from_art($art) {
    $home = ['name' => cms_t('首页', 'Home'), 'url' => cms_home_url()]; // v2026.09.19：面包屑「首页」跟随当前访问站点
    $crumb = [$home];
    $cid = intval($art['category_id'] ?? 0);
    if ($cid > 0) {
        try {
            $st = cms_db()->prepare('SELECT name, name_en, slug FROM categories WHERE id=? LIMIT 1');
            $st->execute([$cid]);
            $c = $st->fetch();
            if ($c) {
                cms_name_i18n($c);   // v2026.09.30：面包屑栏目名英文回退
                $crumb[] = ['name' => $c['name'], 'url' => cms_cat_url($c['slug'])];
            }
        } catch (Exception $e) {}
    }
    $crumb[] = ['name' => trim((string)($art['title'] ?? '')), 'url' => trim((string)($art['url'] ?? ''))];
    cms_set_crumb($crumb);
}
// 输出全站 JSON-LD（@graph 一次给 AI 完整实体 + 站点 + 位置信息）
function cms_head_jsonld($hv = []) {
    $e = cms_entity();
    $base = cms_home_url(); // v2026.09.19：结构化数据（Organization/WebSite/面包屑）跟随当前访问站点
    $vars = (isset($hv['site_vars']) && is_array($hv['site_vars'])) ? $hv['site_vars'] : [];
    $region = trim(implode('', array_filter([
        (string)($vars['province'] ?? ''), (string)($vars['city'] ?? ''), (string)($vars['district'] ?? ''),
    ])));
    $areaServed = $region !== '' ? $region : ($e['area'] !== '' ? $e['area'] : '全国');
    $siteName = trim((string)($vars['site_name'] ?? '')) ?: $e['brand'];
    $org = [
        '@type' => 'Organization',
        '@id'   => $base . '#organization',
        'name'  => $e['full_name'] !== '' ? $e['full_name'] : $siteName,
        'alternateName' => $e['brand'] !== '' ? $e['brand'] : $siteName,
        'url'   => $base,
        'description' => $e['intro'] !== '' ? $e['intro'] : ($e['business'] !== '' ? $e['business'] : $siteName),
        'areaServed' => $areaServed,
    ];
    if ($e['phone'] !== '') $org['telephone'] = $e['phone'];
    if ($e['email'] !== '') $org['email'] = $e['email'];
    if (!empty($e['knows_about'])) $org['knowsAbout'] = $e['knows_about'];
    if ($e['address'] !== '' || $region !== '') {
        $org['address'] = [
            '@type' => 'PostalAddress',
            'addressLocality' => $region !== '' ? $region : '',
            'streetAddress' => $e['address'],
            'addressCountry' => 'CN',
        ];
    }
    $web = [
        '@type' => 'WebSite',
        '@id'   => $base . '#website',
        'name'  => $siteName,
        'url'   => $base,
        'publisher' => ['@id' => $base . '#organization'],
        'inLanguage' => cms_lang_code(),
    ];
    $graph = [$org, $web];
    // 面包屑
    $crumb = $GLOBALS['_dk_crumb'] ?? [];
    if (!$crumb) {
        $crumb = [
            ['name' => cms_t('首页', 'Home'), 'url' => $base],
            ['name' => trim((string)($hv['page_title'] ?? $siteName)), 'url' => trim((string)($hv['canonical'] ?? $base))],
        ];
    }
    if ($crumb) {
        $items = [];
        $i = 0;
        foreach ($crumb as $c) {
            $i++;
            $items[] = ['@type' => 'ListItem', 'position' => $i, 'name' => (string)$c['name'], 'item' => (string)$c['url']];
        }
        $graph[] = ['@type' => 'BreadcrumbList', 'itemListElement' => $items];
    }
    $json = ['@context' => 'https://schema.org', '@graph' => $graph];
    return '<script type="application/ld+json">' . json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . '</script>' . "\n";
}

// 前台 </head> 前统一输出的增强标记 + 推送代码（所有模板共用）
function cms_head_extra($hv = []) {
    $vars = (isset($hv['site_vars']) && is_array($hv['site_vars'])) ? $hv['site_vars'] : [];
    $rawTitle = trim((string)($hv['page_title'] ?? ''));
    // v2026.12.01：官网首页等已自带正式 title 的页面可用 title_plain 直通，避免被文章标题模板改写成另一串
    $fullTitle = trim((string)($hv['title_plain'] ?? '')) ?: cms_seo_title_full($rawTitle, $hv);
    $desc = trim((string)($hv['page_description'] ?? ''));
    $kw = trim((string)($hv['page_keywords'] ?? ''));
    $url = trim((string)($hv['canonical'] ?? cms_base_url() . '/'));
    $upd = trim((string)($hv['updated_at'] ?? ''));
    if ($upd === '') $upd = $GLOBALS['_dk_updated_at'] ?? cms_latest_content_time($vars['scope_ids'] ?? []);
    $iso = preg_replace('/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2})$/', '$1T$2+08:00', $upd) ?: $upd;
    // 模板层未加载时（如独立脚本调用）降级为直接读设置
    $m = function_exists('cms_site_meta') ? cms_site_meta()
        : ['company' => trim((string)cms_setting('company_name', '')) ?: CMS_SITE_TITLE, 'phone' => trim((string)cms_setting('contact_phone', ''))];
    $region = trim(implode('', array_filter([
        (string)($vars['province'] ?? ''), (string)($vars['city'] ?? ''), (string)($vars['district'] ?? ''),
    ])));
    $summary = $desc;
    if ($summary === '') {
        $gen = function_exists('cms_seo_desc_full') ? cms_seo_desc_full($rawTitle, $hv) : '';
        $summary = $gen !== '' ? $gen : (($region !== '') ? (string)($m['company'] ?? '') . '服务' . $region : '');
    }
    $h = '';
    if ($fullTitle !== '') $h .= '<meta name="toutiao-title" content="' . cms_e($fullTitle) . '">' . "\n";
    if ($summary !== '') $h .= '<meta name="toutiao-summary" content="' . cms_e($summary) . '">' . "\n";
    $h .= '<meta property="bytedance:published_time" content="' . cms_e($upd) . '">' . "\n";
    $h .= '<meta property="bytedance:lrDate_time" content="' . cms_e($upd) . '">' . "\n";
    $h .= '<meta property="bytedance:updated_time" content="' . cms_e($upd) . '">' . "\n";
    $h .= '<meta property="article:published_time" content="' . cms_e($iso) . '">' . "\n";
    $h .= '<meta property="article:modified_time" content="' . cms_e($iso) . '">' . "\n";
    $h .= '<meta property="og:type" content="article">' . "\n";
    if ($fullTitle !== '') $h .= '<meta property="og:title" content="' . cms_e($fullTitle) . '">' . "\n";
    if ($summary !== '') $h .= '<meta property="og:description" content="' . cms_e($summary) . '">' . "\n";
    $h .= '<meta property="og:url" content="' . cms_e($url) . '">' . "\n";
    $h .= '<meta name="twitter:card" content="summary_large_image">' . "\n";
    if ($fullTitle !== '') $h .= '<meta name="twitter:title" content="' . cms_e($fullTitle) . '">' . "\n";
    if ($summary !== '') $h .= '<meta name="twitter:description" content="' . cms_e($summary) . '">' . "\n";
    $h .= '<meta name="robots" content="index,follow,max-image-preview:large,max-snippet:-1,max-video-preview:-1">' . "\n";
    $h .= '<meta name="geo.region" content="CN">' . "\n";
    if ($region !== '') $h .= '<meta name="geo.placename" content="' . cms_e($region) . '">' . "\n";
    // 搜索平台自动推送 / 统计 / 验证代码（后台「基本设置」配置，原样输出）
    foreach (['push_baidu', 'push_toutiao', 'push_other'] as $k) {
        $code = trim((string)cms_setting($k, ''));
        if ($code !== '') $h .= $code . "\n";
    }
    return $h;
}

// ===== 分站链接模式（v2026.09.19）=====
// 关闭（默认，路径模式）：分站 = 主域 + 路径前缀，如 https://www.vdouk.cn/hainansheng/ 、/hainansheng/news/1.html
// 开启（泛域名模式）：分站 = 子域名，如     https://hainansheng.www.vdouk.cn/ 、/news/1.html
function cms_wildcard_on() {
    return (string)cms_setting('wildcard_on', '0') === '1';
}
function cms_wildcard_root() {
    $root = trim((string)cms_setting('wildcard_root', ''));
    if ($root === '') {
        $root = (string)(parse_url(cms_config_base_url(), PHP_URL_HOST) ?: '');
    }
    $root = strtolower(trim($root, '/'));
    if (substr($root, 0, 4) === 'www.') $root = substr($root, 4);
    return $root;
}
// 站点自身的访问基址（http(s)://host[:port]）：
//   ① 站点自己绑定了域名 → 用它；② 泛域名模式 → https://{slug}.{根域}；③ 其它 → 当前访问域/主域
function cms_site_base_url($site) {
    // 兼容传入 cms_vars() 的模板变量数组（字段名为 site_domain / site_slug）
    $arr = is_array($site) ? $site : [];
    $dom = trim((string)($arr['domain'] ?? ($arr['site_domain'] ?? '')));
    if ($dom !== '') {
        return (stripos($dom, 'http') === 0) ? rtrim($dom, '/') : ('https://' . rtrim($dom, '/'));
    }
    if (!is_array($site) && $site !== null && $site !== '') {
        $s = cms_site_by_id(intval($site));
        if ($s) return cms_site_base_url($s);
    }
    $slug = trim((string)($arr['slug'] ?? ($arr['site_slug'] ?? '')));
    if ($slug === '' && is_object($site)) $slug = '';
    if (cms_wildcard_on() && $slug !== '' && $slug !== 'main') {
        $root = cms_wildcard_root();
        if ($root !== '') return 'https://' . $slug . '.' . $root;
    }
    return cms_base_url();
}
// SEO 文件地址（sitemap.xml / llms.txt / robots.txt），随分站链接模式自动变化：
//   主站            → https://主域/sitemap.xml
//   路径模式分站    → https://主域/{slug}/sitemap.xml
//   泛域名/绑定域名 → https://{slug}.{根域}/sitemap.xml
function cms_seo_file_url($file, $site = null) {
    $file = ltrim((string)$file, '/');
    $lp = cms_lang_url_prefix();   // v2026.09.30：/en/sitemap.xml
    if (is_array($site) && $site) {
        $base = rtrim(cms_site_base_url($site), '/');
        $prefix = cms_site_url_prefix($site);   // 已绑定域名/泛域名时为空
        return $base . $lp . $prefix . '/' . $file;
    }
    return rtrim(cms_config_base_url(), '/') . $lp . '/' . $file;
}
// 分站的「路径前缀」：未绑定独立域名的分站，用 /{slug}/ 前缀在主域下获得独立 URL
// （如 /beijing-dongcheng/news/3.html）。绑定了域名或主站的返回空串。
function cms_site_url_prefix($site) {
    if (!is_array($site)) return '';
    $dom = trim((string)($site['domain'] ?? ($site['site_domain'] ?? '')));
    if ($dom !== '') return '';
    $slug = trim((string)($site['slug'] ?? ($site['site_slug'] ?? '')));
    if ($slug === '' || $slug === 'main') return '';
    // 泛域名模式：站点用子域名承载，链接里不再加路径前缀
    if (cms_wildcard_on()) return '';
    return '/' . rawurlencode($slug);
}
// 把内容链接改写到指定站点：① 绑定了独立域名 → 换域名；② 未绑定 → 加 /{slug} 路径前缀
function cms_url_for_site($url, $site) {
    $url = (string)$url;
    if ($url === '') return $url;
    // v2026.09.30：语言前缀 /en 排在所有前缀之前（/en/{分站slug}/{栏目}/{id}.html）
    $lp = cms_lang_url_prefix();
    $root = rtrim(cms_config_base_url(), '/');
    $isAbs = strpos($url, 'http') === 0;
    // 去掉主域前缀，得到纯路径部分
    $path = $url;
    if ($isAbs) {
        if (strpos($path, $root) !== 0) return $url; // 外链不动
        $path = substr($path, strlen($root));
    }
    if ($path === '') $path = '/';
    // 剥离已有语言前缀（幂等：调用方传入带不带 /en 都能归一，不会叠加成 /en/en/）
    if ($path === '/en' || strpos($path, '/en/') === 0) {
        $path = substr($path, 3);
        if ($path === '') $path = '/';
    }
    if (!$isAbs) return $lp . $path;             // 相对路径：保持相对，只加语言前缀
    $base = cms_site_base_url($site);
    $prefix = cms_site_url_prefix($site);
    if ($base !== $root) return $base . $lp . $path;   // 绑定域名/泛域名：换域名
    if ($path === '/') return $root . $lp . $prefix . '/';
    if ($prefix === '') return $root . $lp . $path;    // 主站：只加语言前缀
    if (strpos($path, $prefix . '/') === 0) return $root . $lp . $path; // 已有分站前缀，不重复加
    return $root . $lp . $prefix . $path;
}
// 地区站名（如 武汉市 → 武汉站；东城区 → 东城站），用于在站点名称旁标注分站地区
function cms_region_label($vars) {
    if (!is_array($vars)) return '';
    foreach (['district', 'city', 'province'] as $k) {
        $v = trim((string)($vars[$k] ?? ''));
        if ($v === '') continue;
        // 分站名多为「省 市 区」组合（如 北京市 北京市 西城区），只取本级那一段
        $parts = preg_split('/[\s　]+/u', $v);
        if (is_array($parts) && $parts) $v = trim((string)end($parts));
        $v = preg_replace('/(特别行政区|维吾尔自治区|壮族自治区|回族自治区|自治区|自治州|自治县|地区|市辖区|市|区|县|省)$/u', '', $v);
        $v = trim((string)$v);
        if ($v !== '') return $v . '站';
    }
    return '';
}
// 服务地区文案（用于询盘弹窗「XX（服务甘肃庆阳）」这类标注）：
// 取「省 + 市」并去掉 省/市 后缀；没有市级则退回区县；都没有则退回站点名
function cms_service_area($vars) {
    if (!is_array($vars)) return '';
    $strip = function ($s) {
        return trim((string)preg_replace('/(特别行政区|维吾尔自治区|壮族自治区|回族自治区|自治区|自治州|自治县|地区|市辖区|市|区|县|省)$/u', '', trim((string)$s)));
    };
    // 站点名多为「省 市 区」组合，逐段拆开并去掉连续重复（如「北京市 北京市」）
    $tokens = [];
    foreach (['province', 'city', 'district'] as $k) {
        $v = trim((string)($vars[$k] ?? ''));
        if ($v === '') continue;
        foreach (preg_split('/[\s　]+/u', $v) as $t) {
            $t = $strip($t);
            if ($t === '') continue;
            if ($tokens && end($tokens) === $t) continue;
            if (in_array($t, $tokens, true)) continue;
            $tokens[] = $t;
        }
    }
    if (!$tokens) return trim((string)($vars['site_name'] ?? ''));
    // 显示方式可配置（后台「基础信息 → 服务地区显示方式」）：
    //   prov_city（默认）：取前两段（省+市）→ 安徽省合肥市政务区 = 安徽合肥
    //   city_dist        ：取后两段（市+区县）→ 合肥政务
    //   local            ：只取末段（本级）    → 政务（可再加「地区」等后缀）
    $mode = (string)cms_setting('service_area_mode', 'prov_city');
    $suffix = trim((string)cms_setting('service_area_suffix', ''));
    if ($mode === 'local') {
        $area = (string)end($tokens);
    } elseif ($mode === 'city_dist') {
        $area = implode('', array_slice($tokens, -2));
    } else {
        $area = implode('', array_slice($tokens, 0, 2));
    }
    return $area . $suffix;
}

// 把内容链接改写到当前访问站域名下（子站共享父站内容时，站内链接保持在本子域）
function cms_url_local($url, $site = null) {
    if ($site === null) $site = cms_current_site(); // v2026.09.19：默认按当前访问站点改写（含路径前缀）
    if ($site !== null) return cms_url_for_site($url, $site);
    $url = (string)$url;
    if ($url === '') return $url;
    $base = rtrim(cms_base_url(), '/');
    $root = rtrim(cms_config_base_url(), '/');
    if ($base === $root) return $url;
    if (strpos($url, $root) === 0) return $base . substr($url, strlen($root));
    // 相对路径直接拼接当前站域名
    if (strpos($url, 'http') !== 0) return $base . '/' . ltrim($url, '/');
    return $url;
}

function cms_vars($site) {
    if (!$site || !is_array($site)) $site = ['name' => '', 'slug' => '', 'domain' => '', 'level' => 'main', 'vars' => ''];
    $vars = [
        // v2026.09.30：站点名英文回退（sites.name_en，空则回退中文）
        'site_name' => (cms_lang() === 'en' && trim((string)($site['name_en'] ?? '')) !== '') ? $site['name_en'] : ($site['name'] ?? ''),
        'site_slug' => $site['slug'] ?? '',
        'site_domain' => $site['domain'] ?? '',
        'site_id' => $site['id'] ?? 0,
        'template' => $site['template'] ?? CMS_DEFAULT_TEMPLATE,
        'base_url' => cms_base_url(),
        'year' => date('Y'),
        'province' => '',
        'city' => '',
        'district' => '',
        'parent_id' => intval($site['parent_id'] ?? 0),
        'site_level' => $site['level'] ?? 'main',
    ];
    // 从祖先链补全 province/city/district
    foreach (cms_ancestors($site) as $a) {
        // v2026.09.30：省/市/区等地区名同样走英文回退（分站名存 name_en）
        if ($a['level'] !== 'main') $vars[$a['level']] = (cms_lang() === 'en' && trim((string)($a['name_en'] ?? '')) !== '') ? $a['name_en'] : $a['name'];
    }
    if ($site['level'] !== 'main') $vars[$site['level']] = (cms_lang() === 'en' && trim((string)($site['name_en'] ?? '')) !== '') ? $site['name_en'] : $site['name'];
    // 自定义 GEO 模板变量
    if (!empty($site['vars'])) {
        $custom = json_decode($site['vars'], true);
        if (is_array($custom)) foreach ($custom as $k => $v) $vars[$k] = $v;
    }
    // 站群内容范围（本站 + 可继承的祖先站），模板层按此取内容，子站即可共享父站内容
    $vars['scope_ids'] = cms_scope_ids($site);
    return $vars;
}

function cms_render($text, $vars) {
    if (!is_string($text) || empty($vars)) return $text;
    $map = [];
    foreach ($vars as $k => $v) {
        // v2026.09.19：跳过数组/对象（如 scope_ids），否则 str_replace 会触发
        // "Array to string conversion" 告警并把占位符替换成字面量 "Array"
        if (is_array($v) || is_object($v)) continue;
        // v5.28.77 安全加固：站点变量（站名/省市区等）会被拼进文章标题与正文的 HTML 上下文，
        // 原先 str_replace 完全不转义 —— 只要某个变量里带 " 或标签就能突破属性边界造成 XSS。
        // 这些变量的来源都是后台设置（站点名/地区名，纯文本），转义后显示效果完全一致。
        $map['{{' . $k . '}}'] = htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    }
    if (!$map) return $text;
    return str_replace(array_keys($map), array_values($map), $text);
}

// ==================== 全局设置 / 友情链接（Phase5）====================
function cms_settings_all() {
    if (isset($GLOBALS['_cms_settings_cache']) && is_array($GLOBALS['_cms_settings_cache'])) return $GLOBALS['_cms_settings_cache'];
    $cache = [];
    try {
        foreach (cms_db()->query('SELECT k,v FROM cms_settings')->fetchAll() as $r) $cache[$r['k']] = $r['v'];
    } catch (Exception $e) {}
    $GLOBALS['_cms_settings_cache'] = $cache;
    return $cache;
}
function cms_setting($k, $def = '') {
    $a = cms_settings_all();
    return (isset($a[$k]) && $a[$k] !== '') ? $a[$k] : $def;
}
function cms_setting_save($k, $v) {
    cms_db()->prepare('INSERT INTO cms_settings (k,v) VALUES (?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)')->execute([$k, (string)$v]);
    // 同步内存缓存，避免同一次请求内「保存后仍读到旧值」
    if (isset($GLOBALS['_cms_settings_cache']) && is_array($GLOBALS['_cms_settings_cache'])) $GLOBALS['_cms_settings_cache'][$k] = (string)$v;
}
// 商业许可要求的页脚署名：所有由兜客CMS生成的站点都必须保留，禁止去除。
// 版本号从站点根目录 version.txt 实时读取，读不到则不显示版本号，绝不写死。
function cms_footer_credit_version() {
    $f = __DIR__ . '/version.txt';
    if (!is_file($f)) return '';
    $v = trim((string)@file_get_contents($f));
    return preg_match('/^[\w.\-]{1,20}$/', $v) ? $v : '';
}
function cms_footer_credit_html() {
    $v = cms_footer_credit_version();
    return '<div class="dk-credit">本站基于：<a href="https://www.vdouk.cn/cms/index.html" target="_blank" rel="noopener noreferrer">兜客CMS城市分站建站系统</a>搭建' . ($v !== '' ? ' ' . cms_e($v) : '') . '</div>';
}

// ==================== 多语言（v2026.09.29：中英文切换）====================
// 后台「系统参数 → 多语言设置」：
//   site_lang_enabled = zh（仅中文）/ en（仅英文）/ both（中英双语，前台显示切换按钮）
//   site_lang_default = zh / en（双语时的默认语言；单语模式下该设置无效）
// 内容双语：articles.title_en / summary_en / content_en（空 = 前台英文模式回退显示中文）。
function cms_lang_enabled() {
    $v = cms_setting('site_lang_enabled', 'zh');
    return in_array($v, ['zh', 'en', 'both'], true) ? $v : 'zh';
}
function cms_lang_default() {
    $v = cms_setting('site_lang_default', 'zh');
    return in_array($v, ['zh', 'en'], true) ? $v : 'zh';
}
function cms_lang_ok($l) { return $l === 'en' || $l === 'zh'; }
// 当前语言，优先级：URL ?lang= > cookie（cms_lang，30 天）> 后台默认语言。
// 只启用一种语言时强制固定（忽略 query/cookie），对应「只开启中文/只开启英文」。
// URL 命中时顺手写 cookie：站内导航链接不带 lang 参数，靠 cookie 保持语言不跳回。
function cms_lang() {
    static $l = null;
    if ($l !== null) return $l;
    $enabled = cms_lang_enabled();
    if ($enabled !== 'both') { $l = $enabled; return $l; }
    // v2026.09.30 双语模式：语言**只由 URL 决定**，且是固定映射 ——
    //   /             → 中文（主域根目录就是中文站，官网落地页在这里）
    //   /en/...       → 英文
    // 教训：此前这里用 site_lang_default 决定「无前缀时显示什么」，一旦后台默认语言设成英文，
    // 首页就被整站翻成英文（专属落地页彻底消失），而且「中文」切换按钮指向 / 仍是英文、看起来点不动。
    // 默认语言（site_lang_default）现在只作为「首访自动跳转」的判定基准，不再参与 URL→语言 映射。
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
    $path = (string)(parse_url($uri, PHP_URL_PATH) ?: '');
    if ($path === '/en' || strpos($path, '/en/') === 0) { $l = 'en'; return $l; }
    $q = isset($_GET['lang']) ? strtolower(trim((string)$_GET['lang'])) : '';
    if ($q === 'en') { $l = 'en'; return $l; }
    $l = 'zh';
    return $l;
}
// 首访语言自动跳转：仅对「真人浏览器 + 未明确指定语言」生效，爬虫不跳转
// （Googlebot 的 Accept-Language 是 en-US，强制跳会让中文页被抓成英文，严重伤收录）。
// 命中后写 30 天 cookie 记住偏好；之后访问不带前缀的 URL 会再次跳到偏好语言。
function cms_lang_auto_redirect() {
    if (cms_lang_enabled() !== 'both') return;
    if ((string)cms_setting('lang_auto_redirect', '0') !== '1') return;
    if (!empty($_GET['lang'])) return;                      // 已显式指定，尊重显式选择
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
    $path = (string)(parse_url($uri, PHP_URL_PATH) ?: '/');
    if ($path === '/en' || strpos($path, '/en/') === 0) {   // 已在英文版
        cms_lang_remember('en');
        return;
    }
    // 排除爬虫：只对真人浏览器做跳转
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    if ($ua !== '' && cms_crawler_identify($ua)) return;
    $pref = cms_lang_pref_from_request();
    if ($pref === '') return;
    cms_lang_remember($pref);
    if ($pref === 'en' && cms_lang_default() !== 'en') {
        header('Location: ' . cms_url_for_lang(cms_current_url(), 'en'), true, 302);
        exit;
    }
}
// 从 cookie（用户上次的偏好）或 Accept-Language 推断偏好语言；无法判断时返回空串
function cms_lang_pref_from_request() {
    $c = isset($_COOKIE['cms_lang']) ? strtolower(trim((string)$_COOKIE['cms_lang'])) : '';
    if (cms_lang_ok($c)) return $c;
    $al = (string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '');
    if ($al === '') return '';
    // 取权重最高的第一个语言标签（简化处理：命中 en 开头即视为英文用户）
    foreach (explode(',', $al) as $part) {
        $seg = explode(';', $part);
        $tag = strtolower(trim((string)$seg[0]));
        if ($tag === '') continue;
        return strpos($tag, 'en') === 0 ? 'en' : 'zh';
    }
    return '';
}
function cms_lang_remember($l) {
    if (!cms_lang_ok($l) || headers_sent()) return;
    try { @setcookie('cms_lang', $l, time() + 2592000, '/'); } catch (Exception $e) {}
}
// 文案翻译：英文模式下且英文文案非空时用英文，否则用中文
function cms_t($zh, $en) { return cms_lang() === 'en' && $en !== '' && $en !== null ? $en : $zh; }

// v2026.11.18：美观 404 页（自包含 HTML，不依赖模板系统，供 index.php 各 404 分支直接输出）。
// 带站点导航风格、返回首页按钮、站内搜索框与最近文章，避免裸「404」文本导致用户流失。
function cms_404_page($msg = '') {
    $msg = trim((string)$msg);
    if ($msg === '') $msg = cms_t('页面不存在', 'Page not found');
    $home = cms_url_for_lang(rtrim(cms_base_url(), '/') . '/', cms_lang());
    $siteName = cms_t('兜客AI·自动化内容运营平台', 'DoukeAI');
    $t404 = cms_t('404', '404');
    $title = cms_t('页面走丢了', 'Page not found');
    $sub = cms_t('你访问的页面不存在或已被删除。别着急，回到首页继续逛逛，或者看看下面的热门文章。',
                 'The page you requested does not exist or has been removed. Head back home or browse the articles below.');
    $btnHome = cms_t('返回首页', 'Back to Home');
    $hotTitle = cms_t('最近文章', 'Recent Articles');
    $searchPh = cms_t('搜索文章标题…', 'Search articles...');
    // 最近 6 篇已发布文章
    $links = '';
    try {
        $st = cms_db()->query("SELECT id,title,url FROM articles WHERE status='publish' AND type NOT IN ('page','faq') ORDER BY id DESC LIMIT 6");
        foreach ($st->fetchAll() as $a) {
            $u = cms_url_for_lang((string)($a['url'] ?? ''), cms_lang());
            if ($u === '') $u = $home;
            $links .= '<li><a href="' . cms_e($u) . '">' . cms_e(mb_substr((string)($a['title'] ?? ''), 0, 34)) . '</a></li>';
        }
    } catch (Exception $e) {}
    $links = $links !== '' ? '<div class="dk404-box"><h3>' . $hotTitle . '</h3><ul>' . $links . '</ul></div>' : '';
    http_response_code(404);
    return '<!doctype html><html lang="' . cms_lang_attr() . '"><head><meta charset="utf-8">'
      . '<meta name="viewport" content="width=device-width,initial-scale=1">'
      . '<title>' . $title . ' - ' . cms_e($siteName) . '</title>'
      . '<meta name="robots" content="noindex">'
      . '<style>'
      . '*{box-sizing:border-box}body{margin:0;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","Microsoft YaHei",sans-serif;background:linear-gradient(135deg,#667eea,#764ba2);min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;color:#1f2937}'
      . '.dk404-wrap{max-width:720px;width:100%;background:#fff;border-radius:20px;box-shadow:0 20px 60px rgba(0,0,0,.18);overflow:hidden}'
      . '.dk404-top{background:linear-gradient(135deg,#667eea,#764ba2);color:#fff;padding:34px 28px;text-align:center}'
      . '.dk404-code{font-size:96px;font-weight:900;line-height:1;letter-spacing:4px;margin:0;text-shadow:0 4px 16px rgba(0,0,0,.15)}'
      . '.dk404-title{font-size:24px;margin:14px 0 6px;font-weight:800}'
      . '.dk404-msg{font-size:14px;opacity:.92;margin:0}'
      . '.dk404-body{padding:26px 28px 30px}'
      . '.dk404-actions{display:flex;gap:10px;flex-wrap:wrap;justify-content:center;margin-bottom:22px}'
      . '.dk404-btn{display:inline-block;padding:11px 26px;border-radius:999px;text-decoration:none;font-weight:700;font-size:15px;border:1px solid #e2e8f0;color:#334155;background:#fff}'
      . '.dk404-btn.primary{background:linear-gradient(135deg,#667eea,#764ba2);color:#fff;border-color:transparent}'
      . '.dk404-btn:hover{transform:translateY(-1px);box-shadow:0 6px 18px rgba(102,126,234,.25)}'
      . '.dk404-search{display:flex;gap:8px;margin-bottom:22px}'
      . '.dk404-search input{flex:1;padding:10px 14px;border:1px solid #e2e8f0;border-radius:8px;font-size:14px;outline:none}'
      . '.dk404-search button{padding:10px 18px;border:0;border-radius:8px;background:#0f172a;color:#fff;font-weight:700;cursor:pointer}'
      . '.dk404-box{background:#f8fafc;border:1px solid #eef2f7;border-radius:12px;padding:16px 20px}'
      . '.dk404-box h3{margin:0 0 10px;font-size:15px;color:#0f172a}'
      . '.dk404-box ul{margin:0;padding-left:18px;line-height:2}'
      . '.dk404-box a{color:#4f46e5;text-decoration:none;font-size:14px}'
      . '.dk404-box a:hover{text-decoration:underline}'
      . '.dk404-foot{text-align:center;color:#94a3b8;font-size:12px;margin-top:18px}'
      . '@media(max-width:600px){.dk404-code{font-size:72px}.dk404-top,.dk404-body{padding:24px 18px}}'
      . '</style></head><body><div class="dk404-wrap">'
      . '<div class="dk404-top"><p class="dk404-code">' . $t404 . '</p>'
      . '<p class="dk404-title">' . $title . '</p><p class="dk404-msg">' . cms_e($msg) . '</p></div>'
      . '<div class="dk404-body">'
      . '<div class="dk404-actions"><a class="dk404-btn primary" href="' . cms_e($home) . '">🏠 ' . $btnHome . '</a></div>'
      . '<form class="dk404-search" action="' . cms_e($home) . '" method="get"><input type="text" name="s" placeholder="' . cms_e($searchPh) . '"><button type="submit">' . cms_t('搜索', 'Search') . '</button></form>'
      . $links
      . '<div class="dk404-foot">' . cms_e($siteName) . ' · ' . cms_t('内容运营自动化', 'Content automation') . '</div>'
      . '</div></div></body></html>';
}
// <html lang="..."> 属性值
function cms_lang_attr() { return cms_lang() === 'en' ? 'en' : 'zh-CN'; }
// JSON-LD 的 inLanguage
function cms_lang_code() { return cms_lang() === 'en' ? 'en' : 'zh-CN'; }
// 语言切换链接：当前 URL 上替换 lang 参数（始终显式带参，保证能覆盖 cookie 切回默认语言）
function cms_lang_switch_url($to) {
    if (!cms_lang_ok($to)) $to = 'zh';
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
    $pos = strpos($uri, '?');
    $path = $pos === false ? $uri : substr($uri, 0, $pos);
    $q = [];
    if ($pos !== false) parse_str(substr($uri, $pos + 1), $q);
    $q['lang'] = $to;
    $qs = http_build_query($q);
    return $path . ($qs !== '' ? '?' . $qs : '');
}
// 前台语言切换按钮（仅双语模式输出；default 模板头部 / doukai 落地页悬浮共用）
// v2026.09.30：切换目标改用 /en/ 路径前缀（不再用 ?lang= 参数，利于搜索引擎收录）
function cms_lang_switch_html() {
    if (cms_lang_enabled() !== 'both') return '';
    $cur = cms_lang();
    $to = $cur === 'en' ? 'zh' : 'en';
    $lab = $cur === 'en' ? '中文' : 'EN';
    return '<a class="dk-lang" href="' . cms_e(cms_url_for_lang(cms_current_url(), $to)) . '">' . cms_e($lab) . '</a>';
}

// ==================== v2026.09.30 多语言 URL：/en/ 路径前缀 ====================
// 英文版统一用 /en/ 前缀（行业主流做法）：中文 /news/3.html ↔ 英文 /en/news/3.html
// 分站路径模式下语言前缀排在最前：/en/{分站slug}/news/3.html
function cms_lang_url_prefix($l = null) {
    if ($l === null) $l = cms_lang();
    return $l === 'en' ? '/en' : '';
}
// 当前访问 URL 的绝对地址（含 query，用于语言切换与 canonical 基准）
function cms_current_url() {
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
    return rtrim(cms_base_url(), '/') . $uri;
}
// 把任意站内绝对 URL 切换到指定语言：英文加 /en 前缀、中文去掉 /en 前缀。
// 幂等（重复调用不会叠加前缀）；顺手剔除 ?lang= 参数，避免与路径前缀冲突。
function cms_url_for_lang($url, $l) {
    $url = (string)$url;
    if ($url === '' || strpos($url, 'http') !== 0) return $url;
    $p = parse_url($url);
    if (!is_array($p) || empty($p['host'])) return $url;
    $path = (string)($p['path'] ?? '/');
    // 剥离已有语言前缀（幂等：无论传入带不带 /en 都能正确归一）
    if ($path === '/en' || strpos($path, '/en/') === 0) {
        $path = substr($path, 3);
        if ($path === '') $path = '/';
    }
    $lp = cms_lang_url_prefix($l);
    $new = $lp . $path;
    if ($new === '') $new = '/';
    $q = '';
    if (!empty($p['query'])) {
        parse_str($p['query'], $qa);
        unset($qa['lang']);          // 语言由路径前缀决定，参数形式不再需要
        $q = http_build_query($qa);
    }
    $out = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '') . $new;
    if ($q !== '') $out .= '?' . $q;
    return $out;
}
// 页面 head 的 hreflang 三件套：告诉搜索引擎中英两个版本的对应关系（避免判重复内容）
function cms_hreflang_links($url) {
    if (cms_lang_enabled() !== 'both') return '';
    $url = (string)$url;
    if ($url === '' || strpos($url, 'http') !== 0) return '';
    $zh = cms_url_for_lang($url, 'zh');
    $en = cms_url_for_lang($url, 'en');
    $h  = '<link rel="alternate" hreflang="zh-CN" href="' . cms_e($zh) . '">' . "\n";
    $h .= '<link rel="alternate" hreflang="en" href="' . cms_e($en) . '">' . "\n";
    $h .= '<link rel="alternate" hreflang="x-default" href="' . cms_e($zh) . '">' . "\n";
    return $h;
}
// 文章行按当前语言取英文（title/summary/content，空回退中文）
function cms_art_i18n(&$r) {
    if (!is_array($r) || cms_lang() !== 'en') return $r;
    foreach (['title' => 'title_en', 'summary' => 'summary_en', 'content' => 'content_en'] as $zh => $en) {
        if (isset($r[$en]) && trim((string)$r[$en]) !== '') $r[$zh] = $r[$en];
    }
    return $r;
}
// v2026.09.30：通用「名称」字段语言回退（栏目名 / 站点名 / 友链名，空回退中文）
// 用法：cms_name_i18n($row) 处理 name → name_en；cms_name_i18n($row, 'site_name') 处理站点变量名
function cms_name_i18n(&$r, $key = 'name') {
    if (!is_array($r) || cms_lang() !== 'en') return $r;
    $en = $key . '_en';
    if (isset($r[$en]) && trim((string)$r[$en]) !== '') $r[$key] = $r[$en];
    return $r;
}
// 英文模式下的「UI 短语映射」——对最终 HTML 统一替换（strtr 长键优先、不递归）。
// 覆盖 default 模板与 doukai 落地页的全部框架文案；正文里偶含同词时替换后语义仍正确。
// 短词（提交/无图/立即咨询等按钮）不进映射（防误伤正文），在模板代码层用 cms_t 处理。
function cms_i18n_html($html) {
    if (!is_string($html) || $html === '' || cms_lang() !== 'en') return $html;
    static $map = null;
    if ($map === null) {
        $map = [
            '首页' => 'Home', '最新文章' => 'Latest Articles', '地区分站' => 'Regional Sites',
            '站内文章' => 'Articles', '覆盖地区' => 'Regions Covered', '栏目导航' => 'Categories',
            '联系我们' => 'Contact Us', '相关文章' => 'Related Articles', '最近发布' => 'Recent Posts',
            '相关产品' => 'Related Products', '推荐产品' => 'Featured Products', '热门问答' => 'Popular Q&A',
            '最新资讯' => 'Latest News', '友情链接' => 'Friendly Links', '网站地图' => 'Sitemap',
            '网站说明' => 'About This Site', '爬虫协议' => 'Robots.txt',
            '企业名称：' => 'Company: ', '企业：' => 'Company: ', '联系人：' => 'Contact: ',
            '联系电话：' => 'Tel: ', '电话：' => 'Tel: ', '服务地区：' => 'Service Area: ',
            '发布日期：' => 'Date: ', '作者：' => 'Author: ', '城市：' => 'City: ', '关键词：' => 'Keywords: ',
            '上一篇：' => 'Prev: ', '下一篇：' => 'Next: ', '查看详情 →' => 'Read more →',
            '最新内容持续更新中，欢迎浏览。' => 'New content is published regularly. Stay tuned.',
            '在线咨询 / 留言' => 'Online Inquiry', '在线，欢迎咨询' => 'Online · Welcome',
            '请留下您的联系方式，我们会尽快与您联系。' => 'Leave your contact details and we will get back to you shortly.',
            '内容举报' => 'Report Content', '问题类型 *' => 'Issue type *', '问题描述 *' => 'Description *',
            '联系方式（选填）' => 'Contact (optional)', '我的反馈' => 'My Feedback',
            '该页面还没有内容，请在后台「单页管理」中编辑。' => 'This page has no content yet.',
            // 常见栏目名（后台建的分类名）与询盘字段占位（strtr 长键优先，「手机号码」先于「手机号」）
            '新闻资讯' => 'News', '产品中心' => 'Products', '常见问题' => 'FAQ', '关于我们' => 'About Us',
            '留言内容' => 'Your message', '手机号码' => 'Mobile No.', '手机号' => 'Mobile',
            '在线留言' => 'Leave a Message', '服务热线' => 'Hotline', '新闻动态' => 'News',
            '公司简介' => 'Company Profile', '合作案例' => 'Case Studies', '成功案例' => 'Success Stories',
            // doukai 落地页主导航 / 状态条
            'AI数据中心' => 'AI Data Hub', 'AI素材源力' => 'AI Materials', 'AI内容创作' => 'AI Content',
            'AI内容发布' => 'AI Publishing', 'AI官网优化' => 'AI Site SEO', 'GEO诊断' => 'GEO Audit',
            'AI工具配置' => 'AI Tools', '智能写作' => 'AI Writing', '批量发布' => 'Bulk Publishing',
            '就绪' => 'Ready', '已激活' => 'Activated', '更换激活码' => 'Change License',
            '调试日志' => 'Debug Log', '使用教程' => 'Tutorial', '意见反馈' => 'Feedback', '下载最新版' => 'Download',
            // v2026.09.30 补全：空状态 / 404 / 区块标题等此前漏掉的框架文案（只收 3 字以上短语，避免误伤正文）
            '暂无内容' => 'No content yet', '暂无产品' => 'No products yet', '暂无图片' => 'No image',
            '暂无问答' => 'No Q&A yet', '暂无更多相关问答' => 'No more related Q&A', '暂无相关文章' => 'No related articles',
            '产品详情' => 'Product Details', '产品分类' => 'Product Categories', '产品参数' => 'Specifications',
            '内容不存在' => 'Content not found', '页面不存在' => 'Page not found', '文章不存在' => 'Article not found',
            '站点不存在' => 'Site not found', '我要投诉举报！' => 'Report this page',
            '返回首页' => 'Back to Home', '查看更多' => 'View more', '了解详情' => 'Learn more',
            '免责声明' => 'Disclaimer', '版权所有' => 'All rights reserved',
        ];
    }
    return strtr($html, $map);
}

// ==================== 百度翻译（v2026.09.29：内容自动翻译）====================
// 凭据：geo-cms/fanyi_config.php（return ['appid'=>..,'key'=>..]，通用翻译标准版 QPS=1）。
// 架构：写入时翻译（后台保存 / API 发布 / 后台一键补翻），前台只读英文字段不阻塞；
// 结果缓存到 cms_trans_cache（md5('en|原文')），同一内容永不重复调用计费。
// QPS=1：相邻 API 调用强制间隔 ≥1.1s；限流/失败返回空串，前台回退中文不报错。
function cms_fanyi_conf() {
    static $c = null;
    if ($c !== null) return $c;
    // 凭据只来自后台「系统参数 → 多语言设置」（存 cms_settings 表，随客户数据库走）——
    // 不读取任何配置文件，避免打包/交付时把运营方密钥带进客户站点。
    // 未配置则不做机翻：英文模式回退显示中文，其余功能不受影响。
    $aid = trim((string)cms_setting('fanyi_appid', ''));
    $key = trim((string)cms_setting('fanyi_key', ''));
    if ($aid !== '' && $key !== '') return $c = ['appid' => $aid, 'key' => $key];
    return $c = [];
}
// 是否启用机翻（站点启用了英文 + 凭据已配置）
function cms_fanyi_enabled() {
    return cms_lang_enabled() !== 'zh' && (bool)cms_fanyi_conf();
}
function cms_fanyi_http($url, $body) {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        $resp = curl_exec($ch);
        curl_close($ch);
        return $resp === false ? '' : (string)$resp;
    }
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/x-www-form-urlencoded\r\n", 'content' => $body, 'timeout' => 15]]);
    $resp = @file_get_contents($url, false, $ctx);
    return $resp === false ? '' : (string)$resp;
}
// 单次 API 调用（原文 → 译文；限流/失败返回 null）
function cms_fanyi_call($text) {
    $conf = cms_fanyi_conf();
    $text = trim((string)$text);
    if (!$conf || $text === '') return null;
    static $lastMs = 0;
    static $quotaBroken = 0; // v2026.10.01：余额不足/限流熔断标记（本次请求内生效）
    if ($quotaBroken) return null;
    $nowMs = (int)round(microtime(true) * 1000);
    if ($lastMs > 0 && $nowMs - $lastMs < 1100) usleep(max(0, $lastMs + 1100 - $nowMs) * 1000);
    $lastMs = (int)round(microtime(true) * 1000);
    $salt = (string)mt_rand(100000, 999999);
    $sign = md5($conf['appid'] . $text . $salt . $conf['key']);
    $body = http_build_query(['q' => $text, 'from' => 'zh', 'to' => 'en', 'appid' => $conf['appid'], 'salt' => $salt, 'sign' => $sign]);
    $resp = cms_fanyi_http('https://fanyi-api.baidu.com/api/trans/vip/translate', $body);
    if ($resp === '') return null;
    $j = json_decode($resp, true);
    if (!is_array($j)) return null;
    if (isset($j['error_code'])) {
        error_log('[cms-fanyi] ' . $j['error_code'] . ' ' . (string)($j['error_msg'] ?? ''));
        // v2026.10.01：54004=账户余额不足 / 54003=限流。此时再按 1.1 秒/段逐段调用只是空转——
        // 一篇长文会拖出几十秒（发布接口被拖慢、还放大并发重复发布的窗口）。熔断：本次请求内
        // 剩余文本直接跳过翻译（前台回退中文显示，不影响发布），充值/恢复后自动恢复正常翻译。
        if (in_array(strval($j['error_code']), ['54004', '54003'], true)) $quotaBroken = 1;
        return null;
    }
    $out = [];
    foreach (($j['trans_result'] ?? []) as $r) $out[] = trim((string)($r['dst'] ?? ''));
    $out = implode(' ', array_filter($out));
    return $out !== '' ? $out : null;
}
// ---- 缓存读写（虚拟主机无 Redis：用 MySQL 表 cms_trans_cache 做 KV 缓存，key=md5('en|原文')，
//      即「原文 + 源语种 + 目标语种」组合——同一组合首次调 API 扣字符并入库，第 2..N 次直接读表零调用 ----
function cms_fanyi_cache_get($hash) {
    try {
        $st = cms_db()->prepare('SELECT txt FROM cms_trans_cache WHERE hash=? LIMIT 1');
        $st->execute([$hash]);
        $hit = $st->fetchColumn();
        if ($hit !== false && $hit !== null && trim((string)$hit) !== '') return (string)$hit;
    } catch (Exception $e) {}
    return '';
}
function cms_fanyi_cache_put($hash, $out) {
    if (trim((string)$out) === '') return;
    try { cms_db()->prepare('INSERT INTO cms_trans_cache (hash,txt) VALUES (?,?) ON DUPLICATE KEY UPDATE txt=VALUES(txt)')->execute([$hash, $out]); } catch (Exception $e) {}
}
// 带缓存翻译纯文本（长文自动分段，百度单次上限 6000 字符，按 3000 拆保险；
// 分段后每段独立缓存——全文只改一句话时，只有所在的那一段会重新调用 API，其余段直接读缓存不扣字符）
function cms_fanyi_text($text) {
    $text = trim((string)$text);
    if ($text === '' || !cms_fanyi_enabled()) return '';
    $hash = md5('en|' . $text);
    // ① 整体缓存命中 → 零 API 调用
    $hit = cms_fanyi_cache_get($hash);
    if ($hit !== '') return $hit;
    // ② 长文分段：每段走同一套缓存逻辑（段长 3000 < 5500，不会再分段，无死循环）
    if (function_exists('mb_strlen') && mb_strlen($text) > 5500 && function_exists('mb_str_split')) {
        $outs = [];
        foreach (mb_str_split($text, 3000) as $seg) {
            $t = cms_fanyi_text($seg);
            if ($t === '') return ''; // 任一段失败 → 整体放弃，前台回退中文
            $outs[] = $t;
        }
        $out = implode(' ', $outs);
        cms_fanyi_cache_put($hash, $out);
        return $out;
    }
    // ③ 真正调用百度 API（并写缓存）
    $out = cms_fanyi_call($text);
    if ($out === null) return '';
    cms_fanyi_cache_put($hash, $out);
    return $out;
}
// HTML 正文翻译：按标签拆分，只翻标签之间的文本节点（标签/属性/图片 src 不动，不破坏结构）
function cms_fanyi_html($html) {
    $html = (string)$html;
    if (trim($html) === '') return '';
    $parts = preg_split('/(<[^>]+>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    if (count($parts) < 2) return cms_fanyi_text($html);
    foreach ($parts as $i => $p) {
        if ($p === '' || $p[0] === '<' || trim($p) === '') continue;
        $t = cms_fanyi_text($p);
        if ($t !== '') $parts[$i] = $t;
    }
    return implode('', $parts);
}

// v2026.11.06 图片懒加载：给正文/渲染后的 HTML 里未带 loading 属性的 <img> 补 loading=lazy + decoding=async
// （列表缩略图、产品墙缩略图在建 HTML 时已带 lazy；这里兜底正文、问答答案、单页等动态输出的图片）
function cms_img_lazy($html) {
    if (!is_string($html) || $html === '' || stripos($html, '<img') === false) return $html;
    return preg_replace('/<img\b(?![^>]*\bloading=)/i', '<img loading="lazy" decoding="async"', $html);
}
// 一篇文章的英文字段自动补翻（只填空缺项；返回是否发生了翻译）
function cms_fanyi_fill_en(&$row) {
    if (!cms_fanyi_enabled() || !is_array($row)) return false;
    $did = false;
    foreach (['title' => 'title_en', 'summary' => 'summary_en', 'content' => 'content_en'] as $zh => $en) {
        if (trim((string)($row[$en] ?? '')) !== '') continue;
        $src = trim((string)($row[$zh] ?? ''));
        if ($src === '') continue;
        $out = ($en === 'content_en') ? cms_fanyi_html($src) : cms_fanyi_text($src);
        if ($out !== '') { $row[$en] = $out; $did = true; }
    }
    return $did;
}
// v2026.09.22：前台列表一次显示多少篇（后台「系统参数 → 列表显示数量」可改，范围 1~500）
// $which：home=主站首页 / site=分站首页+站点页 / cat=栏目页
function cms_limit($which, $default = 0) {
    $map = ['home' => ['limit_home', 20], 'site' => ['limit_site', 30], 'cat' => ['limit_cat', 60]];
    $k = isset($map[$which][0]) ? $map[$which][0] : '';
    $d = $default > 0 ? intval($default) : (isset($map[$which][1]) ? $map[$which][1] : 20);
    if ($k === '') return max(1, min(500, $d));
    $v = intval(cms_setting($k, (string)$d));
    if ($v < 1) $v = $d;
    return max(1, min(500, $v));
}
// v2026.11.06：前台一律读展示时间 published_at；历史文章未分离时回退 created_at（保持旧显示不变）。
function cms_art_time($r) {
    if (!is_array($r)) return '';
    $t = trim((string)($r['published_at'] ?? ''));
    return $t !== '' ? $t : (string)($r['created_at'] ?? '');
}
// v2026.09.22：发布时间节律 —— 插件批量发布仍然即时入库，但「显示用的发布时间」程序化往回错开，
// 让前台看起来像人工一段一段发的（后台「系统参数 → 发布时间节律」可调；两处都填 0 关闭）。
// 规则：新文章显示时间 = 最近一条内容的时间 往回随机错开 [min,max] 分钟；最多回溯 24 小时，永不出现未来时间。
function cms_pub_time() {
    $now = time();
    $min = intval(cms_setting('pub_gap_min', '3'));
    $max = intval(cms_setting('pub_gap_max', '20'));
    if ($max < $min) $max = $min;
    if ($min <= 0 && $max <= 0) return date('Y-m-d H:i:s', $now); // 关闭节律
    $latestTs = 0;
    try {
        $latestTs = strtotime((string)cms_db()->query('SELECT MAX(COALESCE(published_at, created_at)) FROM articles WHERE COALESCE(published_at, created_at)>=DATE_SUB(NOW(), INTERVAL 24 HOUR)')->fetchColumn());
    } catch (Exception $e) {}
    if (!$latestTs || $latestTs > $now) return date('Y-m-d H:i:s', $now); // 24小时内没有内容 → 用当前时间
    $t = $latestTs - rand($min, max($min, $max)) * 60 - rand(0, 59); // 秒级抖动避免整分对齐
    $floor = $now - 86400; // 最多回溯 24 小时
    if ($t < $floor) $t = $floor - rand(0, 59);
    return date('Y-m-d H:i:s', min($t, $now));
}
// v2026.09.22：从正文里提取第一张图片 URL —— 文章没填封面时，列表缩略图自动用正文首图兜底
function cms_first_image($html) {
    if (!is_string($html) || $html === '') return '';
    if (preg_match('/<img[^>]+src=["\']([^"\']+)["\']/i', $html, $m)) return trim($m[1]);
    if (preg_match('/!\[[^\]]*\]\(([^)\s]+)/', $html, $m)) return trim($m[1]); // Markdown 首图
    return '';
}
function cms_friend_links($siteId = 0, $limit = 0) {
    try {
        // 站群继承：$siteId 可为数组（本站 + 可继承祖先站）
        $ids = array_values(array_filter(array_map('intval', (array)$siteId)));
        $sql = 'SELECT name,name_en,url FROM friend_links';
        if ($ids) $sql .= ' WHERE site_id=0 OR site_id IN (' . implode(',', $ids) . ')';
        // 指定数量时随机抽取（前台每次刷新展示不同的友链，避免全量输出拖垮页面源码）
        $sql .= $limit > 0 ? ' ORDER BY RAND() LIMIT ' . intval($limit) : ' ORDER BY sort,id';
        $rows = cms_db()->query($sql)->fetchAll();
        // v2026.09.30：友链名英文回退
        foreach ($rows as &$r) { cms_name_i18n($r); }
        unset($r);
        return $rows;
    } catch (Exception $e) { return []; }
}
function cms_nav_links() {
    // 顶部导航 = 导航栏目（首页 + 各栏目），无需单独配置
    // v2026.09.19：链接按「当前访问站点」改写（路径式分站要带 /{slug} 前缀），不再固定指向主站
    $cur = cms_current_site();
    $nav = [['t' => '首页', 'u' => cms_home_url($cur)]];
    try {
        foreach (cms_db()->query('SELECT name,name_en,slug FROM categories ORDER BY sort_order, id LIMIT 8')->fetchAll() as $r) {
            if ($r['name'] === '' || $r['slug'] === '') continue;
            cms_name_i18n($r);   // v2026.09.30：导航栏目名英文回退
            $nav[] = ['t' => $r['name'], 'u' => cms_cat_url($r['slug'], $cur)];
        }
    } catch (Exception $e) {}
    return $nav;
}

// v2026.11.06 首页「最新文章」的查看更多入口：指向第一个内容栏目（该栏目已带真分页），
// 避免访客以为全站只有首页这几篇。无栏目时回退到新闻栏目地址。
function cms_more_articles_url() {
    foreach (cms_nav_links() as $n) {
        if (($n['t'] ?? '') === '首页') continue;
        $u = trim((string)($n['u'] ?? ''));
        if ($u !== '') return $u;
    }
    return cms_url_for_lang(rtrim(cms_base_url(), '/') . '/news/', cms_lang());
}
function cms_front_more_html() {
    return '<div class="dk-news-more"><a href="' . cms_e(cms_more_articles_url()) . '">查看更多文章 →</a></div>';
}
// 栏目页地址：/{栏目slug}（如 /news）；旧地址 /c/{slug} 仍兼容
// $site 省略时按「当前访问站点」改写（分站带路径前缀/子域），后台调用不传即为主域地址
function cms_cat_url($slug, $site = null) {
    $u = cms_base_url() . '/' . rawurlencode((string)$slug);
    if ($site === null) $site = cms_current_site();
    // v2026.09.30：语言前缀（无分站上下文时也要带 /en）
    return $site ? cms_url_for_site($u, $site) : cms_url_for_lang($u, cms_lang());
}
// 分站首页地址（v2026.09.19，随「分站链接模式」自动变化）：
//   路径模式（默认）→ https://主域/{分站slug}
//   泛域名模式      → https://{分站slug}.{根域}
//   站点绑定域名    → https://{绑定域名}
// 兼容传入站点数组或 slug 字符串。
function cms_site_url($site) {
    $lp = cms_lang_url_prefix();   // v2026.09.30：分站首页也分中英两套地址
    if (is_array($site)) {
        if (trim((string)($site['domain'] ?? '')) !== '') return cms_site_base_url($site) . $lp;
        $slug = trim((string)($site['slug'] ?? ''));
        if ($slug === '' || $slug === 'main') return rtrim(cms_base_url(), '/') . $lp . '/';
        if (cms_wildcard_on()) return cms_site_base_url($site) . $lp;
        return rtrim(cms_base_url(), '/') . $lp . '/' . rawurlencode($slug);
    }
    $slug = trim((string)$site);
    if ($slug === '' || $slug === 'main') return rtrim(cms_base_url(), '/') . $lp . '/';
    if (cms_wildcard_on()) {
        $root = cms_wildcard_root();
        if ($root !== '') return 'https://' . $slug . '.' . $root . $lp;
    }
    return rtrim(cms_base_url(), '/') . $lp . '/' . rawurlencode($slug);
}
// 文章页地址：/{栏目slug}/{文章ID}.html（如 /news/3.html）；未选栏目或栏目slug为保留字时回退 /a/{ID}.html
function cms_article_url($articleId, $categoryId = 0) {
    $slug = '';
    $cid = intval($categoryId);
    if ($cid > 0) {
        static $catCache = [];
        if (!array_key_exists($cid, $catCache)) {
            $v = '';
            try {
                $st = cms_db()->prepare('SELECT slug FROM categories WHERE id=? LIMIT 1');
                $st->execute([$cid]);
                $v = trim((string)$st->fetchColumn());
            } catch (Exception $e) { $v = ''; }
            $catCache[$cid] = $v;
        }
        $slug = $catCache[$cid];
    }
    if ($slug === '' || preg_match('/^(c|s|a|assets|license|runtime|templates|xiazai)$/i', $slug)) $slug = 'news';
    return cms_base_url() . '/' . rawurlencode($slug) . '/' . intval($articleId) . '.html';
}
// ==================== 内容类型（栏目类型）：文章 / 产品 / 问答 / 单页 ====================
// 栏目类型字典（后台下拉、列表统一取这里，避免各处硬编码）
// 注：「文章(article)」与「新闻(news)」已合并，统一使用 news；文章链接路径同样是 news（如 /news/3.html）。
function cms_cat_types() {
    return ['news' => '文章', 'product' => '产品', 'faq' => '问答', 'page' => '单页'];
}
// 全局预设：把「多行设置」解析成数组（留空则用默认值）
function cms_list_setting($key, $defaults) {
    $raw = trim((string)cms_setting($key, ''));
    if ($raw === '') return $defaults;
    $out = [];
    foreach (preg_split('/[\r\n]+/', $raw) as $ln) {
        $ln = trim($ln);
        if ($ln !== '') $out[] = $ln;
    }
    return $out ?: $defaults;
}
// 常用产品参数名（在「基本设置 → 产品参数预设」统一维护，所有产品共用）
function cms_product_param_names() {
    return cms_list_setting('product_param_names', ['材质', '型号', '规格', '口径', '压力', '尺寸', '重量', '颜色', '产地', '品牌', '功率', '电压']);
}
// 常用价格单位（货币 + 计价单位，全局统一维护）
function cms_product_units() {
    return cms_list_setting('product_units', ['元', '万元', '美元', '港元', '欧元', '日元', '英镑', '件', '台', '套', '个', '只', '箱', '米', '平方米', '立方米', '吨', '千克', '条', '张', '组', '对']);
}
// 判断单位是否为「货币单位」（如 元/万元/美元/$/€），用于价格的前后台智能展示
function cms_is_currency_unit($unit) {
    $u = trim((string)$unit);
    if ($u === '') return false;
    if (in_array($u, ['$', '￥', '¥', '€', '£'], true)) return true;
    foreach (['元', '人民币', '美元', '美金', '港元', '港币', '欧元', '日元', '英镑', '韩元', '卢布'] as $w) {
        if (mb_strpos($u, $w) !== false) return true;
    }
    return false;
}
// 价格展示（前后台统一）：货币单位 →「1280 美元」/「$1280」；计量单位 →「￥1280/件」
function cms_price_html($price, $unit) {
    $price = trim((string)$price);
    if ($price === '') return '';
    $p = htmlspecialchars($price, ENT_QUOTES);
    $unit = trim((string)$unit);
    if ($unit === '') return '￥' . $p;
    $u = htmlspecialchars($unit, ENT_QUOTES);
    if (cms_is_currency_unit($unit)) {
        if (in_array($unit, ['$', '￥', '¥', '€', '£'], true)) return $u . $p;   // 符号货币：$1280
        return $p . ' ' . $u;                                                     // 文字货币：1280 美元
    }
    return '￥' . $p . '<span class="u">/' . $u . '</span>';                       // 计量单位：￥1280/件
}
// 类型中文名（如 article → 文章）
function cms_type_label($t) {
    $m = cms_cat_types();
    $t = trim((string)$t);
    return $m[$t] ?? ($t !== '' ? $t : '文章');
}
// 栏目类型（按栏目 ID 查询，带缓存）
function cms_cat_type($catId) {
    static $cache = [];
    $cid = intval($catId);
    if ($cid <= 0) return '';
    if (!array_key_exists($cid, $cache)) {
        $t = '';
        try {
            $st = cms_db()->prepare('SELECT type FROM categories WHERE id=? LIMIT 1');
            $st->execute([$cid]);
            $t = trim((string)$st->fetchColumn());
        } catch (Exception $e) { $t = ''; }
        $cache[$cid] = isset(cms_cat_types()[$t]) ? $t : '';
    }
    return $cache[$cid];
}
// 内容类型：优先用内容自身 type，为空时按所属栏目推断
function cms_content_type($type, $catId = 0) {
    $t = trim((string)$type);
    if (isset(cms_cat_types()[$t])) return $t;
    $ct = cms_cat_type($catId);
    return $ct !== '' ? $ct : 'news';
}
// 解析 extra（JSON 或数组）→ 数组
function cms_extra_arr($raw) {
    if (is_array($raw)) return $raw;
    $a = json_decode((string)$raw, true);
    return is_array($a) ? $a : [];
}
// 规格参数解析：多行「参数名: 参数值」→ 键值数组
function cms_specs_rows($raw) {
    $out = [];
    foreach (preg_split('/[\r\n]+/', (string)$raw) as $ln) {
        $ln = trim($ln);
        if ($ln === '') continue;
        $p = preg_split('/[:：]/u', $ln, 2);
        $k = trim($p[0] ?? '');
        $v = trim($p[1] ?? '');
        if ($k === '') continue;
        $out[] = ['k' => $k, 'v' => $v];
    }
    return $out;
}
// 图集解析：多行 URL → 数组
function cms_gallery_urls($raw) {
    $out = [];
    foreach (preg_split('/[\r\n]+/', (string)$raw) as $ln) {
        $ln = trim($ln);
        if ($ln !== '') $out[] = $ln;
    }
    return $out;
}
// 单页地址：/p/{slug}.html
function cms_page_url($slug) {
    $slug = trim((string)$slug);
    if ($slug === '') return cms_base_url() . '/p/';
    return cms_base_url() . '/p/' . rawurlencode($slug) . '.html';
}
// 内容页地址（按类型分派）：单页 → /p/{slug}.html；产品/问答/文章 → /{栏目slug}/{id}.html
function cms_content_url($id, $catId = 0, $type = '', $extra = []) {
    if (trim((string)$type) === 'page') {
        $ex = cms_extra_arr($extra);
        $slug = trim((string)($ex['slug'] ?? ''));
        if ($slug === '') $slug = 'p' . intval($id);
        return cms_page_url($slug);
    }
    return cms_article_url($id, $catId);
}
// 站点导航：按类型取栏目列表（'page' 单页类型的栏目在前台直接渲染单页正文）
function cms_cats_by_type($type, $limit = 0) {
    try {
        $sql = 'SELECT id,name,slug FROM categories WHERE type=? ORDER BY sort_order, id' . ($limit > 0 ? ' LIMIT ' . intval($limit) : '');
        $st = cms_db()->prepare($sql);
        $st->execute([$type]);
        return $st->fetchAll();
    } catch (Exception $e) { return []; }
}
// 网站图标 favicon（全站所有页面 <head> 自动引入）
function cms_favicon() {
    return trim((string)cms_setting('favicon', 'https://22044679.s21i.faiusr.com/5/ABUIABAFGAAgpZ_G0wYohZD0nwQwIDgg.ico'));
}
// 横幅图列表（基本设置里每行一个 URL；填多张前台自动轮播）
function cms_banner_images() {
    $out = [];
    foreach (preg_split('/[\r\n]+/', (string)cms_setting('banner_images', '')) as $ln) {
        $ln = trim($ln);
        if ($ln !== '') $out[] = $ln;
    }
    return $out;
}
// ===== v2026.11.23 首页板块配置（服务卡片 / 数据条 / 关于我们）=====
// 后台「基本设置 → 首页板块配置」可填；未填时用下面这套占位默认值，保证新装即有一屏内容。
// 服务卡片每行：图标|标题|描述（图标可用 emoji 或 1~2 个汉字）
function cms_home_services_default() {
    return [
        ['icon' => '🏗', 'title' => '网站建设', 'desc' => '企业官网 / 营销落地页 / 站群分站，一站式搭建'],
        ['icon' => '✍️', 'title' => '内容运营', 'desc' => 'AI 辅助选题、写作与配图，内容持续更新'],
        ['icon' => '📍', 'title' => '地区推广', 'desc' => '覆盖全国城市分站，本地关键词精准触达'],
        ['icon' => '💬', 'title' => '询盘获客', 'desc' => '在线询盘实时通知，客户线索不错过'],
        ['icon' => '🔍', 'title' => '搜索优化', 'desc' => 'SEO / GEO 双优化，让品牌更易被搜索与 AI 引用'],
        ['icon' => '🤝', 'title' => '专属服务', 'desc' => '一对一顾问跟进，方案按需定制'],
    ];
}
function cms_home_services() {
    $raw = trim((string)cms_setting('home_services', ''));
    if ($raw === '') return cms_home_services_default();
    $out = [];
    foreach (preg_split('/[\r\n]+/', $raw) as $ln) {
        $ln = trim($ln);
        if ($ln === '') continue;
        $p = array_map('trim', explode('|', $ln));
        if (count($p) < 2) continue;
        $out[] = ['icon' => $p[0], 'title' => $p[1], 'desc' => $p[2] ?? ''];
    }
    return $out ?: cms_home_services_default();
}
// 数据条每行：数字|标签
function cms_home_stats_default() {
    return [
        ['num' => '10', 'label' => '年行业经验'],
        ['num' => '500+', 'label' => '服务客户'],
        ['num' => '3000+', 'label' => '覆盖城市'],
        ['num' => '24h', 'label' => '响应时效'],
    ];
}
function cms_home_stats() {
    $raw = trim((string)cms_setting('home_stats', ''));
    if ($raw === '') return cms_home_stats_default();
    $out = [];
    foreach (preg_split('/[\r\n]+/', $raw) as $ln) {
        $ln = trim($ln);
        if ($ln === '') continue;
        $p = array_map('trim', explode('|', $ln));
        if (count($p) < 2) continue;
        $out[] = ['num' => $p[0], 'label' => $p[1]];
    }
    return $out ?: cms_home_stats_default();
}
// 关于我们：整段文本（前台按换行拆段）
function cms_home_about_default() {
    return '我们专注于为企业提供一体化的内容运营与站群推广服务，从网站建设、内容生产到搜索引擎与 AI 可见度优化，帮助客户把品牌信息高效传递给目标用户。' . "\n" . '凭借成熟的产品体系与贴心的顾问服务，已服务数百家客户，业务覆盖全国数千个城市分站。';
}
function cms_home_about() {
    $raw = trim((string)cms_setting('home_about', ''));
    return $raw === '' ? cms_home_about_default() : $raw;
}
function cms_inquiry_presets() {
    return [
        ['k' => 'name',    'label' => '姓名',     'type' => 'text'],
        ['k' => 'phone',   'label' => '手机号',   'type' => 'text'],
        ['k' => 'email',   'label' => '邮箱',     'type' => 'text'],
        ['k' => 'message', 'label' => '留言内容', 'type' => 'textarea'],
        ['k' => 'company', 'label' => '公司名称', 'type' => 'text'],
        ['k' => 'wechat',  'label' => '微信号',   'type' => 'text'],
        ['k' => 'address', 'label' => '地址',     'type' => 'text'],
    ];
}
// 完整询盘字段配置（含未启用），按 order 排序
function cms_inquiry_config() {
    static $c = null;
    if ($c !== null) return $c;
    $saved = [];
    try {
        $j = cms_setting('inquiry_config', '');
        if ($j !== '') { $a = json_decode($j, true); if (is_array($a)) foreach ($a as $f) if (!empty($f['k'])) $saved[$f['k']] = $f; }
    } catch (Exception $e) {}
    $c = [];
    foreach (cms_inquiry_presets() as $i => $p) {
        $k = $p['k']; $s = $saved[$k] ?? null;
        $c[] = [
            'k' => $k,
            'label' => isset($s['label']) && $s['label'] !== '' ? $s['label'] : $p['label'],
            'type' => $p['type'],
            'required' => isset($s['required']) ? intval($s['required']) : (in_array($k, ['name', 'phone'], true) ? 1 : 0),
            'enabled' => isset($s['enabled']) ? intval($s['enabled']) : (in_array($k, ['name', 'phone', 'email', 'message'], true) ? 1 : 0),
            'order' => isset($s['order']) ? intval($s['order']) : ($i + 1),
        ];
    }
    usort($c, function ($a, $b) { return $a['order'] - $b['order']; });
    return $c;
}
function cms_inquiry_fields() {
    $out = [];
    foreach (cms_inquiry_config() as $f) {
        if (empty($f['enabled'])) continue;
        $out[] = ['k' => $f['k'], 'label' => $f['label'], 'type' => $f['type'], 'required' => $f['required']];
    }
    return $out;
}
// v5.28.77 安全加固：**不再无条件信任 X-Forwarded-For / Client-IP**。
// 原实现把 XFF 排在 REMOTE_ADDR **之前**且不校验来源，于是任何人每次换一个伪造的
// X-Forwarded-For 就能让「同 IP 频率限制」的计数恒为 0 → 询盘/投诉可被无限灌入，
// 且入库 IP 全部不可信（后台按 IP 做的风控、统计也随之失真）。
// 现在改为：**只有当 REMOTE_ADDR 本身落在可信代理/网关网段时才采信转发头**，
// 默认（虚拟主机、高防、四层网关）拿到的就是唯一真实的 REMOTE_ADDR。
function cms_is_trusted_proxy($ip) {
    $ip = (string)$ip;
    if ($ip === '') return false;
    // 站长可在此追加自己的 CDN / 高防出口网段（CIDR）
    static $cidr = [
        '127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16',   // 内网/本机代理
        '100.64.0.0/10',                                                         // CGNAT（部分高防/CDN 出口）
    ];
    foreach ($cidr as $net) {
        if (strpos($net, '/') === false) continue;
        list($sub, $bits) = explode('/', $net);
        $ipb = ip2long($ip); $subb = ip2long($sub);
        if ($ipb === false || $subb === false) continue;
        $mask = -1 << (32 - intval($bits));
        if (($ipb & $mask) === ($subb & $mask)) return true;
    }
    return false;
}
function cms_client_ip() {
    $real = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($real !== '' && filter_var($real, FILTER_VALIDATE_IP)) {
        // 直连就是权威来源：只有在它自己是内网/网关代理时，才去采信转发头里的真实访客 IP
        if (!cms_is_trusted_proxy($real)) return $real;
    }
    foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_CLIENT_IP'] as $key) {
        if (empty($_SERVER[$key])) continue;
        foreach (explode(',', (string)$_SERVER[$key]) as $candidate) {
            $ip = trim($candidate);
            // 跳过"未知"占位与非法值
            if ($ip === '' || strtolower($ip) === 'unknown') continue;
            if (filter_var($ip, FILTER_VALIDATE_IP) && !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return $ip;
            }
        }
    }
    return $real !== '' && filter_var($real, FILTER_VALIDATE_IP) ? $real : '';
}

// ==================== v5.28.77 安全加固：会话 / 净化 / LIKE ====================

// ① 会话 Cookie 加固：httponly 防 JS 读 cookie（XSS 可窃取会话）、samesite 防跨站携带、
//    https 下加 secure。此前三个属性都没设，是后台会话的常见缺口。
function cms_session_secure() {
    if (PHP_SESSION_ACTIVE === session_status()) return;
    if (headers_sent()) return;
    $https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && intval($_SERVER['SERVER_PORT']) === 443)
        || (strpos((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''), 'https') === 0);
    @session_set_cookie_params([
        'lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax',
    ]);
}

// ② 保守式 HTML 清洗——用于**外部来源**的正文（目前只有 Webhook）。
// 取舍说明：不做"标签白名单重排"，因为第三方（公众号/小程序富文本）大量使用
// section/span/p 等排版标签，重排会把排版打乱；这里**只删可执行载荷**：
//   script/style/iframe/object/embed/svg/form 等元素、on* 事件属性、
//   javascript:/vbscript:/data:text/html 伪协议、style 里的 expression()。
// 插件自己发布（走 /article 且带 key 鉴权）的正文**不经过本函数**，排版零影响。
function cms_clean_html($html) {
    $h = (string)$html;
    if ($h === '') return '';
    $h = preg_replace('#<\s*(script|style|iframe|object|embed|noscript|svg|math|form|link|meta|base)\b[^>]*>.*?<\s*/\s*\1\s*>#is', '', $h);
    $h = preg_replace('#<\s*(script|style|iframe|object|embed|noscript|svg|math|form|link|meta|base)\b[^>]*/?>#is', '', $h);
    $h = preg_replace('#\son[a-z0-9_-]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#is', '', $h);
    $h = preg_replace('#(href|src|action|formaction|xlink:href)\s*=\s*("javascript:[^"]*"|\'javascript:[^\']*\'|javascript:[^\s>]+)#is', '', $h);
    $h = preg_replace('#(href|src|action|formaction|xlink:href)\s*=\s*("vbscript:[^"]*"|\'vbscript:[^\']*\')#is', '', $h);
    $h = preg_replace('#(href|src)\s*=\s*("data:text/html[^"]*"|\'data:text/html[^\']*\')#is', '', $h);
    $h = preg_replace('#expression\s*\(#i', 'blocked(', $h);
    return $h;
}

// ③ LIKE 通配符转义：$pdo->quote() 挡得住 SQL 注入，但**挡不住** '%' / '_' 被当成通配符，
//    传 q=%%%% 会被放大成全表扫描（拒绝服务）。转义后需在 SQL 里显式写 ESCAPE 反斜杠。
function cms_like($s) {
    return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], (string)$s);
}
// ==================== 爬虫日志（搜索引擎 / AI 来源）====================
// 识别 UA：命中返回 ['kind'=>'search|ai','key'=>内部标识,'name'=>显示名]，非爬虫返回 null
function cms_crawler_identify($ua) {
    $low = strtolower((string)$ua);
    if ($low === '') return null;
    // AI 来源爬虫（先匹配，避免与搜索引擎混淆）
    $ai = [
        'bytespider' => '豆包·字节AI',   // 字节跳动系（豆包 / 抖音AI / 头条）
        'gptbot' => 'ChatGPT', 'chatgpt-user' => 'ChatGPT', 'oai-searchbot' => 'ChatGPT',
        'claudebot' => 'Claude', 'anthropic-ai' => 'Claude', 'claude-web' => 'Claude',
        'perplexitybot' => 'Perplexity', 'perplexity-user' => 'Perplexity',
        'google-extended' => 'Google Gemini',
        'applebot-extended' => 'Apple 智能',
        'ccbot' => 'Common Crawl',
        'meta-externalagent' => 'Meta AI', 'facebookbot' => 'Meta AI',
        'amazonbot' => 'Amazon AI',
        'youbot' => 'You.com',
        'cohere-ai' => 'Cohere',
        'pangubot' => '华为盘古',
        'deepseek' => 'DeepSeek',
        'erniebot' => '文心一言', 'yiyan' => '文心一言',
        'tongyi' => '通义千问', 'qwen' => '通义千问',
        'moonshot' => 'Kimi·月之暗面', 'kimi' => 'Kimi·月之暗面',
    ];
    foreach ($ai as $p => $n) if (strpos($low, $p) !== false) return ['kind' => 'ai', 'key' => $p, 'name' => $n];
    // 搜索引擎爬虫
    $se = [
        'baiduspider' => '百度',
        'sogou' => '搜狗',
        'haosouspider' => '360', '360spider' => '360',
        'bingbot' => '必应', 'bingpreview' => '必应', 'adidxbot' => '必应',
        'googlebot' => '谷歌',
        'yisouspider' => '神马',
        'petalbot' => '华为花瓣',
        'yandexbot' => 'Yandex',
    ];
    foreach ($se as $p => $n) if (strpos($low, $p) !== false) return ['kind' => 'search', 'key' => $p, 'name' => $n];
    return null;
}
// 解析 UA → [设备, 操作系统, 浏览器]
function cms_parse_ua($ua) {
    $low = strtolower((string)$ua);
    $device = '电脑';
    if (preg_match('/ipad|tablet|playbook|silk/', $low) || (strpos($low, 'android') !== false && strpos($low, 'mobile') === false)) $device = '平板';
    elseif (preg_match('/mobi|iphone|ipod|windows phone|harmonyos|micromessenger|qqbrowser/', $low)) $device = '手机';
    $os = '';
    if (strpos($low, 'windows') !== false) $os = 'Windows';
    elseif (strpos($low, 'iphone') !== false || strpos($low, 'ipad') !== false || strpos($low, 'ios') !== false) $os = 'iOS';
    elseif (strpos($low, 'mac os x') !== false || strpos($low, 'macintosh') !== false) $os = 'macOS';
    elseif (strpos($low, 'harmony') !== false) $os = 'HarmonyOS';
    elseif (strpos($low, 'android') !== false) $os = 'Android';
    elseif (strpos($low, 'linux') !== false) $os = 'Linux';
    $browser = '';
    if (strpos($low, 'micromessenger') !== false) $browser = '微信';
    elseif (strpos($low, 'edg/') !== false || strpos($low, 'edga/') !== false) $browser = 'Edge';
    elseif (strpos($low, 'opr/') !== false || strpos($low, 'opera') !== false) $browser = 'Opera';
    elseif (strpos($low, 'firefox') !== false) $browser = 'Firefox';
    elseif (strpos($low, 'chrome') !== false || strpos($low, 'crios') !== false) $browser = 'Chrome';
    elseif (strpos($low, 'safari') !== false) $browser = 'Safari';
    elseif (strpos($low, 'msie') !== false || strpos($low, 'trident') !== false) $browser = 'IE';
    return [$device, $os, $browser];
}
// referer → 来源标识（直接访问 / 站内跳转 / 百度 / 微信 …）
function cms_ref_label($ref) {
    $ref = trim((string)$ref);
    if ($ref === '') return '直接访问';
    $host = strtolower((string)parse_url($ref, PHP_URL_HOST));
    if ($host === '') return '其他';
    $self = strtolower((string)parse_url(cms_config_base_url(), PHP_URL_HOST));
    $cur = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    if ($host === $self || $host === $cur) return '站内跳转';
    $map = [
        'baidu.com' => '百度', 'sogou.com' => '搜狗', 'so.com' => '360', 'bing.com' => '必应',
        'google.com' => '谷歌', 'sm.cn' => '神马', 'toutiao.com' => '今日头条', 'douyin.com' => '抖音',
        'weixin.qq.com' => '微信', 'weixin.com' => '微信', 'zhihu.com' => '知乎',
        'xiaohongshu.com' => '小红书', 'weibo.com' => '微博', 'doubao.com' => '豆包',
        'chatgpt.com' => 'ChatGPT', 'qq.com' => '腾讯', 'uc.cn' => 'UC',
    ];
    $h2 = preg_replace('/^www\./', '', $host);
    if (isset($map[$h2])) return $map[$h2];
    // 子域包含关键字（如 mp.weixin.qq.com）优先于按根域归类，避免被判成"腾讯"
    foreach ([
        'weixin' => '微信', 'wechat' => '微信', 'baidu' => '百度', 'sogou' => '搜狗',
        'bing' => '必应', 'google' => '谷歌', 'douyin' => '抖音', 'toutiao' => '今日头条',
        'zhihu' => '知乎', 'xiaohongshu' => '小红书', 'weibo' => '微博', 'doubao' => '豆包',
        'chatgpt' => 'ChatGPT', 'shenma' => '神马',
    ] as $needle => $label) {
        if (strpos($h2, $needle) !== false) return $label;
    }
    $parts = explode('.', $h2);
    if (count($parts) >= 2) {
        $root = $parts[count($parts) - 2] . '.' . $parts[count($parts) - 1];
        if (isset($map[$root])) return $map[$root];
    }
    return $host;
}
// ===== 访问日志：源头减量 + 每日维护（v2026.11.11）=====
// 背景：100MB 配额下，每个前台页面写一条明细，约 50 天就会写满并触发主机只读锁。
// 策略：① 普通访客按 1/N 抽样，蜘蛛 / AI 抓取全记；② 每天确定性清理，只保留近 N 天明细，
//       更早的按 kind 汇总成累计次数写入 cms_settings 后删除明细；③ 表大小超阈值时先归档再
//       TRUNCATE（InnoDB 的 DELETE 不释放磁盘空间，TRUNCATE 才真正归还）。
function cms_crawler_conf() {
    $keep   = max(1, min(90, intval(cms_setting('crawler_keep_days', '7'))));
    $sample = max(1, min(100, intval(cms_setting('crawler_sample_rate', '10'))));
    $maxMb  = max(5, min(500, intval(cms_setting('crawler_max_mb', '25'))));
    return array($keep, $sample, $maxMb);
}
// 已清理明细的历史累计（按 kind），供后台统计页把「累计次数」补回来
function cms_crawler_arch($kind) {
    $k = in_array($kind, array('search', 'ai', 'human'), true) ? $kind : 'search';
    return intval(cms_setting('crawler_arch_' . $k, '0'));
}
// v2026.11.17：按天汇总表 + 区间总数。明细只保留近 N 天，更早记录在归档删除前按 (kind, 日期)
// 汇总进 crawler_daily（归档写入与明细删除互补不重叠）。统计「今日/昨日/近7天/近30天」总数 =
// 按天表区间和 + 明细表区间数，保证不受明细保留天数影响、区间数字准确。
function cms_crawler_daily_ensure($pdo) {
    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS crawler_daily (
            kind VARCHAR(16) NOT NULL,
            day DATE NOT NULL,
            cnt INT NOT NULL DEFAULT 0,
            PRIMARY KEY (kind, day)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        return true;
    } catch (Exception $e) { return false; }
}
// v2026.11.28：按天 + 按引擎归档表。明细可随时清理，但「来源分布」的历史数据不能跟着丢。
function cms_crawler_daily_engine_ensure($pdo) {
    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS crawler_daily_engine (
            kind VARCHAR(16) NOT NULL,
            day DATE NOT NULL,
            engine VARCHAR(64) NOT NULL,
            cnt INT NOT NULL DEFAULT 0,
            PRIMARY KEY (kind, day, engine)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        return true;
    } catch (Exception $e) { return false; }
}
// 归档指定范围的明细（总数 + 引擎分布），供删除/TRUNCATE 前调用；归档与删除互补不重叠。
function cms_crawler_archive_scope($pdo, $where, $args = array()) {
    cms_crawler_daily_ensure($pdo);
    cms_crawler_daily_engine_ensure($pdo);
    try {
        $st = $pdo->prepare('SELECT kind, DATE(created_at) d, engine, COUNT(*) c FROM crawler_logs WHERE ' . $where . ' GROUP BY kind, DATE(created_at), engine');
        $st->execute($args);
        $insEng = $pdo->prepare('INSERT INTO crawler_daily_engine (kind,day,engine,cnt) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE cnt=cnt+VALUES(cnt)');
        $dayCnt = array();
        foreach ($st->fetchAll() as $rd) {
            $kd = in_array($rd['kind'], array('search', 'ai', 'human'), true) ? $rd['kind'] : 'search';
            $day = (string)$rd['d']; $c = intval($rd['c']);
            $key = $kd . '|' . $day;
            $dayCnt[$key] = (isset($dayCnt[$key]) ? $dayCnt[$key] : 0) + $c;
            $eng = (string)$rd['engine'];
            if ($eng !== '' && $c > 0) $insEng->execute([$kd, $day, $eng, $c]);
        }
        $insDay = $pdo->prepare('INSERT INTO crawler_daily (kind,day,cnt) VALUES (?,?,?) ON DUPLICATE KEY UPDATE cnt=cnt+VALUES(cnt)');
        foreach ($dayCnt as $key => $c) {
            $pt = explode('|', $key, 2);
            $insDay->execute([$pt[0], $pt[1], $c]);
        }
        return true;
    } catch (Exception $e) { return false; }
}
// 区间来源分布（含端点，日期 Y-m-d）：归档引擎表 + 仍在明细表里的记录，结果按次数降序。
function cms_crawler_range_dist($pdo, $kind, $start, $end) {
    $out = array();
    try {
        cms_crawler_daily_engine_ensure($pdo);
        $st = $pdo->prepare('SELECT engine, SUM(cnt) c FROM crawler_daily_engine WHERE kind=? AND day>=? AND day<=? GROUP BY engine');
        $st->execute([$kind, $start, $end]);
        foreach ($st->fetchAll() as $r) {
            $e = (string)$r['engine'];
            if ($e !== '') $out[$e] = intval($r['c']);
        }
    } catch (Exception $e) {}
    try {
        $st = $pdo->prepare('SELECT engine, COUNT(*) c FROM crawler_logs WHERE kind=? AND created_at>=? AND created_at<DATE_ADD(?, INTERVAL 1 DAY) GROUP BY engine');
        $st->execute([$kind, $start, $end]);
        foreach ($st->fetchAll() as $r) {
            $e = (string)$r['engine'];
            if ($e !== '') $out[$e] = (isset($out[$e]) ? $out[$e] : 0) + intval($r['c']);
        }
    } catch (Exception $e) {}
    arsort($out, SORT_NUMERIC);
    $rows = array();
    foreach ($out as $e => $c) { if ($c > 0) $rows[] = ['engine' => $e, 'c' => $c]; }
    return $rows;
}
// 来源下拉项：归档表与明细表里的全部引擎
function cms_crawler_engine_set($pdo, $kind) {
    $set = array();
    try {
        cms_crawler_daily_engine_ensure($pdo);
        $st = $pdo->prepare('SELECT DISTINCT engine FROM crawler_daily_engine WHERE kind=? UNION SELECT DISTINCT engine FROM crawler_logs WHERE kind=? ORDER BY engine');
        $st->execute([$kind, $kind]);
        foreach ($st->fetchAll() as $r) { $e = (string)$r['engine']; if ($e !== '') $set[] = $e; }
    } catch (Exception $e) {}
    return $set;
}
// 一次性补齐：历史明细已清空、但按天总数还在时，按现存明细的引擎占比回填近似来源分布。
// 只填「既无明细、也无引擎归档」的日期，且按 kind 分开；不与后续归档重复计数。
function cms_crawler_engine_backfill($pdo) {
    if (cms_setting('crawler_engine_backfill', '') === '1') return;
    $touched = 0;
    try {
        cms_crawler_daily_ensure($pdo);
        cms_crawler_daily_engine_ensure($pdo);
        foreach (array('search', 'ai', 'human') as $kind) {
            $st = $pdo->prepare('SELECT engine, COUNT(*) c FROM crawler_logs WHERE kind=? GROUP BY engine ORDER BY c DESC');
            $st->execute([$kind]);
            $ratio = array(); $sum = 0;
            foreach ($st->fetchAll() as $r) {
                $e = (string)$r['engine']; $c = intval($r['c']);
                if ($e === '' || $c <= 0) continue;
                $ratio[$e] = $c; $sum += $c;
            }
            if (!$ratio || $sum <= 0) continue;
            $st2 = $pdo->prepare('SELECT day, cnt FROM crawler_daily WHERE kind=? AND cnt>0 ORDER BY day');
            $st2->execute([$kind]);
            $ins = $pdo->prepare('INSERT INTO crawler_daily_engine (kind,day,engine,cnt) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE cnt=VALUES(cnt)');
            foreach ($st2->fetchAll() as $d) {
                $day = (string)$d['day']; $cnt = intval($d['cnt']);
                $chk = $pdo->prepare('SELECT 1 FROM crawler_daily_engine WHERE kind=? AND day=? LIMIT 1');
                $chk->execute([$kind, $day]); if ($chk->fetchColumn()) continue;
                $chk2 = $pdo->prepare('SELECT 1 FROM crawler_logs WHERE kind=? AND created_at>=? AND created_at<DATE_ADD(?, INTERVAL 1 DAY) LIMIT 1');
                $chk2->execute([$kind, $day, $day]); if ($chk2->fetchColumn()) continue;
                $names = array_keys($ratio); $alloc = array(); $used = 0; $fracs = array();
                foreach ($names as $e) {
                    $exact = $cnt * $ratio[$e] / $sum;
                    $n = (int)floor($exact);
                    $alloc[$e] = $n; $used += $n;
                    $fracs[] = [$e, $exact - $n];
                }
                $remain = $cnt - $used;
                if ($remain > 0) {
                    usort($fracs, function ($a, $b) { return $b[1] < $a[1] ? -1 : ($b[1] > $a[1] ? 1 : 0); });
                    for ($i = 0; $i < $remain && $i < count($fracs); $i++) $alloc[$fracs[$i][0]]++;
                }
                foreach ($alloc as $e => $n) { if ($n > 0) { $ins->execute([$kind, $day, $e, $n]); $touched++; } }
            }
        }
    } catch (Exception $e) {}
    if ($touched > 0) cms_setting_save('crawler_engine_backfill', '1');
}
// 区间总数（含端点，日期 Y-m-d）：已归档按天汇总 + 仍在明细表里的记录。上界交给 MySQL DATE_ADD 计算避免时区错位。
function cms_crawler_range_total($pdo, $kind, $start, $end) {
    $n = 0;
    try {
        $st = $pdo->prepare('SELECT COALESCE(SUM(cnt),0) FROM crawler_daily WHERE kind=? AND day>=? AND day<=?');
        $st->execute([$kind, $start, $end]);
        $n += intval($st->fetchColumn());
    } catch (Exception $e) {}
    try {
        $st = $pdo->prepare('SELECT COUNT(*) FROM crawler_logs WHERE kind=? AND created_at>=? AND created_at<DATE_ADD(?, INTERVAL 1 DAY)');
        $st->execute([$kind, $start, $end]);
        $n += intval($st->fetchColumn());
    } catch (Exception $e) {}
    return $n;
}
// 每天最多执行一次维护；与日志 INSERT 解耦，写入异常时维护不受影响
function cms_crawler_maintenance() {
    try {
        list($keep, $sample, $maxMb) = cms_crawler_conf();
        $today = date('Y-m-d');
        if (cms_setting('crawler_clean_day', '') === $today) return;
        cms_setting_save('crawler_clean_day', $today);
        $pdo = cms_db();
        $cut = 'DATE_SUB(NOW(), INTERVAL ' . $keep . ' DAY)';
        // v2026.11.28：历史遗留明细已清的数据先补近似来源分布；再把将被删除的明细按 (kind,日期,引擎) 归档
        cms_crawler_engine_backfill($pdo);
        cms_crawler_archive_scope($pdo, 'created_at < ' . $cut, array());
        // 先把过期明细按 kind 汇总进累计次数，再删除明细
        $rs = $pdo->query('SELECT kind, COUNT(*) c FROM crawler_logs WHERE created_at < ' . $cut . ' GROUP BY kind')->fetchAll();
        foreach ($rs as $r) {
            $k = in_array($r['kind'], array('search', 'ai', 'human'), true) ? $r['kind'] : 'search';
            cms_setting_save('crawler_arch_' . $k, (string)(cms_crawler_arch($k) + intval($r['c'])));
        }
        $pdo->exec('DELETE FROM crawler_logs WHERE created_at < ' . $cut);
        // 容量兜底：超过阈值时归档当前明细数后 TRUNCATE，立即释放 InnoDB 空间
        try {
            $st = $pdo->prepare("SELECT ROUND((DATA_LENGTH+INDEX_LENGTH)/1048576,2) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='crawler_logs'");
            $st->execute();
            if ((float)$st->fetchColumn() > $maxMb) {
                // v2026.11.28：TRUNCATE 前按 (kind,日期,引擎) 归档，避免区间总数与来源分布断档
                cms_crawler_archive_scope($pdo, '1=1', array());
                $rs2 = $pdo->query('SELECT kind, COUNT(*) c FROM crawler_logs GROUP BY kind')->fetchAll();
                foreach ($rs2 as $r) {
                    $k = in_array($r['kind'], array('search', 'ai', 'human'), true) ? $r['kind'] : 'search';
                    cms_setting_save('crawler_arch_' . $k, (string)(cms_crawler_arch($k) + intval($r['c'])));
                }
                $pdo->exec('TRUNCATE TABLE crawler_logs');
            }
        } catch (Exception $e3) {}
        // 每日容量巡检：磁盘 / 数据库告警（内部带阈值与冷却，不会重复推送）
        if (function_exists('dk_quota_alert_check')) {
            try { dk_quota_alert_check('disk'); dk_quota_alert_check('db'); } catch (Exception $e4) {}
        }
    } catch (Exception $e) {}
}
// 记录一次访问：爬虫（搜索引擎 / AI）与真实访客统一入库；异常静默，绝不拖累前台
function cms_log_crawler($siteId = 0) {
    cms_crawler_maintenance();
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    if ($ua === '') return;   // 无 UA（扫描器/探针）不记
    $bot = cms_crawler_identify($ua);
    // v2026.09.28：伪装成正常浏览器的脚本/采集器/无头浏览器不计入真实访问——
    // 它们 UA 伪装成 Chrome（无 referer=「直接访问」、桌面 Windows），站群被批量探测时数量很大，
    // 若识别不到已知爬虫引擎则不记录（统计页只查 kind='human'，这类请求本就不是真人）。
    if (!$bot && preg_match('/(bot|crawl|spider|slurp|curl|wget|python|java\/|okhttp|go-http-client|httpclient|scrapy|headless|phantomjs|puppeteer|playwright|selenium|axios|node-fetch|libwww|monitor|uptime|pingdom|semrush|ahrefs|mj12bot|dotbot|petalbot|dataforseo|bytespider|python-requests|winhttp|powershell|facebookexternalhit|embedly|quora|vkshare|slack|telegram|whatsapp|discord)/i', $ua)) return;
    list($keep, $sample, $maxMb) = cms_crawler_conf();
    // 源头减量：普通访客按 1/N 抽样；蜘蛛 / AI 抓取全量记录
    if (!$bot && $sample > 1 && mt_rand(1, $sample) !== 1) return;
    try {
        $pdo = cms_db();
        $ref = (string)($_SERVER['HTTP_REFERER'] ?? '');
        list($device, $os, $browser) = cms_parse_ua($ua);
        if ($bot) {
            $kind = $bot['kind']; $engine = $bot['name']; $key = $bot['key'];
        } else {
            $kind = 'human'; $engine = '访客'; $key = '';
        }
        $pdo->prepare('INSERT INTO crawler_logs (kind,engine,key_name,site_id,ip,ua,referer,url,device,os,browser,ref_host) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([
                $kind, $engine, $key, intval($siteId),
                cms_client_ip(),
                mb_substr($ua, 0, 500),
                mb_substr($ref, 0, 500),
                mb_substr((string)($_SERVER['REQUEST_URI'] ?? ''), 0, 500),
                $device, $os, $browser,
                mb_substr(cms_ref_label($ref), 0, 120),
            ]);
    } catch (Exception $e) {}
}
// 语义别名：记录一次访客/爬虫访问
function cms_log_visit($siteId = 0) { cms_log_crawler($siteId); }
function cms_disclaimer() {
    return cms_setting('disclaimer',
        '内容声明：本站所展示的商品 / 服务的标题、详情等信息内容系由店铺经营者发布，其真实性、准确性和合法性均由商铺经营者负责，本站提醒您购买商品 / 服务前注意谨慎核实，如您对商品 / 服务的标题、详情等任何信息有任何疑问，请在购买前通过电话与店铺经营者沟通确认；本站存在海量店铺，如您发现店铺内有任何违法 / 侵权信息，请立即向本站举报并提供有效线索。');
}
// 当前页面类型（home / site / category / article），用于「内容声明展示位置」判断
function cms_page_type($t = null) {
    static $cur = '';
    if ($t !== null) $cur = $t;
    return $cur;
}
// 内容声明展示位置：默认全站（首页 / 分站页 / 文章列表页 / 文章详情页）；'none' = 全不展示
function cms_disclaimer_pages() {
    $v = trim((string)cms_setting('disclaimer_pages', ''));
    if ($v === '') return ['home', 'site', 'category', 'article'];
    if ($v === 'none') return [];
    $out = [];
    foreach (explode(',', $v) as $x) { $x = trim($x); if ($x !== '') $out[] = $x; }
    return $out;
}
// 内容声明：桌面悬浮固定在网页底部；移动端跟随文档流固定在页面末尾（v2026.11.06 用户要求，不再悬浮遮挡画面）
function cms_disclaimer_bar() {
    $t = trim(cms_disclaimer());
    if ($t === '') return '';
    $pt = cms_page_type();
    if ($pt !== '' && !in_array($pt, cms_disclaimer_pages(), true)) return '';
    $txt = htmlspecialchars($t, ENT_QUOTES);
    return <<<HTML
<div class="dk-dbar" id="dkDbar">
  <div class="dk-dbar-in">
    <div class="txt">{$txt} <span class="report" onclick="if(typeof dkOpenReport==='function'){dkOpenReport()}">我要投诉举报！</span></div>
  </div>
</div>
<style>
.dk-dbar{position:fixed;left:0;right:0;bottom:0;z-index:70;background:rgba(255,255,255,.97);border-top:1px solid #e2e8f0;box-shadow:0 -6px 18px rgba(15,23,42,.08);font-size:12.5px;color:#64748b;line-height:1.75}
.dk-dbar .dk-dbar-in{max-width:1180px;margin:0 auto;padding:9px 16px;display:flex;align-items:flex-start;gap:10px}
.dk-dbar .txt{flex:1;min-width:0}
.dk-dbar .report{color:#0f172a;font-weight:700;text-decoration:underline;cursor:pointer}
/* 询盘浮窗自动上移，避免遮住内容声明 */
.dk-inq{bottom:calc(22px + var(--dbar-h,0px))!important}
@media (max-width:900px){
  .dk-dbar .dk-dbar-in{padding:8px 12px}
  .dk-dbar .txt{max-height:2.6em}
  .dk-inq{bottom:calc(12px + var(--dbar-h,0px))!important}
}
/* v2026.11.06 移动端：内容声明不再悬浮（跟随文档流固定在页面最底部），全文展示、不在容器内滚动；
   全宽铺满不预留右侧空白（图标改由页面底部留白让位，见 site.css 的 body padding-bottom） */
@media (max-width:640px){
  .dk-dbar.dk-dbar{position:static!important;bottom:auto!important;box-shadow:none;background:#fff}
  .dk-dbar .dk-dbar-in{padding:10px 12px}
  .dk-dbar .txt{max-height:none!important;overflow:visible!important}
}
</style>
<script>
(function(){
  var b=document.getElementById('dkDbar'); if(!b) return;
  function sync(){
    /* v2026.11.06 移动端底部固定条（.dk-mbar）也在最底部，高度一并计入；
       固定条在声明条之后才输出，故等 DOM 就绪再算高度；
       实测高度写入 --mbar-h（无固定条=0px），声明条/询盘浮窗的 bottom 由 CSS 引用该变量 */
    var mob=(window.matchMedia && window.matchMedia('(max-width:640px)').matches);
    var m=document.querySelector('.dk-mbar');
    var mh=(m && m.offsetHeight>0) ? m.offsetHeight : 0;
    document.documentElement.style.setProperty('--mbar-h', mh+'px');
    /* 移动端声明条是文档流内容（不悬浮），--dbar-h 归零、body 只需给底部固定条让位；
       桌面仍是悬浮声明条，按实测高度避让 */
    var h=mob ? 0 : b.offsetHeight;
    document.documentElement.style.setProperty('--dbar-h', h+'px');
    /* 页面末尾只给底部固定条让位（mh+6），不再为图标预留大块留白；
       图标抬升量 --dk-fab-lift 由 assets/site.js 统一计算（覆盖无声明条页面） */
    document.body.style.paddingBottom=(h+mh+6)+'px';
  }
  if(document.readyState==='loading'){document.addEventListener('DOMContentLoaded',sync);}else{sync();}
  window.addEventListener('resize',sync);
})();
</script>
HTML;
}

// 自动内链：将正文中的关键词替换为指向站内/站外 URL 的锚文本（跳过已有 <a>）
function cms_internal_links($html, $siteId) {
    // 站群继承：$siteId 可为数组（本站 + 可继承祖先站），0=全局内链始终生效
    $ids = array_values(array_filter(array_map('intval', (array)$siteId)));
    $in = $ids ? (' OR site_id IN (' . implode(',', $ids) . ')') : '';
    $rows = cms_db()->query("SELECT keyword, url FROM internal_links WHERE site_id=0" . $in . " ORDER BY site_id DESC")->fetchAll();
    if (empty($rows)) return $html;
    $parts = preg_split('/(<a\b[^>]*>.*?<\/a>)/is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($parts === false) return $html;
    foreach ($parts as &$seg) {
        if ($seg === '' || preg_match('/^<a\b/is', $seg)) continue;
        foreach ($rows as $r) {
            $kw = trim($r['keyword']);
            if ($kw === '') continue;
            $seg = preg_replace('/(' . preg_quote($kw, '/') . ')/u', '<a href="' . htmlspecialchars($r['url'], ENT_QUOTES) . '">$1</a>', $seg, 1);
        }
    }
    return implode('', $parts);
}

// ==================== v2026.11.01 素材库 = 图床能力（上传API / 容量统计 / 容量告警）====================
// 复用兜客图床 do_upload / storage_stats / quota 的思路，但落库到 CMS 的 materials 表，
// 容量告警推送走 CMS 现有的 Webhook（cms_webhooks + dk_wh_notify），不再依赖图床那套 tk_admin 字段。

if (!function_exists('dk_mat_ensure_cols')) {
function dk_mat_ensure_cols() {
    static $done = false; if ($done) return; $done = true;
    try {
        $pdo = cms_db();
        $have = array();
        $st = $pdo->query('SHOW COLUMNS FROM materials');
        if ($st) { foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $have[$r['Field']] = 1; } }
        $want = array(
            'size'          => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'mime'          => "VARCHAR(64) NOT NULL DEFAULT ''",
            'ext'           => "VARCHAR(10) NOT NULL DEFAULT ''",
            'original_name' => "VARCHAR(255) NOT NULL DEFAULT ''",
        );
        foreach ($want as $col => $def) {
            if (isset($have[$col])) continue;
            try { $pdo->query('ALTER TABLE materials ADD COLUMN `' . $col . '` ' . $def); } catch (Exception $e) {}
        }
        $up = __DIR__ . '/uploads';
        if (!is_dir($up)) @mkdir($up, 0755, true);
    } catch (Exception $e) {}
}
}

if (!function_exists('dk_mat_fmt_bytes')) {
function dk_mat_fmt_bytes($b) {
    if ($b === null) return '未知';
    $u = array('B', 'KB', 'MB', 'GB', 'TB'); $i = 0; $v = (float)$b;
    while ($v >= 1024 && $i < 4) { $v = $v / 1024; $i++; }
    return round($v, 2) . ' ' . $u[$i];
}
}

if (!function_exists('dk_mat_storage_stats')) {
function dk_mat_storage_stats() {
    $pdo = cms_db();
    $row = $pdo->query('SELECT COUNT(*) c, COALESCE(SUM(size),0) s FROM materials')->fetch(PDO::FETCH_ASSOC);
    $used = intval($row['s'] ?? 0);
    $count = intval($row['c'] ?? 0);
    $free = null;
    $dir = __DIR__ . '/uploads';
    if (function_exists('disk_free_space') && is_dir($dir)) {
        $f = @disk_free_space($dir);
        if ($f !== false) $free = (int)$f;
    }
    return array('used' => $used, 'count' => $count, 'free' => $free);
}
}

if (!function_exists('dk_mat_quota_snapshot')) {
function dk_mat_quota_snapshot() {
    $st = dk_mat_storage_stats();
    $used = $st['used'];
    $free = ($st['free'] === null) ? null : $st['free'];
    $total = ($free === null) ? $used : ($used + $free);
    $percent = $total > 0 ? round($used * 100 / $total, 1) : 0;
    return array('used' => $used, 'free' => $free, 'total' => $total, 'percent' => $percent, 'count' => $st['count']);
}
}

// v2026.11.10：默认配图改为「最近最少使用优先」，对齐插件端 dk_mat_used 的轮转策略。
// 插件端 v5.27.91：记录每张图上次使用时间，先随机打散再按该时间升序稳定排序，
// 只在最久未用的前 1/3 候选里取图，从未用过的素材永远排最前。
// CMS 端不能直接照搬「随机」：AI 接口推文的幂等键（mcp.php 的 ext_id）含正文 md5，
// 而插图发生在算键之前，同一篇重复推送若换了图就会被当成新文章再插一条。因此这里：
//   ① cms_article_imgs 按文章固定分配并存 url 快照，重复推送直接复用（幂等）；
//   ② 选图用「上次使用时间升序 + 按文章哈希打散」代替随机，效果等价且可重现；
//   ③ 取图窗口 = 最久未用的前 1/3（至少 need 张），与插件一致；
//   ④ 候选池不再截断成前 200 张，后上传的素材也有机会轮到。
if (!function_exists('cms_ami_table')) {
function cms_ami_table($pdo) {
    static $done = false;
    if ($done) return true;
    try {
        $r = $pdo->query('SELECT article_key FROM cms_article_imgs LIMIT 1');
        if ($r === false) throw new Exception('no table');
        $done = true;
        return true;
    } catch (Exception $e) {}
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS cms_article_imgs (article_key VARCHAR(64) NOT NULL, material_id INT NOT NULL DEFAULT 0, ord TINYINT NOT NULL DEFAULT 0, url VARCHAR(1000) NOT NULL DEFAULT '', used_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (article_key, ord), KEY idx_mat (material_id), KEY idx_time (used_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $done = true;
        return true;
    } catch (Exception $e) {}
    return false;
}
}
// 已有分配：同篇文章重复推送必命中，取回的 url 与首次完全一致
if (!function_exists('cms_ami_assigned')) {
function cms_ami_assigned($pdo, $artKey, $count) {
    $out = array();
    try {
        $st = $pdo->prepare('SELECT url FROM cms_article_imgs WHERE article_key=? ORDER BY ord, material_id');
        $st->execute([$artKey]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $u = trim((string)$r['url']);
            if ($u !== '') $out[] = $u;
        }
    } catch (Exception $e) {}
    return $out;
}
}
// 兼容升级前已推送过的文章：同标题旧文章若带自动插图，沿用它的图，避免重复推送换图产生重复文章
if (!function_exists('cms_ami_legacy')) {
function cms_ami_legacy($pdo, $seed, $count, &$assign) {
    $out = array();
    try {
        $st = $pdo->prepare('SELECT content FROM articles WHERE title=? AND content LIKE ? ORDER BY id ASC LIMIT 1');
        $st->execute([$seed, '%<p style="text-align:center"><img%']);
        $body = (string)$st->fetchColumn();
        // v2026.11.18：新配图带 style，正则同时兼容新旧两种正文，避免老文章重复推送时换图。
        if ($body !== '' && preg_match_all('/<p style="text-align:center"><img src="([^"]+)"(?: style="[^"]*")? alt=""><\/p>/i', $body, $m)) {
            foreach (array_slice($m[1], 0, $count) as $u0) {
                $u = html_entity_decode($u0, ENT_QUOTES, 'UTF-8');
                if ($u === '') continue;
                $out[] = $u;
                $mid = 0;
                try {
                    $q = $pdo->prepare('SELECT id FROM materials WHERE url=? LIMIT 1');
                    $q->execute([$u]);
                    $mid = intval($q->fetchColumn());
                } catch (Exception $e2) {}
                $assign[] = array($mid, $u);
            }
        }
    } catch (Exception $e) {}
    return $out;
}
}
// 候选池：整组图片 + 每张图最后一次被分配的时间（从未用过记为 0，排最前）
if (!function_exists('cms_ami_pool')) {
function cms_ami_pool($pdo, $groupId) {
    try {
        $st = $pdo->prepare("SELECT m.id, m.url, COALESCE(t.last_at, '0') AS last_at FROM materials m LEFT JOIN (SELECT material_id, MAX(used_at) AS last_at FROM cms_article_imgs GROUP BY material_id) t ON t.material_id=m.id WHERE m.group_id=? AND m.url<>'' ORDER BY m.id ASC LIMIT 5000");
        $st->execute([$groupId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {}
    // 记录表不可用时的降级：仍能插图，只是没有轮转
    try {
        $st = $pdo->prepare("SELECT id, url, '0' AS last_at FROM materials WHERE group_id=? AND url<>'' ORDER BY id ASC LIMIT 5000");
        $st->execute([$groupId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e2) { return array(); }
}
}
// 纯选图：等价于插件端「先随机打散，再按上次使用时间稳定排序，取最久未用的前 1/3 窗口」。
// 这里用 md5(素材id-文章key) 代替随机数，结果可重现，是保住推文幂等的关键。
if (!function_exists('cms_ami_pick')) {
function cms_ami_pick($rows, $artKey, $count) {
    if (!$rows || $count <= 0) return array();
    usort($rows, function ($a, $b) use ($artKey) {
        $ta = isset($a['last_at']) ? (string)$a['last_at'] : '0';
        $tb = isset($b['last_at']) ? (string)$b['last_at'] : '0';
        $c = strcmp($ta, $tb);
        if ($c !== 0) return $c;
        return strcmp(md5($a['id'] . '-' . $artKey), md5($b['id'] . '-' . $artKey));
    });
    $win = max($count, (int)ceil(count($rows) / 3));
    if ($win > count($rows)) $win = count($rows);
    return array_slice($rows, 0, min($count, $win));
}
}
// 落盘分配：INSERT IGNORE 兜住并发重复推送；ord 参与主键，同篇不会因 material_id=0 丢图
if (!function_exists('cms_ami_save')) {
function cms_ami_save($pdo, $artKey, $assign) {
    try {
        $ins = $pdo->prepare('INSERT IGNORE INTO cms_article_imgs (article_key, material_id, ord, url, used_at) VALUES (?,?,?,?,NOW())');
        foreach ($assign as $i => $one) {
            $ins->execute([$artKey, intval($one[0]), $i, (string)$one[1]]);
        }
    } catch (Exception $e) {}
}
}
// v2026.11.20：配图插入规则（对齐插件端，禁区放宽版）。
// 收集所有块级元素并记录偏移，候选=正文段(p/div/blockquote/li)且非空/无图/非首块/非末块；
// 图插在段落末尾，前面必然隔着整段正文，所以「标题后那一段」也是合法位置（不是标题正下方）；
// 均匀选 N 个插入点（相邻候选索引差 >= 2），从后往前插避免偏移叠加。没有合格段落则一张都不插。
if (!function_exists('cms_ami_insert_at_paragraphs')) {
function cms_ami_insert_at_paragraphs($html, $imgs) {
    $html = (string)$html;
    $total = is_array($imgs) ? count($imgs) : 0;
    if ($total <= 0 || trim($html) === '') return $html;
    $re = '/<(p|h[1-6]|div|blockquote|section|ul|ol|li)\b[^>]*>([\s\S]*?)<\/\1>/i';
    if (!preg_match_all($re, $html, $mm, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) return $html;
    $blocks = array();
    foreach ($mm as $one) {
        $blocks[] = array(
            'tag' => strtolower($one[1][0]),
            'start' => $one[0][1],
            'end' => $one[0][1] + strlen($one[0][0]),
            'html' => $one[0][0],
        );
    }
    $paraTags = array('p' => 1, 'div' => 1, 'blockquote' => 1, 'li' => 1);
    $cand = array();
    $bn = count($blocks);
    for ($i = 0; $i < $bn; $i++) {
        $b = $blocks[$i];
        if (!isset($paraTags[$b['tag']])) continue;
        $txt = preg_replace('/<[^>]*>/', '', $b['html']);
        $txt = str_replace('&nbsp;', ' ', (string)$txt);
        $txt = preg_replace('/\s/u', '', $txt);
        if ($txt === '' || stripos($b['html'], '<img') !== false) continue;
        if ($i === 0 || $i === $bn - 1) continue;
        $cand[] = $b['end'];
    }
    $m = count($cand);
    if ($m <= 0) return $html;
    $n = min($total, intval(floor(($m + 1) / 2)));
    if ($n < 1) $n = 1;
    $picks = array();
    for ($k = 0; $k < $n; $k++) {
        $lo = $k === 0 ? 0 : $picks[$k - 1] + 2;
        $hi = $k === $n - 1 ? $m - 1 : $m - 1 - ($n - 1 - $k) * 2;
        if ($lo > $hi) $lo = $hi;
        $ideal = $n === 1 ? intval(floor(($m - 1) / 2)) : intval(round($k * ($m - 1) / ($n - 1)));
        $picks[] = max($lo, min($hi, $ideal));
    }
    $out = $html;
    for ($j = count($picks) - 1; $j >= 0; $j--) {
        $at = $cand[$picks[$j]];
        $out = substr($out, 0, $at) . $imgs[$j] . substr($out, $at);
    }
    return $out;
}
}
if (!function_exists('cms_auto_match_images')) {
function cms_auto_match_images($content, $groupId, $count, $seed = '') {
    $content = (string)$content;
    $groupId = intval($groupId);
    $count = max(1, min(10, intval($count)));
    if ($groupId <= 0 || trim($content) === '' || stripos($content, '<img') !== false) return $content;
    try { $pdo = cms_db(); } catch (Exception $e) { return $content; }
    cms_ami_table($pdo);
    // 稳定 key 只依赖「插图前」的标题与正文，与选到的图无关 —— 重复推送必命中同一分配
    $artKey = md5((string)$seed . '|' . md5($content));
    $urls = cms_ami_assigned($pdo, $artKey, $count);
    $assign = array();
    if (!$urls) $urls = cms_ami_legacy($pdo, (string)$seed, $count, $assign);
    if (!$urls) {
        $picked = cms_ami_pick(cms_ami_pool($pdo, $groupId), $artKey, $count);
        foreach ($picked as $r) {
            $u = trim((string)$r['url']);
            if ($u === '') continue;
            $urls[] = $u;
            $assign[] = array(intval($r['id']), $u);
        }
    }
    if (!$urls) return $content;
    if ($assign) cms_ami_save($pdo, $artKey, $assign);
    $imgs = array();
    foreach ($urls as $u) {
        // v2026.11.18：与插件端自动配图保持一致，提前给图片加宽度约束（max-width:min(1200px,100%);height:auto）。
        // 正文被同步到插件、再发到第三方建站平台时，即使平台正文容器 overflow:hidden 且没有全局 img 样式，也不会超宽被裁。
        $imgs[] = '<p style="text-align:center"><img src="' . htmlspecialchars($u, ENT_QUOTES, 'UTF-8') . '" style="max-width:min(1200px,100%);height:auto" alt=""></p>';
    }
    // v2026.11.20：对齐插件端 v5.36.17 配图规则——只在正文中间的普通段落末尾穿插，
    // 避开文章顶部/末尾、标题正下方（CMS 里 ## 小标题实际渲染成 <h3>，故 h1~h6 全避），
    // 任意两张图之间至少隔一个正文段落；合格段落不够时宁可少插，绝不堆到顶部或末尾。
    return cms_ami_insert_at_paragraphs($content, $imgs);
}
}

if (!function_exists('dk_mat_do_upload')) {
function dk_mat_do_upload($file, $group_id) {
    foreach (array('name', 'type', 'tmp_name', 'error', 'size') as $k) {
        if (isset($file[$k]) && is_array($file[$k])) $file[$k] = reset($file[$k]);
    }
    if (!isset($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) return array('error' => '无效上传');
    if (intval($file['error'] ?? 0) !== UPLOAD_ERR_OK) return array('error' => '上传错误码 ' . intval($file['error'] ?? 0));
    $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    // v2026.11.01：单图大小上限 / 允许后缀改为后台可配置（默认 10MB、jpg/jpeg/png/gif/webp/bmp），对齐兜客图床系统设置
    $allowedRaw = trim((string)cms_setting('mat_allowed_ext', 'jpg,jpeg,png,gif,webp,bmp'));
    $allowed = array_filter(array_map('trim', explode(',', $allowedRaw)), function ($x) { return $x !== ''; });
    if (empty($allowed)) $allowed = array('jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp');
    if (!in_array($ext, $allowed, true)) return array('error' => '不支持的格式：' . $ext . '（允许：' . implode('/', $allowed) . '）');
    $maxMb = floatval(cms_setting('mat_max_size_mb', '10'));
    if ($maxMb <= 0) $maxMb = 10;
    $max = intval($maxMb * 1024 * 1024);
    if (intval($file['size'] ?? 0) > $max) return array('error' => '超过 ' . $maxMb . 'MB 上限');
    $upDir = __DIR__ . '/uploads';
    if (!is_dir($upDir)) @mkdir($upDir, 0755, true);
    $fname = time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    $dest = $upDir . '/' . $fname;
    if (!move_uploaded_file($file['tmp_name'], $dest)) return array('error' => '文件保存失败');
    $mime = function_exists('mime_content_type') ? @mime_content_type($dest) : '';
    $rel = 'uploads/' . $fname;
    $url = rtrim((string)cms_base_url(), '/') . '/' . $rel;
    return array(
        'ok' => true,
        'group_id' => intval($group_id),
        'name' => basename((string)($file['name'] ?? $fname)),
        'original_name' => (string)($file['name'] ?? ''),
        'url' => $url,
        'rel' => $rel,
        'ext' => $ext,
        'mime' => $mime,
        'size' => intval($file['size'] ?? filesize($dest)),
    );
}
}

if (!function_exists('dk_mat_quota_check')) {
function dk_mat_quota_check($force = false) {
    $threshold = intval(cms_setting('mat_quota_threshold', '90'));
    $interval  = intval(cms_setting('mat_quota_interval', '6'));
    if ($threshold < 1) $threshold = 90;
    if ($threshold > 100) $threshold = 100;
    if ($interval < 1) $interval = 6;
    $lastAt = intval(cms_setting('mat_quota_last_at', '0'));
    $q = dk_mat_quota_snapshot();
    if (!$force && $q['percent'] < $threshold) return array('ok' => false, 'reason' => 'below', 'quota' => $q);
    if (!$force && $lastAt > 0 && (time() - $lastAt) < $interval * 3600) return array('ok' => false, 'reason' => 'cooldown', 'quota' => $q);
    $lines = array(
        '**素材库容量即将用完**',
        '当前占用：' . $q['percent'] . '%（告警阈值 ' . $threshold . '%）',
        '已用空间：' . dk_mat_fmt_bytes($q['used']),
        '剩余空间：' . dk_mat_fmt_bytes($q['free']),
        '容量总计：' . dk_mat_fmt_bytes($q['total']),
        '素材张数：' . $q['count'] . ' 张',
        '时间：' . date('Y-m-d H:i:s'),
    );
    if ($q['free'] !== null && $q['free'] < 20 * 1024 * 1024) $lines[] = '> 剩余不足 20MB，建议尽快清理或扩容。';
    $text = implode("\n", $lines);
    $sent = 0;
    if (function_exists('dk_wh_notify')) $sent = dk_wh_notify('material_quota', '素材库容量告警', $text);
    if ($sent > 0) cms_setting_save('mat_quota_last_at', (string)time());
    return array('ok' => $sent > 0, 'reason' => $sent > 0 ? 'sent' : 'no_webhook', 'sent' => $sent, 'quota' => $q);
}
}

// ===== 磁盘 / 数据库容量告警（v2026.11.11，接入 Webhook 机器人）=====
// 与素材库容量告警同一套模式：阈值(%) + 冷却(小时) + 上次推送时间，事件走 dk_wh_notify。
if (!function_exists('dk_space_snapshot')) {
function dk_space_snapshot() {
    $out = array(
        'disk' => array('known' => false, 'used' => 0, 'free' => null, 'total' => 0, 'percent' => 0),
        'db'   => array('known' => false, 'used' => 0, 'free' => null, 'total' => 0, 'percent' => 0, 'src' => ''),
    );
    $t = @disk_total_space(__DIR__); $f = @disk_free_space(__DIR__);
    if ($t && $f !== false) {
        $used = max(0, (float)$t - (float)$f);
        $out['disk'] = array('known' => true, 'total' => (float)$t, 'free' => (float)$f, 'used' => $used,
                             'percent' => ((float)$t > 0 ? round($used * 100 / (float)$t, 1) : 0));
    }
    try {
        $pdo = cms_db();
        $used = (float)$pdo->query('SELECT SUM(data_length + index_length) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
        $total = 0.0; $src = '';
        $q = (float)cms_setting('db_quota_mb', '');
        if ($q > 0) { $total = $q * 1048576; $src = '后台设置'; }
        else {
            $r = $pdo->query("SHOW VARIABLES LIKE 'datadir'")->fetch(PDO::FETCH_ASSOC);
            if (!empty($r['Value'])) {
                $dd = rtrim((string)$r['Value'], '/\\');
                $dt = @disk_total_space($dd);
                if ($dt) { $total = (float)$dt; $src = '数据目录实测'; }
            }
        }
        if ($total > 0) {
            $out['db'] = array('known' => true, 'total' => $total, 'used' => $used,
                               'free' => max(0, $total - $used), 'percent' => round($used * 100 / $total, 1), 'src' => $src);
        } else {
            $out['db']['used'] = $used;
        }
    } catch (Exception $e) {}
    return $out;
}
}
if (!function_exists('dk_quota_alert_check')) {
function dk_quota_alert_check($kind, $force = false) {
    $cfg = array(
        'disk' => array('event' => 'disk_quota', 'title' => '磁盘容量告警', 'label' => '磁盘空间',
                        'th' => 'disk_quota_threshold', 'iv' => 'disk_quota_interval', 'last' => 'disk_quota_last_at'),
        'db'   => array('event' => 'db_quota', 'title' => '数据库容量告警', 'label' => '数据库',
                        'th' => 'db_quota_threshold', 'iv' => 'db_quota_interval', 'last' => 'db_quota_last_at'),
    );
    if (!isset($cfg[$kind])) return array('ok' => false, 'reason' => 'bad_kind');
    $c = $cfg[$kind];
    $th = intval(cms_setting($c['th'], '90')); if ($th < 1) $th = 90; if ($th > 100) $th = 100;
    $iv = intval(cms_setting($c['iv'], '6')); if ($iv < 1) $iv = 6;
    $last = intval(cms_setting($c['last'], '0'));
    $snap = dk_space_snapshot(); $q = $snap[$kind];
    if (empty($q['known']) || $q['total'] <= 0) return array('ok' => false, 'reason' => 'unknown_quota', 'quota' => $q);
    if (!$force && $q['percent'] < $th) return array('ok' => false, 'reason' => 'below', 'quota' => $q);
    if (!$force && $last > 0 && (time() - $last) < $iv * 3600) return array('ok' => false, 'reason' => 'cooldown', 'quota' => $q);
    $lines = array(
        '**' . $c['label'] . '容量即将用完**',
        '当前占用：' . $q['percent'] . '%（告警阈值 ' . $th . '%）',
        '已用：' . dk_mat_fmt_bytes($q['used']),
        '总量：' . dk_mat_fmt_bytes($q['total']),
        '剩余：' . ($q['free'] !== null ? dk_mat_fmt_bytes($q['free']) : '未知'),
        '时间：' . date('Y-m-d H:i:s'),
    );
    if ($kind === 'db') {
        if ($q['free'] !== null && $q['free'] < 10 * 1048576) $lines[] = '> 数据库剩余不足 10MB，建议清理访问日志或联系主机商扩容。';
        $lines[] = '> 可用「基本设置 → 数据库配额」页的日志精简设置减少写入。';
    } else {
        $lines[] = '> 建议清理旧文章图片 / 素材库，或联系主机商扩容。';
    }
    $sent = 0;
    if (function_exists('dk_wh_notify')) $sent = dk_wh_notify($c['event'], $c['title'], implode("\n", $lines));
    if ($sent > 0) cms_setting_save($c['last'], (string)time());
    return array('ok' => $sent > 0, 'reason' => $sent > 0 ? 'sent' : 'no_webhook', 'sent' => $sent, 'quota' => $q);
}
}
if (!function_exists('dk_disk_quota_check')) {
function dk_disk_quota_check($force = false) { return dk_quota_alert_check('disk', $force); }
}
if (!function_exists('dk_db_quota_check')) {
function dk_db_quota_check($force = false) { return dk_quota_alert_check('db', $force); }
}

// ==================== v1.9 自助升级核心（供后台「检查更新」内嵌页调用）====================
// 说明：独立 update.php 是自包含版本（给尚未升级的老站点单文件引导用）；
//       本段是同一套逻辑的 lib 版，供已升级站点在后台内直接调用。
if (!defined('CMS_UPDATE_MANIFEST')) define('CMS_UPDATE_MANIFEST', 'https://www.vdouk.cn/cms/update.json');
if (!defined('CMS_BACKUP_PREFIX')) define('CMS_BACKUP_PREFIX', '_dk_update_backup_');

if (!function_exists('cms_current_version')) {
function cms_current_version() {
    $f = __DIR__ . '/version.txt';
    if (!is_file($f)) return '1.0';
    clearstatcache(true, $f);
    $v = trim((string)file_get_contents($f));
    return $v !== '' ? $v : '1.0';
}
}

if (!function_exists('cms_upgrade_whitelist')) {
function cms_upgrade_whitelist() {
    return [
        'lib.php', 'template.php', 'index.php', 'admin.php', 'api.php',
        'mcp.php', 'article.php', 'sitemap.php', 'install.php',
        'lead.php', 'complaint.php', 'webhook_lib.php', 'huashu.php',
        'llms.php', 'robots.php',
        'assets/admin.css', 'assets/site.css', 'assets/site.js',
        'assets/style.css', 'assets/wangeditor.css', 'assets/wangeditor.min.js',
        'assets/pinyin.js', 'assets/regions.js',
        'templates/blue/skin.css', 'templates/green/skin.css',
        'templates/purple/skin.css',
        'update.php', 'version.txt',
        'sql/schema.sql', 'sql/patch_author.sql', 'sql/patch_cat_sort.sql',
        'sql/patch_page_url.sql', 'sql/patch_phase2.sql', 'sql/patch_phase4.sql',
    ];
}
}

if (!function_exists('cms_upgrade_http_get')) {
function cms_upgrade_http_get($url, $timeout = 60) {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(12, max(3, (int)$timeout)),
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_USERAGENT => 'DoukeCMS-Upgrader/' . cms_current_version(),
        ]);
        $body = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($body === false) throw new Exception('下载失败：' . $err);
        if ($code < 200 || $code >= 300) throw new Exception('下载失败：HTTP ' . $code);
        return $body;
    }
    $ctx = stream_context_create(['http' => [
        'timeout' => $timeout,
        'header' => "User-Agent: DoukeCMS-Upgrader/" . cms_current_version() . "\r\n",
    ]]);
    $body = @file_get_contents($url, false, $ctx);
    if ($body === false) throw new Exception('下载失败：服务器可能禁用了 allow_url_fopen 且未安装 curl 扩展');
    return $body;
}
}

if (!function_exists('cms_upgrade_fetch_manifest')) {
function cms_upgrade_fetch_manifest() {
    $raw = cms_upgrade_http_get(CMS_UPDATE_MANIFEST, 20);
    $m = json_decode($raw, true);
    if (!is_array($m) || empty($m['latest']) || empty($m['package']['url']) || empty($m['package']['sha256'])) {
        throw new Exception('官网版本清单格式异常，请联系官方');
    }
    return $m;
}
}

if (!function_exists('cms_upgrade_apply')) {
function cms_upgrade_apply($pkg) {
    if (!class_exists('ZipArchive')) {
        throw new Exception('服务器未开启 PHP zip 扩展，无法自动解压更新包。请让空间商开启 zip 扩展后重试。');
    }
    $tmp = __DIR__ . '/_dk_update_download_' . date('Ymd_His') . '.zip';
    $body = cms_upgrade_http_get($pkg['url'], 120);
    if (@file_put_contents($tmp, $body) === false) {
        throw new Exception('更新包无法写入站点根目录，请检查目录写权限');
    }
    $sha = strtolower(hash_file('sha256', $tmp));
    if ($sha !== strtolower((string)$pkg['sha256'])) {
        @unlink($tmp);
        throw new Exception('更新包校验失败（sha256 不一致），已中止升级。请稍后重试或联系官方。');
    }
    $zip = new ZipArchive();
    if ($zip->open($tmp) !== true) {
        @unlink($tmp);
        throw new Exception('更新包无法解压（文件可能损坏）');
    }
    $map = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $raw = $zip->getNameIndex($i);
        $norm = str_replace('\\', '/', $raw);
        $map[$norm] = $raw;
    }
    $ts = date('Ymd_His');
    $bakDir = __DIR__ . '/' . CMS_BACKUP_PREFIX . $ts;
    if (!@mkdir($bakDir, 0755) && !is_dir($bakDir)) {
        $zip->close(); @unlink($tmp);
        throw new Exception('无法创建备份目录，请检查站点根目录写权限（升级前必须能备份）');
    }
    @file_put_contents($bakDir . '/.htaccess', "Require all denied\nDeny from all\n");
    @file_put_contents($bakDir . '/index.html', '');
    $records = [];
    foreach (cms_upgrade_whitelist() as $rel) {
        if (!isset($map[$rel])) continue;
        $target = __DIR__ . '/' . $rel;
        $dir = dirname($target);
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $existed = file_exists($target);
        if ($existed) {
            $bak = $bakDir . '/' . $rel . '.bak';
            $bd = dirname($bak);
            if (!is_dir($bd)) @mkdir($bd, 0755, true);
            if (!@copy($target, $bak)) {
                $zip->close(); @unlink($tmp);
                throw new Exception('备份失败：' . $rel . '（升级已中止，未覆盖任何文件）');
            }
        }
        $data = $zip->getFromName($map[$rel]);
        if ($data === false) {
            $zip->close(); @unlink($tmp);
            throw new Exception('读取更新包文件失败：' . $rel);
        }
        $written = @file_put_contents($target, $data);
        // admin.php / update.php 可能正被当前请求占用，写入失败不中断其它文件升级
        if ($written === false && $rel !== 'admin.php' && $rel !== 'update.php') {
            $zip->close(); @unlink($tmp);
            throw new Exception('写入文件失败：' . $rel . '（检查写权限；如已覆盖部分文件请用备份 ' . $ts . ' 回滚）');
        }
        $records[] = ['path' => $rel, 'existed' => $existed, 'skip' => ($written === false)];
    }
    $zip->close();
    @unlink($tmp);
    @file_put_contents($bakDir . '/manifest.json', json_encode([
        'ts' => $ts,
        'from' => cms_current_version(),
        'to' => isset($pkg['version']) ? $pkg['version'] : '',
        'files' => $records,
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    try { cms_db(); } catch (Exception $e) {}
    return ['ts' => $ts, 'count' => count($records)];
}
}

if (!function_exists('cms_upgrade_rollback')) {
function cms_upgrade_rollback($ts) {
    if (!preg_match('/^\d{8}_\d{6}$/', $ts)) throw new Exception('备份编号格式不正确');
    $bakDir = __DIR__ . '/' . CMS_BACKUP_PREFIX . $ts;
    $mf = $bakDir . '/manifest.json';
    if (!is_file($mf)) throw new Exception('备份清单不存在，无法回滚');
    $m = json_decode((string)file_get_contents($mf), true);
    if (!is_array($m) || empty($m['files'])) throw new Exception('备份清单损坏，无法回滚');
    $wl = cms_upgrade_whitelist();
    $n = 0;
    foreach ($m['files'] as $r) {
        $rel = isset($r['path']) ? (string)$r['path'] : '';
        if (!in_array($rel, $wl, true)) continue;
        $target = __DIR__ . '/' . $rel;
        $bak = $bakDir . '/' . $rel . '.bak';
        if (!empty($r['existed']) && is_file($bak)) {
            @copy($bak, $target);
        } elseif (empty($r['existed']) && is_file($target)) {
            @unlink($target);
        }
        $n++;
    }
    return $n;
}
}

if (!function_exists('cms_upgrade_list_backups')) {
function cms_upgrade_list_backups() {
    $out = [];
    foreach (glob(__DIR__ . '/' . CMS_BACKUP_PREFIX . '*', GLOB_ONLYDIR) as $d) {
        $ts = substr(basename($d), strlen(CMS_BACKUP_PREFIX));
        if (!preg_match('/^\d{8}_\d{6}$/', $ts)) continue;
        $m = is_file($d . '/manifest.json') ? json_decode((string)file_get_contents($d . '/manifest.json'), true) : null;
        $out[] = ['ts' => $ts, 'from' => isset($m['from']) ? $m['from'] : '?', 'to' => isset($m['to']) ? $m['to'] : '?'];
    }
    rsort($out);
    return $out;
}
}

// ===== 2026-12-10 页面级惰性缓存（命中时全程不连数据库）=====
// 分类型 TTL：首页/分站首页/文章详情 300s、栏目列表 120s、搜索与带参页不缓存。
// 2026-12-11：文章详情从 1800s 降为 300s——爬虫扫海量文章时，长 TTL 会让落盘缓存
// 一夜堆到近万个文件撑爆磁盘；配合 cms_page_cache_save 的 3000 文件上限双保险。
// 只缓存「被真实访问过」的页面并到期自动过期，不像全量静态化那样把几千篇明细落盘撑爆 1G 配额。
// 文件名前缀 home_/site_/cat_/art_ 便于按类型失效；发布/更新由既有 8 处 cms_home_cache_clear() 调用统一刷新。
function cms_page_cache_file($type, $path) {
    $dir = __DIR__ . '/runtime/pagecache';
    return $dir . '/' . $type . '_' . md5((string)($_SERVER['HTTP_HOST'] ?? '') . '|' . $path) . '.html';
}
// 2026-12-10：条件请求（ETag / Last-Modified / 304）。基于缓存文件的 mtime+size 生成，
// 内容不变时蜘蛛带 If-None-Match / If-Modified-Since 来只回 304 空响应，省掉整页传输。
function cms_conditional_get($file, $ctype = '') {
    if (!is_file($file)) return;
    $mt = (int)@filemtime($file);
    $sz = (int)@filesize($file);
    if ($mt <= 0) return;
    $etag = '"' . dechex($mt) . '-' . dechex($sz) . '"';
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mt) . ' GMT');
    header('ETag: ' . $etag);
    if ($ctype !== '') header('Content-Type: ' . $ctype);
    $inm = trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
    if ($inm !== '' && strpos($inm, $etag) !== false) { http_response_code(304); exit; }
    $ims = trim((string)($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? ''));
    if ($ims !== '') {
        $ts = strtotime($ims);
        if ($ts !== false && $ts >= $mt) { http_response_code(304); exit; }
    }
}
function cms_page_cache_serve($file, $ttl, $type = '') {
    if (is_file($file) && filesize($file) > 0 && (time() - filemtime($file)) < $ttl) {
        header('X-DK-Page-Cache: HIT');
        header('Cache-Control: public, max-age=60');
        header('Pragma: ');
        cms_conditional_get($file, 'text/html; charset=utf-8');
        readfile($file);
        exit;
    }
    return $file;
}
function cms_page_cache_save($file, $html) {
    if (!$file || !is_string($html) || strlen($html) < 100) return;
    $dir = dirname($file);
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    // 2026-12-11 爆盘根治：缓存文件无上限时，爬虫扫不同文章 URL 会无限落盘
    // （实测一夜生成 9998 个 art_*.html ≈ 300MB，撑爆 1GB 配额导致 FTP 552）。
    // 超过 3000 个就删最旧的一半。注意：所有文件操作都必须 @ 抑制警告——
    // 并发下文件可能已被其他请求清掉，裸 filemtime() 会刷出百万行 Warning 撑爆 php-error.log。
    // 用 1/20 抽样触发检查，避免每次保存都 glob 近万个文件。
    if (mt_rand(1, 20) === 1) {
        $__all = glob($dir . '/*.html');
        if (is_array($__all) && count($__all) > 3000) {
            $__stamped = [];
            foreach ($__all as $__f) {
                $__mt = @filemtime($__f);
                if ($__mt !== false) $__stamped[] = [$__mt, $__f];
            }
            usort($__stamped, function ($a, $b) { return $a[0] - $b[0]; });
            $__drop = array_slice($__stamped, 0, (int)(count($__stamped) / 2));
            foreach ($__drop as $__pair) { @unlink($__pair[1]); }
        }
    }
    @file_put_contents($file, $html, LOCK_EX);
}
function cms_home_cache_clear() {
    // 发布/更新后清「列表类」缓存（首页/分站首页/栏目页）；详情页只按 TTL 自然过期，
    // 避免一次批量推文把全部详情缓存清空后引发雪崩式重建。
    $pats = [
        '/runtime/pagecache/home_*.html',
        '/runtime/pagecache/site_*.html',
        '/runtime/pagecache/cat_*.html',
        '/runtime/home_*.html',   // 兼容 12-09 旧版缓存文件
    ];
    foreach ($pats as $g) {
        foreach (glob(__DIR__ . $g) as $f) { @unlink($f); }
    }
    // 同步让 sitemap 失效：静态文件 + runtime 缓存一起删，
    // 否则下次访问只重建静态文件却读到旧的 runtime 缓存（发布后 sitemap 不变）。
    @unlink(__DIR__ . '/sitemap.xml');
    @unlink(__DIR__ . '/runtime/sitemap_' . md5('full_xml') . '.xml');
    @unlink(__DIR__ . '/runtime/sitemap_' . md5('full_html') . '.xml');
}
// 兼容旧版调用点（现均走 cms_page_cache_save），保留以免遗漏。
function cms_home_cache_save($file, $html) { cms_page_cache_save($file, $html); }

