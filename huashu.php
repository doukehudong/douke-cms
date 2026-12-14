<?php
// ============================================================
// 兜客AI 授权服务器 - 独立话术库（企微应用 / 企微侧边栏可用）
// 单文件架构：免登录，凭链接里的 token 访问，移动端优先
//
// 两种模式：
//   huashu.php?k=ADMIN_KEY                → 话术库管理（新建/改名/重置链接/停用/删除）
//   huashu.php?k=某话术库token            → 该话术库独立页面（纯话术功能，无后台其它内容）
//   huashu.php?k=无效值                   → 链接无效提示页
//
// 数据表：dk_hs_libs / dk_hs_groups / dk_hs_items（首次访问自动创建）
// 上传目录：同目录 hsuploads/（自动创建，内含禁执行 .htaccess）
// ============================================================

// ===== 兜客AI CMS 独立版引导：话术库数据存在 CMS 自己的数据库，与授权后台零依赖 =====
require_once __DIR__ . '/config.php';   // CMS 配置：CMS_DB_HOST / CMS_DB_NAME / CMS_DB_USER / CMS_DB_PASS
// 让原样照搬的 huashu.php 逻辑无需改动：DB_* 指向 CMS 库，db_connect() 用 mysqli 连 CMS 库
if (!defined('DB_HOST')) define('DB_HOST', CMS_DB_HOST);
if (!defined('DB_PORT')) define('DB_PORT', defined('CMS_DB_PORT') ? CMS_DB_PORT : 3306);
if (!defined('DB_NAME')) define('DB_NAME', CMS_DB_NAME);
if (!defined('DB_USER')) define('DB_USER', CMS_DB_USER);
if (!defined('DB_PASS')) define('DB_PASS', CMS_DB_PASS);
if (!function_exists('db_connect')) {
    function db_connect() {
        $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, (int)DB_PORT);
        if ($conn->connect_error) {
            http_response_code(500); header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'db_error']); exit;
        }
        $conn->set_charset('utf8mb4');
        return $conn;
    }
}
// ADMIN_KEY：CMS 后台话术库管理端密钥，存在 cms_settings 的 hs_admin_key（首次自动生成）
if (!defined('ADMIN_KEY')) {
    $__hsKey = '';
    try {
        $__c = @new mysqli(CMS_DB_HOST, CMS_DB_USER, CMS_DB_PASS, CMS_DB_NAME, (int)(defined('CMS_DB_PORT') ? CMS_DB_PORT : 3306));
        if (!$__c->connect_error) {
            $__c->set_charset('utf8mb4');
            $__c->query("CREATE TABLE IF NOT EXISTS cms_settings (k VARCHAR(64) NOT NULL, v TEXT, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, PRIMARY KEY(k)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $__r = $__c->query("SELECT v FROM cms_settings WHERE k='hs_admin_key' LIMIT 1");
            if ($__r && ($__row = $__r->fetch_assoc())) $__hsKey = (string)$__row['v'];
            if ($__hsKey === '') {
                $__hsKey = bin2hex(random_bytes(16));
                $__st = $__c->prepare("INSERT INTO cms_settings (k,v) VALUES ('hs_admin_key',?) ON DUPLICATE KEY UPDATE v=VALUES(v)");
                $__st->bind_param('s', $__hsKey); $__st->execute(); $__st->close();
            }
            $__c->close();
        }
    } catch (Throwable $__e) {}
    define('ADMIN_KEY', $__hsKey);
}
// ===== CMS 独立版引导结束 =====

ini_set('display_errors', '0');
ini_set('log_errors', '1');
ob_start();
register_shutdown_function(function () {
    $e = error_get_last();
    if (!$e) return;
    $isFatal = in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true);
    if (!$isFatal) return;
    while (ob_get_level() > 0) { @ob_end_clean(); }
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(500);
    }
    echo json_encode(['ok' => false, 'error' => 'server_fatal', 'message' => $e['message'], 'line' => $e['line']], JSON_UNESCAPED_UNICODE);
});

// ---------------- 基础工具 ----------------

function dk_hs_json($d) {
    while (ob_get_level() > 0) { @ob_end_clean(); }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($d, JSON_UNESCAPED_UNICODE);
    exit;
}

function dk_hs_fail($err, $msg = '') {
    $d = ['ok' => false, 'error' => $err];
    if ($msg !== '') $d['msg'] = $msg;
    dk_hs_json($d);
}

function dk_hs_body() {
    $raw = file_get_contents('php://input');
    $j = json_decode((string)$raw, true);
    return is_array($j) ? $j : [];
}

// 拼音首字母（GB2312 一级字库按拼音排序的边界表法，覆盖常用 3755 字；生僻字回退为空）
function dk_hs_py_initial($ch) {
    if (preg_match('/[a-zA-Z0-9]/', $ch)) return strtolower($ch);
    if (!function_exists('iconv')) return '';
    $gb = @iconv('UTF-8', 'GB2312//IGNORE', $ch);
    if ($gb === false || strlen($gb) !== 2) return '';
    $asc = ord($gb[0]) * 256 + ord($gb[1]) - 65536;
    static $map = [
        [-20319, -20284, 'A'], [-20283, -19776, 'B'], [-19775, -19219, 'C'],
        [-19218, -18711, 'D'], [-18710, -18527, 'E'], [-18526, -18240, 'F'],
        [-18239, -17923, 'G'], [-17922, -17418, 'H'], [-17417, -16475, 'J'],
        [-16474, -16213, 'K'], [-16212, -15641, 'L'], [-15640, -15166, 'M'],
        [-15165, -14923, 'N'], [-14922, -14915, 'O'], [-14914, -14631, 'P'],
        [-14630, -14150, 'Q'], [-14149, -14091, 'R'], [-14090, -13319, 'S'],
        [-13318, -12839, 'T'], [-12838, -12557, 'W'], [-12556, -11848, 'X'],
        [-11847, -11056, 'Y'], [-11055, -10247, 'Z'],
    ];
    foreach ($map as $m) {
        if ($asc >= $m[0] && $asc <= $m[1]) return strtolower($m[2]);
    }
    return '';
}

function dk_hs_py($s) {
    $s = trim((string)$s);
    if ($s === '' || !function_exists('iconv')) return '';
    $chars = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY);
    if (!is_array($chars)) return '';
    $out = '';
    foreach ($chars as $c) $out .= dk_hs_py_initial($c);
    return strtoupper(substr($out, 0, 64));
}

function dk_hs_base_url() {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443);
    $scheme = $https ? 'https' : 'http';
    $host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '';
    $dir = rtrim(str_replace('\\', '/', dirname(isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '/license/huashu.php')), '/');
    return $scheme . '://' . $host . $dir . '/';
}

function dk_hs_parse_size($v) {
    $v = trim((string)$v);
    $n = (float)$v;
    if (stripos($v, 'G') !== false) $n *= 1024 * 1024 * 1024;
    elseif (stripos($v, 'M') !== false) $n *= 1024 * 1024;
    elseif (stripos($v, 'K') !== false) $n *= 1024;
    return (int)$n;
}

// ---------------- 数据表 ----------------

function dk_hs_ensure_tables($conn) {
    static $done = false;
    if ($done) return;
    $done = true;
    $sqls = [
        "CREATE TABLE IF NOT EXISTS dk_hs_libs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(100) NOT NULL DEFAULT '',
            type VARCHAR(20) NOT NULL DEFAULT 'text',
            token VARCHAR(40) NOT NULL DEFAULT '',
            enabled TINYINT NOT NULL DEFAULT 1,
            created_at DATETIME DEFAULT NULL,
            KEY token (token)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS dk_hs_groups (
            id INT AUTO_INCREMENT PRIMARY KEY,
            lib_id INT NOT NULL DEFAULT 0,
            parent_id INT NOT NULL DEFAULT 0,
            name VARCHAR(100) NOT NULL DEFAULT '',
            sort INT NOT NULL DEFAULT 0,
            created_at DATETIME DEFAULT NULL,
            KEY lib (lib_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS dk_hs_items (
            id INT AUTO_INCREMENT PRIMARY KEY,
            lib_id INT NOT NULL DEFAULT 0,
            group_id INT NOT NULL DEFAULT 0,
            title VARCHAR(200) NOT NULL DEFAULT '',
            type VARCHAR(20) NOT NULL DEFAULT 'text',
            content MEDIUMTEXT,
            file_url VARCHAR(600) DEFAULT '',
            tags VARCHAR(300) DEFAULT '',
            color VARCHAR(20) NOT NULL DEFAULT '',
            bgcol VARCHAR(20) NOT NULL DEFAULT '',
            py VARCHAR(100) DEFAULT '',
            sort INT NOT NULL DEFAULT 0,
            created_at DATETIME DEFAULT NULL,
            updated_at DATETIME DEFAULT NULL,
            KEY lib (lib_id),
            KEY grp (group_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];
    foreach ($sqls as $s) {
        try { $conn->query($s); } catch (Throwable $e) {}
    }
    // v2：存量表补 color 列（话术标题颜色）
    $hasColor = false;
    try { $hasColor = $conn->query("SELECT color FROM dk_hs_items LIMIT 1"); } catch (Throwable $e) { $hasColor = false; }
    if ($hasColor === false) {
        try { $conn->query("ALTER TABLE dk_hs_items ADD COLUMN color VARCHAR(20) NOT NULL DEFAULT '' AFTER tags"); } catch (Throwable $e2) {}
    }
    // v4：存量表补 bgcol 列（标题背景颜色，圆角胶囊）
    $hasBg = false;
    try { $hasBg = $conn->query("SELECT bgcol FROM dk_hs_items LIMIT 1"); } catch (Throwable $e) { $hasBg = false; }
    if ($hasBg === false) {
        try { $conn->query("ALTER TABLE dk_hs_items ADD COLUMN bgcol VARCHAR(20) NOT NULL DEFAULT '' AFTER color"); } catch (Throwable $e2) {}
    }
}

// ---------------- 请求入口与鉴权 ----------------

$conn = db_connect();
dk_hs_ensure_tables($conn);

$K = isset($_GET['k']) ? (string)$_GET['k'] : (isset($_POST['k']) ? (string)$_POST['k'] : '');
$action = isset($_GET['a']) ? (string)$_GET['a'] : (isset($_POST['a']) ? (string)$_POST['a'] : '');

$MODE = '';            // manager | lib
$LIB = null;
$ADMIN_KEY_STR = (string)ADMIN_KEY;

if ($ADMIN_KEY_STR !== '' && $K !== '' && hash_equals($ADMIN_KEY_STR, $K)) {
    $MODE = 'manager';
} else {
    // 库 token 模式
    $st = $conn->prepare("SELECT id, name, type, token, enabled FROM dk_hs_libs WHERE token = ? LIMIT 1");
    $lib = null;
    if ($st) {
        $st->bind_param('s', $K);
        $st->execute();
        $lib = $st->get_result()->fetch_assoc();
        $st->close();
    }
    if ($lib) {
        $MODE = 'lib';
        $LIB = $lib;
    }
}

// ---------------- 管理端接口（k=ADMIN_KEY）----------------

if ($MODE === 'manager' && $action !== '') {
    $method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');

    if ($action === 'libs' && $method === 'GET') {
        $libs = [];
        $res = $conn->query("SELECT id, name, type, token, enabled, created_at FROM dk_hs_libs ORDER BY id DESC");
        if ($res) while ($r = $res->fetch_assoc()) $libs[] = $r;
        $gcnt = [];
        $res = $conn->query("SELECT lib_id, COUNT(*) c FROM dk_hs_groups GROUP BY lib_id");
        if ($res) while ($r = $res->fetch_assoc()) $gcnt[(int)$r['lib_id']] = (int)$r['c'];
        $icnt = [];
        $res = $conn->query("SELECT lib_id, COUNT(*) c FROM dk_hs_items GROUP BY lib_id");
        if ($res) while ($r = $res->fetch_assoc()) $icnt[(int)$r['lib_id']] = (int)$r['c'];
        foreach ($libs as &$l) {
            $lid = (int)$l['id'];
            $l['groups'] = isset($gcnt[$lid]) ? $gcnt[$lid] : 0;
            $l['items'] = isset($icnt[$lid]) ? $icnt[$lid] : 0;
            $l['url'] = dk_hs_base_url() . 'huashu.php?k=' . $l['token'];
        }
        unset($l);
        dk_hs_json(['ok' => true, 'libs' => $libs]);
    }

    if ($action === 'lib_save' && $method === 'POST') {
        $b = dk_hs_body();
        $id = isset($b['id']) ? (int)$b['id'] : 0;
        $name = trim((string)($b['name'] ?? ''));
        $type = trim((string)($b['type'] ?? 'text'));
        if (!in_array($type, ['text', 'image', 'video'], true)) $type = 'text';
        if ($name === '') dk_hs_fail('name_required', '请填写话术库名称');
        $now = date('Y-m-d H:i:s');
        if ($id > 0) {
            $st = $conn->prepare("UPDATE dk_hs_libs SET name=?, type=? WHERE id=?");
            $st->bind_param('ssi', $name, $type, $id);
            $st->execute();
            $st->close();
            dk_hs_json(['ok' => true, 'id' => $id]);
        } else {
            $token = bin2hex(random_bytes(16));
            $st = $conn->prepare("INSERT INTO dk_hs_libs (name, type, token, enabled, created_at) VALUES (?,?,?,1,?)");
            $st->bind_param('ssss', $name, $type, $token, $now);
            $st->execute();
            $nid = $conn->insert_id;
            $st->close();
            dk_hs_json(['ok' => true, 'id' => $nid, 'token' => $token]);
        }
    }

    if ($action === 'lib_copy' && $method === 'POST') {
        // 整库复制：新库（新 token）+ 全部分组（保持层级与排序）+ 全部话术
        $b = dk_hs_body();
        $id = (int)($b['id'] ?? 0);
        $st = $conn->prepare("SELECT name,type,enabled FROM dk_hs_libs WHERE id=?");
        $st->bind_param('i', $id);
        $st->execute();
        $lib = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$lib) dk_hs_fail('not_found', '话术库不存在');
        $newName = mb_substr($lib['name'] . '-副本', 0, 100);
        $token = bin2hex(random_bytes(16));
        $now = date('Y-m-d H:i:s');
        $st = $conn->prepare("INSERT INTO dk_hs_libs (name, type, token, enabled, created_at) VALUES (?,?,?,?,?)");
        $st->bind_param('sssis', $newName, $lib['type'], $token, $lib['enabled'], $now);
        $st->execute();
        $newId = $conn->insert_id;
        $st->close();
        // 分组：先一级后二级，边插边建新旧 id 映射
        $st = $conn->prepare("SELECT id,parent_id,name,sort FROM dk_hs_groups WHERE lib_id=? ORDER BY parent_id,id");
        $st->bind_param('i', $id);
        $st->execute();
        $rs = $st->get_result();
        $grows = [];
        while ($r = $rs->fetch_assoc()) $grows[] = $r;
        $st->close();
        $gmap = [];
        foreach ($grows as $g) {
            $np = isset($gmap[(int)$g['parent_id']]) ? $gmap[(int)$g['parent_id']] : 0;
            $st = $conn->prepare("INSERT INTO dk_hs_groups (lib_id, parent_id, name, sort, created_at) VALUES (?,?,?,?,?)");
            $st->bind_param('iisis', $newId, $np, $g['name'], $g['sort'], $now);
            $st->execute();
            $gmap[(int)$g['id']] = $conn->insert_id;
            $st->close();
        }
        // 话术
        $st = $conn->prepare("SELECT group_id,title,type,content,file_url,tags,color,bgcol,py,sort FROM dk_hs_items WHERE lib_id=?");
        $st->bind_param('i', $id);
        $st->execute();
        $rs = $st->get_result();
        $irows = [];
        while ($r = $rs->fetch_assoc()) $irows[] = $r;
        $st->close();
        foreach ($irows as $it) {
            $ng = isset($gmap[(int)$it['group_id']]) ? $gmap[(int)$it['group_id']] : 0;
            $st = $conn->prepare("INSERT INTO dk_hs_items (lib_id,group_id,title,type,content,file_url,tags,color,bgcol,py,sort,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)");
            $st->bind_param('iissssssssiss', $newId, $ng, $it['title'], $it['type'], $it['content'], $it['file_url'], $it['tags'], $it['color'], $it['bgcol'], $it['py'], $it['sort'], $now, $now);
            $st->execute();
            $st->close();
        }
        dk_hs_json(['ok' => true, 'id' => $newId, 'token' => $token]);
    }

    if ($action === 'lib_token' && $method === 'POST') {
        $b = dk_hs_body();
        $id = (int)($b['id'] ?? 0);
        $token = bin2hex(random_bytes(16));
        $st = $conn->prepare("UPDATE dk_hs_libs SET token=? WHERE id=?");
        $st->bind_param('si', $token, $id);
        $st->execute();
        $st->close();
        dk_hs_json(['ok' => true, 'token' => $token]);
    }

    if ($action === 'lib_toggle' && $method === 'POST') {
        $b = dk_hs_body();
        $id = (int)($b['id'] ?? 0);
        try { $conn->query("UPDATE dk_hs_libs SET enabled = 1 - enabled WHERE id=" . $id); } catch (Throwable $e) {}
        dk_hs_json(['ok' => true]);
    }

    if ($action === 'lib_del' && $method === 'POST') {
        $b = dk_hs_body();
        $id = (int)($b['id'] ?? 0);
        $st = $conn->prepare("DELETE FROM dk_hs_items WHERE lib_id=?");
        $st->bind_param('i', $id); $st->execute(); $st->close();
        $st = $conn->prepare("DELETE FROM dk_hs_groups WHERE lib_id=?");
        $st->bind_param('i', $id); $st->execute(); $st->close();
        $st = $conn->prepare("DELETE FROM dk_hs_libs WHERE id=?");
        $st->bind_param('i', $id); $st->execute(); $st->close();
        dk_hs_json(['ok' => true]);
    }

    dk_hs_fail('unknown_action');
}

// ---------------- 库端接口（k=库token）----------------

if ($MODE === 'lib' && $action !== '') {
    $method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $libId = (int)$LIB['id'];

    if ((int)$LIB['enabled'] !== 1 && $action !== 'data') dk_hs_fail('lib_disabled', '该话术库已停用');

    if ($action === 'data' && $method === 'GET') {
        $groups = [];
        $st = $conn->prepare("SELECT id, parent_id, name, sort FROM dk_hs_groups WHERE lib_id=? ORDER BY sort ASC, id ASC");
        $st->bind_param('i', $libId);
        $st->execute();
        $res = $st->get_result();
        while ($r = $res->fetch_assoc()) $groups[] = $r;
        $st->close();
        $items = [];
        $st = $conn->prepare("SELECT id, group_id, title, type, content, file_url, tags, color, bgcol, py, sort, created_at, updated_at FROM dk_hs_items WHERE lib_id=? ORDER BY sort ASC, id ASC");
        $st->bind_param('i', $libId);
        $st->execute();
        $res = $st->get_result();
        while ($r = $res->fetch_assoc()) $items[] = $r;
        $st->close();
        dk_hs_json([
            'ok' => true,
            'lib' => ['id' => $libId, 'name' => $LIB['name'], 'type' => $LIB['type'], 'enabled' => (int)$LIB['enabled']],
            'groups' => $groups,
            'items' => $items,
        ]);
    }

    // ---- 素材：新增 / 保存 ----
    if ($action === 'save_item' && $method === 'POST') {
        $b = dk_hs_body();
        $id = (int)($b['id'] ?? 0);
        $gid = (int)($b['group_id'] ?? 0);
        $title = mb_substr(trim((string)($b['title'] ?? '')), 0, 200);
        $type = (string)($b['type'] ?? 'text');
        if (!in_array($type, ['text', 'article', 'image', 'video', 'link', 'file'], true)) $type = 'text';
        $content = (string)($b['content'] ?? '');
        if (in_array($type, ['text', 'article'], true) && $content === '') dk_hs_fail('content_required', '话术内容不能为空');
        if ($type === 'link') {
            // 链接类型允许「链接 + 说明文字」（可直接粘贴给客户看），不再强制以 http 开头
            $content = trim($content);
            if ($content === '') dk_hs_fail('content_required', '请填写链接或说明内容');
        }
        $fileUrl = trim((string)($b['file_url'] ?? ''));
        if (in_array($type, ['image', 'video', 'file'], true) && $fileUrl !== '' && !preg_match('#^https?://#i', $fileUrl)) $fileUrl = '';
        if ($type === 'image' && $fileUrl === '' && $content !== '' && preg_match('#^https?://#i', trim($content))) {
            $fileUrl = trim($content); $content = '';
        }
        if ($type === 'image' && $fileUrl === '') dk_hs_fail('file_required', '请上传图片或填写图片外链');
        if (in_array($type, ['video', 'file'], true) && $fileUrl === '' && trim($content) === '') dk_hs_fail('content_required', '请填写内容（可粘贴链接并换行写说明）');
        $tags = mb_substr(trim((string)($b['tags'] ?? '')), 0, 300);
        $colorRaw = trim((string)($b['color'] ?? ''));
        $color = preg_match('/^#[0-9a-fA-F]{6}$/', $colorRaw) ? $colorRaw : '';
        $bgRaw = trim((string)($b['bgcol'] ?? ''));
        $bgcol = preg_match('/^#[0-9a-fA-F]{6}$/', $bgRaw) ? $bgRaw : '';
        $py = dk_hs_py($title . ' ' . $tags);
        $now = date('Y-m-d H:i:s');
        if ($id > 0) {
            $st = $conn->prepare("UPDATE dk_hs_items SET group_id=?, title=?, type=?, content=?, file_url=?, tags=?, color=?, bgcol=?, py=?, updated_at=? WHERE id=? AND lib_id=?");
            $st->bind_param('isssssssssii', $gid, $title, $type, $content, $fileUrl, $tags, $color, $bgcol, $py, $now, $id, $libId);
            $st->execute();
            $st->close();
            dk_hs_json(['ok' => true, 'id' => $id]);
        } else {
            $st = $conn->prepare("SELECT COALESCE(MAX(sort),0)+1 FROM dk_hs_items WHERE lib_id=?");
            $st->bind_param('i', $libId);
            $st->execute();
            $row = $st->get_result()->fetch_row();
            $st->close();
            $sort = $row ? (int)$row[0] : 1;
            $st = $conn->prepare("INSERT INTO dk_hs_items (lib_id, group_id, title, type, content, file_url, tags, color, bgcol, py, sort, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)");
            $st->bind_param('iissssssssiss', $libId, $gid, $title, $type, $content, $fileUrl, $tags, $color, $bgcol, $py, $sort, $now, $now);
            $st->execute();
            $nid = $conn->insert_id;
            $st->close();
            dk_hs_json(['ok' => true, 'id' => $nid]);
        }
    }

    if ($action === 'del_item' && $method === 'POST') {
        $b = dk_hs_body();
        $id = (int)($b['id'] ?? 0);
        $st = $conn->prepare("DELETE FROM dk_hs_items WHERE id=? AND lib_id=?");
        $st->bind_param('ii', $id, $libId);
        $st->execute();
        $st->close();
        dk_hs_json(['ok' => true]);
    }

    // ---- 素材排序：上移 / 下移（仅在同一分组内交换）----
    // 修正：原按「全库 sort 单链」相邻交换，当某分组条目在全局 sort 中与其他分组交错时，
    // 上/下会越过分组边界去和别的组条目交换，导致图片分组等「调序看起来没反应」。
    // 现改为只在本分组内按 sort 排序后相邻交换，再重写本分组 sort=1..n（分组间互不影响）。
    if ($action === 'move_item' && $method === 'POST') {
        $b = dk_hs_body();
        $id = (int)($b['id'] ?? 0);
        $dir = (($b['dir'] ?? '') === 'up') ? -1 : 1;
        $st = $conn->prepare("SELECT group_id FROM dk_hs_items WHERE id=? AND lib_id=?");
        $st->bind_param('ii', $id, $libId);
        $st->execute();
        $me = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$me) dk_hs_json(['ok' => true]);
        $gid = (int)$me['group_id'];
        $st = $conn->prepare("SELECT id, sort FROM dk_hs_items WHERE lib_id=? AND group_id=? ORDER BY sort ASC, id ASC");
        $st->bind_param('ii', $libId, $gid);
        $st->execute();
        $res = $st->get_result();
        $rows = [];
        while ($r = $res->fetch_assoc()) $rows[] = $r;
        $st->close();
        $idx = -1;
        for ($i = 0; $i < count($rows); $i++) { if ((int)$rows[$i]['id'] === $id) { $idx = $i; break; } }
        $j = $idx + $dir;
        if ($idx >= 0 && $j >= 0 && $j < count($rows)) {
            $tmp = $rows[$idx]; $rows[$idx] = $rows[$j]; $rows[$j] = $tmp;
            foreach ($rows as $i2 => $r2) {
                $st = $conn->prepare("UPDATE dk_hs_items SET sort=? WHERE id=? AND lib_id=?");
                $s2 = $i2 + 1;
                $st->bind_param('iii', $s2, $r2['id'], $libId);
                $st->execute();
                $st->close();
            }
        }
        dk_hs_json(['ok' => true]);
    }

    // ---- 分组 ----
    if ($action === 'save_group' && $method === 'POST') {
        $b = dk_hs_body();
        $id = (int)($b['id'] ?? 0);
        $pid = (int)($b['parent_id'] ?? 0);
        $name = mb_substr(trim((string)($b['name'] ?? '')), 0, 100);
        if ($name === '') dk_hs_fail('name_required', '请填写分组名称');
        if ($pid > 0) {
            // 父分组必须属于本库且是一级分组（仅两级树）
            $st = $conn->prepare("SELECT id FROM dk_hs_groups WHERE id=? AND lib_id=? AND parent_id=0");
            $st->bind_param('ii', $pid, $libId);
            $st->execute();
            $ok = $st->get_result()->fetch_row();
            $st->close();
            if (!$ok) $pid = 0;
        }
        if ($id > 0) {
            if ($pid === $id) dk_hs_fail('bad_parent', '父分组不能是自己');
            $st = $conn->prepare("SELECT sort,parent_id FROM dk_hs_groups WHERE id=? AND lib_id=?");
            $st->bind_param('ii', $id, $libId);
            $st->execute();
            $oldRow = $st->get_result()->fetch_assoc();
            $st->close();
            if (!$oldRow) dk_hs_fail('not_found', '分组不存在');
            $oldSort = (int)$oldRow['sort'];
            $oldPid = (int)$oldRow['parent_id'];
            $st = $conn->prepare("UPDATE dk_hs_groups SET parent_id=?, name=? WHERE id=? AND lib_id=?");
            $st->bind_param('isii', $pid, $name, $id, $libId);
            $st->execute();
            $st->close();
            if (isset($b['sort'])) {
                $sv = (int)$b['sort'];
                if ($sv >= 1 && $sv !== $oldSort) {
                    if ($oldPid === $pid) {
                        if ($sv < $oldSort) {
                            $st2 = $conn->prepare("UPDATE dk_hs_groups SET sort=sort+1 WHERE lib_id=? AND parent_id=? AND sort>=? AND sort<? AND id<>?");
                            $st2->bind_param('iiiii', $libId, $pid, $sv, $oldSort, $id);
                        } else {
                            $st2 = $conn->prepare("UPDATE dk_hs_groups SET sort=sort-1 WHERE lib_id=? AND parent_id=? AND sort>? AND sort<=? AND id<>?");
                            $st2->bind_param('iiiii', $libId, $pid, $oldSort, $sv, $id);
                        }
                    } else {
                        $st2 = $conn->prepare("UPDATE dk_hs_groups SET sort=sort+1 WHERE lib_id=? AND parent_id=? AND sort>=?");
                        $st2->bind_param('iii', $libId, $pid, $sv);
                    }
                    $st2->execute();
                    $st2->close();
                    $st2 = $conn->prepare("UPDATE dk_hs_groups SET sort=? WHERE id=? AND lib_id=?");
                    $st2->bind_param('iii', $sv, $id, $libId);
                    $st2->execute();
                    $st2->close();
                }
            }
            dk_hs_json(['ok' => true, 'id' => $id]);
        } else {
            $st = $conn->prepare("SELECT COALESCE(MAX(sort),0)+1 FROM dk_hs_groups WHERE lib_id=? AND parent_id=?");
            $st->bind_param('ii', $libId, $pid);
            $st->execute();
            $row = $st->get_result()->fetch_row();
            $st->close();
            $sort = $row ? (int)$row[0] : 1;
            if (isset($b['sort'])) {
                $sv = (int)$b['sort'];
                if ($sv >= 1) $sort = $sv;
            }
            $st = $conn->prepare("UPDATE dk_hs_groups SET sort=sort+1 WHERE lib_id=? AND parent_id=? AND sort>=?");
            $st->bind_param('iii', $libId, $pid, $sort);
            $st->execute();
            $st->close();
            $now = date('Y-m-d H:i:s');
            $st = $conn->prepare("INSERT INTO dk_hs_groups (lib_id, parent_id, name, sort, created_at) VALUES (?,?,?,?,?)");
            $st->bind_param('iisss', $libId, $pid, $name, $sort, $now);
            $st->execute();
            $nid = $conn->insert_id;
            $st->close();
            dk_hs_json(['ok' => true, 'id' => $nid]);
        }
    }

    if ($action === 'del_group' && $method === 'POST') {
        $b = dk_hs_body();
        $id = (int)($b['id'] ?? 0);
        // 收集本分组 + 子分组
        $ids = [$id];
        $st = $conn->prepare("SELECT id FROM dk_hs_groups WHERE parent_id=? AND lib_id=?");
        $st->bind_param('ii', $id, $libId);
        $st->execute();
        $res = $st->get_result();
        while ($r = $res->fetch_assoc()) $ids[] = (int)$r['id'];
        $st->close();
        $in = implode(',', array_map('intval', $ids));
        try { $conn->query("UPDATE dk_hs_items SET group_id=0 WHERE lib_id=$libId AND group_id IN ($in)"); } catch (Throwable $e) {}
        try { $conn->query("DELETE FROM dk_hs_groups WHERE lib_id=$libId AND id IN ($in)"); } catch (Throwable $e) {}
        dk_hs_json(['ok' => true]);
    }

    if ($action === 'move_group' && $method === 'POST') {
        $b = dk_hs_body();
        $id = (int)($b['id'] ?? 0);
        $dir = (($b['dir'] ?? '') === 'up') ? -1 : 1;
        $st = $conn->prepare("SELECT id, parent_id FROM dk_hs_groups WHERE id=? AND lib_id=?");
        $st->bind_param('ii', $id, $libId);
        $st->execute();
        $me = $st->get_result()->fetch_assoc();
        $st->close();
        if ($me) {
            $pid = (int)$me['parent_id'];
            $st = $conn->prepare("SELECT id FROM dk_hs_groups WHERE parent_id=? AND lib_id=? ORDER BY sort ASC, id ASC");
            $st->bind_param('ii', $pid, $libId);
            $st->execute();
            $res = $st->get_result();
            $rows = [];
            while ($r = $res->fetch_assoc()) $rows[] = (int)$r['id'];
            $st->close();
            $idx = array_search($id, $rows);
            $j = $idx + $dir;
            if ($idx !== false && $j >= 0 && $j < count($rows)) {
                $tmp = $rows[$idx]; $rows[$idx] = $rows[$j]; $rows[$j] = $tmp;
                foreach ($rows as $i2 => $gid2) {
                    $st = $conn->prepare("UPDATE dk_hs_groups SET sort=? WHERE id=? AND lib_id=?");
                    $s2 = $i2 + 1;
                    $st->bind_param('iii', $s2, $gid2, $libId);
                    $st->execute();
                    $st->close();
                }
            }
        }
        dk_hs_json(['ok' => true]);
    }

    // ---- 上传 ----
    if ($action === 'upload' && $method === 'POST') {
        $kind = (string)($_POST['kind'] ?? 'file');
        $allow = [
            'image' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'],
            'video' => ['mp4', 'mov', 'm4v', 'webm'],
            'file'  => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'mp4', 'mov', 'm4v', 'webm', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'md', 'csv', 'zip', 'rar'],
        ];
        $exts = isset($allow[$kind]) ? $allow[$kind] : $allow['file'];
        if (empty($_FILES['f']) || !is_uploaded_file($_FILES['f']['tmp_name'])) dk_hs_fail('no_file', '未收到文件');
        $orig = (string)$_FILES['f']['name'];
        $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
        if (!in_array($ext, $exts, true)) dk_hs_fail('bad_ext', '不支持的文件类型：' . $ext);
        $maxBytes = dk_hs_parse_size(ini_get('upload_max_filesize'));
        if ((int)$_FILES['f']['size'] > $maxBytes) dk_hs_fail('too_large', '文件超过服务器上限 ' . ini_get('upload_max_filesize'));
        $root = __DIR__ . '/hsuploads/lib' . $libId;
        if (!is_dir($root)) { @mkdir($root, 0755, true); }
        $sub = $root . '/' . date('Ym');
        if (!is_dir($sub)) { @mkdir($sub, 0755, true); }
        $ht = $root . '/.htaccess';
        if (!is_file($ht)) {
            @file_put_contents($ht, "# 禁止脚本执行与目录列举（话术库上传目录）\n<FilesMatch \"\\.(php|php3|php4|php5|php7|phtml|phar|cgi|pl|py|sh|asp|aspx|jsp)$\">\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n</FilesMatch>\nOptions -Indexes\n");
        }
        $rel = date('Ym') . '/' . bin2hex(random_bytes(8)) . '.' . $ext;
        if (!@move_uploaded_file($_FILES['f']['tmp_name'], $root . '/' . $rel)) dk_hs_fail('save_error', '保存文件失败');
        dk_hs_json(['ok' => true, 'url' => dk_hs_base_url() . 'hsuploads/lib' . $libId . '/' . $rel]);
    }

    dk_hs_fail('unknown_action');
}

// ---------------- 页面渲染 ----------------

function dk_hs_page_invalid() {
    http_response_code(200);
    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: noindex');
    echo '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>链接无效</title></head>';
    echo '<body style="font-family:-apple-system,PingFang SC,sans-serif;background:#f3f4f6;display:flex;min-height:100vh;align-items:center;justify-content:center;margin:0">';
    echo '<div class="hs-invalid" style="text-align:center;padding:40px 24px;background:#fff;border-radius:14px;box-shadow:0 4px 24px rgba(0,0,0,.08);max-width:340px">';
    echo '<div style="font-size:44px">💬</div><h2 style="font-size:18px;color:#111827;margin:12px 0 8px">链接无效</h2>';
    echo '<p style="font-size:14px;color:#6b7280;margin:0">话术库链接不正确或已被重置，请联系管理员获取最新链接。</p></div></body></html>';
    exit;
}

if ($MODE === '') dk_hs_page_invalid();

$cfg = [
    'mode' => $MODE,
    'k' => $K,
    'lib' => $LIB ? ['id' => (int)$LIB['id'], 'name' => (string)$LIB['name'], 'type' => (string)$LIB['type'], 'enabled' => (int)$LIB['enabled']] : null,
    'maxUpload' => ini_get('upload_max_filesize') ?: '2M',
];
header('X-Robots-Tag: noindex');
?>
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=5,user-scalable=yes,viewport-fit=cover">
<meta name="robots" content="noindex">
<title><?php echo $MODE === 'manager' ? '话术库管理' : htmlspecialchars($LIB['name'], ENT_QUOTES, 'UTF-8'); ?></title>
<style>
*{box-sizing:border-box;-webkit-tap-highlight-color:transparent}
body{margin:0;font-family:-apple-system,BlinkMacSystemFont,"PingFang SC","Microsoft YaHei",sans-serif;background:#f3f4f6;color:#111827;font-size:13px}
button{font-family:inherit;cursor:pointer}
input,select,textarea{font-family:inherit;font-size:15px}
.hs-wrap{max-width:920px;margin:0 auto;min-height:100vh;display:flex;flex-direction:column}
.hs-top{background:#fff;border-bottom:1px solid #e5e7eb;padding:8px 10px;display:flex;align-items:center;gap:8px;flex-wrap:wrap;position:sticky;top:0;z-index:20}
.hs-top .ttl{font-size:17px;font-weight:700;display:flex;align-items:center;gap:8px;min-width:0;flex:1 1 auto}
.hs-top .ttl .nm{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.badge{display:inline-block;padding:1px 8px;border-radius:999px;font-size:11px;font-weight:700;white-space:nowrap}
.badge.text{background:#eff6ff;color:#2563eb}.badge.image{background:#fef3c7;color:#b45309}.badge.video{background:#fce7f3;color:#be185d}
.badge.off{background:#f3f4f6;color:#9ca3af}
.hs-search{flex:1 1 140px;min-width:140px;position:relative}
.hs-search input{width:100%;padding:6px 8px 6px 26px;border:1.5px solid #e5e7eb;border-radius:8px;outline:none;background:#f9fafb;font-size:13px}
.hs-search input:focus{border-color:#2563eb;background:#fff}
.hs-search .mag{position:absolute;left:7px;top:50%;transform:translateY(-50%);color:#9ca3af;font-size:12px}
.hs-btn{border:none;border-radius:10px;padding:9px 14px;font-size:14px;font-weight:600;background:#2563eb;color:#fff;white-space:nowrap}
.hs-btn:active{opacity:.85}
.hs-btn.gray{background:#e5e7eb;color:#374151}
.hs-btn.red{background:#fee2e2;color:#dc2626}
.hs-btn.sm{padding:3px 8px;font-size:11px;border-radius:7px}
.hs-body{flex:1;display:flex;min-height:0;align-items:stretch}
.hs-side{width:230px;flex:0 0 auto;background:#fff;border-right:1px solid #e5e7eb;padding:10px 8px;overflow-y:auto}
.hs-side .grp{padding:9px 10px;border-radius:9px;display:flex;align-items:center;gap:6px;cursor:pointer;font-size:14px;color:#374151}
.hs-side .grp.on{background:#eff6ff;color:#2563eb;font-weight:600}
.hs-side .grp .cnt{margin-left:auto;font-size:11px;color:#9ca3af}
.hs-side .grp.sub{padding-left:26px}
.hs-side .grp .ops{margin-left:auto;display:none;gap:2px}
.hs-side .grp:hover .ops,.hs-side .grp.on .ops{display:flex}
.hs-side .grp .ops button{border:none;background:none;font-size:13px;padding:2px 3px;color:#9ca3af;border-radius:5px}
.hs-side .grp .ops button:hover{background:#e5e7eb;color:#374151}
.hs-side .side-foot{padding:8px 4px;border-top:1px solid #f3f4f6;margin-top:8px}
.hs-main{flex:1;padding:10px 10px 74px;min-width:0;display:flex;flex-direction:column;gap:6px}
.hs-item{background:#fff;border-radius:9px;padding:8px 10px;box-shadow:0 1px 3px rgba(0,0,0,.05);display:flex;flex-direction:column;gap:4px;cursor:pointer;transition:box-shadow .15s}
.hs-item:hover{box-shadow:0 5px 16px rgba(37,99,235,.14);transform:translateY(-1px)}
.hs-item .row1{display:flex;align-items:flex-start;gap:8px}
.hs-item .it-title{font-weight:600;font-size:13px;flex:0 1 auto;width:fit-content;max-width:100%;min-width:0;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.hs-item .it-type{flex:0 0 auto;font-size:14px;line-height:1.2}
.hs-item .it-content{font-size:12px;line-height:1.5;color:#374151;white-space:pre-wrap;word-break:break-all;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
.hs-side .grp .dot{flex:0 0 auto;width:8px;height:8px;border-radius:50%}
.copy-hint{font-size:11px;color:#c0c4cc}
.hs-item .it-url{font-size:11px;color:#2563eb;word-break:break-all}
.hs-item .it-imgbox{width:100%;height:64px;background:#f8fafc;border:1px solid #eef1f5;border-radius:7px;overflow:hidden;display:flex;align-items:center;justify-content:center}
.hs-item .it-imgbox img{max-width:100%;max-height:100%;width:auto;height:auto;object-fit:contain}
.hs-item .tags{display:flex;flex-wrap:wrap;gap:6px}
.hs-item .tag{background:#f3f4f6;color:#6b7280;font-size:10px;padding:1px 6px;border-radius:999px}
.hs-item .acts{display:flex;align-items:center;gap:4px;flex-wrap:wrap}
.hs-item .meta{margin-left:auto;font-size:11px;color:#c0c4cc;display:flex;gap:6px;align-items:center}
.hs-item .meta button{border:none;background:none;color:#9ca3af;font-size:12px;padding:2px 3px;border-radius:5px}
.hs-item .meta button:hover{background:#f3f4f6;color:#374151}
.fab{position:fixed;right:12px;bottom:calc(62px + env(safe-area-inset-bottom));width:42px;height:42px;border-radius:50%;border:none;background:#2563eb;color:#fff;font-size:20px;box-shadow:0 6px 20px rgba(37,99,235,.45);z-index:30;display:flex;align-items:center;justify-content:center}
.fab:active{transform:scale(.94)}
.qref{flex:0 0 auto;margin-left:6px;border:none;background:#f3f4f6;color:#6b7280;min-width:30px;height:32px;border-radius:8px;font-size:16px;padding:0 8px}
.empty{text-align:center;color:#9ca3af;padding:30px 12px;font-size:12px}
.empty .big{font-size:40px;margin-bottom:10px}
.side-toggle{display:none}
.mask{position:fixed;inset:0;background:rgba(15,23,42,.45);z-index:40;opacity:0;visibility:hidden;transition:.2s}
.mask.open{opacity:1;visibility:visible}
.modal{position:fixed;inset:0;z-index:50;display:flex;align-items:flex-end;justify-content:center;opacity:0;visibility:hidden;transition:.2s}
.modal.open{opacity:1;visibility:visible}
.modal .mbox{background:#fff;width:100%;max-width:480px;max-height:88vh;overflow-y:auto;border-radius:16px 16px 0 0;padding:13px 12px calc(13px + env(safe-area-inset-bottom));transform:translateY(30px);transition:.22s}
.modal.open .mbox{transform:translateY(0)}
@media(min-width:600px){.modal{align-items:center}.modal .mbox{border-radius:14px}}
.mbox h3{margin:0 0 10px;font-size:15px;display:flex;align-items:center}
.mbox .x{margin-left:auto;border:none;background:none;font-size:20px;color:#9ca3af;padding:2px 6px}
.fld{margin-bottom:9px}
.fld label{display:block;font-size:11px;color:#6b7280;margin-bottom:4px;font-weight:600}
.fld input[type=text],.fld input[type=url],.fld select,.fld textarea{width:100%;padding:7px 9px;border:1.5px solid #e5e7eb;border-radius:8px;outline:none;background:#f9fafb;font-size:13px}
.fld input:focus,.fld select:focus,.fld textarea:focus{border-color:#2563eb;background:#fff}
.fld textarea{min-height:140px;resize:vertical;line-height:1.6}
.fld .hint{font-size:11px;color:#9ca3af;margin-top:4px}
.segrow{display:flex;gap:8px;flex-wrap:wrap}
.segrow .opt{padding:5px 10px;border-radius:999px;border:1.5px solid #e5e7eb;background:#fff;font-size:12px;color:#374151}
.segrow .opt.on{border-color:#2563eb;background:#eff6ff;color:#2563eb;font-weight:700}
.fup{border:1.5px dashed #d1d5db;border-radius:10px;padding:12px;text-align:center;color:#6b7280;font-size:13px;background:#f9fafb}
.fup input{display:none}
.fup .picked{color:#16a34a;font-weight:600;word-break:break-all}
.mfoot{display:flex;gap:8px;margin-top:4px}
.mfoot button{flex:1;padding:9px;border-radius:9px;border:none;font-size:14px;font-weight:700}
.mfoot .ok{background:#2563eb;color:#fff}
.mfoot .cc{background:#f3f4f6;color:#374151}
.chips{display:flex;gap:5px;flex-wrap:wrap;padding:6px 8px;background:#fff;border-bottom:1px solid #eef0f3;flex:0 0 auto;position:sticky;top:0;z-index:15}
.chips::-webkit-scrollbar{display:none}
.chip{flex:0 0 auto;padding:4px 10px;border-radius:999px;background:#f3f4f6;color:#374151;font-size:11px;cursor:pointer;white-space:nowrap;border:1.5px solid transparent}
.chip:hover{background:#eef4ff;color:#2563eb}
.chip.on{background:#eef4ff;color:#2563eb;border-color:#bfdbfe;font-weight:700}
.sec{margin:0}
.sec-h{display:flex;align-items:center;gap:6px;padding:3px 8px;background:#eaf1fc;border:1px solid #dfe9fa;border-radius:7px;cursor:pointer;user-select:none}
.sec-h:hover{background:#dde8fa}
.sec-h .caret{color:#64748b;font-size:12px;transition:transform .18s;flex:0 0 auto}
.sec-h.closed .caret{transform:rotate(-90deg)}
.sec-h .snm{font-weight:700;font-size:12px;color:#1e293b;flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.sec-h .cnt{font-size:10px;color:#94a3b8;flex:0 0 auto}
.sec-h .sec-ops{display:flex;gap:2px;flex:0 0 auto}
.sec-h .sec-ops button{border:none;background:none;font-size:15px;color:#94a3b8;padding:5px 7px;border-radius:6px;white-space:nowrap}
.sec-h .sec-ops button:hover{background:#d7e5f8;color:#2563eb}
.sec-body{padding:3px 0 1px 2px;display:flex;flex-direction:column;gap:5px}
.bsearch{position:fixed;left:0;right:0;bottom:0;background:#fff;border-top:1px solid #e5e7eb;padding:7px 10px calc(7px + env(safe-area-inset-bottom));z-index:25;display:flex}
.bsearch .hs-search{flex:1}
.cdot{display:inline-block;width:11px;height:11px;border-radius:50%;vertical-align:-2px}
.hs-item .row1 .tags{margin-left:auto;flex:0 1 auto;flex-wrap:nowrap;gap:4px;overflow:hidden;max-width:62%}
.frow{display:flex;align-items:center;gap:8px}
.frow>label{margin-bottom:0;flex:0 0 auto}
.frow input,.frow select{flex:1;min-width:0}
.segrow.onerow{flex-wrap:wrap;row-gap:5px}
.segrow.onerow::-webkit-scrollbar{display:none}
.segrow .opt{flex:0 0 auto}
.cseg{flex:1;min-width:0}
.cseg .opt{padding:3px 7px}
.qclr{flex:0 0 auto;margin-left:6px;border:none;background:#f3f4f6;color:#6b7280;min-width:30px;height:32px;border-radius:8px;font-size:13px;padding:0 8px}
.smi:hover{background:#eff6ff}
.cpill{display:inline-block;padding:1px 7px;border-radius:999px;font-size:10px;line-height:1.5;font-weight:600}
.frow{gap:6px}
.frow>label{font-size:11px}
.segrow.onerow .opt{padding:4px 8px;font-size:11px}
.cseg .opt{padding:3px 6px}
.cdot{width:10px;height:10px}
@media(max-width:599px){.modal{align-items:stretch}.modal .mbox{max-width:100%;height:100%;max-height:100%;border-radius:0}}
/* 管理端 */
.lib-card{background:#fff;border-radius:12px;padding:14px;box-shadow:0 1px 3px rgba(0,0,0,.05);display:flex;flex-direction:column;gap:9px}
.lib-card .row1{display:flex;align-items:center;gap:8px}
.lib-card .nm{font-weight:700;font-size:16px;flex:1;min-width:0;word-break:break-all}
.lib-card .url{display:flex;gap:8px;align-items:center;background:#f9fafb;border:1px solid #e5e7eb;border-radius:9px;padding:7px 10px}
.lib-card .url .u{flex:1;font-size:12px;color:#6b7280;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;word-break:break-all}
.lib-card .ops{display:flex;gap:7px;flex-wrap:wrap}
.mgr-top{padding:16px 14px 4px;display:flex;align-items:center;gap:10px}
.mgr-top .ttl{font-size:19px;font-weight:800;flex:1}
.mgr-tip{font-size:12px;color:#9ca3af;padding:2px 16px 10px;line-height:1.6}
.toast{position:fixed;left:50%;bottom:78px;transform:translateX(-50%) translateY(20px);background:rgba(17,24,39,.92);color:#fff;font-size:13px;padding:8px 16px;border-radius:999px;z-index:99;opacity:0;transition:.25s;pointer-events:none;max-width:86vw}
.toast.show{opacity:1;transform:translateX(-50%) translateY(0)}
.disabled-veil{margin:40px auto;text-align:center;color:#9ca3af;font-size:14px;padding:30px;background:#fff;border-radius:12px;max-width:340px}
@media(max-width:719px){
  .hs-side{position:fixed;top:0;left:0;bottom:0;width:78vw;max-width:300px;z-index:45;transform:translateX(-102%);transition:.24s;box-shadow:4px 0 24px rgba(0,0,0,.12)}
  .hs-side.open{transform:translateX(0)}
  .side-toggle{display:inline-flex}
}
@media(min-width:720px){
  .hs-body{padding:0}
}
</style>
</head>
<body>
<div id="app"></div>
<div class="mask" id="mask" onclick="HS.closeAll()"></div>
<div class="toast" id="toast"></div>
<script>
var CFG = <?php echo json_encode($cfg, JSON_UNESCAPED_UNICODE); ?>;
</script>
<script>
(function(){
"use strict";
var K = CFG.k, MODE = CFG.mode, BASE = location.pathname + '?k=' + encodeURIComponent(K);
var S = {groups:[], items:[], lib:CFG.lib, q:'', collapsed:{}, chipGroup:null};

// ---------- 工具 ----------
function $(id){return document.getElementById(id);}
function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');}
function safeUrl(u){u=String(u||'').trim();return /^https?:\/\//i.test(u)?u:'';}
var TYPES={text:{n:'文本',i:'📝'},article:{n:'文章',i:'📰'},image:{n:'图片',i:'🖼️'},video:{n:'视频',i:'🎬'},link:{n:'链接',i:'🔗'},file:{n:'文件',i:'📄'}};
var LIBTYPES={text:{n:'话术库',i:'💬'},image:{n:'图片库',i:'🖼️'},video:{n:'视频库',i:'🎬'}};
function toast(t){var el=$('toast');el.textContent=t;el.classList.add('show');clearTimeout(el._t);el._t=setTimeout(function(){el.classList.remove('show');},1600);}
function copyText(t,msg){
  var done=function(){toast(msg||'已复制成功，去输入框粘贴即可发送');};
  if(navigator.clipboard&&window.isSecureContext){
    navigator.clipboard.writeText(t).then(done,function(){fallbackCopy(t,done);});
  }else{fallbackCopy(t,done);}
}
function copyItem(x){
  var txt=(x.type==='text'||x.type==='article')?(x.content||''):(x.type==='link'?(x.content||''):(safeUrl(x.file_url)||(x.content||'')));
  var u=(x.type==='image')?safeUrl(x.file_url):'';
  var doTxt=function(){if(txt)copyText(txt);};
  if(!u||!(navigator.clipboard&&window.ClipboardItem&&window.isSecureContext)){doTxt();return;}
  toast('图片复制中…');
  fetch(u,{mode:'cors',credentials:'omit'}).then(function(r){if(!r.ok)throw new Error('http');return r.blob();}).then(function(b){
    var m={};m[b.type||'image/png']=b;
    return navigator.clipboard.write([new ClipboardItem(m)]);
  }).then(function(){toast('已复制图片，去输入框粘贴即可发送');}).catch(function(){doTxt();});
}
function fallbackCopy(t,done){
  try{
    var ta=document.createElement('textarea');ta.value=t;ta.setAttribute('readonly','');
    ta.style.cssText='position:fixed;left:-9999px;top:0';
    document.body.appendChild(ta);ta.select();ta.setSelectionRange(0,t.length);
    var ok=document.execCommand('copy');document.body.removeChild(ta);
    if(ok)done();else toast('复制失败，请长按内容手动复制');
  }catch(e){toast('复制失败，请长按内容手动复制');}
}
function api(a,params,isForm){
  var opt={credentials:'same-origin'};
  if(isForm){opt.method='POST';opt.body=params;}
  else if(params){opt.method='POST';opt.headers={'Content-Type':'application/json'};opt.body=JSON.stringify(params);}
  else{opt.method='GET';}
  return fetch(BASE+'&a='+encodeURIComponent(a),opt).then(function(r){return r.json();}).then(function(d){
    if(!d||!d.ok){var m=(d&&d.msg)||(d&&d.error)||'操作失败';throw new Error(m);}
    return d;
  });
}
function fmtTime(s){if(!s)return '';return String(s).replace('T',' ').slice(5,16);}

// ---------- 弹窗 ----------
function openModal(html){
  var m=document.createElement('div');m.className='modal';m.innerHTML='<div class="mbox">'+html+'</div>';
  document.body.appendChild(m);
  requestAnimationFrame(function(){m.classList.add('open');});
  return m;
}
function closeModal(m){m.classList.remove('open');setTimeout(function(){if(m.parentNode)m.parentNode.removeChild(m);},220);}
function confirmBox(title,text,onOk,okTxt){
  var m=openModal('<h3>'+esc(title)+'</h3><p style="font-size:14px;color:#4b5563;line-height:1.7;margin:0 0 14px">'+text+'</p>'+
    '<div class="mfoot"><button class="cc" data-a="n">取消</button><button class="ok" data-a="y">'+esc(okTxt||'确定')+'</button></div>');
  m.querySelector('[data-a=n]').onclick=function(){closeModal(m);};
  m.querySelector('[data-a=y]').onclick=function(){closeModal(m);onOk();};
}

// ---------- 分组树 ----------
function groupChildren(pid){
  var out=[];for(var i=0;i<S.groups.length;i++){if(+S.groups[i].parent_id===+pid)out.push(S.groups[i]);}return out;
}
function groupDescIds(gid){
  var ids=[+gid],kids=groupChildren(gid);
  for(var i=0;i<kids.length;i++)ids=ids.concat(groupDescIds(kids[i].id));
  return ids;
}
function groupCount(gid){var n=0,ids=groupDescIds(gid);for(var i=0;i<S.items.length;i++){if(ids.indexOf(+S.items[i].group_id)>=0)n++;}return n;}

// ---------- 库端视图（客服宝式：分组条 + 分组折叠分区，话术嵌在分组下，单击复制） ----------
var GCOLORS=['#2563eb','#16a34a','#ea580c','#be185d','#7c3aed','#0891b2','#ca8a04','#dc2626'];
function gcolor(id){return GCOLORS[Math.abs(+id)%GCOLORS.length];}
function grpName(gid){for(var i=0;i<S.groups.length;i++)if(+S.groups[i].id===+gid)return S.groups[i].name;return '';}

function renderLib(){
  var lib=S.lib;
  var h='<div class="hs-wrap">'+
    '<div class="chips" id="chips"></div>'+
    '<main class="hs-main" id="main"></main>'+
    (lib.enabled===0?'':'<button class="fab" id="fab">＋</button>')+
    '<div class="bsearch"><div class="hs-search"><span class="mag">🔍</span><input id="q" placeholder="搜索：关键词 / 拼音首字母，支持模糊" value="'+esc(S.q)+'"></div><button class="qclr" id="qclr" type="button">✕</button><button class="qref" id="qref" type="button" title="刷新页面">⟳</button></div>'+
  '</div>';
  $('app').innerHTML=h;
  $('q').oninput=function(){S.q=this.value;renderChips();renderList();};
  var qb=$('qclr');
  if(qb)qb.onclick=function(){S.q='';$('q').value='';renderChips();renderList();$('q').focus();};
  var fb=$('fab');if(fb)fb.onclick=function(){openItemModal(null);};
  var fr=$('qref');if(fr)fr.onclick=function(){location.reload();};
  var cp=$('chips');
  if(cp)cp.onclick=function(ev){
    var c=ev.target.closest?ev.target.closest('.chip'):null;if(!c)return;
    if(c.getAttribute('data-newgrp')){openGroupModal(null,0);return;}
    var j=c.getAttribute('data-jump');
    if(j===''){S.chipGroup=null;}
    else{var gid=+j;S.chipGroup=(S.chipGroup===gid)?null:gid;if(S.chipGroup)delete S.collapsed[gid];}
    renderChips();renderList();window.scrollTo({top:0});
  };
  renderChips();renderList();
}
function renderChips(){
  var cp=$('chips');if(!cp)return;
  if(S.q.trim()){cp.style.display='none';return;}
  cp.style.display='flex';
  var h='<span class="chip'+(S.chipGroup===null?' on':'')+'" data-jump="">📋 全部</span>';
  groupChildren(0).forEach(function(g){h+='<span class="chip'+(S.chipGroup===+g.id?' on':'')+'" data-jump="'+g.id+'">'+esc(g.name)+'</span>';});
  h+='<span class="chip" data-newgrp="1" style="color:#2563eb;font-weight:700">＋ 分组</span>';
  cp.innerHTML=h;
}

function pickUrl(s){var mm=String(s||'').match(/https?:\/\/[^\s，,；;）)】"']+/);return mm?mm[0]:'';}
function hsSubseq(needle,hay){
  var i=0;
  for(var j=0;j<hay.length&&i<needle.length;j++){if(hay.charAt(j)===needle.charAt(i))i++;}
  return i===needle.length;
}
function filteredItems(){
  var kw=S.q.trim().toLowerCase(),kwUp=kw.toUpperCase();
  if(!kw)return S.items.slice();
  var toks=kw.split(/\s+/).filter(Boolean);
  function hit(x,tok){
    var t=(x.title||'').toLowerCase(),c=(x.content||'').toLowerCase(),g=(x.tags||'').toLowerCase(),p=(x.py||'');
    var pu=tok.toUpperCase();
    if(t.indexOf(tok)>=0||c.indexOf(tok)>=0||g.indexOf(tok)>=0||p.indexOf(pu)>=0)return true;
    // 模糊：允许漏字/错字——标题、标签、拼音首字母的子序列匹配（如 wxh 也能命中 微信版）
    if(hsSubseq(tok,t)||hsSubseq(tok,g)||(/^[-a-z0-9]+$/i.test(tok)&&hsSubseq(pu,p)))return true;
    return false;
  }
  return S.items.filter(function(x){
    for(var i=0;i<toks.length;i++){if(!hit(x,toks[i]))return false;}
    return true;
  });
}
function itemHtml(x,showGrp){
  var t=TYPES[x.type]||TYPES.text;
  var tcol=(x.color&&/^#[0-9a-fA-F]{6}$/i.test(x.color))?x.color:'';
  var tbg=(x.bgcol&&/^#[0-9a-fA-F]{6}$/i.test(x.bgcol))?x.bgcol:'';
  var tsty='';
  if(tbg)tsty+='background:'+tbg+';padding:2px 9px;border-radius:999px;';
  if(tcol)tsty+='color:'+tcol+';';
  var tags=(x.tags||'').split(/[,，\s]+/).filter(Boolean).map(function(tg){return '<span class="tag">#'+esc(tg)+'</span>';}).join('');
  var gn=showGrp?grpName(x.group_id):'';
  var gtag=gn?'<span class="tag" style="background:#eff6ff;color:#2563eb">📁 '+esc(gn)+'</span>':'';
  var body='';
  if(x.type==='image'&&safeUrl(x.file_url)){var u=safeUrl(x.file_url);body='<div class="it-imgbox"><img src="'+esc(u)+'" loading="lazy" alt=""></div>';}
  else{var fu=safeUrl(x.file_url);body=fu?'<div class="it-url">'+(x.type==='video'?'🎬 ':(x.type==='file'?'📄 ':'🔗 '))+esc(fu)+'</div>':'<div class="it-content">'+esc(x.content)+'</div>';}
  var copyTxt=(x.type==='text'||x.type==='article')?(x.content||''):(x.type==='link'?(x.content||''):(safeUrl(x.file_url)||(x.content||'')));
  var ttl=x.title||'';
  var titleHtml=ttl?'<span class="it-title"'+(tsty?' style="'+tsty+'"':'')+'>'+esc(ttl)+'</span>':'';
  var row1=(titleHtml||gtag||tags)?'<div class="row1">'+(titleHtml?'<span class="it-type">'+t.i+'</span>':'')+titleHtml+((gtag||tags)?'<span class="tags">'+gtag+tags+'</span>':'')+'</div>':'';
  return '<div class="hs-item" data-id="'+x.id+'" title="单击复制">'+
    row1+
    body+
    '<div class="acts">'+
      (copyTxt?'<button class="hs-btn sm" data-op="copy">📋 复制</button>':'')+
      (x.type==='image'&&safeUrl(x.file_url)?'<button class="hs-btn gray sm" data-op="open">打开</button>':'')+
      (x.type!=='text'&&x.type!=='image'&&(safeUrl(x.file_url)||pickUrl(x.content))?'<button class="hs-btn gray sm" data-op="open">打开链接</button>':'')+
      '<span class="meta"><button data-op="edit" title="编辑">✏️</button><button data-op="up" title="上移">↑</button><button data-op="down" title="下移">↓</button><button data-op="del" title="删除">🗑</button></span>'+
    '</div>'+
  '</div>';
}
function secHtml(g,depth){
  var isOrphan=!g;
  var gid=isOrphan?0:+g.id;
  var items=S.items.filter(function(x){return +x.group_id===gid;}).slice().sort(function(a,b){return (+a.sort||0)-(+b.sort||0)||((+a.id)-(+b.id));});
  var subs=isOrphan?[]:groupChildren(gid);
  var total=isOrphan?items.length:groupCount(gid);
  var collapsed=!isOrphan&&!!S.collapsed[gid];
  var caret=isOrphan?'<span class="caret" style="visibility:hidden">▾</span>':'<span class="caret">▾</span>';
  var dot='<span class="dot" style="background:'+(isOrphan?'#cbd5e1':gcolor(gid))+'"></span>';
  var h='<section class="sec" style="margin-left:'+(depth?Math.min(depth*14,28):0)+'px">'+
    '<div class="sec-h'+(collapsed?' closed':'')+'" data-gid="'+gid+'"'+(isOrphan?' data-orphan="1"':'')+'>'+caret+dot+
      '<span class="snm">'+(isOrphan?'📥 未分组':esc(g.name))+'</span><span class="cnt">'+total+' 条</span>'+
      '<span class="sec-ops" data-gid="'+gid+'">'+
        '<button data-op="additem" title="添加内容到该分组">＋</button>'+
        (isOrphan?'':'<button data-op="menu" title="分组设置">⚙️</button>')+
      '</span>'+
    '</div>';
  if(collapsed)return h+'</section>';
  h+='<div class="sec-body">';
  subs.forEach(function(sg){h+=secHtml(sg,depth+1);});
  items.forEach(function(x){h+=itemHtml(x,false);});
  h+='</div></section>';
  return h;
}
function renderList(){
  var main=$('main');if(!main)return;
  var kw=S.q.trim(),h='';
  if(kw){
    var list=filteredItems();
    if(!list.length)h='<div class="empty"><div class="big">🔍</div>没有匹配的内容<br><span style="font-size:12px">试试关键词或拼音首字母，如「kh」=「客户」</span></div>';
    list.forEach(function(x){h+=itemHtml(x,true);});
  }else{
    var roots=groupChildren(0);
    if(S.chipGroup!==null){
      roots=roots.filter(function(g){return +g.id===+S.chipGroup;});
      if(!roots.length){S.chipGroup=null;renderChips();}
    }
    roots.forEach(function(g){h+=secHtml(g,0);});
    if(S.chipGroup===null&&S.items.some(function(x){return +x.group_id===0;}))h+=secHtml(null,0);
    if(!roots.length&&!S.items.length)h='<div class="empty"><div class="big">🗂️</div>还没有内容<br><span style="font-size:12px">点上方「＋ 分组」先建分组，或点右下角 ＋ 直接添加内容</span></div>';
  }
  main.innerHTML=h;
  main.onclick=onMainClick;
}
function closeSecMenu(){
  var m=document.getElementById('sec-menu');
  if(m&&m.parentNode)m.parentNode.removeChild(m);
  document.removeEventListener('click',secMenuOut,true);
}
function secMenuOut(ev){
  var m=document.getElementById('sec-menu');
  if(m&&!m.contains(ev.target))closeSecMenu();
}
function openSecMenu(anchor,gid,isOrphan){
  closeSecMenu();
  var items=[['edit','✏️ 编辑分组'],['addsub','└ ＋ 子分组'],['up','↑ 上移'],['down','↓ 下移'],['del','🗑 删除分组']];
  var d=document.createElement('div');
  d.id='sec-menu';
  d.style.cssText='position:fixed;z-index:60;background:#fff;border:1px solid #e5e7eb;border-radius:10px;box-shadow:0 8px 30px rgba(0,0,0,.16);padding:4px;min-width:132px';
  d.innerHTML=items.map(function(it){return '<div class="smi" data-op="'+it[0]+'" style="padding:9px 12px;font-size:13px;border-radius:7px;cursor:pointer;color:'+(it[0]==='del'?'#dc2626':'#374151')+'">'+it[1]+'</div>';}).join('');
  document.body.appendChild(d);
  var r=anchor.getBoundingClientRect();
  var mw=d.offsetWidth,mh=d.offsetHeight;
  var left=Math.min(Math.max(6,r.left),window.innerWidth-mw-6);
  var top=(r.bottom+4+mh>window.innerHeight-8)?(r.top-mh-4):(r.bottom+4);
  d.style.left=left+'px';d.style.top=Math.max(6,top)+'px';
  d.addEventListener('click',function(ev){
    var it=ev.target.closest?ev.target.closest('.smi'):null;if(!it)return;
    var op=it.getAttribute('data-op');closeSecMenu();
    handleSecOp(op,gid,isOrphan);
  });
  setTimeout(function(){document.addEventListener('click',secMenuOut,true);},0);
}
function handleSecOp(op,gid,isOrphan){
  if(op==='additem'){openItemModal(null,gid||0);return;}
  if(isOrphan)return;
  var g=null;for(var i=0;i<S.groups.length;i++)if(+S.groups[i].id===gid){g=S.groups[i];break;}
  if(!g)return;
  if(op==='addsub')openGroupModal(null,gid);
  else if(op==='edit')openGroupModal(g,null);
  else if(op==='up'||op==='down')api('move_group',{id:gid,dir:op}).then(function(){load();});
  else if(op==='del')confirmBox('删除分组','删除「'+esc(g.name)+'」'+(groupChildren(gid).length?'及其子分组，':'')+'组内内容将移到「未分组」，确定？',function(){api('del_group',{id:gid}).then(function(){load();toast('已删除');});},'删除');
}
function onMainClick(ev){
  var t=ev.target;
  if(!t||!t.closest)return;
  var secH=t.closest('.sec-h');
  if(secH){
    var opBtn=t.closest('[data-op]');
    var gid=+secH.getAttribute('data-gid');
    var isOrphan=secH.getAttribute('data-orphan')==='1';
    if(opBtn&&secH.contains(opBtn)){var sop=opBtn.getAttribute('data-op');if(sop==='menu'){openSecMenu(opBtn,gid,isOrphan);return;}handleSecOp(sop,gid,isOrphan);return;}
    if(!isOrphan){S.collapsed[gid]=!S.collapsed[gid];renderList();}
    return;
  }
  var card=t.closest('.hs-item');
  if(!card)return;
  var opBtn2=t.closest('[data-op]');
  var op=(opBtn2&&card.contains(opBtn2))?opBtn2.getAttribute('data-op'):null;
  var id=+card.getAttribute('data-id');
  var x=null;for(var i=0;i<S.items.length;i++)if(+S.items[i].id===id){x=S.items[i];break;}
  if(!x)return;
  if(op==='copy'){copyItem(x);}
  else if(op==='open'){
    var u=safeUrl(x.file_url)||pickUrl(x.content);if(u)window.open(u,'_blank');
  }else if(op==='edit'){openItemModal(x);}
  else if(op==='up'||op==='down'){api('move_item',{id:id,dir:op}).then(function(){load();});}
  else if(op==='del'){
    confirmBox('删除内容','确定删除「'+esc(x.title||TYPES[x.type].n)+'」？此操作不可恢复。',function(){
      api('del_item',{id:id}).then(function(){load();toast('已删除');});
    },'删除');
  }else{
    // 竞品交互：单击整条即复制（图片优先复制文件本体，失败回落外链）
    copyItem(x);
  }
}

// ---------- 新建/编辑分组 ----------
function openGroupModal(g,parentOf){
  var isEdit=!!g;
  var opts='<option value="0">作为一级分组</option>';
  if(!isEdit){
    if(parentOf){
      for(var pp=0;pp<S.groups.length;pp++){if(+S.groups[pp].id===+parentOf&&+S.groups[pp].parent_id>0){parentOf=+S.groups[pp].parent_id;break;}}
      var pn='';for(var pq=0;pq<S.groups.length;pq++){if(+S.groups[pq].id===+parentOf){pn=S.groups[pq].name;break;}}
      opts='<option value="'+parentOf+'" selected>└ '+esc(pn)+' 的子分组</option>'+opts;
    }
    groupChildren(0).forEach(function(gg){
      if(+gg.id!==+parentOf)opts+='<option value="'+gg.id+'">'+esc(gg.name)+' 的子分组</option>';
    });
  }else{
    groupChildren(0).forEach(function(gg){
      if(+gg.id!==+g.id)opts+='<option value="'+gg.id+'"'+(+g.parent_id===+gg.id?' selected':'')+'>'+esc(gg.name)+' 的子分组</option>';
    });
  }
  var curIdx=1;
  if(isEdit){var sib=groupChildren(+g.parent_id);for(var si=0;si<sib.length;si++){if(+sib[si].id===+g.id){curIdx=si+1;break;}}}
  var m=openModal('<h3>'+(isEdit?'编辑分组':'新建分组')+'<button class="x" data-x>✕</button></h3>'+
    '<div class="fld"><label>分组名称</label><input type="text" id="g-name" maxlength="30" placeholder="如：开场白 / 产品图 / 案例视频" value="'+esc(isEdit?g.name:'')+'"></div>'+
    '<div class="fld"><label>上级分组（最多两级）</label><select id="g-parent">'+opts+'</select></div>'+
    '<div class="fld"><label>排序序号（填几就排第几，留空排最后）</label><input type="text" id="g-sort" inputmode="numeric" placeholder="如：1" value="'+(isEdit?(g.sort||curIdx):'')+'"></div>'+
    '<div class="mfoot"><button class="cc" data-c>取消</button><button class="ok" data-s>保存</button></div>');
  m.querySelector('[data-x]').onclick=function(){closeModal(m);};
  m.querySelector('[data-c]').onclick=function(){closeModal(m);};
  m.querySelector('[data-s]').onclick=function(){
    var name=m.querySelector('#g-name').value.trim();
    if(!name){toast('请填写分组名称');return;}
    var pid=+m.querySelector('#g-parent').value||0;
    var p={name:name,parent_id:pid};
    if(isEdit)p.id=g.id;
    var sv=parseInt(m.querySelector('#g-sort').value,10);if(sv>=1)p.sort=sv;
    api('save_group',p).then(function(){closeModal(m);load();toast('已保存');}).catch(function(e){toast(e.message);});
  };
  setTimeout(function(){m.querySelector('#g-name').focus();},240);
}

// ---------- 新建/编辑内容 ----------
function openItemModal(x,presetGid){
  var isEdit=!!x;
  var type=x?x.type:'text';
  var grpOpts='<option value="0">未分组</option>';
  groupChildren(0).forEach(function(g){
    grpOpts+='<option value="'+g.id+'"'+((x&&+x.group_id===+g.id)||(!x&&presetGid&&+g.id===+presetGid)?' selected':'')+'>'+esc(g.name)+'</option>';
    groupChildren(g.id).forEach(function(sg){
      grpOpts+='<option value="'+sg.id+'"'+((x&&+x.group_id===+sg.id)||(!x&&presetGid&&+sg.id===+presetGid)?' selected':'')+'>　└ '+esc(sg.name)+'</option>';
    });
  });
  var COMBOS=[['红','#fee2e2','#dc2626'],['橙','#ffedd5','#ea580c'],['黄','#fef9c3','#a16207'],['绿','#dcfce7','#16a34a'],['青','#cffafe','#0891b2'],['蓝','#dbeafe','#2563eb'],['紫','#f3e8ff','#7c3aed'],['灰','#e5e7eb','#374151']];
  var m=openModal('<h3>'+(isEdit?'编辑内容':'添加内容')+'<button class="x" data-x>✕</button></h3>'+
    '<div class="fld frow"><label>类型</label><div class="segrow onerow" id="t-seg">'+
      Object.keys(TYPES).map(function(k){return '<button class="opt'+(k===type?' on':'')+'" data-t="'+k+'">'+TYPES[k].i+' '+TYPES[k].n+'</button>';}).join('')+
    '</div></div>'+
    '<div class="fld frow"><label>标题</label><input type="text" id="i-title" maxlength="100" placeholder="便于搜索" value="'+esc(x?x.title:'')+'"></div>'+
    '<div class="fld" id="f-content"><label>内容（支持多行，可直接粘贴链接 + 写说明）</label><textarea id="i-content" placeholder="输入话术内容…">'+esc(x&&x.type!=='image'?x.content:'')+'</textarea></div>'+
    '<div class="fld" id="f-file"><label>图片外链地址</label><input type="url" id="i-furl" placeholder="https://…" value="'+esc(x?x.file_url:'')+'"><div class="hint">粘贴图片直链（以 http(s):// 开头，如 CDN / 图床地址）</div></div>'+
    '<div class="fld"><label>标签（逗号分隔）</label><input type="text" id="i-tags" maxlength="100" placeholder="如：客户,报价,售后" value="'+esc(x?x.tags:'')+'"></div>'+
    '<div class="fld frow"><label>颜色</label><div class="segrow onerow cseg" id="c-seg">'+
      '<button class="opt'+(!curColor&&!curBg?' on':'')+'" data-i="-1">默认</button>'+
      COMBOS.map(function(cb,i){return '<button class="opt'+(curColor===cb[2]&&curBg===cb[1]?' on':'')+'" data-i="'+i+'"><span class="cpill" style="background:'+cb[1]+';color:'+cb[2]+'">字</span></button>';}).join('')+
    '</div></div>'+
    '<div class="fld"><label>分组</label><select id="i-grp">'+grpOpts+'</select></div>'+
    '<div class="mfoot"><button class="cc" data-c>取消</button><button class="ok" data-s>保存</button></div>');
  m.querySelector('[data-x]').onclick=function(){closeModal(m);};
  m.querySelector('[data-c]').onclick=function(){closeModal(m);};
  var curType=type;
  var curColor=(x&&x.color)?x.color:'';
  var curBg=(x&&x.bgcol)?x.bgcol:'';

  function syncType(){
    var tc=m.querySelector('#f-content'),tf=m.querySelector('#f-file');
    if(curType==='image'){tc.style.display='none';tf.style.display='';}
    else{tc.style.display='';tf.style.display='none';
      m.querySelector('#i-content').placeholder=curType==='article'?'输入文章内容…':(curType==='link'?'粘贴链接，可换行写用途说明…':(curType==='video'?'粘贴视频链接，可换行写说明…':(curType==='file'?'粘贴文件链接，可换行写说明…':'输入话术内容…')));}
    m.querySelectorAll('#t-seg .opt').forEach(function(o){o.classList.toggle('on',o.getAttribute('data-t')===curType);});
  }
  m.querySelectorAll('#t-seg .opt').forEach(function(o){o.onclick=function(){curType=o.getAttribute('data-t');syncType();};});
  m.querySelectorAll('#c-seg .opt').forEach(function(o){o.onclick=function(){var i=+o.getAttribute('data-i');if(i<0){curColor='';curBg='';}else{curBg=COMBOS[i][1];curColor=COMBOS[i][2];}m.querySelectorAll('#c-seg .opt').forEach(function(o2){o2.classList.toggle('on',o2===o);});};});
  syncType();
  m.querySelector('[data-s]').onclick=function(){
    var title=m.querySelector('#i-title').value.trim();
    var tags=m.querySelector('#i-tags').value.trim();
    var gid=+m.querySelector('#i-grp').value||0;
    var save=function(fileUrl){
      var p={title:title,type:curType,tags:tags,group_id:gid,file_url:fileUrl||'',color:curColor,bgcol:curBg};
      if(curType!=='image')p.content=m.querySelector('#i-content').value;
      else p.content='';
      if(isEdit)p.id=x.id;
      if(curType!=='image'&&!p.content.trim()){toast('内容不能为空');return;}
      if(curType==='image'&&!p.file_url){toast('请填写图片外链地址');return;}
      api('save_item',p).then(function(){closeModal(m);load();toast('已保存');}).catch(function(e){toast(e.message);});
    };
    save(m.querySelector('#i-furl').value.trim());
  };
}

// ---------- 管理端视图 ----------
function renderMgr(){
  $('app').innerHTML='<div class="hs-wrap">'+
    '<div class="mgr-top"><div class="ttl">💬 话术库管理</div><button class="hs-btn" id="m-add">＋ 新建话术库</button></div>'+
    '<div class="mgr-tip">每个话术库都有独立访问链接（免登录），可直接放进企微应用主页 / 侧边栏 / 聊天工具栏，或发给团队使用。点击「打开」进入库里录入与管理内容。</div>'+
    '<main class="hs-main" id="libs"></main></div>';
  $('m-add').onclick=function(){openLibModal(null);};
  api('libs',null,false).then(function(d){S.libs=d.libs||[];renderLibs();}).catch(function(e){
    $('libs').innerHTML='<div class="empty">加载失败：'+esc(e.message)+'</div>';
  });
  $('libs').innerHTML='<div class="empty">加载中…</div>';
}
function renderLibs(){
  var box=$('libs');if(!box)return;
  if(!S.libs.length){box.innerHTML='<div class="empty"><div class="big">📭</div>还没有话术库，点右上角「＋ 新建话术库」创建第一个</div>';return;}
  box.innerHTML=S.libs.map(function(l){
    var lt=LIBTYPES[l.type]||LIBTYPES.text;
    return '<div class="lib-card">'+
      '<div class="row1">'+lt.i+'<span class="nm">'+esc(l.name)+'</span><span class="badge '+esc(l.type)+'">'+lt.n+'</span>'+(+l.enabled===0?'<span class="badge off">已停用</span>':'')+'</div>'+
      '<div style="font-size:12px;color:#9ca3af">'+(l.groups||0)+' 个分组 · '+(l.items||0)+' 条内容 · 创建于 '+esc(fmtTime(l.created_at))+'</div>'+
      '<div class="url"><span class="u">'+esc(l.url)+'</span><button class="hs-btn gray sm" data-op="copy">复制链接</button><a class="hs-btn sm" style="text-decoration:none" href="'+esc(l.url)+'" target="_blank" rel="noopener">打开</a></div>'+
      '<div class="ops">'+
        '<button class="hs-btn gray sm" data-op="edit">✏️ 改名</button>'+
        '<button class="hs-btn gray sm" data-op="token">🔄 重置链接</button>'+
        '<button class="hs-btn gray sm" data-op="toggle">'+(+l.enabled===0?'✅ 启用':'⏸ 停用')+'</button>'+
        '<button class="hs-btn red sm" data-op="del">🗑 删除</button>'+
      '</div></div>';
  }).join('');
  box.querySelectorAll('.lib-card').forEach(function(card,i){
    var l=S.libs[i];
    card.onclick=function(ev){
      var op=ev.target.getAttribute&&ev.target.getAttribute('data-op');
      if(!op)return;
      if(op==='copy')copyText(l.url,'链接已复制');
      else if(op==='edit')openLibModal(l);
      else if(op==='token')confirmBox('重置链接','重置后旧链接立即失效，需要把新链接重新配到企微侧边栏。确定重置「'+esc(l.name)+'」的链接？',function(){
        api('lib_token',{id:l.id}).then(function(){toast('已重置');loadMgr();});
      },'重置');
      else if(op==='toggle')api('lib_toggle',{id:l.id}).then(function(){loadMgr();});
      else if(op==='del')confirmBox('删除话术库','删除「'+esc(l.name)+'」及其全部分组和内容，不可恢复。确定？',function(){
        api('lib_del',{id:l.id}).then(function(){toast('已删除');loadMgr();});
      },'删除');
    };
  });
}
function openLibModal(l){
  var isEdit=!!l;
  var m=openModal('<h3>'+(isEdit?'编辑话术库':'新建话术库')+'<button class="x" data-x>✕</button></h3>'+
    '<div class="fld"><label>名称</label><input type="text" id="l-name" maxlength="30" placeholder="如：销售部话术库" value="'+esc(isEdit?l.name:'')+'"></div>'+
    '<div class="fld"><label>类型</label><div class="segrow" id="l-seg">'+
      Object.keys(LIBTYPES).map(function(k){return '<button class="opt'+((isEdit?l.type:'text')===k?' on':'')+'" data-t="'+k+'">'+LIBTYPES[k].i+' '+LIBTYPES[k].n+'</button>';}).join('')+
    '</div></div>'+
    '<div class="mfoot"><button class="cc" data-c>取消</button><button class="ok" data-s>保存</button></div>');
  m.querySelector('[data-x]').onclick=function(){closeModal(m);};
  m.querySelector('[data-c]').onclick=function(){closeModal(m);};
  var cur=(isEdit?l.type:'text');
  m.querySelectorAll('#l-seg .opt').forEach(function(o){o.onclick=function(){cur=o.getAttribute('data-t');m.querySelectorAll('#l-seg .opt').forEach(function(o2){o2.classList.toggle('on',o2===o);});};});
  m.querySelector('[data-s]').onclick=function(){
    var name=m.querySelector('#l-name').value.trim();
    if(!name){toast('请填写名称');return;}
    var p={name:name,type:cur};if(isEdit)p.id=l.id;
    api('lib_save',p).then(function(){closeModal(m);toast('已保存');loadMgr();}).catch(function(e){toast(e.message);});
  };
}

// ---------- 启动 ----------
function load(){api('data',null,false).then(function(d){S.groups=d.groups||[];S.items=d.items||[];if(d.lib)S.lib=d.lib;renderLib();}).catch(function(e){
  $('app').innerHTML='<div class="disabled-veil">加载失败：'+esc(e.message)+'</div>';
});}
function loadMgr(){api('libs',null,false).then(function(d){S.libs=d.libs||[];renderLibs();});}

if(MODE==='manager'){
  renderMgr();
}else{
  if(CFG.lib&&CFG.lib.enabled===0){
    api('data',null,false).then(function(d){S.groups=d.groups||[];S.items=d.items||[];renderLib();
      var veil=document.createElement('div');veil.className='disabled-veil';veil.textContent='该话术库已停用，仅供查看，如需使用请联系管理员。';
      var main=$('main');if(main)main.insertBefore(veil,main.firstChild);
    }).catch(function(e){$('app').innerHTML='<div class="disabled-veil">加载失败：'+esc(e.message)+'</div>';});
  }else{
    load();
  }
}
})();
</script>
</body>
</html>
