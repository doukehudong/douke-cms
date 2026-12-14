<?php
// 通用营销模板 · 共用内页渲染引擎（mkbiz / mktech / mkelegant 共用）
// 三套模板的 tpl.php 只写薄包装：tpl_<name>_article($vars,$art){ return mk_inner('article','<name>',$vars,$art); }
// 说明：本文件只依赖 template.php/lib.php 已定义的函数；输出全新营销风格 HTML（与 default 布局不同），
//      但完整保留 TDK、面包屑、上下篇、相关推荐、FAQ/Article/Product 结构化数据、询盘浮窗、多语言。
// 目录名以下划线开头，cms_tpl 的模板选择只认站点 template 字段，不会误选本目录。

function mk_inner_scope($vars, $art = null) {
    if (isset($vars['scope_ids']) && is_array($vars['scope_ids']) && $vars['scope_ids']) return array_map('intval', $vars['scope_ids']);
    $sid = intval($art['site_id'] ?? ($vars['site_id'] ?? 0));
    return $sid > 0 ? [$sid] : [];
}
function mk_inner_cover($a) {
    $c = trim((string)($a['cover'] ?? ''));
    if ($c === '') { $im = json_decode((string)($a['images'] ?? ''), true); if (is_array($im)) $c = trim((string)($im[0] ?? '')); }
    if ($c === '') $c = cms_first_image((string)($a['content_head'] ?? ($a['content'] ?? '')));
    return $c;
}
// 统一外壳：head + 全宽营销主体 + foot（内页不用 default 的右栏，信息改为内联卡片）
function mk_inner_shell($theme, $hv, $body, $vars) {
    $h  = tpl_default_head($hv);
    $h .= "\n" . '<main class="dk-main mk-main mk-' . $theme . '"><div class="mk-wrap">' . $body . '</div></main>';
    $h .= tpl_default_foot($vars);
    return $h;
}
function mk_inner_hv($vars, $title, $kw, $desc, $url, $pageType = 'article') {
    cms_page_type($pageType);
    return array_merge($vars, [
        'page_title' => $title, 'page_keywords' => $kw, 'page_description' => $desc,
        'canonical' => cms_url_for_site($url, $vars), 'banner' => 1,
    ]);
}
function mk_inner_tdk($art) {
    $t = json_decode((string)($art['tdk'] ?? '') ?: '{}', true);
    return is_array($t) ? $t : [];
}
function mk_inner_desc($art, $tdk, $ansTxt = '') {
    if (trim((string)($tdk['description'] ?? '')) !== '') return (string)$tdk['description'];
    if (trim((string)($art['summary'] ?? '')) !== '') return (string)$art['summary'];
    $src = $ansTxt !== '' ? $ansTxt : (string)($art['content'] ?? '');
    return mb_substr(preg_replace('/\s+/u', ' ', strip_tags($src)), 0, 110);
}

// ---------------- 文章详情 ----------------
function mk_inner_article($type, $vars, $art) {
    $pdo = cms_db();
    $GLOBALS['_dk_updated_at'] = cms_art_time($art) ?: date('Y-m-d H:i:s');
    cms_set_crumb_from_art($art);
    $contentType = cms_content_type($art['type'] ?? '', $art['category_id'] ?? 0);
    if ($contentType === 'product') return mk_inner_product($type, $vars, $art);
    if ($contentType === 'faq')     return mk_inner_faq($type, $vars, $art);
    if ($contentType === 'page')    return mk_inner_page($type, $vars, $art);

    $scope = mk_inner_scope($vars, $art); $scopePh = $scope ? cms_scope_ph($scope) : '';
    // 相关推荐（同栏目优先，关键词命中加分）
    $rel = [];
    $sql = "SELECT id,title,title_en,url,cover,images,content FROM articles WHERE status='publish' AND id<>?";
    $args = [intval($art['id'])];
    if ($scope) { $sql .= " AND site_id IN (" . $scopePh . ")"; $args = array_merge($args, $scope); }
    $sql .= " ORDER BY id DESC LIMIT 9";
    try { $st = $pdo->prepare($sql); $st->execute($args); $rel = $st->fetchAll(); } catch (Exception $e) {}
    foreach ($rel as &$r) { cms_art_i18n($r); $r['url'] = cms_url_for_site($r['url'], $vars); } unset($r);
    // 上下篇
    $prev = $next = null;
    try {
        $st = $pdo->prepare("SELECT id,title,title_en,url FROM articles WHERE status='publish' AND id<?" . ($scope ? " AND site_id IN (" . $scopePh . ")" : "") . " ORDER BY id DESC LIMIT 1");
        $pa = [intval($art['id'])]; if ($scope) $pa = array_merge($pa, $scope); $st->execute($pa); $prev = $st->fetch();
        $st = $pdo->prepare("SELECT id,title,title_en,url FROM articles WHERE status='publish' AND id>?" . ($scope ? " AND site_id IN (" . $scopePh . ")" : "") . " ORDER BY id ASC LIMIT 1");
        $na = [intval($art['id'])]; if ($scope) $na = array_merge($na, $scope); $st->execute($na); $next = $st->fetch();
    } catch (Exception $e) {}
    if ($prev) { cms_art_i18n($prev); $prev['url'] = cms_url_for_site($prev['url'], $vars); }
    if ($next) { cms_art_i18n($next); $next['url'] = cms_url_for_site($next['url'], $vars); }

    $tdk = mk_inner_tdk($art); $m = cms_site_meta();
    $artContent = cms_seo_content($art['content'], $art['title'], $GLOBALS['_dk_updated_at']);
    $faqJson = cms_faq_jsonld_from_html($art['content']);

    $body = '<article class="mk-detail">';
    $body .= '<div class="mk-detail-head"><span class="mk-kicker">' . cms_e(cms_t('资讯详情', 'Article')) . '</span>'
           . '<h1>' . cms_e($art['title']) . '</h1><div class="mk-detail-meta">'
           . '<span>🕒 ' . cms_e(substr(cms_art_time($art) ?: date('Y-m-d H:i'), 0, 16)) . '</span>';
    if (!empty($art['author'])) $body .= '<span>✍ ' . cms_e($art['author']) . '</span>';
    $body .= '</div></div>';
    $body .= '<div class="mk-detail-body dk-content">' . $artContent . '</div>';
    $body .= '<div class="mk-prevnext">';
    $body .= $prev ? '<a href="' . cms_e($prev['url']) . '">← ' . cms_e($prev['title']) . '</a>' : '<span></span>';
    $body .= $next ? '<a href="' . cms_e($next['url']) . '" class="nx">' . cms_e($next['title']) . ' →</a>' : '<span></span>';
    $body .= '</div></article>';
    $body .= $faqJson;
    // 详情底部转化条
    $body .= '<div class="mk-detail-cta"><div><h3>' . cms_e(cms_t('需要了解更多？', 'Need more info?')) . '</h3><p>' . cms_e(cms_t('我们的顾问随时为您解答', 'Our team is ready to help')) . '</p></div>'
           . '<button type="button" class="mk-btn mk-btn-primary" onclick="dkInqOpen()">' . cms_e(cms_t('立即咨询', 'Contact us')) . ' →</button></div>';
    if ($rel) {
        $body .= '<section class="mk-block"><h2>' . cms_e(cms_t('相关推荐', 'Related')) . '</h2><div class="mk-rel-grid">';
        foreach (array_slice($rel, 0, 6) as $r) {
            $cv = mk_inner_cover($r);
            $body .= '<a class="mk-rel" href="' . cms_e($r['url']) . '"><div class="mk-rel-th">' . ($cv !== '' ? '<img src="' . cms_e($cv) . '" alt="' . cms_e($r['title']) . '" loading="lazy">' : '<span>' . cms_e(cms_t('暂无图片', 'No image')) . '</span>') . '</div>'
                   . '<h3>' . cms_e($r['title']) . '</h3></a>';
        }
        $body .= '</div></section>';
    }
    // Article 结构化数据
    $jsonld = json_encode([
        '@context' => 'https://schema.org', '@type' => 'Article', 'headline' => $art['title'],
        'description' => mk_inner_desc($art, $tdk), 'datePublished' => cms_art_time($art) ?: date('c'),
        'author' => !empty($art['author']) ? ['@type' => 'Person', 'name' => $art['author']] : ['@type' => 'Organization', 'name' => $m['company']],
        'publisher' => ['@type' => 'Organization', 'name' => $m['company']],
        'mainEntityOfPage' => ['@type' => 'WebPage', '@id' => $art['url']],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    $body .= '<script type="application/ld+json">' . $jsonld . '</script>';

    $hv = mk_inner_hv($vars, ($tdk['title'] ?? '') !== '' ? $tdk['title'] : $art['title'], $tdk['keywords'] ?? '', mk_inner_desc($art, $tdk), $art['url'], 'article');
    return mk_inner_shell($type, $hv, $body, $vars);
}

// ---------------- 产品详情 ----------------
function mk_inner_product($type, $vars, $art) {
    $pdo = cms_db();
    $GLOBALS['_dk_updated_at'] = cms_art_time($art) ?: date('Y-m-d H:i:s');
    cms_set_crumb_from_art($art);
    $scope = mk_inner_scope($vars, $art); $scopePh = $scope ? cms_scope_ph($scope) : '';
    $ex = cms_extra_arr($art['extra'] ?? '');
    $price = trim((string)($ex['price'] ?? '')); $unit = trim((string)($ex['unit'] ?? ''));
    $specs = cms_specs_rows($ex['specs'] ?? '');
    if (cms_lang() === 'en') { $se = cms_specs_rows($ex['specs_en'] ?? ''); if ($se) $specs = $se; }
    $gallery = cms_gallery_urls($ex['gallery'] ?? '');
    $cover = trim((string)($art['cover'] ?? '')); if ($cover === '' && $gallery) $cover = $gallery[0];
    $imgs = []; if ($cover !== '') $imgs[] = $cover;
    foreach ($gallery as $g) if ($g !== $cover) $imgs[] = $g;
    // 相关产品
    $rel = [];
    try {
        $st = $pdo->prepare("SELECT id,title,title_en,url,cover,extra FROM articles WHERE status='publish' AND type='product' AND id<>?" . ($scope ? " AND site_id IN (" . $scopePh . ")" : "") . " ORDER BY id DESC LIMIT 6");
        $pa = [intval($art['id'])]; if ($scope) $pa = array_merge($pa, $scope); $st->execute($pa); $rel = $st->fetchAll();
    } catch (Exception $e) {}
    foreach ($rel as &$r) { cms_art_i18n($r); $r['url'] = cms_url_for_site($r['url'], $vars); } unset($r);
    $tdk = mk_inner_tdk($art); $m = cms_site_meta();

    $body = '<div class="mk-prod-detail">';
    $body .= '<div class="mk-gallery"><div class="mk-g-main"><img id="mkGMain" src="' . cms_e($imgs[0] ?? '') . '" alt="' . cms_e($art['title']) . '"></div>';
    if (count($imgs) > 1) {
        $body .= '<div class="mk-g-thumbs">';
        foreach ($imgs as $i => $g) $body .= '<img src="' . cms_e($g) . '" class="' . ($i === 0 ? 'on' : '') . '" onclick="mkProdImg(this)" alt="' . cms_e($art['title']) . '">';
        $body .= '</div>';
    }
    $body .= '</div>';
    $body .= '<div class="mk-prod-info"><span class="mk-kicker">' . cms_e(cms_t('产品详情', 'Product')) . '</span><h1>' . cms_e($art['title']) . '</h1>';
    if ($price !== '') $body .= '<div class="mk-price">' . cms_price_html($price, $unit) . '</div>';
    if (!empty($art['summary'])) $body .= '<p class="mk-sum">' . cms_e($art['summary']) . '</p>';
    if ($specs) {
        $body .= '<table class="mk-specs"><tbody>';
        foreach ($specs as $s) $body .= '<tr><th>' . cms_e($s['k']) . '</th><td>' . cms_e($s['v']) . '</td></tr>';
        $body .= '</tbody></table>';
    }
    $body .= '<div class="mk-prod-cta"><button type="button" class="mk-btn mk-btn-primary" onclick="dkInqOpen()">' . cms_e(cms_t('立即咨询', 'Inquire now')) . '</button>';
    if ($m['phone'] !== '') $body .= '<a class="mk-btn mk-btn-line" href="tel:' . cms_e($m['phone']) . '">📞 ' . cms_e($m['phone']) . '</a>';
    $body .= '</div></div></div>';
    if (trim((string)$art['content']) !== '') {
        $body .= '<section class="mk-block"><h2>' . cms_e(cms_t('产品详情', 'Details')) . '</h2><div class="mk-detail-body dk-content">' . cms_seo_content($art['content'], $art['title'], $GLOBALS['_dk_updated_at']) . '</div></section>';
    }
    if ($rel) {
        $body .= '<section class="mk-block"><h2>' . cms_e(cms_t('相关产品', 'Related products')) . '</h2><div class="mk-rel-grid">';
        foreach ($rel as $r) { $cv = mk_inner_cover($r);
            $body .= '<a class="mk-rel" href="' . cms_e($r['url']) . '"><div class="mk-rel-th">' . ($cv !== '' ? '<img src="' . cms_e($cv) . '" alt="' . cms_e($r['title']) . '" loading="lazy">' : '<span>' . cms_e(cms_t('暂无图片', 'No image')) . '</span>') . '</div><h3>' . cms_e($r['title']) . '</h3></a>';
        }
        $body .= '</div></section>';
    }
    $body .= '<script>function mkProdImg(el){var m=document.getElementById("mkGMain");if(!m)return;m.src=el.getAttribute("src");var p=el.parentNode.children;for(var i=0;i<p.length;i++)p[i].className=(p[i]===el?"on":"");}</script>';
    $jsonld = json_encode([
        '@context' => 'https://schema.org', '@type' => 'Product', 'name' => $art['title'],
        'description' => mk_inner_desc($art, $tdk), 'image' => $imgs,
        'brand' => ['@type' => 'Brand', 'name' => $m['company']],
        'offers' => ['@type' => 'Offer', 'price' => $price !== '' ? $price : '0', 'priceCurrency' => 'CNY', 'availability' => 'https://schema.org/InStock', 'url' => $art['url']],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    $body .= '<script type="application/ld+json">' . $jsonld . '</script>';
    $hv = mk_inner_hv($vars, ($tdk['title'] ?? '') !== '' ? $tdk['title'] : $art['title'], $tdk['keywords'] ?? '', mk_inner_desc($art, $tdk), $art['url'], 'article');
    return mk_inner_shell($type, $hv, $body, $vars);
}

// ---------------- 问答详情 ----------------
function mk_inner_faq($type, $vars, $art) {
    $pdo = cms_db();
    $GLOBALS['_dk_updated_at'] = cms_art_time($art) ?: date('Y-m-d H:i:s');
    cms_set_crumb_from_art($art);
    $scope = mk_inner_scope($vars, $art); $scopePh = $scope ? cms_scope_ph($scope) : '';
    $rel = [];
    try {
        $st = $pdo->prepare("SELECT id,title,title_en,url FROM articles WHERE status='publish' AND type='faq' AND id<>?" . ($scope ? " AND site_id IN (" . $scopePh . ")" : "") . " ORDER BY id DESC LIMIT 8");
        $pa = [intval($art['id'])]; if ($scope) $pa = array_merge($pa, $scope); $st->execute($pa); $rel = $st->fetchAll();
    } catch (Exception $e) {}
    foreach ($rel as &$r) { cms_art_i18n($r); $r['url'] = cms_url_for_site($r['url'], $vars); } unset($r);
    $tdk = mk_inner_tdk($art);
    $ansTxt = trim(preg_replace('/\s+/u', ' ', strip_tags((string)$art['content'])));
    $body = '<article class="mk-detail mk-faq-detail"><div class="mk-detail-head"><span class="mk-kicker">' . cms_e(cms_t('常见问题', 'FAQ')) . '</span>'
          . '<h1>Q：' . cms_e($art['title']) . '</h1></div>'
          . '<div class="mk-detail-body dk-content"><div class="mk-a-label">A：</div>' . cms_seo_content($art['content'], $art['title'], $GLOBALS['_dk_updated_at']) . '</div>'
          . '<div class="mk-detail-cta"><div><h3>' . cms_e(cms_t('还有疑问？', 'Still have questions?')) . '</h3><p>' . cms_e(cms_t('在线咨询，一对一为您解答', 'Talk to our team')) . '</p></div>'
          . '<button type="button" class="mk-btn mk-btn-primary" onclick="dkInqOpen()">' . cms_e(cms_t('在线咨询', 'Ask us')) . ' →</button></div></article>';
    if ($rel) {
        $body .= '<section class="mk-block"><h2>' . cms_e(cms_t('相关问答', 'Related questions')) . '</h2><div class="mk-faq-list">';
        foreach ($rel as $r) $body .= '<a class="mk-faq-i" href="' . cms_e($r['url']) . '">' . cms_e($r['title']) . ' →</a>';
        $body .= '</div></section>';
    }
    $jsonld = json_encode([
        '@context' => 'https://schema.org', '@type' => 'FAQPage',
        'mainEntity' => [['@type' => 'Question', 'name' => $art['title'], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => mb_substr($ansTxt, 0, 800)]]],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    $body .= '<script type="application/ld+json">' . $jsonld . '</script>';
    $hv = mk_inner_hv($vars, ($tdk['title'] ?? '') !== '' ? $tdk['title'] : $art['title'], $tdk['keywords'] ?? '', mk_inner_desc($art, $tdk, $ansTxt), $art['url'], 'article');
    return mk_inner_shell($type, $hv, $body, $vars);
}

// ---------------- 单页详情 ----------------
function mk_inner_page($type, $vars, $pg) {
    $GLOBALS['_dk_updated_at'] = cms_art_time($pg) ?: date('Y-m-d H:i:s');
    cms_set_crumb_from_art($pg);
    $pg['content'] = cms_render((string)($pg['content'] ?? ''), $vars);
    $tdk = mk_inner_tdk($pg);
    $m = cms_site_meta();
    $body = '<article class="mk-detail mk-page-detail"><div class="mk-detail-head"><span class="mk-kicker">' . cms_e($m['company']) . '</span>'
          . '<h1>' . cms_e($pg['title']) . '</h1></div>'
          . '<div class="mk-detail-body dk-content">' . cms_img_lazy($pg['content']) . '</div>'
          . '<div class="mk-detail-cta"><div><h3>' . cms_e(cms_t('联系我们', 'Contact us')) . '</h3><p>' . cms_e($m['company']) . ($m['phone'] !== '' ? ' · ' . cms_e($m['phone']) : '') . '</p></div>'
          . '<button type="button" class="mk-btn mk-btn-primary" onclick="dkInqOpen()">' . cms_e(cms_t('在线留言', 'Leave a message')) . ' →</button></div></article>';
    $hv = mk_inner_hv($vars, ($tdk['title'] ?? '') !== '' ? $tdk['title'] : $pg['title'], $tdk['keywords'] ?? '', mk_inner_desc($pg, $tdk), $pg['url'], 'article');
    return mk_inner_shell($type, $hv, $body, $vars);
}

// ---------------- 栏目列表（文章/新闻）----------------
function mk_inner_category($type, $vars, $cat, $arts) {
    cms_page_type('category');
    cms_set_crumb([['name' => '首页', 'url' => cms_home_url()], ['name' => (string)$cat['name'], 'url' => cms_cat_url($cat['slug'])]]);
    $contentType = cms_content_type($cat['type'] ?? '', $cat['id'] ?? 0);
    if ($contentType === 'product') return mk_inner_cat_product($type, $vars, $cat, $arts);
    if ($contentType === 'faq')     return mk_inner_cat_faq($type, $vars, $cat, $arts);
    if ($contentType === 'page')    return mk_inner_cat_page($type, $vars, $cat, $arts);
    $body = '<section class="mk-list-page"><div class="mk-list-head"><span class="mk-kicker">' . cms_e(cms_t('栏目', 'Category')) . '</span><h1>' . cms_e($cat['name']) . '</h1></div>';
    if (!empty($arts)) {
        $body .= '<div class="mk-art-list">';
        foreach ($arts as $a) {
            $url = (string)($a['url'] ?? '#'); $cv = mk_inner_cover($a);
            $body .= '<a class="mk-art-row" href="' . cms_e($url) . '"><div class="mk-art-th">' . ($cv !== '' ? '<img src="' . cms_e($cv) . '" alt="' . cms_e($a['title']) . '" loading="lazy">' : '<span>' . cms_e(cms_t('暂无图片', 'No image')) . '</span>') . '</div>'
                   . '<div class="mk-art-tx"><h3>' . cms_e($a['title']) . '</h3>'
                   . (trim((string)($a['summary'] ?? '')) !== '' ? '<p>' . cms_e(mb_substr($a['summary'], 0, 90)) . '</p>' : '')
                   . '<span>🕒 ' . cms_e(substr(cms_art_time($a), 0, 10)) . '</span></div></a>';
        }
        $body .= '</div>' . ($GLOBALS['_dk_front_pager'] ?? '');
    } else {
        $body .= '<p class="mk-empty">' . cms_e(cms_t('暂无内容', 'No content yet')) . '</p>';
    }
    $body .= '</section>';
    $hv = mk_inner_hv($vars, $cat['name'] . ' - ' . $vars['site_name'], $cat['tdk_keywords'] ?? '', $cat['tdk_description'] ?? '', cms_cat_url($cat['slug']), 'category');
    return mk_inner_shell($type, $hv, $body, $vars);
}

// ---------------- 产品墙栏目 ----------------
function mk_inner_cat_product($type, $vars, $cat, $arts) {
    $body = '<section class="mk-list-page"><div class="mk-list-head"><span class="mk-kicker">' . cms_e(cms_t('产品与方案', 'Products')) . '</span><h1>' . cms_e($cat['name']) . '</h1></div>';
    if (empty($arts)) {
        $body .= '<p class="mk-empty">' . cms_e(cms_t('暂无产品', 'No products yet')) . '</p>';
    } else {
        $body .= '<div class="mk-prod-grid">';
        foreach ($arts as $a) {
            $ex = cms_extra_arr($a['extra'] ?? ''); $g = cms_gallery_urls($ex['gallery'] ?? '');
            $cover = trim((string)($a['cover'] ?? '')); if ($cover === '' && $g) $cover = $g[0];
            $price = trim((string)($ex['price'] ?? '')); $unit = trim((string)($ex['unit'] ?? ''));
            $body .= '<a class="mk-pcard" href="' . cms_e($a['url']) . '"><div class="mk-pcard-th">' . ($cover !== '' ? '<img src="' . cms_e($cover) . '" alt="' . cms_e($a['title']) . '" loading="lazy">' : '<span>◈</span>') . '</div>'
                   . '<div class="mk-pcard-tx"><h3>' . cms_e($a['title']) . '</h3>'
                   . ($price !== '' ? '<div class="mk-price sm">' . cms_price_html($price, $unit) . '</div>' : '')
                   . (trim((string)($a['summary'] ?? '')) !== '' ? '<p>' . cms_e(mb_substr($a['summary'], 0, 50)) . '</p>' : '') . '</div></a>';
        }
        $body .= '</div>' . ($GLOBALS['_dk_front_pager'] ?? '');
    }
    $body .= '</section>';
    $hv = mk_inner_hv($vars, $cat['name'] . ' - ' . $vars['site_name'], $cat['tdk_keywords'] ?? '', $cat['tdk_description'] ?? '', cms_cat_url($cat['slug']), 'category');
    return mk_inner_shell($type, $hv, $body, $vars);
}

// ---------------- FAQ 栏目（手风琴 + FAQPage 结构化）----------------
function mk_inner_cat_faq($type, $vars, $cat, $arts) {
    $body = '<section class="mk-list-page"><div class="mk-list-head"><span class="mk-kicker">FAQ</span><h1>' . cms_e($cat['name']) . '</h1></div>';
    if (empty($arts)) {
        $body .= '<p class="mk-empty">' . cms_e(cms_t('暂无问答', 'No questions yet')) . '</p>';
    } else {
        $body .= '<div class="mk-faq-acc">';
        foreach ($arts as $a) {
            $body .= '<details class="mk-faq-i2"><summary>' . cms_e($a['title']) . '</summary><div class="mk-faq-a">' . cms_img_lazy(cms_render((string)($a['content'] ?? ''), $vars)) . '<a href="' . cms_e($a['url']) . '">' . cms_e(cms_t('查看详情', 'Details')) . ' →</a></div></details>';
        }
        $body .= '</div>' . ($GLOBALS['_dk_front_pager'] ?? '');
        // FAQPage 结构化数据
        $items = [];
        foreach (array_slice($arts, 0, 20) as $a) {
            $txt = trim(preg_replace('/\s+/u', ' ', strip_tags(cms_render((string)($a['content'] ?? ''), $vars))));
            if ($txt === '') continue;
            $items[] = ['@type' => 'Question', 'name' => $a['title'], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => mb_substr($txt, 0, 500)]];
        }
        if ($items) $body .= '<script type="application/ld+json">' . json_encode(['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $items], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . '</script>';
    }
    $body .= '</section>';
    $hv = mk_inner_hv($vars, $cat['name'] . ' - ' . $vars['site_name'], $cat['tdk_keywords'] ?? '', $cat['tdk_description'] ?? '', cms_cat_url($cat['slug']), 'category');
    return mk_inner_shell($type, $hv, $body, $vars);
}

// ---------------- 单页栏目 ----------------
function mk_inner_cat_page($type, $vars, $cat, $arts) {
    if (empty($arts)) {
        $body = '<section class="mk-list-page"><div class="mk-list-head"><h1>' . cms_e($cat['name']) . '</h1></div><p class="mk-empty">' . cms_e(cms_t('该页面还没有内容', 'No content yet')) . '</p></section>';
        $hv = mk_inner_hv($vars, $cat['name'] . ' - ' . $vars['site_name'], '', '', cms_cat_url($cat['slug']), 'category');
        return mk_inner_shell($type, $hv, $body, $vars);
    }
    $pg = $arts[0];
    if (trim((string)$pg['title']) === '') $pg['title'] = $cat['name'];
    $pg['content'] = cms_render((string)($pg['content'] ?? ''), $vars);
    $body = '<article class="mk-detail mk-page-detail"><div class="mk-detail-head"><span class="mk-kicker">' . cms_e($vars['site_name']) . '</span><h1>' . cms_e($pg['title']) . '</h1></div>'
          . '<div class="mk-detail-body dk-content">' . cms_img_lazy($pg['content']) . '</div></article>';
    $hv = mk_inner_hv($vars, $pg['title'] . ' - ' . $vars['site_name'], '', '', cms_cat_url($cat['slug']), 'category');
    return mk_inner_shell($type, $hv, $body, $vars);
}

// ---------------- 搜索结果 ----------------
function mk_inner_search($type, $vars, $arts, $kw) {
    cms_page_type('search');
    $body = '<section class="mk-list-page"><div class="mk-list-head"><span class="mk-kicker">SEARCH</span><h1>「' . cms_e($kw) . '」' . cms_e(cms_t('的搜索结果', '— search results')) . '</h1></div>';
    if (!empty($arts)) {
        $body .= '<p class="mk-empty">' . cms_e(cms_t('共找到', 'Found')) . ' ' . count($arts) . ' ' . cms_e(cms_t('条相关内容', 'results')) . '</p><div class="mk-art-list">';
        foreach ($arts as $a) {
            $cv = mk_inner_cover($a);
            $body .= '<a class="mk-art-row" href="' . cms_e($a['url'] ?? '#') . '"><div class="mk-art-th">' . ($cv !== '' ? '<img src="' . cms_e($cv) . '" alt="' . cms_e($a['title']) . '" loading="lazy">' : '<span>' . cms_e(cms_t('暂无图片', 'No image')) . '</span>') . '</div>'
                   . '<div class="mk-art-tx"><h3>' . cms_e($a['title']) . '</h3><span>🕒 ' . cms_e(substr(cms_art_time($a), 0, 10)) . '</span></div></a>';
        }
        $body .= '</div>';
    } else {
        $body .= '<p class="mk-empty">' . cms_e(cms_t('没有找到相关内容，换个关键词试试。', 'No results. Try another keyword.')) . '</p>';
    }
    $body .= '</section>';
    $hv = array_merge($vars, ['page_title' => cms_t('搜索', 'Search') . ' ' . $kw . ' - ' . $vars['site_name'], 'page_keywords' => '', 'page_description' => '', 'canonical' => '', 'banner' => 1, 'noindex' => 1]);
    return mk_inner_shell($type, $hv, $body, $vars);
}

// ---------------- 分站首页 ----------------
function mk_inner_site($type, $vars, $site, $children, $arts) {
    cms_page_type('site');
    cms_set_crumb([['name' => '首页', 'url' => cms_home_url($site)], ['name' => (string)$site['name'], 'url' => cms_url_for_site(cms_site_url($site['slug']), $site)]]);
    $m = cms_site_meta();
    $body = '<section class="mk-site-hero"><span class="mk-kicker">' . cms_e(cms_t('地区站点', 'Local site')) . '</span><h1>' . cms_e($site['name']) . '</h1>'
          . '<p>' . cms_e($m['company']) . ' · ' . cms_e(cms_t('本地化服务', 'Local service')) . '</p>'
          . '<button type="button" class="mk-btn mk-btn-primary" onclick="dkInqOpen()">' . cms_e(cms_t('咨询服务', 'Get a quote')) . ' →</button></section>';
    if (!empty($children)) {
        $body .= '<section class="mk-block"><h2>' . cms_e(cms_t('覆盖地区', 'Areas')) . '</h2><div class="mk-chips">';
        foreach ($children as $c) $body .= '<a href="' . cms_e(cms_site_url($c['slug'])) . '">' . cms_e($c['name']) . '</a>';
        $body .= '</div></section>';
    }
    if (!empty($arts)) {
        $body .= '<section class="mk-block"><h2>' . cms_e(cms_t('本站资讯', 'News')) . '</h2><div class="mk-art-list">';
        foreach (array_slice($arts, 0, 8) as $a) {
            $cv = mk_inner_cover($a);
            $body .= '<a class="mk-art-row" href="' . cms_e($a['url'] ?? '#') . '"><div class="mk-art-th">' . ($cv !== '' ? '<img src="' . cms_e($cv) . '" alt="' . cms_e($a['title']) . '" loading="lazy">' : '<span>' . cms_e(cms_t('暂无图片', 'No image')) . '</span>') . '</div>'
                   . '<div class="mk-art-tx"><h3>' . cms_e($a['title']) . '</h3><span>🕒 ' . cms_e(substr(cms_art_time($a), 0, 10)) . '</span></div></a>';
        }
        $body .= '</div></section>';
    }
    $hv = mk_inner_hv($vars, $site['name'] . ' - ' . $vars['site_name'], $site['tdk_keywords'] ?? '', $site['tdk_description'] ?? '', cms_url_for_site(cms_site_url($site) . '/', $vars), 'site');
    return mk_inner_shell($type, $hv, $body, $vars);
}

// ---------------- 统一分派入口 ----------------
// $kind: home 之外的内页类型；$theme: mkbiz/mktech/mkelegant
function mk_inner($kind, $theme, $vars, $a = null, $b = null, $c = null) {
    switch ($kind) {
        case 'article':  return mk_inner_article($theme, $vars, $a);
        case 'product':  return mk_inner_product($theme, $vars, $a);
        case 'faq':      return mk_inner_faq($theme, $vars, $a);
        case 'page':     return mk_inner_page($theme, $vars, $a);
        case 'category': return mk_inner_category($theme, $vars, $a, $b);
        case 'search':   return mk_inner_search($theme, $vars, $a, $b);
        case 'site':     return mk_inner_site($theme, $vars, $a, $b, $c);
    }
    return '';
}
