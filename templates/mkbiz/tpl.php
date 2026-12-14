<?php
// 通用营销型模板 · 商务蓝（mkbiz）—— 适合企业服务 / 制造 / 建筑 / B2B 等
// 只重写首页；文章/产品/问答/单页/栏目等内页自动回退 default，完整保留 SEO/多语言/询盘/举报/移动底栏。
// 数据来自后台：横幅标题/副标题、首页板块配置（服务/数据/关于）、文章、产品、问答、分站。
// 删除本目录即回退默认模板。样式见同目录 skin.css（被 cms_skin_css 注入 head）。

function tpl_mkbiz_home($vars, $tree, $arts) {
    cms_page_type('home');
    $pdo = cms_db();
    $m   = cms_site_meta();

    // 站群内容范围（与 default 同口径）
    $scope = (isset($vars['scope_ids']) && is_array($vars['scope_ids']) && $vars['scope_ids'])
        ? array_map('intval', $vars['scope_ids'])
        : (intval($vars['site_id'] ?? 0) > 0 ? [intval($vars['site_id'])] : []);
    $scopePh = $scope ? cms_scope_ph($scope) : '';

    // 封面兜底（与 default 一致：cover → images[0] → 正文首图）
    $coverOf = function ($a) {
        $c = trim((string)($a['cover'] ?? ''));
        if ($c === '') { $im = json_decode((string)($a['images'] ?? ''), true); if (is_array($im)) $c = trim((string)($im[0] ?? '')); }
        if ($c === '') $c = cms_first_image((string)($a['content_head'] ?? ($a['content'] ?? '')));
        return $c;
    };

    $body = '';

    // ① 营销 Hero（首屏）：标题/副标题取后台横幅配置，回退公司名
    $ht = trim((string)$m['banner_t']); if ($ht === '') $ht = $m['company'];
    $hs = trim((string)$m['banner_s']);
    $body .= '<section class="mk-hero"><div class="mk-wrap mk-hero-in">';
    $body .= '<div class="mk-hero-tx"><span class="mk-kicker">' . cms_e(cms_t('专注品质 · 值得信赖', 'Quality you can trust')) . '</span>';
    $body .= '<h1>' . cms_e($ht) . '</h1>';
    if ($hs !== '') $body .= '<p class="mk-lead">' . cms_e($hs) . '</p>';
    $body .= '<div class="mk-hero-cta">';
    $body .= '<button type="button" class="mk-btn mk-btn-primary" onclick="dkInqOpen()">' . cms_e(cms_t('立即咨询', 'Get a quote')) . ' →</button>';
    if ($m['phone'] !== '') $body .= '<a class="mk-btn mk-btn-ghost" href="tel:' . cms_e($m['phone']) . '">📞 ' . cms_e(cms_t('电话咨询', 'Call us')) . '</a>';
    $body .= '</div>';
    $body .= '<div class="mk-trust"><span>✓ ' . cms_e(cms_t('多年行业经验', 'Years of experience')) . '</span><span>✓ ' . cms_e(cms_t('专业团队', 'Expert team')) . '</span><span>✓ ' . cms_e(cms_t('服务保障', 'Service guarantee')) . '</span></div>';
    $body .= '</div>';
    $body .= '<div class="mk-hero-art"><div class="mk-orb"></div><div class="mk-card"><div class="mk-card-h">📈</div><b>' . cms_e(cms_t('稳健增长', 'Steady growth')) . '</b><span>' . cms_e(cms_t('用结果说话', 'Results that speak')) . '</span></div></div>';
    $body .= '</div></section>';

    // ② 数据实力条
    $stats = cms_home_stats();
    if ($stats) {
        $body .= '<section class="mk-stats"><div class="mk-wrap mk-stat-grid">';
        foreach ($stats as $s) $body .= '<div class="mk-stat"><b>' . cms_e($s['num']) . '</b><span>' . cms_e($s['label']) . '</span></div>';
        $body .= '</div></section>';
    }

    // ③ 核心服务（后台「首页板块配置」驱动）
    $svcs = cms_home_services();
    if ($svcs) {
        $body .= '<section class="mk-sec"><div class="mk-wrap"><div class="mk-head"><span class="mk-kicker">OUR SERVICES</span><h2>' . cms_e(cms_t('核心服务', 'Our Services')) . '</h2><p>' . cms_e(cms_t('从需求到落地，一站式解决', 'From idea to delivery, all in one place')) . '</p></div>';
        $body .= '<div class="mk-svc-grid">';
        foreach ($svcs as $i => $s) {
            $body .= '<div class="mk-svc"><span class="mk-svc-no">0' . ($i + 1) . '</span><div class="mk-svc-ic">' . cms_e($s['icon']) . '</div><h3>' . cms_e($s['title']) . '</h3>'
                . ($s['desc'] !== '' ? '<p>' . cms_e($s['desc']) . '</p>' : '') . '</div>';
        }
        $body .= '</div></div></section>';
    }

    // ④ 为什么选择我们（营销固定模块）
    $body .= '<section class="mk-sec mk-sec-alt"><div class="mk-wrap"><div class="mk-head"><span class="mk-kicker">WHY CHOOSE US</span><h2>' . cms_e(cms_t('为什么选择我们', 'Why choose us')) . '</h2></div>';
    $body .= '<div class="mk-why">'
        . '<div class="mk-why-i"><b>01</b><h3>' . cms_e(cms_t('专业团队', 'Expert team')) . '</h3><p>' . cms_e(cms_t('资深从业者把关，方案更专业、执行更到位。', 'Seasoned professionals keep every step on point.')) . '</p></div>'
        . '<div class="mk-why-i"><b>02</b><h3>' . cms_e(cms_t('透明流程', 'Transparent process')) . '</h3><p>' . cms_e(cms_t('节点清晰、进度可视，合作全程心中有数。', 'Clear milestones and visible progress, always.')) . '</p></div>'
        . '<div class="mk-why-i"><b>03</b><h3>' . cms_e(cms_t('高性价比', 'Great value')) . '</h3><p>' . cms_e(cms_t('按需定制，把预算花在真正有效的地方。', 'Tailored plans that make every budget count.')) . '</p></div>'
        . '<div class="mk-why-i"><b>04</b><h3>' . cms_e(cms_t('长期陪伴', 'Long-term partner')) . '</h3><p>' . cms_e(cms_t('交付不是终点，持续跟进陪伴成长。', 'Delivery is just the beginning of our partnership.')) . '</p></div>'
        . '</div></div></section>';

    // ⑤ 服务流程（营销固定模块）
    $steps = [
        ['01', cms_t('需求沟通', 'Discover'), cms_t('深入了解业务目标与痛点，明确方向。', 'Understand your goals and challenges.')],
        ['02', cms_t('方案定制', 'Plan'), cms_t('量身定制可落地的执行方案与排期。', 'A tailored, actionable plan and timeline.')],
        ['03', cms_t('高效执行', 'Execute'), cms_t('专业团队推进，节点清晰、进度可视。', 'Our team delivers with clear milestones.')],
        ['04', cms_t('交付复盘', 'Review'), cms_t('验收交付并持续跟进，陪伴长期成长。', 'Review results and support lasting growth.')],
    ];
    $body .= '<section class="mk-sec"><div class="mk-wrap"><div class="mk-head"><span class="mk-kicker">HOW IT WORKS</span><h2>' . cms_e(cms_t('服务流程', 'How it works')) . '</h2></div><div class="mk-steps">';
    foreach ($steps as $s) $body .= '<div class="mk-step"><b>' . $s[0] . '</b><h3>' . cms_e($s[1]) . '</h3><p>' . cms_e($s[2]) . '</p></div>';
    $body .= '</div></div></section>';

    // ⑥ 精选案例 / 最新文章（$arts 由首页路由传入）
    if (!empty($arts)) {
        $body .= '<section class="mk-sec mk-sec-alt"><div class="mk-wrap"><div class="mk-head"><span class="mk-kicker">INSIGHTS</span><h2>' . cms_e(cms_t('精选案例与资讯', 'Cases & insights')) . '</h2></div><div class="mk-news-grid">';
        foreach (array_slice($arts, 0, 6) as $a) {
            $url = (string)($a['url'] ?? '#');
            $cv  = $coverOf($a);
            $body .= '<a class="mk-ncard" href="' . cms_e($url) . '"><div class="mk-nthumb">' . ($cv !== '' ? '<img src="' . cms_e($cv) . '" alt="' . cms_e($a['title']) . '" loading="lazy">' : '<span class="mk-noimg">' . cms_e(cms_t('暂无图片', 'No image')) . '</span>') . '</div>'
                . '<div class="mk-ntx"><h3>' . cms_e($a['title']) . '</h3><span>' . cms_e(substr(cms_art_time($a), 0, 10)) . '</span></div></a>';
        }
        $body .= '</div>' . cms_front_more_html() . '</div></section>';
    }

    // ⑦ 客户评价（营销固定模块）
    $body .= '<section class="mk-sec"><div class="mk-wrap"><div class="mk-head"><span class="mk-kicker">TESTIMONIALS</span><h2>' . cms_e(cms_t('客户怎么说', 'What clients say')) . '</h2></div><div class="mk-quotes">'
        . '<div class="mk-quote"><p>“' . cms_e(cms_t('团队专业高效，方案贴合实际，合作过程非常省心。', 'Professional and efficient — a truly worry-free collaboration.')) . '”</p><b>' . cms_e(cms_t('—— 企业客户', '— Enterprise client')) . '</b></div>'
        . '<div class="mk-quote"><p>“' . cms_e(cms_t('交付质量超出预期，后续服务也很到位，值得推荐。', 'Results exceeded expectations, with great follow-up service.')) . '”</p><b>' . cms_e(cms_t('—— 合作伙伴', '— Partner')) . '</b></div>'
        . '<div class="mk-quote"><p>“' . cms_e(cms_t('响应速度快，问题都能及时解决，是长期靠谱的伙伴。', 'Fast response and reliable support — a partner for the long run.')) . '”</p><b>' . cms_e(cms_t('—— 长期客户', '— Long-term client')) . '</b></div>'
        . '</div></div></section>';

    // ⑧ FAQ（读 type=faq 真实问答）
    $faqs = [];
    try {
        $sql = "SELECT id,title,title_en,url,content FROM articles WHERE status='publish' AND type='faq'";
        $fa = [];
        if ($scope) { $sql .= " AND site_id IN (" . $scopePh . ")"; $fa = array_merge($fa, $scope); }
        $sql .= " ORDER BY pinned DESC, id DESC LIMIT 8";
        $st = $pdo->prepare($sql); $st->execute($fa); $faqs = $st->fetchAll();
    } catch (Exception $e) { $faqs = []; }
    if ($faqs) {
        foreach ($faqs as &$r) { cms_art_i18n($r); $r['url'] = cms_url_for_site($r['url'], $vars); }
        unset($r);
        $body .= '<section class="mk-sec mk-sec-alt"><div class="mk-wrap mk-wrap-narrow"><div class="mk-head"><span class="mk-kicker">FAQ</span><h2>' . cms_e(cms_t('常见问题', 'FAQ')) . '</h2></div><div class="mk-faq">';
        foreach ($faqs as $q) {
            $body .= '<details class="mk-faq-i"><summary>' . cms_e($q['title']) . '</summary><div class="mk-faq-a">' . cms_img_lazy(cms_render((string)($q['content'] ?? ''), $vars)) . '</div></details>';
        }
        $body .= '</div></div></section>';
    }

    // ⑨ CTA 转化横幅
    $body .= '<section class="mk-cta"><div class="mk-wrap mk-cta-in"><div><h2>' . cms_e(cms_t('准备好开始了吗？', 'Ready to get started?')) . '</h2><p>' . cms_e(cms_t('告诉我们您的需求，立即获取专属方案。', 'Tell us your needs and get a tailored plan today.')) . '</p></div>'
        . '<button type="button" class="mk-btn mk-btn-light" onclick="dkInqOpen()">' . cms_e(cms_t('免费咨询', 'Free consultation')) . ' →</button></div></section>';

    // ⑩ 关于我们 + 联系我们
    $about   = cms_home_about();
    $paras   = array_filter(array_map('trim', preg_split('/[\r\n]+/', $about)));
    $entity  = trim((string)cms_setting('entity_full_name', ''));
    $body .= '<section class="mk-sec"><div class="mk-wrap"><div class="mk-head"><span class="mk-kicker">ABOUT US</span><h2>' . cms_e(cms_t('关于我们', 'About Us')) . '</h2></div><div class="mk-about">';
    foreach ($paras as $p) $body .= '<p>' . cms_e($p) . '</p>';
    $body .= '</div><div class="mk-contact"><h3>' . cms_e(cms_t('联系我们', 'Contact Us')) . '</h3>';
    $body .= '<p><b>' . cms_e($m['company']) . '</b>' . ($entity !== '' && $entity !== $m['company'] ? '（' . cms_e($entity) . '）' : '') . '</p>';
    if ($m['contact'] !== '') $body .= '<p>' . cms_e(cms_t('联系人', 'Contact')) . '：' . cms_e($m['contact']) . '</p>';
    if ($m['phone'] !== '') $body .= '<p>' . cms_e(cms_t('电话', 'Tel')) . '：<a href="tel:' . cms_e($m['phone']) . '">' . cms_e($m['phone']) . '</a></p>';
    $addr = trim((string)cms_setting('entity_address', ''));
    if ($addr !== '') $body .= '<p>' . cms_e(cms_t('地址', 'Address')) . '：' . cms_e($addr) . '</p>';
    $body .= '<button type="button" class="mk-btn mk-btn-primary" onclick="dkInqOpen()">' . cms_e(cms_t('在线留言', 'Send a message')) . '</button></div></div></section>';

    // head：关闭默认 banner（搜索条由 skin.css 隐藏），body 自建营销 Hero
    $hv = array_merge($vars, [
        'page_title' => $vars['site_name'], 'page_keywords' => '', 'page_description' => '',
        'canonical' => cms_url_for_lang(CMS_BASE_URL . '/', cms_lang()), 'banner' => 0,
    ]);
    return tpl_default_wrap_home($hv, $body, $vars);
}


// ---------------- 内页（全新营销风格，共用引擎；不回退 default）----------------
require_once __DIR__ . '/../_mkcore/inner.php';
function tpl_mkbiz_article($vars, $art)  { return mk_inner('article',  'mkbiz', $vars, $art); }
function tpl_mkbiz_product($vars, $art)  { return mk_inner('product',  'mkbiz', $vars, $art); }
function tpl_mkbiz_faq($vars, $art)      { return mk_inner('faq',      'mkbiz', $vars, $art); }
function tpl_mkbiz_page($vars, $pg)      { return mk_inner('page',     'mkbiz', $vars, $pg); }
function tpl_mkbiz_category($vars, $cat, $arts) { return mk_inner('category', 'mkbiz', $vars, $cat, $arts); }
function tpl_mkbiz_search($vars, $arts, $kw)    { return mk_inner('search',   'mkbiz', $vars, $arts, $kw); }
function tpl_mkbiz_site($vars, $site, $children, $arts) { return mk_inner('site', 'mkbiz', $vars, $site, $children, $arts); }