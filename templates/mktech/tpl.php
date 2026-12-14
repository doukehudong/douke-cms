<?php
// 通用营销型模板 · 科技紫（mktech）—— 适合 SaaS / 互联网 / AI / 软件 / 科技企业
// 只重写首页；内页自动回退 default，完整保留 SEO/多语言/询盘/举报/移动底栏。
// 数据来自后台：横幅标题/副标题、首页板块配置（服务/数据/关于）、文章、产品、问答、分站。
// 删除本目录即回退默认模板。样式见同目录 skin.css。

function tpl_mktech_home($vars, $tree, $arts) {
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

    // ① 科技 Hero：网格背景 + 渐变大标题 + 双 CTA
    $ht = trim((string)$m['banner_t']); if ($ht === '') $ht = $m['company'];
    $hs = trim((string)$m['banner_s']);
    $body .= '<section class="tk-hero"><div class="tk-grid"></div><div class="tk-wrap tk-hero-in">';
    $body .= '<div class="tk-badge">✦ ' . cms_e(cms_t('面向未来的解决方案', 'Solutions built for the future')) . '</div>';
    $body .= '<h1>' . cms_e($ht) . '</h1>';
    if ($hs !== '') $body .= '<p class="tk-lead">' . cms_e($hs) . '</p>';
    $body .= '<div class="tk-hero-cta">';
    $body .= '<button type="button" class="tk-btn tk-btn-primary" onclick="dkInqOpen()">' . cms_e(cms_t('免费试用 / 咨询', 'Start free / Consult')) . ' →</button>';
    if ($m['phone'] !== '') $body .= '<a class="tk-btn tk-btn-line" href="tel:' . cms_e($m['phone']) . '">📞 ' . cms_e($m['phone']) . '</a>';
    $body .= '</div></div></section>';

    // ② 数据条
    $stats = cms_home_stats();
    if ($stats) {
        $body .= '<section class="tk-stats"><div class="tk-wrap tk-stat-grid">';
        foreach ($stats as $s) $body .= '<div class="tk-stat"><b>' . cms_e($s['num']) . '</b><span>' . cms_e($s['label']) . '</span></div>';
        $body .= '</div></section>';
    }

    // ③ 核心能力（后台服务配置）
    $svcs = cms_home_services();
    if ($svcs) {
        $body .= '<section class="tk-sec"><div class="tk-wrap"><div class="tk-head"><span class="tk-kicker">CAPABILITIES</span><h2>' . cms_e(cms_t('核心能力', 'Core capabilities')) . '</h2><p>' . cms_e(cms_t('一套平台，覆盖业务全流程', 'One platform for your entire workflow')) . '</p></div><div class="tk-feat-grid">';
        foreach ($svcs as $s) {
            $body .= '<div class="tk-feat"><div class="tk-feat-ic">' . cms_e($s['icon']) . '</div><h3>' . cms_e($s['title']) . '</h3>'
                . ($s['desc'] !== '' ? '<p>' . cms_e($s['desc']) . '</p>' : '') . '</div>';
        }
        $body .= '</div></div></section>';
    }

    // ④ 产品 / 方案展示（读 type=product）
    $prods = [];
    try {
        $sql = "SELECT id,title,title_en,url,summary,extra,cover,images,content FROM articles WHERE status='publish' AND type='product'";
        $pa = [];
        if ($scope) { $sql .= " AND site_id IN (" . $scopePh . ")"; $pa = array_merge($pa, $scope); }
        $sql .= " ORDER BY pinned DESC, id DESC LIMIT 6";
        $st = $pdo->prepare($sql); $st->execute($pa); $prods = $st->fetchAll();
    } catch (Exception $e) { $prods = []; }
    if ($prods) {
        foreach ($prods as &$r) { cms_art_i18n($r); $r['url'] = cms_url_for_site($r['url'], $vars); }
        unset($r);
        $body .= '<section class="tk-sec tk-sec-alt"><div class="tk-wrap"><div class="tk-head"><span class="tk-kicker">SOLUTIONS</span><h2>' . cms_e(cms_t('产品与方案', 'Products & solutions')) . '</h2></div><div class="tk-prod-grid">';
        foreach ($prods as $p) {
            $cv = $coverOf($p);
            $body .= '<a class="tk-prod" href="' . cms_e($p['url']) . '"><div class="tk-prod-thumb">' . ($cv !== '' ? '<img src="' . cms_e($cv) . '" alt="' . cms_e($p['title']) . '" loading="lazy">' : '<span class="tk-noimg">◈</span>') . '</div>'
                . '<div class="tk-prod-tx"><h3>' . cms_e($p['title']) . '</h3>'
                . (trim((string)($p['summary'] ?? '')) !== '' ? '<p>' . cms_e(mb_substr($p['summary'], 0, 60)) . '</p>' : '') . '<span class="tk-more">' . cms_e(cms_t('了解更多', 'Learn more')) . ' →</span></div></a>';
        }
        $body .= '</div></div></section>';
    }

    // ⑤ 技术优势（营销固定模块）
    $adv = [
        ['⚡', cms_t('快速交付', 'Fast delivery'), cms_t('成熟方案 + 高效团队，缩短上线周期。', 'Proven solutions and a fast team shorten time-to-launch.')],
        ['🔒', cms_t('安全可靠', 'Secure & reliable'), cms_t('多层防护与稳定架构，业务安心运行。', 'Layered security and stable architecture.')],
        ['🔌', cms_t('灵活扩展', 'Scalable'), cms_t('模块化设计，随业务增长平滑扩展。', 'Modular design that scales with your growth.')],
        ['📊', cms_t('数据驱动', 'Data-driven'), cms_t('实时洞察关键指标，决策有据可依。', 'Real-time insights to guide every decision.')],
    ];
    $body .= '<section class="tk-sec"><div class="tk-wrap"><div class="tk-head"><span class="tk-kicker">WHY US</span><h2>' . cms_e(cms_t('为什么选择我们', 'Why choose us')) . '</h2></div><div class="tk-adv-grid">';
    foreach ($adv as $a) $body .= '<div class="tk-adv"><span>' . $a[0] . '</span><div><h3>' . cms_e($a[1]) . '</h3><p>' . cms_e($a[2]) . '</p></div></div>';
    $body .= '</div></div></section>';

    // ⑥ 最新资讯（$arts）
    if (!empty($arts)) {
        $body .= '<section class="tk-sec tk-sec-alt"><div class="tk-wrap"><div class="tk-head"><span class="tk-kicker">BLOG</span><h2>' . cms_e(cms_t('最新资讯', 'Latest news')) . '</h2></div><div class="tk-news-grid">';
        foreach (array_slice($arts, 0, 6) as $a) {
            $url = (string)($a['url'] ?? '#'); $cv = $coverOf($a);
            $body .= '<a class="tk-ncard" href="' . cms_e($url) . '"><div class="tk-nthumb">' . ($cv !== '' ? '<img src="' . cms_e($cv) . '" alt="' . cms_e($a['title']) . '" loading="lazy">' : '<span class="tk-noimg">' . cms_e(cms_t('暂无图片', 'No image')) . '</span>') . '</div>'
                . '<div class="tk-ntx"><h3>' . cms_e($a['title']) . '</h3><span>' . cms_e(substr(cms_art_time($a), 0, 10)) . '</span></div></a>';
        }
        $body .= '</div>' . cms_front_more_html() . '</div></section>';
    }

    // ⑦ FAQ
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
        $body .= '<section class="tk-sec"><div class="tk-wrap tk-wrap-narrow"><div class="tk-head"><span class="tk-kicker">FAQ</span><h2>' . cms_e(cms_t('常见问题', 'FAQ')) . '</h2></div><div class="tk-faq">';
        foreach ($faqs as $q) $body .= '<details class="tk-faq-i"><summary>' . cms_e($q['title']) . '</summary><div class="tk-faq-a">' . cms_img_lazy(cms_render((string)($q['content'] ?? ''), $vars)) . '</div></details>';
        $body .= '</div></div></section>';
    }

    // ⑧ CTA
    $body .= '<section class="tk-cta"><div class="tk-grid"></div><div class="tk-wrap tk-cta-in"><div><h2>' . cms_e(cms_t('开启您的下一步', 'Take the next step')) . '</h2><p>' . cms_e(cms_t('立即体验，让技术为业务提速。', 'Get started and accelerate your business.')) . '</p></div>'
        . '<button type="button" class="tk-btn tk-btn-light" onclick="dkInqOpen()">' . cms_e(cms_t('立即咨询', 'Talk to us')) . ' →</button></div></section>';

    // ⑨ 关于 + 联系
    $about  = cms_home_about();
    $paras  = array_filter(array_map('trim', preg_split('/[\r\n]+/', $about)));
    $entity = trim((string)cms_setting('entity_full_name', ''));
    $body .= '<section class="tk-sec"><div class="tk-wrap"><div class="tk-head"><span class="tk-kicker">ABOUT</span><h2>' . cms_e(cms_t('关于我们', 'About Us')) . '</h2></div><div class="tk-about">';
    foreach ($paras as $p) $body .= '<p>' . cms_e($p) . '</p>';
    $body .= '</div><div class="tk-contact"><h3>' . cms_e(cms_t('联系我们', 'Contact Us')) . '</h3>';
    $body .= '<p><b>' . cms_e($m['company']) . '</b>' . ($entity !== '' && $entity !== $m['company'] ? '（' . cms_e($entity) . '）' : '') . '</p>';
    if ($m['contact'] !== '') $body .= '<p>' . cms_e(cms_t('联系人', 'Contact')) . '：' . cms_e($m['contact']) . '</p>';
    if ($m['phone'] !== '') $body .= '<p>' . cms_e(cms_t('电话', 'Tel')) . '：<a href="tel:' . cms_e($m['phone']) . '">' . cms_e($m['phone']) . '</a></p>';
    $addr = trim((string)cms_setting('entity_address', ''));
    if ($addr !== '') $body .= '<p>' . cms_e(cms_t('地址', 'Address')) . '：' . cms_e($addr) . '</p>';
    $body .= '<button type="button" class="tk-btn tk-btn-primary" onclick="dkInqOpen()">' . cms_e(cms_t('在线留言', 'Send a message')) . '</button></div></div></section>';

    $hv = array_merge($vars, [
        'page_title' => $vars['site_name'], 'page_keywords' => '', 'page_description' => '',
        'canonical' => cms_url_for_lang(CMS_BASE_URL . '/', cms_lang()), 'banner' => 0,
    ]);
    return tpl_default_wrap_home($hv, $body, $vars);
}


// ---------------- 内页（全新营销风格，共用引擎；不回退 default）----------------
require_once __DIR__ . '/../_mkcore/inner.php';
function tpl_mktech_article($vars, $art)  { return mk_inner('article',  'mktech', $vars, $art); }
function tpl_mktech_product($vars, $art)  { return mk_inner('product',  'mktech', $vars, $art); }
function tpl_mktech_faq($vars, $art)      { return mk_inner('faq',      'mktech', $vars, $art); }
function tpl_mktech_page($vars, $pg)      { return mk_inner('page',     'mktech', $vars, $pg); }
function tpl_mktech_category($vars, $cat, $arts) { return mk_inner('category', 'mktech', $vars, $cat, $arts); }
function tpl_mktech_search($vars, $arts, $kw)    { return mk_inner('search',   'mktech', $vars, $arts, $kw); }
function tpl_mktech_site($vars, $site, $children, $arts) { return mk_inner('site', 'mktech', $vars, $site, $children, $arts); }