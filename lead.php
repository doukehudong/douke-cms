<?php
// 询盘提交（支持后台自定义字段：未知字段追加进 message；记录客户端 IP）
require_once __DIR__ . '/lib.php';
header('Content-Type: application/json; charset=utf-8');
$name = trim($_POST['name'] ?? '');
$phone = trim($_POST['phone'] ?? '');
$email = trim($_POST['email'] ?? '');
$message = trim($_POST['message'] ?? '');
$siteId = intval($_POST['site_id'] ?? 0);

$known = ['name', 'phone', 'email', 'message', 'site_id'];
$extra = [];
foreach ($_POST as $k => $v) {
    if (in_array($k, $known, true)) continue;
    $v = trim((string)$v);
    if ($v !== '') $extra[$k] = $v;
}
if (!empty($extra)) {
    $lines = [];
    foreach ($extra as $k => $v) $lines[] = $k . '：' . $v;
    $message = trim($message . ($message !== '' ? "\n" : '') . implode("\n", $lines));
}
if ($message === '' && $phone === '' && $name === '') {
    echo json_encode(['ok' => 0, 'msg' => '请填写称呼/电话或需求']);
    exit;
}
// v5.28.17【安全修复】：询盘接口原为「无限流、无验证码」，可被脚本高频灌水（垃圾询盘刷爆后台）。
// 这里加一道轻量限流：同一 IP 10 分钟内提交 >=5 次即拒绝。判定基于 leads 表最近记录，
// 不引入额外组件（缓存/Redis）。阈值宽松，正常用户不会触发；脚本则会被拦下。
// 注：created_at 为 DATETIME，用 NOW() - INTERVAL 10 MINUTE 正确；cms_client_ip() 本文件下方已用于入库。
$rlIp = cms_client_ip();
$rlStmt = cms_db()->prepare('SELECT COUNT(*) FROM leads WHERE ip=? AND created_at > NOW() - INTERVAL 10 MINUTE');
$rlStmt->execute([$rlIp]);
if (intval($rlStmt->fetchColumn()) >= 5) {
    echo json_encode(['ok' => 0, 'msg' => '提交过于频繁，请稍后再试']);
    exit;
}
// 来源页面：优先显式 page_url 参数，回退 HTTP_REFERER（同页 AJAX 提交时即当前页）
$pageUrl = trim((string)($_POST['page_url'] ?? ($_SERVER['HTTP_REFERER'] ?? '')));
$pageUrl = mb_substr($pageUrl, 0, 500);
cms_db()->prepare('INSERT INTO leads (site_id,name,phone,email,message,ip,page_url) VALUES (?,?,?,?,?,?,?)')
    ->execute([$siteId, $name, $phone, $email, $message, cms_client_ip(), $pageUrl]);
// v2026.10.15：新询盘 Webhook 机器人通知（企业微信 / 飞书 / 钉钉 / 自定义，后台「基本设置 - Webhook 通知」配置）
try {
    if (is_file(__DIR__ . '/webhook_lib.php')) {
        require_once __DIR__ . '/webhook_lib.php';
        $whSite = '';
        try {
            $whSt = cms_db()->prepare('SELECT name FROM sites WHERE id=? LIMIT 1');
            $whSt->execute([$siteId]);
            $whSite = trim((string)($whSt->fetchColumn() ?: ''));
        } catch (Exception $e) {}
        // v2026.10.15b：通知内容跟随「询盘设置」——只输出启用的字段，值为空则整行跳过（不再显示「未填写」）
        // company/wechat/address 等扩展字段入库时已并入 message（"字段名：值"），不重复输出
        $whVals = ['name' => $name, 'phone' => $phone, 'email' => $email, 'message' => $message];
        $whLines = [];
        try {
            foreach (cms_inquiry_config() as $whF) {
                if (empty($whF['enabled'])) continue;
                $whK = (string)$whF['k'];
                if (!array_key_exists($whK, $whVals)) continue;
                $whV = trim((string)$whVals[$whK]);
                if ($whV === '') continue;
                $whLines[] = $whF['label'] . '：' . mb_substr($whV, 0, 500);
            }
        } catch (Exception $e) {
            foreach (['留言内容' => $message, '手机号' => $phone] as $whL => $whV) {
                if (trim((string)$whV) !== '') $whLines[] = $whL . '：' . mb_substr((string)$whV, 0, 500);
            }
        }
        $whText = "站点：" . ($whSite !== '' ? $whSite : ('#' . $siteId))
            . "\n时间：" . date('Y/m/d H:i')
            . ($whLines ? ("\n" . implode("\n", $whLines)) : '')
            . "\n客户端IP：" . cms_client_ip()
            . ($pageUrl !== '' ? "\n来源页：" . $pageUrl : '');
        dk_wh_notify('lead_new', '📩 新询盘', $whText);
    }
} catch (Throwable $e) {}
echo json_encode(['ok' => 1, 'msg' => '提交成功，我们会尽快联系您']);
