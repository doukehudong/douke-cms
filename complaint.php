<?php
// 投诉/举报提交 + 「我的反馈」查询（记录客户端 IP）
require_once __DIR__ . '/lib.php';
header('Content-Type: application/json; charset=utf-8');
// v5.28.77 安全加固：会话 Cookie 加 httponly / samesite / secure
cms_session_secure();
session_start();
$pdo = cms_db();

// 查询（我的反馈）：?ids=1,2,3
// 安全：只允许查询「本浏览器自己提交过」的反馈 id（提交时记入 session），
// 否则任何人都能 ?ids=1,2,3... 枚举拉取全部举报内容（含联系方式），属于越权泄露。
$ids = trim($_GET['ids'] ?? '');
if ($ids !== '') {
    $mine = isset($_SESSION['my_complaints']) && is_array($_SESSION['my_complaints']) ? $_SESSION['my_complaints'] : [];
    $arr = array_values(array_filter(array_map('intval', explode(',', $ids)), function ($x) use ($mine) {
        return $x > 0 && in_array($x, $mine, true);
    }));
    if (count($arr) > 50) $arr = array_slice($arr, 0, 50);
    $list = [];
    if ($arr) {
        $in = implode(',', array_fill(0, count($arr), '?'));
        $st = $pdo->prepare("SELECT id,type,content,status,created_at FROM complaints WHERE id IN ($in) ORDER BY id DESC");
        $st->execute($arr);
        $list = $st->fetchAll();
    }
    echo json_encode(['ok' => 1, 'list' => $list], JSON_UNESCAPED_UNICODE);
    exit;
}

$type = trim($_POST['type'] ?? '');
$content = trim($_POST['content'] ?? '');
$contact = trim($_POST['contact'] ?? '');
$siteId = intval($_POST['site_id'] ?? 0);
// 兼容旧版客户端：未单独传类型、但内容里带「【类型】」前缀时，自动拆分
if ($type === '' && preg_match('/^\s*【(.+?)】/', $content, $m)) {
    $type = $m[1];
    $content = trim(preg_replace('/^\s*【.+?】/', '', $content));
}
if ($content === '') {
    echo json_encode(['ok' => 0, 'msg' => '举报内容不能为空']);
    exit;
}
// 来源页面：优先显式 page_url 参数，回退 HTTP_REFERER（同页 AJAX 提交时即当前页）
$pageUrl = trim((string)($_POST['page_url'] ?? ($_SERVER['HTTP_REFERER'] ?? '')));
$pageUrl = mb_substr($pageUrl, 0, 500);
// v5.28.77 安全加固：本接口原先**完全没有限流**（询盘接口 lead.php 有），
// 任何人可脚本循环无限写入 complaints 表，瞬间撑爆数据库并让后台投诉列表不可用。
// 阈值与lead.php 保持一致：同一 IP 10 分钟内提交 >=5 次即拒绝（宽松，不影响正常用户）。
$rlIp = cms_client_ip();
try {
    $rlStmt = $pdo->prepare('SELECT COUNT(*) FROM complaints WHERE ip=? AND created_at > NOW() - INTERVAL 10 MINUTE');
    $rlStmt->execute([$rlIp]);
    if (intval($rlStmt->fetchColumn()) >= 5) {
        echo json_encode(['ok' => 0, 'msg' => '提交过于频繁，请稍后再试'], JSON_UNESCAPED_UNICODE);
        exit;
    }
} catch (Exception $e) {}
$pdo->prepare('INSERT INTO complaints (site_id,type,content,contact,ip,page_url) VALUES (?,?,?,?,?,?)')
    ->execute([$siteId, $type, $content, $contact, cms_client_ip(), $pageUrl]);
$newId = intval($pdo->lastInsertId());
// v2026.10.15：新投诉 Webhook 机器人通知（企业微信 / 飞书 / 钉钉 / 自定义，后台「基本设置 - Webhook 通知」配置）
try {
    if (is_file(__DIR__ . '/webhook_lib.php')) {
        require_once __DIR__ . '/webhook_lib.php';
        $whSite = '';
        try {
            $whSt = $pdo->prepare('SELECT name FROM sites WHERE id=? LIMIT 1');
            $whSt->execute([$siteId]);
            $whSite = trim((string)($whSt->fetchColumn() ?: ''));
        } catch (Exception $e) {}
        // v2026.10.15b：通知内容精简——空值整行跳过（不再显示「未填写」），统一带时间与客户端IP
        $whText = "站点：" . ($whSite !== '' ? $whSite : ('#' . $siteId))
            . "\n时间：" . date('Y/m/d H:i')
            . ($type !== '' ? "\n类型：" . $type : '')
            . ($content !== '' ? "\n内容：" . mb_substr($content, 0, 500) : '')
            . ($contact !== '' ? "\n联系：" . $contact : '')
            . "\n客户端IP：" . cms_client_ip()
            . ($pageUrl !== '' ? "\n来源页：" . $pageUrl : '');
        dk_wh_notify('complaint_new', '⚑ 新投诉 / 举报', $whText);
    }
} catch (Throwable $e) {}
// 记入本会话，供「我的反馈」回查（配合上面的越权防护）
if (!isset($_SESSION['my_complaints']) || !is_array($_SESSION['my_complaints'])) $_SESSION['my_complaints'] = [];
if ($newId > 0) {
    $_SESSION['my_complaints'][] = $newId;
    if (count($_SESSION['my_complaints']) > 50) $_SESSION['my_complaints'] = array_slice($_SESSION['my_complaints'], -50);
}
echo json_encode(['ok' => 1, 'id' => $newId, 'msg' => '举报已提交，感谢监督'], JSON_UNESCAPED_UNICODE);
