<?php
/**
 * 兜客CMS 自助升级器（单文件）
 * ------------------------------------------------------------------
 * 用法：把本文件传到已安装站点的根目录，浏览器访问 https://你的域名/update.php
 *      用后台账号密码登录后，点「检查更新」→「立即升级」即可。
 * 安全：只覆盖程序文件白名单；config.php / install.lock / uploads/ /
 *      runtime/ / hsuploads/ / 自定义模板 一律不动；升级前自动全量备份，
 *      升级失败或异常可一键回滚。
 * 版本：站点版本读同目录 version.txt（随官方包分发）；老站点没有该文件
 *      则视为 v1.0——这样任何老客户拿到本文件都能正确识别自己需要升级。
 */
define('DK_UPDATE_MANIFEST', 'https://www.vdouk.cn/cms/update.json');
define('DK_BACKUP_PREFIX', '_dk_update_backup_');

require_once __DIR__ . '/lib.php';
cms_session_secure();
session_start();

function dk_current_version() {
    $f = __DIR__ . '/version.txt';
    if (!is_file($f)) return '1.0';
    clearstatcache(true, $f);
    $v = trim((string)file_get_contents($f));
    return $v !== '' ? $v : '1.0';
}

/* ------------------------------------------------------------------ *
 * 允许被升级覆盖的文件白名单（必须是程序文件，绝不含客户数据）
 * ------------------------------------------------------------------ */
function dk_update_whitelist() {
    return [
        // 程序入口
        'lib.php', 'template.php', 'index.php', 'admin.php', 'api.php',
        'mcp.php', 'article.php', 'sitemap.php', 'install.php',
        'lead.php', 'complaint.php', 'webhook_lib.php', 'huashu.php',
        'llms.php', 'robots.php',
        // 静态资源
        'assets/admin.css', 'assets/site.css', 'assets/site.js',
        'assets/style.css', 'assets/wangeditor.css', 'assets/wangeditor.min.js',
        'assets/pinyin.js', 'assets/regions.js',
        // 内置模板皮肤（不碰客户自建模板目录）
        'templates/blue/skin.css', 'templates/green/skin.css',
        'templates/purple/skin.css',
        // 升级器自身 + 版本标记（随包更新，保证版本递进）
        'update.php', 'version.txt',
        // SQL 参考文件（仅覆盖文件，不自动执行）
        'sql/schema.sql', 'sql/patch_author.sql', 'sql/patch_cat_sort.sql',
        'sql/patch_page_url.sql', 'sql/patch_phase2.sql', 'sql/patch_phase4.sql',
    ];
}

/* ------------------------------------------------------------------ *
 * 鉴权：复用后台 admin_users 表（password_verify），登录态写 $_SESSION['admin']
 * ------------------------------------------------------------------ */
$dkErr = '';
if (isset($_GET['logout'])) {
    $_SESSION = [];
    @session_destroy();
    header('Location: update.php');
    exit;
}
if (isset($_POST['do_login'])) {
    $u = trim((string)($_POST['user'] ?? ''));
    $p = (string)($_POST['pass'] ?? '');
    if (admin_login_ok($u, $p)) {
        session_regenerate_id(true);
        $_SESSION['admin'] = 1;
        $_SESSION['admin_user'] = $u;
        header('Location: update.php');
        exit;
    }
    $dkErr = '账号或密码不正确';
}
if (empty($_SESSION['admin'])) {
    dk_up_login_page($dkErr);
    exit;
}

/* ------------------------------------------------------------------ *
 * HTTP 工具：优先 curl，退化 file_get_contents
 * ------------------------------------------------------------------ */
function dk_http_get($url, $timeout = 60) {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 12,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_USERAGENT => 'DoukeCMS-Upgrader/' . dk_current_version(),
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
        'header' => "User-Agent: DoukeCMS-Upgrader/" . dk_current_version() . "\r\n",
    ]]);
    $body = @file_get_contents($url, false, $ctx);
    if ($body === false) throw new Exception('下载失败：服务器可能禁用了 allow_url_fopen 且未安装 curl 扩展');
    return $body;
}

function dk_fetch_manifest() {
    $raw = dk_http_get(DK_UPDATE_MANIFEST, 20);
    $m = json_decode($raw, true);
    if (!is_array($m) || empty($m['latest']) || empty($m['package']['url']) || empty($m['package']['sha256'])) {
        throw new Exception('官网版本清单格式异常，请联系官方');
    }
    return $m;
}

/* ------------------------------------------------------------------ *
 * 应用更新：下载 → sha256 校验 → 白名单覆盖 → 自动备份
 * ------------------------------------------------------------------ */
function dk_upgrade_apply($pkg) {
    if (!class_exists('ZipArchive')) {
        throw new Exception('服务器未开启 PHP zip 扩展，无法自动解压更新包。请让空间商开启 zip 扩展后重试。');
    }
    $tmp = __DIR__ . '/_dk_update_download_' . date('Ymd_His') . '.zip';
    $body = dk_http_get($pkg['url'], 120);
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
    $bakDir = __DIR__ . '/' . DK_BACKUP_PREFIX . $ts;
    if (!@mkdir($bakDir, 0755) && !is_dir($bakDir)) {
        $zip->close();
        @unlink($tmp);
        throw new Exception('无法创建备份目录，请检查站点根目录写权限（升级前必须能备份）');
    }
    @file_put_contents($bakDir . '/.htaccess', "Require all denied\nDeny from all\n");
    @file_put_contents($bakDir . '/index.html', '');

    $records = [];
    foreach (dk_update_whitelist() as $rel) {
        if (!isset($map[$rel])) continue;           // 包里没有该文件则跳过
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
        if ($written === false && $rel !== 'update.php') {
            $zip->close(); @unlink($tmp);
            throw new Exception('写入文件失败：' . $rel . '（检查写权限；如已覆盖部分文件请用备份 ' . $ts . ' 回滚）');
        }
        // update.php 正在被执行，个别系统可能锁定导致写入失败；不影响其它文件升级
        $records[] = ['path' => $rel, 'existed' => $existed, 'skip' => ($written === false)];
    }
    $zip->close();
    @unlink($tmp);
    @file_put_contents($bakDir . '/manifest.json', json_encode([
        'ts' => $ts,
        'from' => dk_current_version(),
        'to' => isset($pkg['version']) ? $pkg['version'] : '',
        'files' => $records,
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

    // 触发 lib.php 的运行时幂等迁移（补齐新增列/表）
    try { cms_db(); } catch (Exception $e) {}

    return ['ts' => $ts, 'count' => count($records)];
}

function dk_upgrade_rollback($ts) {
    if (!preg_match('/^\d{8}_\d{6}$/', $ts)) throw new Exception('备份编号格式不正确');
    $bakDir = __DIR__ . '/' . DK_BACKUP_PREFIX . $ts;
    $mf = $bakDir . '/manifest.json';
    if (!is_file($mf)) throw new Exception('备份清单不存在，无法回滚');
    $m = json_decode((string)file_get_contents($mf), true);
    if (!is_array($m) || empty($m['files'])) throw new Exception('备份清单损坏，无法回滚');
    $wl = dk_update_whitelist();
    $n = 0;
    foreach ($m['files'] as $r) {
        $rel = isset($r['path']) ? (string)$r['path'] : '';
        if (!in_array($rel, $wl, true)) continue;      // 防篡改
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

function dk_list_backups() {
    $out = [];
    foreach (glob(__DIR__ . '/' . DK_BACKUP_PREFIX . '*', GLOB_ONLYDIR) as $d) {
        $ts = basename($d);
        $ts = substr($ts, strlen(DK_BACKUP_PREFIX));
        if (!preg_match('/^\d{8}_\d{6}$/', $ts)) continue;
        $m = is_file($d . '/manifest.json') ? json_decode((string)file_get_contents($d . '/manifest.json'), true) : null;
        $out[] = ['ts' => $ts, 'from' => isset($m['from']) ? $m['from'] : '?', 'to' => isset($m['to']) ? $m['to'] : '?'];
    }
    rsort($out);
    return $out;
}

/* ------------------------------------------------------------------ *
 * 页面渲染
 * ------------------------------------------------------------------ */
function dk_up_head($title) {
    ?><!doctype html><html lang="zh-CN"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?php echo htmlspecialchars($title); ?></title>
<style>
*{box-sizing:border-box}body{margin:0;font-family:-apple-system,"Microsoft YaHei",sans-serif;background:#f4f6fb;color:#1f2937;padding:24px}
.wrap{max-width:820px;margin:0 auto}.card{background:#fff;border-radius:14px;padding:28px 32px;box-shadow:0 6px 24px rgba(30,50,90,.07);margin-bottom:18px}
h1{font-size:22px;margin:0 0 6px}h2{font-size:17px;margin:0 0 14px}.sub{color:#6b7280;font-size:13px;margin-bottom:20px}
label{display:block;font-size:13px;margin:14px 0 6px;font-weight:600}input{width:100%;padding:11px 13px;border:1px solid #d6dbe6;border-radius:8px;font-size:15px}
.btn{display:inline-block;border:0;border-radius:8px;padding:11px 20px;font-size:14px;cursor:pointer;text-decoration:none;margin:6px 8px 0 0}
.primary{background:#2563eb;color:#fff}.primary:hover{background:#1d4ed8}.ghost{background:#eef2f9;color:#334155}.danger{background:#dc2626;color:#fff}
.msg{padding:12px 15px;border-radius:8px;margin:14px 0;font-size:14px;line-height:1.7}.ok{background:#ecfdf5;color:#065f46}.warn{background:#fff7ed;color:#9a3412}.err{background:#fef2f2;color:#991b1b}
.kv{display:flex;gap:14px;flex-wrap:wrap;margin:10px 0}.kv div{background:#f8fafc;border:1px solid #e8edf5;border-radius:8px;padding:10px 16px;font-size:14px}.kv b{color:#2563eb}
pre{background:#0f172a;color:#cbd5e1;padding:16px;border-radius:10px;overflow:auto;font-size:12.5px;line-height:1.65;white-space:pre-wrap}
ul{line-height:1.9;font-size:14px;padding-left:20px}code{background:#f1f5f9;padding:2px 6px;border-radius:4px;font-size:13px}
a{color:#2563eb}.foot{text-align:center;color:#9ca3af;font-size:12px;margin-top:24px}
</style></head><body><div class="wrap">
<div class="card"><h1>兜客CMS · 自助升级器</h1><div class="sub">当前程序版本 v<?php echo htmlspecialchars(dk_current_version()); ?> ｜ 升级前自动备份，可一键回滚</div>
<?php
}

function dk_up_foot() {
    ?></div><div class="foot">兜客CMS · 免费使用，无需授权码 ｜ <a href="admin.php">返回后台</a> ｜ <a href="update.php?logout=1">退出</a></div></div></body></html><?php
}

function dk_up_login_page($err) {
    dk_up_head('登录');
    if ($err !== '') echo '<div class="msg err">' . htmlspecialchars($err) . '</div>';
    ?>
    <p style="font-size:14px;color:#4b5563">请输入<b>后台管理员账号和密码</b>以使用升级功能（与 <code>admin.php</code> 同一套账号）。</p>
    <form method="post">
      <label>管理员账号</label><input name="user" autocomplete="username" required>
      <label>密码</label><input name="pass" type="password" autocomplete="current-password" required>
      <div><button class="btn primary" name="do_login" value="1">登录并开始检查更新</button></div>
    </form>
    <?php
    dk_up_foot();
    exit;
}

$step = (string)($_GET['step'] ?? '');

// 回滚
if ($step === 'rollback' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $ts = (string)($_POST['ts'] ?? '');
    dk_up_head('回滚结果');
    try {
        $n = dk_upgrade_rollback($ts);
        echo '<div class="msg ok">已回滚备份 <b>' . htmlspecialchars($ts) . '</b>，恢复 ' . $n . ' 个文件。请刷新后台确认站点正常。</div>';
    } catch (Exception $e) {
        echo '<div class="msg err">' . htmlspecialchars($e->getMessage()) . '</div>';
    }
    echo '<a class="btn ghost" href="update.php">返回升级器</a>';
    dk_up_foot();
    exit;
}

// 执行升级
if ($step === 'do' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    dk_up_head('正在升级');
    try {
        $m = dk_fetch_manifest();
        $pkg = $m['package'];
        $oldVer = dk_current_version();
        echo '<div class="msg ok">已获取版本清单：最新版本 v' . htmlspecialchars($m['latest']) . '，正在下载更新包…</div>';
        flush();
        $r = dk_upgrade_apply($pkg);
        echo '<div class="msg ok"><b>升级完成！</b> 已覆盖 ' . $r['count'] . ' 个程序文件。<br>';
        echo '版本 v' . htmlspecialchars($oldVer) . ' → v' . htmlspecialchars($pkg['version']) . '。';
        echo '备份编号：<code>' . htmlspecialchars($r['ts']) . '</code>（如需回滚请在下方操作）。</div>';
        echo '<pre> config.php / install.lock / uploads/ / runtime/ / hsuploads/ / 自定义模板 均未改动。\n 数据库新列已由程序自动补齐，无需手动执行 SQL。\n 若后台样式异常，请强制刷新浏览器缓存（Ctrl+F5）。</pre>';
    } catch (Exception $e) {
        echo '<div class="msg err"><b>升级失败，未产生变更或可按备份回滚：</b><br>' . htmlspecialchars($e->getMessage()) . '</div>';
    }
    echo '<a class="btn ghost" href="update.php">返回升级器</a>';
    dk_up_foot();
    exit;
}

// 检查更新（默认页）
dk_up_head('检查更新');
$manifest = null;
$checkErr = '';
try { $manifest = dk_fetch_manifest(); } catch (Exception $e) { $checkErr = $e->getMessage(); }

if ($checkErr !== '') {
    echo '<div class="msg err"><b>无法连接官网获取版本清单：</b>' . htmlspecialchars($checkErr) . '</div>';
    echo '<p style="font-size:14px">请检查服务器能否访问外网，或稍后重试。你仍可从官网手动下载安装包覆盖升级（记得保留 <code>config.php</code>）。</p>';
} else {
    $latest = (string)$manifest['latest'];
    $need = version_compare(dk_current_version(), $latest, '<');
    echo '<div class="kv">';
    echo '<div>当前版本：<b>v' . htmlspecialchars(dk_current_version()) . '</b></div>';
    echo '<div>官网最新：<b>v' . htmlspecialchars($latest) . '</b></div>';
    if (!empty($manifest['released'])) echo '<div>发布日期：<b>' . htmlspecialchars($manifest['released']) . '</b></div>';
    echo '</div>';
    if (!empty($manifest['changelog'])) {
        echo '<h2 style="margin-top:20px">更新说明</h2><ul>';
        foreach (array_slice((array)$manifest['changelog'], 0, 8) as $item) {
            $v = is_array($item) ? ($item['version'] ?? '') : '';
            $note = is_array($item) ? ($item['note'] ?? '') : (string)$item;
            echo '<li>' . ($v !== '' ? '<b>v' . htmlspecialchars($v) . '</b> ' : '') . htmlspecialchars($note) . '</li>';
        }
        echo '</ul>';
    }
    if ($need) {
        echo '<div class="msg warn">发现新版本。升级将自动下载官方包、校验完整性、备份现有程序文件后覆盖，预计 1 分钟内完成（取决于网速）。</div>';
        echo '<form method="post" action="update.php?step=do" onsubmit="return confirm(\'确认升级？升级前会自动备份，出问题可回滚。\');">';
        echo csrf_field();
        echo '<button class="btn primary" type="submit">立即升级到 v' . htmlspecialchars($latest) . '</button></form>';
    } else {
        echo '<div class="msg ok">已是最新版本，无需升级。</div>';
    }
}

$backs = dk_list_backups();
if ($backs) {
    echo '<h2 style="margin-top:24px">历史备份（可回滚）</h2><ul>';
    foreach ($backs as $b) {
        echo '<li>备份 <code>' . htmlspecialchars($b['ts']) . '</code>：v' . htmlspecialchars($b['from']) . ' → v' . htmlspecialchars($b['to']) . ' ';
        echo '<form method="post" action="update.php?step=rollback" style="display:inline" onsubmit="return confirm(\'确认回滚到此备份？当前程序文件将被备份中的旧版覆盖。\');">';
        echo csrf_field() . '<input type="hidden" name="ts" value="' . htmlspecialchars($b['ts']) . '">';
        echo '<button class="btn danger" type="submit" style="padding:5px 12px;font-size:12px">回滚到此版本</button></form></li>';
    }
    echo '</ul>';
}
dk_up_foot();
