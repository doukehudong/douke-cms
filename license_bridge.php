<?php
// ============================================================
// geo-cms 授权桥接模块（可选组件，可整体删除而不影响 CMS 其他功能）
//
// 作用：用「兜客AI 授权码后台」生成的激活码（DK- 开头）登录 CMS 后台，
//       并复用授权服务器的设备绑定 / 文章额度 / 图片额度。
//       纯 HTTP 对接 verify.php，不改动授权服务器任何代码与数据库；
//       激活记录直接落在授权服务器的 activations/licenses 表里，
//       在授权后台（admin.php）可像普通设备一样查看 / 禁用 / 解绑。
//
// 剥离方法（打包客户独立版时）：
//   方式 A：config.php 中将 CMS_LICENSE_ENABLE 设为 false；
//   方式 B：直接删除本文件（admin.php 已做存在性守护，不会报错）。
// ============================================================
require_once __DIR__ . '/config.php';

function lic_enabled() {
    return defined('CMS_LICENSE_ENABLE') && CMS_LICENSE_ENABLE
        && defined('CMS_LICENSE_VERIFY_URL') && CMS_LICENSE_VERIFY_URL !== '';
}

// CMS 站点唯一设备标识：域名/路径 + 主机名派生（稳定，不含敏感信息）
function lic_device_id() {
    $seed = (defined('CMS_BASE_URL') ? CMS_BASE_URL : '') . '|' . php_uname('n');
    return 'cms-' . substr(sha1($seed), 0, 24);
}

// 调授权服务器 verify.php（action: activate / check）
function lic_http_verify($code, $action) {
    $payload = json_encode([
        'action'    => $action,
        'code'      => $code,
        'device_id' => lic_device_id(),
        'username'  => 'geo-cms站点',
    ]);
    $ch = curl_init(CMS_LICENSE_VERIFY_URL);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
    ]);
    $body = curl_exec($ch);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($body === false) return ['ok' => false, 'error' => 'network: ' . $err];
    $d = json_decode($body, true);
    return is_array($d) ? $d : ['ok' => false, 'error' => 'bad_response'];
}

// ---- 本地文件缓存（不动 CMS 数据库结构，剥离更干净）----
// 注意：部分虚拟主机开启 open_basedir，禁止写系统 /tmp，故缓存放站点目录下 runtime/
function lic_cache_file() {
    $dir = __DIR__ . '/runtime';
    if (!is_dir($dir)) @mkdir($dir, 0777, true);
    return $dir . '/geo-cms-lic-' . substr(sha1(lic_device_id()), 0, 12) . '.json';
}

function lic_cache_read() {
    if (!file_exists(lic_cache_file())) return null;
    $d = json_decode((string)file_get_contents(lic_cache_file()), true);
    return is_array($d) ? $d : null;
}

function lic_cache_get() {
    $d = lic_cache_read();
    if (!$d || empty($d['expire_at']) || $d['expire_at'] < time()) return null;
    return $d;
}

function lic_cache_set($data) {
    $hours = defined('CMS_LICENSE_CACHE_HOURS') ? CMS_LICENSE_CACHE_HOURS : 24;
    $data['expire_at'] = time() + max(1, intval($hours)) * 3600;
    @file_put_contents(lic_cache_file(), json_encode($data, JSON_UNESCAPED_UNICODE));
}

// 登录处理：后台登录页提交 lic_code 时触发（成功 → 等同管理员会话 + 附带授权信息）
function lic_handle_login() {
    if (empty($_POST['lic_code'])) return;
    $code = trim(strval($_POST['lic_code']));
    if ($code === '') return;
    $r = lic_http_verify($code, 'activate');
    if (!empty($r['ok'])) {
        lic_cache_set(array_merge(['code' => $code], $r));
        $_SESSION['admin'] = 1;
        $_SESSION['lic'] = array_merge(['code' => $code], $r);
    } else {
        $_SESSION['lic_error'] = $r['error'] ?? 'verify_failed';
    }
    header('Location: admin.php');
    exit;
}

function lic_error() {
    $e = isset($_SESSION['lic_error']) ? $_SESSION['lic_error'] : '';
    unset($_SESSION['lic_error']);
    return $e;
}

// 后台展示用授权状态：会话 → 本地缓存 → 静默复核一次
function lic_status() {
    $s = isset($_SESSION['lic']) ? $_SESSION['lic'] : null;
    if (is_array($s) && !empty($s['ok'])) return $s;
    $c = lic_cache_get();
    if ($c) return $c;
    $code = '';
    if ($c !== null && !empty($c['code'])) $code = $c['code'];
    elseif (isset($_SESSION['lic']['code'])) $code = $_SESSION['lic']['code'];
    if ($code !== '') {
        $r = lic_http_verify($code, 'check');
        if (!empty($r['ok'])) {
            lic_cache_set(array_merge(['code' => $code], $r));
            return array_merge(['code' => $code], $r);
        }
    }
    return null;
}

// 额度摘要一行（-1 = 不限）
function lic_quota_line($s) {
    if (!$s) return '';
    $al = intval(isset($s['article_limit']) ? $s['article_limit'] : -1);
    $au = intval(isset($s['article_used']) ? $s['article_used'] : 0);
    $il = intval(isset($s['image_limit']) ? $s['image_limit'] : -1);
    $iu = intval(isset($s['image_used']) ? $s['image_used'] : 0);
    return '套餐：' . htmlspecialchars(isset($s['plan_name']) ? $s['plan_name'] : '-')
        . ' ｜ 版本：' . htmlspecialchars(isset($s['edition']) ? $s['edition'] : '-')
        . ' ｜ 文章额度：' . $au . '/' . ($al < 0 ? '不限' : $al)
        . ' ｜ 图片额度：' . $iu . '/' . ($il < 0 ? '不限' : $il);
}
