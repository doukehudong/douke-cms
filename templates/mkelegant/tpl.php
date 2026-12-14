<?php
// 通用营销型模板 · 高端金（mkelegant）—— 适合律所 / 咨询 / 医疗 / 教育 / 高端服务
// 只重写首页；内页自动回退 default，完整保留 SEO/多语言/询盘/举报/移动底栏。
// 数据来自后台：横幅标题/副标题、首页板块配置（服务/数据/关于）、文章、产品、问答、分站。
// 删除本目录即回退默认模板。样式见同目录 skin.css。

function tpl_mkelegant_home($vars, $tree, $arts) {
    cms_page_type('home');
    $pdo = cms_db();
    $m   = cms_site_meta();

    $scope = (isset($vars['scope_ids']) && is_array($vars['scope_ids']) && $vars['scope_ids'])
        ? array_map('intval', $vars['scope_ids'])
        : (intval($vars['site_id'] ?? 0) > 0 ? [intval($vars['site_id'])] : []);
    $scopePh = $scope ? cms_scope_ph($scope) : '';

    $coverOf = function ($a) {
        $c = trim((string)($a['cover'] ?? ''));
        if ($c === '') { $im = json_decode((string)($a['images'] ?? ''), true); if (is_array($im)) $c = trim((string)($im[0] ?? '')); }
        if ($c === '') $c = cms_first_image((string)($a['content_head'] ?? ($a['content'] ?? '')));
        return $c;
    };

    $body = '';

    // ① 优雅 Hero：大留白 + 衬线标题 + 细金线
    $ht = trim((string)$m['banner_t']); if ($ht === '') $ht = $m['company'];
    $hs = trim((string)$m['banner_s']);
    $body .= '<section class="eg-hero"><div class="eg-wrap eg-hero-in"><div class="eg-hero-tx">';
    $body .= '<div class="eg-line"></div><span class="eg-kicker">' . cms_e(cms_t('专业 · 专注 · 至诚', 'Professional · Focused · Sincere')) . '</span>';
    $body .= '<h1>' . cms_e($ht) . '</h1>';
    if ($hs !== '') $body .= '<p class="eg-lead">' . cms_e($hs) . '</p>';
    $body .= '<div class="eg-hero-cta">';
    $body .= '<button type="button" class="eg-btn eg-btn-primary" onclick="dkInqOpen()">' . cms_e(cms_t('预约咨询', 'Book a consultation')) . '</button>';
    if ($m['phone'] !== '') $body .= '<a class="eg-btn eg-btn-line" href="tel:' . cms_e($m['phone']) . '">📞 ' . cms_e($m['phone']) . '</a>';
    $body .= '</div></div>';
    $body .= '<div class="eg-hero-aside"><div class="eg-frame">' . cms_e(mb_substr($m['company'], 0, 1)) . '</div><div class="eg-seal">' . cms_e(cms_t('值得托付', 'Trusted')) . '</div></div>';
    $body .= '</div></section>';

    // ② 数据条
    $stats = cms_home_stats();
    if ($stats) {
        $body .= '<section class="eg-stats"><div class="eg-wrap eg-stat-grid">';
        foreach ($stats as $s) $body .= '<div class="eg-stat"><b>' . cms_e($s['num']) . '</b><span>' . cms_e($s['label']) . '</span></div>';
        $body .= '</div></section>';
    }

    // ③ 专业服务（后台服务配置，左图标右文字列表交错）
    $svcs = cms_home_services();
    if ($svcs) {
        $body .= '<section class="eg-sec"><div class="eg-wrap"><div class="eg-head"><span class="eg-kicker">OUR EXPERTISE</span><h2>' . cms_e(cms_t('专业服务', 'Our Expertise')) . '</h2><p>' . cms_e(cms_t('以专业为您创造长期价值', 'Creating lasting value with expertise')) . '</p></div><div class="eg-svc-grid">';
        foreach ($svcs as $i => $s) {
            $body .= '<article class="eg-svc"><span class="eg-svc-no">0' . ($i + 1) . '</span><div class="eg-svc-ic">' . cms_e($s['icon']) . '</div><div><h3>' . cms_e($s['title']) . '</h3>'
                . ($s['desc'] !== '' ? '<p>' . cms_e($s['desc']) . '</p>' : '') . '</div></article>';
        }
        $body .= '</div></div></section>';
    }

    // ④ 关于我们（图文 + 数据信任）
    $about  = cms_home_about();
    $paras  = array_filter(array_map('trim', preg_split('/[\r\n]+/', $about)));
    $entity = trim((string)cms_setting('entity_full_name', ''));
    $body .= '<section class="eg-sec eg-sec-alt"><div class="eg-wrap eg-about-in"><div class="eg-about-visual"><div class="eg-vframe">' . cms_e(cms_t('专注品质', 'Dedicated to quality')) . '</div></div><div class="eg-about-tx"><div class="eg-head eg-head-left"><span class="eg-kicker">ABOUT US</span><h2>' . cms_e(cms_t('关于我们', 'About Us')) . '</h2></div>';
    foreach ($paras as $p) $body .= '<p>' . cms_e($p) . '</p>';
    $body .= '<div class="eg-about-cta"><button type="button" class="eg-btn eg-btn-primary" onclick="dkInqOpen()">' . cms_e(cms_t('联系我们', 'Contact us')) . ' →</button></div></div></div></section>';

    // ⑤ 服务流程
    $steps = [
        ['01', cms_t('初次沟通', 'Consultation'), cms_t('倾听需求，厘清目标与关键问题。', 'Listen, clarify goals and key questions.')],
        ['02', cms_t('方案建议', 'Proposal'), cms_t('给出专业、可执行的解决建议。', 'Provide professional, actionable advice.')],
        ['03', cms_t('携手推进', 'Collaborate'), cms_t('密切协作，注重每个细节与节点。', 'Work closely with attention to every detail.')],
        ['04', cms_t('长效陪伴', 'Long-term care'), cms_t('持续跟进，成为值得信赖的伙伴。', 'Stay engaged as a trusted partner.')],
    ];
    $body .= '<section class="eg-sec"><div class="eg-wrap"><div class="eg-head"><span class="eg-kicker">THE PROCESS</span><h2>' . cms_e(cms_t('合作流程', 'How we work')) . '</h2></div><div class="eg-steps">';
    foreach ($steps as $s) $body .= '<div class="eg-step"><b>' . $s[0] . '</b><h3>' . cms_e($s[1]) . '</h3><p>' . cms_e($s[2]) . '</p></div>';
    $body .= '</div></div></section>';

    // ⑥ 案例 / 资讯（$arts）
    if (!empty($arts)) {
        $body .= '<section class="eg-sec eg-sec-alt"><div class="eg-wrap"><div class="eg-head"><span class="eg-kicker">INSIGHTS</span><h2>' . cms_e(cms_t('案例与观点', 'Cases & insights')) . '</h2></div><div class="eg-news-grid">';
        foreach (array_slice($arts, 0, 6) as $a) {
            $url = (string)($a['url'] ?? '#'); $cv = $coverOf($a);
            $body .= '<a class="eg-ncard" href="' . cms_e($url) . '"><div class="eg-nthumb">' . ($cv !== '' ? '<img src="' . cms_e($cv) . '" alt="' . cms_e($a['title']) . '" loading="lazy">' : '<span class="eg-noimg">' . cms_e(cms_t('暂无图片', 'No image')) . '</span>') . '</div>'
                . '<div class="eg-ntx"><h3>' . cms_e($a['title']) . '</h3><span>' . cms_e(substr(cms_art_time($a), 0, 10)) . '</span></div></a>';
        }
        $body .= '</div>' . cms_front_more_html() . '</div></section>';
    }

    // ⑦ 客户评价
    $body .= '<section class="eg-sec"><div class="eg-wrap"><div class="eg-head"><span class="eg-kicker">TESTIMONIALS</span><h2>' . cms_e(cms_t('客户评价', 'Client voices')) . '</h2></div><div class="eg-quotes">'
        . '<div class="eg-quote"><span>“</span><p>' . cms_e(cms_t('专业、严谨、值得信赖，是长期合作的理想伙伴。', 'Professional, rigorous and trustworthy — an ideal long-term partner.')) . '</p><b>' . cms_e(cms_t('—— 客户评价', '— Client')) . '</b></div>'
        . '<div class="eg-quote"><span>“</span><p>' . cms_e(cms_t('总能给出切中要害的建议，帮我们少走弯路。', 'Always to-the-point advice that kept us on the right path.')) . '</p><b>' . cms_e(cms_t('—— 合作伙伴', '— Partner')) . '</b></div>'
        . '</div></div></section>';

    // ⑧ FAQ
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
        $body .= '<section class="eg-sec eg-sec-alt"><div class="eg-wrap eg-wrap-narrow"><div class="eg-head"><span class="eg-kicker">FAQ</span><h2>' . cms_e(cms_t('常见问题', 'FAQ')) . '</h2></div><div class="eg-faq">';
        foreach ($faqs as $q) $body .= '<details class="eg-faq-i"><summary>' . cms_e($q['title']) . '</summary><div class="eg-faq-a">' . cms_img_lazy(cms_render((string)($q['content'] ?? ''), $vars)) . '</div></details>';
        $body .= '</div></div></section>';
    }

    // ⑨ 预约 CTA
    $body .= '<section class="eg-cta"><div class="eg-wrap eg-cta-in"><div class="eg-line"></div><h2>' . cms_e(cms_t('与我们聊聊您的需求', 'Let’s talk about your needs')) . '</h2><p>' . cms_e(cms_t('一次沟通，或许就是问题解决的开始。', 'One conversation could be the start of the solution.')) . '</p>'
        . '<button type="button" class="eg-btn eg-btn-light" onclick="dkInqOpen()">' . cms_e(cms_t('立即预约', 'Book now')) . '</button></div></section>';

    // ⑩ 联系方式
    $body .= '<section class="eg-sec"><div class="eg-wrap"><div class="eg-contact"><div><h3>' . cms_e(cms_t('联系我们', 'Contact Us')) . '</h3><p><b>' . cms_e($m['company']) . '</b>' . ($entity !== '' && $entity !== $m['company'] ? '（' . cms_e($entity) . '）' : '') . '</p>';
    if ($m['contact'] !== '') $body .= '<p>' . cms_e(cms_t('联系人', 'Contact')) . '：' . cms_e($m['contact']) . '</p>';
    if ($m['phone'] !== '') $body .= '<p>' . cms_e(cms_t('电话', 'Tel')) . '：<a href="tel:' . cms_e($m['phone']) . '">' . cms_e($m['phone']) . '</a></p>';
    $addr = trim((string)cms_setting('entity_address', ''));
    if ($addr !== '') $body .= '<p>' . cms_e(cms_t('地址', 'Address')) . '：' . cms_e($addr) . '</p>';
    $body .= '</div><button type="button" class="eg-btn eg-btn-primary" onclick="dkInqOpen()">' . cms_e(cms_t('在线留言', 'Leave a message')) . '</button></div></div></section>';

    $hv = array_merge($vars, [
        'page_title' => $vars['site_name'], 'page_keywords' => '', 'page_description' => '',
        'canonical' => cms_url_for_lang(CMS_BASE_URL . '/', cms_lang()), 'banner' => 0,
    ]);
    return tpl_default_wrap_home($hv, $body, $vars);
}


// ---------------- 内页（全新营销风格，共用引擎；不回退 default）----------------
require_once __DIR__ . '/../_mkcore/inner.php';
function tpl_mkelegant_article($vars, $art)  { return mk_inner('article',  'mkelegant', $vars, $art); }
function tpl_mkelegant_product($vars, $art)  { return mk_inner('product',  'mkelegant', $vars, $art); }
function tpl_mkelegant_faq($vars, $art)      { return mk_inner('faq',      'mkelegant', $vars, $art); }
function tpl_mkelegant_page($vars, $pg)      { return mk_inner('page',     'mkelegant', $vars, $pg); }
function tpl_mkelegant_category($vars, $cat, $arts) { return mk_inner('category', 'mkelegant', $vars, $cat, $arts); }
function tpl_mkelegant_search($vars, $arts, $kw)    { return mk_inner('search',   'mkelegant', $vars, $arts, $kw); }
function tpl_mkelegant_site($vars, $site, $children, $arts) { return mk_inner('site', 'mkelegant', $vars, $site, $children, $arts); }