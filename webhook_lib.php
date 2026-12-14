<?php
// ============================================================
// 兜客AI CMS - Webhook 机器人通知（企业微信 / 飞书 / 钉钉 / 自定义）
// 与「兜客AI 授权后台 webhook_lib.php」「插件端 dkNotifyWebhooks」协议完全一致：
//   wecom   : {msgtype:"text", text:{content}}
//   feishu  : {msg_type:"text", content:{text}}
//   dingtalk: {msgtype:"text", text:{content}} + URL 加签(timestamp+sign)
//   custom  : {event, title, text, time}
// 事件类型：lead_new = 新询盘 / complaint_new = 新投诉举报 / material_quota = 素材库容量告警
//           disk_quota = 磁盘容量告警 / db_quota = 数据库容量告警
// 表：cms_webhooks（机器人配置）
// 本文件不含数据库凭据，仅依赖 lib.php 的 cms_db()（PDO），可安全上传。
// ============================================================

if (!function_exists('dk_wh_ensure_tables')) {
function dk_wh_ensure_tables() {
    cms_db()->exec("CREATE TABLE IF NOT EXISTS `cms_webhooks` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `name` VARCHAR(64) NOT NULL DEFAULT '',
        `type` VARCHAR(16) NOT NULL DEFAULT 'wecom',
        `url` VARCHAR(1024) NOT NULL DEFAULT '',
        `secret` VARCHAR(256) NOT NULL DEFAULT '',
        `enabled` TINYINT NOT NULL DEFAULT 1,
        `events` TEXT,
        `created_at` INT NOT NULL DEFAULT 0
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
}

if (!function_exists('dk_wh_types')) {
function dk_wh_types() {
    return [
        'wecom'    => '企业微信机器人',
        'feishu'   => '飞书机器人',
        'dingtalk' => '钉钉机器人（加签）',
        'custom'   => '自定义 Webhook',
    ];
}
}

if (!function_exists('dk_wh_event_names')) {
function dk_wh_event_names() {
    return [
        'lead_new'       => '新询盘',
        'complaint_new'  => '新投诉 / 举报',
        'material_quota' => '素材库容量告警',
        'disk_quota'     => '磁盘容量告警',
        'db_quota'       => '数据库容量告警',
    ];
}
}

if (!function_exists('dk_wh_list')) {
function dk_wh_list() {
    dk_wh_ensure_tables();
    $rows = cms_db()->query("SELECT * FROM cms_webhooks ORDER BY id");
    $out = [];
    if ($rows) { while ($r = $rows->fetch(PDO::FETCH_ASSOC)) { $out[] = $r; } }
    return $out;
}
}

if (!function_exists('dk_wh_get')) {
function dk_wh_get($id) {
    dk_wh_ensure_tables();
    $st = cms_db()->prepare("SELECT * FROM cms_webhooks WHERE id=? LIMIT 1");
    $st->execute([intval($id)]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}
}

// 保存（新增或更新）。$d = [id, name, type, url, secret, enabled, events(数组或 JSON 串)]
if (!function_exists('dk_wh_save')) {
function dk_wh_save($d) {
    dk_wh_ensure_tables();
    $pdo = cms_db();
    $id = intval($d['id'] ?? 0);
    $name = mb_substr(trim((string)($d['name'] ?? '')), 0, 64);
    $type = trim((string)($d['type'] ?? 'wecom'));
    if (!array_key_exists($type, dk_wh_types())) $type = 'wecom';
    $url = mb_substr(trim((string)($d['url'] ?? '')), 0, 1024);
    $secret = mb_substr(trim((string)($d['secret'] ?? '')), 0, 256);
    $enabled = !empty($d['enabled']) ? 1 : 0;
    $ev = $d['events'] ?? [];
    if (is_string($ev)) { $ev = @json_decode($ev, true) ?: []; }
    $evOut = [];
    foreach (array_keys(dk_wh_event_names()) as $evk) {
        $evOut[$evk] = (is_array($ev) && !empty($ev[$evk])) ? 1 : 0;
    }
    $evJson = json_encode($evOut, JSON_UNESCAPED_UNICODE);
    if ($id > 0) {
        $st = $pdo->prepare("UPDATE cms_webhooks SET name=?,type=?,url=?,secret=?,enabled=?,events=? WHERE id=?");
        $st->execute([$name, $type, $url, $secret, $enabled, $evJson, $id]);
        return $id;
    }
    $st = $pdo->prepare("INSERT INTO cms_webhooks (name,type,url,secret,enabled,events,created_at) VALUES (?,?,?,?,?,?,?)");
    $st->execute([$name, $type, $url, $secret, $enabled, $evJson, time()]);
    return intval($pdo->lastInsertId());
}
}

if (!function_exists('dk_wh_del')) {
function dk_wh_del($id) {
    dk_wh_ensure_tables();
    $st = cms_db()->prepare("DELETE FROM cms_webhooks WHERE id=?");
    $st->execute([intval($id)]);
}
}

// 钉钉加签：HMAC-SHA256(timestamp."\n".secret) → base64
if (!function_exists('dk_wh_ding_sign')) {
function dk_wh_ding_sign($secret, $timestamp) {
    return base64_encode(hash_hmac('sha256', $timestamp . "\n" . $secret, $secret, true));
}
}

if (!function_exists('dk_wh_http_post')) {
function dk_wh_http_post($url, $body) {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
        ]);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = $code === 0 ? curl_error($ch) : '';
        curl_close($ch);
        return [$code === 0 ? 0 : $code, $resp, $err];
    }
    $ctx = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => 'Content-Type: application/json',
        'content' => $body,
        'timeout' => 8,
    ]]);
    $resp = @file_get_contents($url, false, $ctx);
    return [$resp === false ? 0 : 200, (string)$resp, $resp === false ? 'request_failed' : ''];
}
}

// 发送单条。$wh 至少含 url/type/secret（可带 _event 供 custom 类型回传）
if (!function_exists('dk_wh_send_one')) {
function dk_wh_send_one($wh, $title, $text) {
    $url = trim((string)($wh['url'] ?? ''));
    if ($url === '') return ['ok' => false, 'err' => 'empty_url'];
    if (!preg_match('#^https?://#i', $url)) return ['ok' => false, 'err' => 'bad_url'];
    $type = (string)($wh['type'] ?? 'wecom');
    $content = $title . "\n" . $text;
    if ($type === 'feishu') {
        $body = json_encode(['msg_type' => 'text', 'content' => ['text' => $content]], JSON_UNESCAPED_UNICODE);
    } else if ($type === 'custom') {
        $body = json_encode([
            'event' => $wh['_event'] ?? '',
            'title' => $title,
            'text' => $text,
            'time' => date('c'),
        ], JSON_UNESCAPED_UNICODE);
    } else {
        $body = json_encode(['msgtype' => 'text', 'text' => ['content' => $content]], JSON_UNESCAPED_UNICODE);
        if ($type === 'dingtalk' && trim((string)($wh['secret'] ?? '')) !== '') {
            $ts = (string)time();
            $sign = dk_wh_ding_sign(trim((string)$wh['secret']), $ts);
            $url .= (strpos($url, '?') !== false ? '&' : '?') . 'timestamp=' . $ts . '&sign=' . urlencode($sign);
        }
    }
    list($code, $resp, $cerr) = dk_wh_http_post($url, $body);
    $ok = $code >= 200 && $code < 300;
    if ($ok) {
        $j = @json_decode((string)$resp, true);
        if (is_array($j)) {
            if ($type === 'feishu') {
                if (isset($j['code']) && $j['code'] !== 0) $ok = false;
                else if (isset($j['StatusCode']) && $j['StatusCode'] !== 0) $ok = false;
            } else if (isset($j['errcode']) && $j['errcode'] !== 0) {
                $ok = false;
            }
        }
    }
    $out = ['ok' => $ok, 'code' => $code, 'resp' => mb_substr((string)$resp, 0, 300)];
    if (!$ok && $cerr !== '') $out['err'] = $cerr;
    return $out;
}
}

// 统一事件通知：遍历启用且订阅了该事件的机器人；返回成功条数
if (!function_exists('dk_wh_notify')) {
function dk_wh_notify($event, $title, $text) {
    try {
        $list = dk_wh_list();
        if (!$list) return 0;
        $sent = 0;
        foreach ($list as $wh) {
            if (empty($wh['enabled'])) continue;
            if (trim((string)($wh['url'] ?? '')) === '') continue;
            $evs = !empty($wh['events']) ? @json_decode((string)$wh['events'], true) : null;
            // v2026.11.11：严格按订阅推送——订阅表里未勾选（含新增事件）就不发，避免界面显示未订阅却收到消息
            if (is_array($evs) && empty($evs[$event])) continue;
            $wh['_event'] = $event;
            $r = dk_wh_send_one($wh, $title, $text);
            if (!empty($r['ok'])) $sent++;
        }
        return $sent;
    } catch (Throwable $e) {
        return 0;
    }
}
}

// 测试发送（配置页「发送测试消息」按钮）
if (!function_exists('dk_wh_test')) {
function dk_wh_test($wh) {
    $wh['_event'] = 'test';
    return dk_wh_send_one($wh, '🔔 兜客AI CMS 测试消息',
        '这是一条测试消息，收到即说明 Webhook 机器人配置正确。'
        . "\n站点：" . (function_exists('cms_setting') ? (cms_setting('company_name', '') ?: '兜客AI CMS') : '兜客AI CMS')
        . "\n时间：" . date('Y-m-d H:i:s'));
}
}
