<?php
/**
 * GEO CMS 一键安装向导
 * 流程：1 环境检测 → 2 数据库/站点配置 → 3 自动建库建表+写配置+锁定
 * 安装完成后生成 install.lock，再次访问本页将被拒绝。
 */
define('CMS_INSTALLING', true);
error_reporting(E_ALL);
ini_set('display_errors', '1');

$LOCK = __DIR__ . '/install.lock';
$CONFIG = __DIR__ . '/config.php';

// 已安装则拒绝重装（如需重装，删除 install.lock）
// v5.28.77 安全加固：已安装时**返回 403**（原来输出一段提示文字，等于对外公开
// "这里有个装好的 CMS"，还顺带泄露安装方式）。install.lock 存在即视为已安装。
if (file_exists($LOCK)) {
    @http_response_code(403);
    echo '<!meta charset="utf-8"><div style="font-family:sans-serif;max-width:560px;margin:80px auto;padding:24px;border:1px solid #ddd;border-radius:8px;">';
    echo '<h2>已安装</h2><p>GEO CMS 已安装完成。如需重新安装，请先通过 FTP 删除目录下的 <code>install.lock</code> 文件。</p>';
    echo '<p><a href="admin.php">进入后台</a> ｜ <a href="./">访问首页</a></p></div>';
    exit;
}

function env_checks() {
    global $CONFIG; // 修复：$CONFIG 在函数作用域内原本未定义，导致检测结果不准
    $ck = function($ok) { return $ok ? '<span style="color:#16a34a">✔ 通过</span>' : '<span style="color:#dc2626">✘ 未通过</span>'; };
    $rows = [
        ['PHP 版本 ≥ 7.4', version_compare(PHP_VERSION, '7.4.0', '>='), '当前 ' . PHP_VERSION],
        ['PDO MySQL 扩展', extension_loaded('pdo_mysql'), '建库建表必需'],
        ['JSON 扩展', extension_loaded('json'), '模板变量/接口必需'],
        ['mbstring 扩展', extension_loaded('mbstring'), '建议开启（非必需）'],
        ['config.php 可写', is_writable($CONFIG) || !file_exists($CONFIG) && is_writable(__DIR__), '安装向导需写入数据库配置'],
        ['目录可写（生成 install.lock）', is_writable(__DIR__), '用于锁定安装入口'],
    ];
    $html = '';
    foreach ($rows as $r) {
        $html .= '<div class="row"><span class="name">' . $r[0] . '</span><span class="tip">' . htmlspecialchars($r[2]) . '</span><span class="st">' . $ck($r[1]) . '</span></div>';
    }
    return $html;
}

function esc_sq($s) { return str_replace(['\\', "'"], ['\\\\', "\\'"], (string)$s); }

function build_config($p) {
    $c  = "<?php\n// CMS 配置文件 —— 由安装向导自动生成于 " . date('Y-m-d H:i:s') . "\n";
    $c .= "define('CMS_DB_HOST', '" . esc_sq($p['db_host']) . "');\n";
    $c .= "define('CMS_DB_PORT', " . intval($p['db_port']) . ");\n";
    $c .= "define('CMS_DB_NAME', '" . esc_sq($p['db_name']) . "');\n";
    $c .= "define('CMS_DB_USER', '" . esc_sq($p['db_user']) . "');\n";
    $c .= "define('CMS_DB_PASS', '" . esc_sq($p['db_pass']) . "');\n\n";
    $c .= "// 兜客AI 插件「我的CMS」里填的 Authorization Key\n";
    $c .= "define('CMS_DEV_API_KEY', '" . esc_sq($p['api_key']) . "');\n\n";
    $c .= "// 后台登录口令\n";
    $c .= "define('CMS_ADMIN_PASS', '" . esc_sq($p['admin_pass']) . "');\n\n";
    $c .= "// 站点前台基础 URL（结尾不带 /）\n";
    $c .= "define('CMS_BASE_URL', '" . esc_sq(rtrim($p['base_url'], '/')) . "');\n\n";
    $c .= "// 站点前台标题（用于首页 / llms.txt）\n";
    $c .= "define('CMS_SITE_TITLE', '" . esc_sq($p['site_title']) . "');\n\n";
    $c .= "// 默认前台模板（default = 站群内容模板；如需官网落地页可在后台把站点模板改为 doukai）\n";
    $c .= "define('CMS_DEFAULT_TEMPLATE', 'default');\n\n";
    $c .= "// ==================== 授权桥接（可选，默认关闭：CMS 免费使用）====================\n";
    $c .= "define('CMS_LICENSE_ENABLE', false);\n";
    $c .= "define('CMS_LICENSE_VERIFY_URL', 'https://www.vdouk.cn/license/verify.php');\n";
    $c .= "define('CMS_LICENSE_CACHE_HOURS', 24);\n";
    return $c;
}

// 全量建表语句（MySQL 5.7+，含 Phase2 vars 列与 Phase4 表）
function schema_statements($dbName) {
    return [
        "CREATE DATABASE IF NOT EXISTS `" . str_replace('`', '', $dbName) . "` DEFAULT CHARSET utf8mb4",
        "USE `" . str_replace('`', '', $dbName) . "`",
        "CREATE TABLE IF NOT EXISTS sites (
          id INT AUTO_INCREMENT PRIMARY KEY,
          parent_id INT NOT NULL DEFAULT 0,
          level ENUM('main','province','city','district') NOT NULL DEFAULT 'main',
          name VARCHAR(120) NOT NULL,
          slug VARCHAR(120) NOT NULL,
          domain VARCHAR(255) NOT NULL DEFAULT '',
          template VARCHAR(40) NOT NULL DEFAULT 'default',
          tdk_title VARCHAR(255) NOT NULL DEFAULT '',
          tdk_keywords VARCHAR(255) NOT NULL DEFAULT '',
          tdk_description VARCHAR(500) NOT NULL DEFAULT '',
          vars JSON,
          inherit TINYINT NOT NULL DEFAULT 1 COMMENT '1=继承父站内容（站群公用），0=本站独立内容',
          status TINYINT NOT NULL DEFAULT 1,
          created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          KEY (parent_id), KEY (slug)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS categories (
          id INT AUTO_INCREMENT PRIMARY KEY,
          site_id INT NOT NULL,
          parent_id INT NOT NULL DEFAULT 0,
          type ENUM('news','product','faq','page') NOT NULL DEFAULT 'news',
          name VARCHAR(120) NOT NULL,
          slug VARCHAR(120) NOT NULL,
          tdk_title VARCHAR(255) NOT NULL DEFAULT '',
          tdk_keywords VARCHAR(255) NOT NULL DEFAULT '',
          tdk_description VARCHAR(500) NOT NULL DEFAULT '',
          sort_order INT NOT NULL DEFAULT 0,
          created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          KEY (site_id), KEY (slug)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS articles (
          id INT AUTO_INCREMENT PRIMARY KEY,
          site_id INT NOT NULL,
          category_id INT NOT NULL DEFAULT 0,
          type VARCHAR(20) NOT NULL DEFAULT 'news' COMMENT '内容类型：news/product/faq/page',
          extra TEXT NULL COMMENT '类型专属字段 JSON（产品价格/规格、单页路径等）',
          ext_id VARCHAR(120) NOT NULL DEFAULT '',
          title VARCHAR(255) NOT NULL,
          content LONGTEXT,
          summary TEXT,
          cover VARCHAR(500) NOT NULL DEFAULT '',
          author VARCHAR(60) NOT NULL DEFAULT '',
          keywords JSON,
          tdk JSON,
          images JSON,
          status ENUM('draft','publish') NOT NULL DEFAULT 'publish',
          pinned TINYINT NOT NULL DEFAULT 0 COMMENT '1=置顶',
          url VARCHAR(500) NOT NULL DEFAULT '',
          indexed TINYINT NOT NULL DEFAULT 0,
          created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          published_at DATETIME NULL DEFAULT NULL COMMENT '前台展示用发布时间（节律）；NULL=回退 created_at',
          updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          UNIQUE KEY (site_id, ext_id),
          KEY (site_id), KEY (status), KEY idx_type (type)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS api_keys (
          id INT AUTO_INCREMENT PRIMARY KEY,
          key_value VARCHAR(64) NOT NULL,
          scope_sites VARCHAR(255) NOT NULL DEFAULT '*',
          remark VARCHAR(100) NOT NULL DEFAULT '',
          quota INT NOT NULL DEFAULT 0,
          expires_at DATETIME DEFAULT NULL,
          status TINYINT NOT NULL DEFAULT 1,
          created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          UNIQUE KEY (key_value)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS admin_users (
          id INT AUTO_INCREMENT PRIMARY KEY,
          username VARCHAR(60) NOT NULL,
          password VARCHAR(255) NOT NULL,
          status TINYINT NOT NULL DEFAULT 1,
          created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          UNIQUE KEY (username)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS internal_links (
          id INT AUTO_INCREMENT PRIMARY KEY,
          site_id INT NOT NULL DEFAULT 0,
          keyword VARCHAR(120) NOT NULL,
          url VARCHAR(500) NOT NULL,
          UNIQUE KEY uk_site_kw (site_id, keyword)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS leads (
          id INT AUTO_INCREMENT PRIMARY KEY,
          site_id INT NOT NULL DEFAULT 0,
          name VARCHAR(120) NOT NULL DEFAULT '',
          phone VARCHAR(60) NOT NULL DEFAULT '',
          email VARCHAR(160) NOT NULL DEFAULT '',
          message TEXT,
          ip VARCHAR(64) NOT NULL DEFAULT '',
          page_url VARCHAR(500) NOT NULL DEFAULT '',
          created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS complaints (
          id INT AUTO_INCREMENT PRIMARY KEY,
          site_id INT NOT NULL DEFAULT 0,
          type VARCHAR(100) NOT NULL DEFAULT '',
          content TEXT NOT NULL,
          contact VARCHAR(200) NOT NULL DEFAULT '',
          ip VARCHAR(64) NOT NULL DEFAULT '',
          page_url VARCHAR(500) NOT NULL DEFAULT '',
          status TINYINT NOT NULL DEFAULT 0,
          created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS cms_settings (
          k VARCHAR(64) NOT NULL,
          v TEXT,
          updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (k)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS friend_links (
          id INT AUTO_INCREMENT PRIMARY KEY,
          site_id INT NOT NULL DEFAULT 0,
          name VARCHAR(120) NOT NULL,
          url VARCHAR(500) NOT NULL,
          sort INT NOT NULL DEFAULT 0,
          created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          KEY (site_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS material_groups (
          id INT AUTO_INCREMENT PRIMARY KEY,
          name VARCHAR(120) NOT NULL DEFAULT '',
          sort_order INT NOT NULL DEFAULT 0,
          created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS materials (
          id INT AUTO_INCREMENT PRIMARY KEY,
          group_id INT NOT NULL DEFAULT 0,
          name VARCHAR(200) NOT NULL DEFAULT '',
          url VARCHAR(1000) NOT NULL DEFAULT '',
          source VARCHAR(20) NOT NULL DEFAULT 'cms',
          created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          KEY idx_group (group_id),
          KEY idx_url (url(191))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS crawler_logs (
          id BIGINT AUTO_INCREMENT PRIMARY KEY,
          kind VARCHAR(10) NOT NULL DEFAULT 'search',
          engine VARCHAR(60) NOT NULL DEFAULT '',
          key_name VARCHAR(40) NOT NULL DEFAULT '',
          site_id INT NOT NULL DEFAULT 0,
          ip VARCHAR(64) NOT NULL DEFAULT '',
          ua VARCHAR(500) NOT NULL DEFAULT '',
          referer VARCHAR(500) NOT NULL DEFAULT '',
          url VARCHAR(500) NOT NULL DEFAULT '',
          device VARCHAR(20) NOT NULL DEFAULT '',
          os VARCHAR(30) NOT NULL DEFAULT '',
          browser VARCHAR(40) NOT NULL DEFAULT '',
          ref_host VARCHAR(120) NOT NULL DEFAULT '',
          created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          KEY idx_kind_time (kind, created_at),
          KEY idx_engine (engine),
          KEY idx_site (site_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];
}

function try_connect($host, $port, $user, $pass, $createDb = '') {
    $dsn = 'mysql:host=' . $host . ';port=' . intval($port) . ';charset=utf8mb4';
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 5,
    ]);
    if ($createDb !== '') {
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `" . str_replace('`', '', $createDb) . "` DEFAULT CHARSET utf8mb4");
    }
    return $pdo;
}

function guess_base_url() {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['SERVER_PORT'] ?? 80) == 443;
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $path = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return ($https ? 'https://' : 'http://') . $host . $path;
}

// 向授权后台注册同名 CMS 试用码（7 天、仅限新注册用户）；best-effort，失败静默，不影响安装
function dk_register_cms($key, $baseUrl) {
    $url = 'https://www.vdouk.cn/license/verify.php';
    $body = json_encode(['action' => 'register_cms', 'key' => $key, 'domain' => $baseUrl, 'days' => 7]);
    try {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8,
                CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0,
            ]);
            curl_exec($ch);
            curl_close($ch);
        } else {
            $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\n", 'content' => $body, 'timeout' => 8]]);
            @file_get_contents($url, false, $ctx);
        }
    } catch (Throwable $e) {}
}

// ---- AJAX：测试数据库连接 ----
if (($_GET['action'] ?? '') === 'test') {
    header('Content-Type: application/json; charset=utf-8');
    $p = $_POST;
    try {
        try_connect(trim($p['db_host']), $p['db_port'], trim($p['db_user']), $p['db_pass']);
        echo json_encode(['ok' => true, 'msg' => '数据库连接成功']);
    } catch (Exception $e) {
        echo json_encode(['ok' => false, 'msg' => '连接失败：' . $e->getMessage()]);
    }
    exit;
}

$step = intval($_GET['step'] ?? 1);
$done = false; $errMsg = '';

// ---- 执行安装 ----
if (($_POST['action'] ?? '') === 'install') {
    $p = [
        'db_host' => trim($_POST['db_host'] ?? '127.0.0.1'),
        'db_port' => intval($_POST['db_port'] ?? 3306),
        'db_name' => trim($_POST['db_name'] ?? ''),
        'db_user' => trim($_POST['db_user'] ?? ''),
        'db_pass' => (string)($_POST['db_pass'] ?? ''),
        'api_key' => trim($_POST['api_key'] ?? ''),
        'admin_user' => trim($_POST['admin_user'] ?? ''),
        'admin_pass' => (string)($_POST['admin_pass'] ?? ''),
        'base_url' => trim($_POST['base_url'] ?? ''),
        'site_title' => trim($_POST['site_title'] ?? ''),
    ];
    if ($p['db_name'] === '' || !preg_match('/^[A-Za-z0-9_]+$/', $p['db_name'])) $errMsg = '数据库名只能使用字母、数字、下划线';
    elseif ($p['db_user'] === '') $errMsg = '请填写数据库用户名';
    // v2026.09.18：管理员账号强制为 11 位手机号，便于把 CMS 账号/密码与插件账号/密码设成同一套，只记一套即可
    elseif (!preg_match('/^1[3-9]\d{9}$/', $p['admin_user'])) $errMsg = '管理员账号必须是 11 位手机号（建议与插件登录账号一致，方便记忆）';
    elseif (strlen($p['admin_pass']) < 6) $errMsg = '后台管理密码至少 6 位';
    elseif ($p['api_key'] === '') $errMsg = '请填写 API Key';
    elseif ($p['base_url'] === '') $errMsg = '请填写站点地址';

    if ($errMsg === '') {
        try {
            // 优先直连目标库：部分虚拟主机禁止 CREATE DATABASE，但库已由面板创建好
            try {
                $pdo = new PDO('mysql:host=' . $p['db_host'] . ';port=' . intval($p['db_port']) . ';dbname=' . $p['db_name'] . ';charset=utf8mb4', $p['db_user'], $p['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
            } catch (Exception $e1) {
                // 直连失败再尝试建库（主机允许时）
                $pdo = try_connect($p['db_host'], $p['db_port'], $p['db_user'], $p['db_pass'], $p['db_name']);
                $pdo->exec('USE `' . $p['db_name'] . '`');
            }
            foreach (schema_statements($p['db_name']) as $sql) {
                if (stripos($sql, 'CREATE DATABASE') === 0 || stripos($sql, 'USE ') === 0) continue;
                $pdo->exec($sql);
            }
            // 初始数据：主站 / 默认栏目 / API Key
            $pdo->prepare('INSERT IGNORE INTO sites (parent_id,level,name,slug,domain) VALUES (0,"main",?,?,?)')
                ->execute([$p['site_title'], 'main', parse_url($p['base_url'], PHP_URL_HOST) ?: '']);
            $st = $pdo->query('SELECT id FROM sites WHERE slug="main" LIMIT 1');
            $mainId = intval($st->fetchColumn());
            $pdo->prepare('INSERT IGNORE INTO categories (site_id,type,name,slug) VALUES (?,"news","新闻资讯","news")')
                ->execute([$mainId]);
            $pdo->prepare('INSERT IGNORE INTO api_keys (key_value,scope_sites,status) VALUES (?,"*",1)')
                ->execute([$p['api_key']]);
            // 后台管理员账号（账号 + 密码登录，区别于 API Key）
            $pdo->prepare('INSERT IGNORE INTO admin_users (username,password,status) VALUES (?,?,1)')
                ->execute([$p['admin_user'], password_hash($p['admin_pass'], PASSWORD_DEFAULT)]);
            // 写配置
            if (@file_put_contents($CONFIG, build_config($p)) === false) {
                throw new Exception('config.php 不可写，请手动将以下内容写入 config.php 后重试（不删库）');
            }
            @file_put_contents($LOCK, 'installed at ' . date('c') . ' base=' . $p['base_url']);
            // 向授权后台注册同名 CMS 试用码（7 天、仅限新注册用户）；失败不影响安装
            dk_register_cms($p['api_key'], $p['base_url']);
            $done = true; $step = 3;
        } catch (Exception $e) {
            $errMsg = $e->getMessage();
            $step = 2;
        }
    } else {
        $step = 2;
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>GEO CMS · 安装向导</title>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:-apple-system,"Segoe UI","Microsoft YaHei",sans-serif;background:#f1f5f9;color:#0f172a;padding:24px}
.wrap{max-width:760px;margin:0 auto}
.card{background:#fff;border-radius:12px;box-shadow:0 1px 3px rgba(0,0,0,.08);overflow:hidden;margin-bottom:20px}
.hd{background:linear-gradient(135deg,#1d4ed8,#3b82f6);color:#fff;padding:28px 32px}
.hd h1{font-size:22px;margin-top:6px}
.hd p{opacity:.85;font-size:13px;margin-top:6px}
.brand{font-size:12px;letter-spacing:2px;opacity:.8}
.body{padding:28px 32px}
.steps{display:flex;gap:10px;margin-bottom:24px}
.step{flex:1;padding:10px;border:1px solid #e2e8f0;border-radius:8px;text-align:center;font-size:14px;color:#64748b}
.step.on{border-color:#2563eb;color:#2563eb;font-weight:600}
h3{font-size:15px;margin-bottom:12px}
.row2{display:grid;grid-template-columns:1fr 1fr;gap:14px}
.field{margin-bottom:14px}
label{display:block;font-size:13px;color:#334155;margin-bottom:6px}
input{width:100%;padding:10px 12px;border:1px solid #cbd5e1;border-radius:8px;font-size:14px}
input:focus{outline:none;border-color:#2563eb}
.btn{display:inline-block;background:#2563eb;color:#fff;border:none;padding:11px 26px;border-radius:8px;font-size:14px;cursor:pointer;text-decoration:none}
.btn.gray{background:#64748b}
.btn:hover{opacity:.92}
.tip{font-size:12px;color:#94a3b8;margin-top:4px}
.chk .row{display:flex;justify-content:space-between;align-items:center;padding:10px 14px;border:1px solid #e2e8f0;border-radius:8px;margin-bottom:8px;font-size:14px}
.chk .tip{margin:0}
.err{background:#fef2f2;border:1px solid #fecaca;color:#b91c1c;padding:12px 16px;border-radius:8px;margin-bottom:16px;font-size:14px}
.ok-box{background:#f0fdf4;border:1px solid #bbf7d0;border-radius:8px;padding:20px;font-size:14px;line-height:2}
.actions{display:flex;justify-content:space-between;margin-top:22px}
a{color:#2563eb}
</style>
</head>
<body>
<div class="wrap">
  <div class="card">
    <div class="hd">
      <div class="brand">GEO CMS · INSTALLATION</div>
      <h1>系统安装向导</h1>
      <p>完成环境检测、数据库配置与站点初始化。安装完成后自动锁定安装入口。</p>
    </div>
    <div class="body">
      <div class="steps">
        <div class="step <?php echo $step===1?'on':''; ?>">1 环境检测</div>
        <div class="step <?php echo $step===2?'on':''; ?>">2 数据库配置</div>
        <div class="step <?php echo $step===3?'on':''; ?>">3 完成安装</div>
      </div>

      <?php if ($errMsg): ?><div class="err"><?php echo htmlspecialchars($errMsg); ?></div><?php endif; ?>

      <?php if ($step === 1): ?>
      <h3>运行环境</h3>
      <div class="chk"><?php echo env_checks(); ?></div>
      <div class="actions"><span></span><a class="btn" href="?step=2">下一步 →</a></div>
      <?php endif; ?>

      <?php if ($step === 2):
        $d = $_POST + ['db_host'=>'127.0.0.1','db_port'=>'3306','db_name'=>'','db_user'=>'','db_pass'=>'','api_key'=>'dk_'.substr(md5(uniqid()),0,10),'admin_user'=>'','admin_pass'=>'','base_url'=>guess_base_url(),'site_title'=>'GEO CMS 内容站'];
      ?>
      <h3>数据库与站点</h3>
      <p class="tip" style="margin-bottom:16px">填数据库连接信息（可使用独立数据库与独立账号）。安装程序自动建库、建表，并写入初始主站、后台管理员账号与 API Key。</p>
      <form method="post" id="f">
        <input type="hidden" name="action" value="install">
        <div class="row2">
          <div class="field"><label>数据库地址</label><input name="db_host" value="<?php echo htmlspecialchars($d['db_host']); ?>"></div>
          <div class="field"><label>端口</label><input name="db_port" value="<?php echo htmlspecialchars($d['db_port']); ?>"></div>
        </div>
        <div class="row2">
          <div class="field"><label>数据库名（不存在会自动创建）</label><input name="db_name" placeholder="只能使用字母、数字、下划线" value="<?php echo htmlspecialchars($d['db_name']); ?>"></div>
          <div class="field"><label>数据库用户名</label><input name="db_user" value="<?php echo htmlspecialchars($d['db_user']); ?>"></div>
        </div>
        <div class="field"><label>数据库密码</label><input name="db_pass" type="password" value="<?php echo htmlspecialchars($d['db_pass']); ?>"></div>
        <h3 style="margin:18px 0 12px;font-size:14px;color:#2563eb">后台管理员账号（用于登录后台）</h3>
        <p class="tip" style="margin:-6px 0 12px">建议把账号/密码设成与「兜客AI 插件」登录账号密码<b>完全一样</b>，以后只记一套账密即可；插件对接仍用下面的 API Key（与登录密码是两回事）。</p>
        <div class="field"><label>管理员账号（必须是 11 位手机号；建议与插件登录账号一致）</label><input name="admin_user" inputmode="numeric" maxlength="11" placeholder="如 13800138000" value="<?php echo htmlspecialchars($d['admin_user']); ?>"></div>
        <div class="field"><label>后台登录密码（至少 6 位）</label><input name="admin_pass" type="password" value="<?php echo htmlspecialchars($d['admin_pass']); ?>"></div>
        <div class="row2">
          <div class="field"><label>API Key（兜客AI 插件「我的CMS」填此值，安装后可在完成页复制）</label><input name="api_key" value="<?php echo htmlspecialchars($d['api_key']); ?>"></div>
          <div class="field"></div>
        </div>
        <div class="field"><label>站点地址（BaseURL，结尾不带 /）</label><input name="base_url" value="<?php echo htmlspecialchars($d['base_url']); ?>"></div>
        <div class="field"><label>站点标题</label><input name="site_title" value="<?php echo htmlspecialchars($d['site_title']); ?>"></div>
        <div class="actions">
          <button class="btn gray" type="button" id="testBtn">⑴ 测试数据库连接</button>
          <button class="btn" type="submit">开始安装 →</button>
        </div>
      </form>
      <p class="tip" id="testTip"></p>
      <script>
      document.getElementById('testBtn').onclick = function(){
        var f=document.getElementById('f'), d=new FormData(f), t=document.getElementById('testTip');
        t.textContent='正在测试连接…';
        fetch('?action=test',{method:'POST',body:d}).then(r=>r.json()).then(j=>{
          t.textContent=j.msg; t.style.color=j.ok?'#16a34a':'#dc2626';
        }).catch(()=>{t.textContent='请求失败';t.style.color='#dc2626';});
      };
      </script>
      <?php endif; ?>

      <?php if ($step === 3 && $done): ?>
      <div class="ok-box">
        ✔ 安装完成！数据库已初始化，配置已写入 <code>config.php</code>，安装入口已锁定。<br>
        后台：<a href="admin.php">admin.php</a>（账号 <b><?php echo htmlspecialchars($p['admin_user']); ?></b> + 你设置的登录密码）<br>
        首页：<a href="./">站点首页</a><br>
        SEO 文件：<a href="sitemap.xml">sitemap.xml</a> ｜ <a href="llms.txt">llms.txt</a> ｜ <a href="robots.txt">robots.txt</a><br>
        <div style="margin:10px 0 4px"><b>API Key（兜客AI 插件「我的CMS」填此值，请复制保存）：</b></div>
        <div style="background:#0f172a;color:#4ade80;padding:10px 14px;border-radius:8px;font-family:monospace;font-size:14px;word-break:break-all"><?php echo htmlspecialchars($p['api_key']); ?></div>
        <b style="display:block;margin-top:10px">下一步</b>：打开兜客AI 插件 →「我的 CMS」，填入站点地址（<?php echo htmlspecialchars($p['base_url']); ?>）与上面的 API Key 即可发布文章。
      </div>
      <?php endif; ?>
    </div>
  </div>
</div>
</body>
</html>
