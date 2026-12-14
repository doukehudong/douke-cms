<?php
// 前台模板分发器 + 默认模板（default）
// 每站点通过 sites.template 选模板；模板文件放 templates/{name}/tpl.php，
// 定义 tpl_{name}_home / _site / _category / _article，缺省回退 tpl_default_*（本文件内定义）。
require_once __DIR__ . '/lib.php';

function cms_e($s) { return htmlspecialchars((string)$s, ENT_QUOTES); }

// 加载指定模板文件（default 即本文件内定义）
function cms_tpl_load($name) {
    static $loaded = [];
    if ($name === 'default' || !empty($loaded[$name])) return;
    $safe = preg_replace('/[^a-z0-9_]/i', '', $name);
    $f = __DIR__ . '/templates/' . $safe . '/tpl.php';
    if (is_file($f)) { require_once $f; $loaded[$safe] = true; }
}

// v2026.09.20：HTML 输出美化 —— 标签之间的空白规整成单个换行，避免整页挤成一行
// （源码可读性 + 搜索引擎抓取体验；<pre>/<textarea> 内部原样保留，不破坏用户排版）
function cms_pretty_html($html) {
    if (!is_string($html) || $html === '' || strpos($html, '<') === false) return $html;
    $html = cms_i18n_html($html); // v2026.09.29：英文模式统一替换框架 UI 短语（default 模板与 doukai 落地页都经过这里）
    // v2026.09.22：script/style 块整体跳过 —— JS 字符串里的 "><"（如 chip() 拼接的 HTML）
    // 被插入换行会导致 SyntaxError，整个脚本块失效（.crx 下载链接失灵的根因）
    $parts = preg_split('/(<pre\b[^>]*>.*?<\/pre\s*>|<textarea\b[^>]*>.*?<\/textarea\s*>|<script\b[^>]*>.*?<\/script\s*>|<style\b[^>]*>.*?<\/style\s*>)/is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    if (count($parts) < 2) {
        return preg_replace('/>[ \t\r\n]*</', ">\n<", $html);
    }
    foreach ($parts as $i => $p) {
        if ($p === '' || (preg_match('/^<(pre|textarea|script|style)\b/i', $p))) continue;
        $parts[$i] = preg_replace('/>[ \t\r\n]*</', ">\n<", $p);
    }
    return implode('', $parts);
}

// 模板分发：按 $vars['template'] 选择，找不到则回退 default
function cms_tpl($type, $vars, ...$args) {
    $name = 'default';
    if (!empty($vars['template'])) {
        $t = preg_replace('/[^a-z0-9_]/i', '', $vars['template']);
        if ($t !== '' && is_dir(__DIR__ . '/templates/' . $t)) $name = $t;
    }
    cms_tpl_load($name);
    // v2026.09.18：把当前站点变量挂到全局，供 head 生成 AI/GEO 增强标记（地区、站点名等）使用
    $GLOBALS['_dk_vars'] = $vars;
    $fn = 'tpl_' . $name . '_' . $type;
    if (!function_exists($fn)) $fn = 'tpl_default_' . $type;
    return cms_pretty_html($fn($vars, ...$args));
}

// 通用站点树
function cms_render_tree($nodes) {
    if (empty($nodes)) return '';
    $h = '<ul class="tree">';
    foreach ($nodes as $n) {
        $h .= '<li><a href="' . cms_site_url($n['slug']) . '">' . cms_e($n['name']) . '</a>';
        if (!empty($n['children'])) $h .= cms_render_tree($n['children']);
        $h .= '</li>';
    }
    return $h . '</ul>';
}

// ---------------- 站点公共信息（企业名/联系人/电话/横幅/导航）----------------
function cms_site_meta() {
    static $m = null;
    if ($m !== null) return $m;
    $m = [
        'company' => cms_setting('company_name', CMS_SITE_TITLE),
        'contact' => cms_setting('contact_name', ''),
        'phone'   => cms_setting('contact_phone', ''),
        'banner_t' => cms_setting('banner_title', ''),
        'banner_s' => cms_setting('banner_sub', ''),
        'nav'     => cms_nav_links(),
    ];
    return $m;
}

// v2026.09.20：换肤模板机制 —— templates/{name}/ 只放一个 skin.css 即可成为可选模板：
// 完整复用 default 的全部布局与页面逻辑（首页/栏目/文章/产品/问答/单页），仅覆盖配色变量。
// 后续所有新模板都基于 default 二次创作，不再各自维护整套布局，避免结构分叉导致的排版问题。
function cms_skin_css() {
    $t = preg_replace('/[^a-z0-9_]/i', '', (string)($GLOBALS['_dk_vars']['template'] ?? ''));
    if ($t === '' || $t === 'default') return '';
    $f = __DIR__ . '/templates/' . $t . '/skin.css';
    if (!is_file($f)) return '';
    $css = @file_get_contents($f);
    if ($css === false || trim($css) === '') return '';
    return '<style>' . $css . '</style>' . "\n";
}

// ---------------- 默认模板 default ----------------
function tpl_default_head($hv) {
    $m = cms_site_meta();
    $nav = '';
    foreach ($m['nav'] as $n) {
        $t = $n['t'] ?? '';
        $u = $n['u'] ?? '#';
        if ($t === '') continue;
        $nav .= '<a href="' . cms_e($u) . '">' . cms_e($t) . '</a>';
    }
    // head 按规范顺序输出并分行，利于搜索引擎与 AI 抓取
    $h  = '<!doctype html>' . "\n";
    $h .= '<html lang="' . cms_lang_attr() . '">' . "\n";
    $h .= '<head>' . "\n";
    $h .= '<meta charset="utf-8">' . "\n";
    $h .= '<meta name="viewport" content="width=device-width,initial-scale=1">' . "\n";
    // v2026.09.18：AI / 搜索增强（标题追加地区+关键词+更新时间；输出头条/字节/geo 等标记与推送代码）
    $hvExt = is_array($hv) ? $hv : [];
    if (!isset($hvExt['site_vars'])) $hvExt['site_vars'] = $GLOBALS['_dk_vars'] ?? [];
    if (!isset($hvExt['updated_at'])) $hvExt['updated_at'] = $GLOBALS['_dk_updated_at'] ?? cms_latest_content_time($GLOBALS['_dk_vars']['scope_ids'] ?? []);
    $fullTitle = cms_seo_title_full($hvExt['page_title'] ?? $m['company'], $hvExt);
    $h .= '<title>' . cms_e($fullTitle) . '</title>' . "\n";
    $h .= '<meta name="keywords" content="' . cms_e($hv['page_keywords'] ?? '') . '">' . "\n";
    $h .= '<meta name="description" content="' . cms_e($hv['page_description'] ?? '') . '">' . "\n";
    if (cms_favicon() !== '') $h .= '<link rel="icon" href="' . cms_e(cms_favicon()) . '" type="image/x-icon">' . "\n";
    // v2026.11.06：搜索结果页不进搜索引擎（noindex,follow）
    if (!empty($hv['noindex'])) $h .= '<meta name="robots" content="noindex,follow">' . "\n";
    // v2026.11.06：canonical 为空（搜索结果页）时不输出空 href 的链接标签
    $dkCanon = trim((string)($hv['canonical'] ?? '')) !== '' ? $hv['canonical'] : (cms_base_url() . '/');
    $h .= '<link rel="canonical" href="' . cms_e($dkCanon) . '">' . "\n";
    // v2026.09.30：中英双版本的对应关系（hreflang 三件套），避免搜索引擎判为重复内容
    $h .= cms_hreflang_links($dkCanon);
    // 子站访问时资源也走当前（子）域名，保持页面自包含、避免跨域加载
    // ?v=filemtime：样式改动后自动失效浏览器缓存，避免看到旧样式
    $cssVer = @filemtime(__DIR__ . '/assets/site.css') ?: time();
    $h .= '<link rel="stylesheet" href="' . cms_base_url() . '/assets/site.css?v=' . $cssVer . '">' . "\n";
    $h .= cms_head_extra($hvExt);
    $h .= cms_head_jsonld($hvExt);
    $h .= cms_skin_css();
    $h .= '</head>' . "\n";
    $h .= '<body>' . "\n";
    $h .= '<header class="dk-header"><div class="dk-wrap inner">';
    // v2026.09.19：站点名称旁标注地区站名（如「武汉站」），参考同行分站头部做法
    $dkRegion = cms_region_label($GLOBALS['_dk_vars'] ?? []);
    $h .= '<div class="dk-brand"><span class="logo">' . cms_e(mb_substr($m['company'], 0, 1)) . '</span>' . cms_e($m['company'])
        . ($dkRegion !== '' ? '<span class="dk-region">' . cms_e($dkRegion) . '</span>' : '') . '</div>';
    $h .= '<nav class="dk-nav">' . $nav . '</nav>';
    // v2026.09.29：双语模式在导航右侧输出「中/EN」切换按钮（单语模式不输出）
    $h .= cms_lang_switch_html();
    if ($m['phone'] !== '') $h .= '<a class="dk-tel" href="tel:' . cms_e($m['phone']) . '">📞 ' . cms_e($m['phone']) . '</a>';
    $h .= '</div></header>';
    // v2026.11.06 站内搜索：横幅副标题下方居中、窄宽度（不再通栏铺满 1200px）
    // 打到专属路径 /search/；分站带隐藏 site=slug，搜索范围跟随当前分站
    $dkSbAction = rtrim(cms_base_url(), '/') . '/search/';
    $dkSbSite = isset($GLOBALS['_dk_cur_site']) && is_array($GLOBALS['_dk_cur_site']) ? trim((string)($GLOBALS['_dk_cur_site']['slug'] ?? '')) : '';
    $dkSearchForm = '<form class="dk-search-form" action="' . cms_e($dkSbAction) . '" method="get" role="search">'
        . '<input type="hidden" name="p" value="search">'
        . ($dkSbSite !== '' ? '<input type="hidden" name="site" value="' . cms_e($dkSbSite) . '">' : '')
        . '<input type="search" name="s" value="' . cms_e(trim((string)($_GET['s'] ?? ''))) . '" maxlength="50" placeholder="' . cms_t('搜索文章 / 产品 / 案例…', 'Search articles / products…') . '" aria-label="站内搜索">'
        . '<button type="submit">' . cms_t('搜索', 'Search') . '</button></form>';
    if (!empty($hv['banner'])) {
        $imgs = cms_banner_images();
        $bt = $hv['banner_t'] ?? $m['banner_t'];
        $bs = $hv['banner_s'] ?? $m['banner_s'];
        if ($imgs) {
            // 横幅图（幻灯片式）：一张静态铺满，多张自动轮播；文字叠加其上
            $slides = '';
            foreach ($imgs as $u) $slides .= '<div class="dk-slide" style="background-image:url(\'' . cms_e($u) . '\')"></div>';
            $h .= '<section class="dk-banner dk-banner-img"><div class="dk-slides">' . $slides . '</div><div class="dk-mask"></div><div class="dk-wrap">';
            if (trim((string)$bt) !== '') $h .= '<h1>' . cms_e($bt) . '</h1>';
            if (trim((string)$bs) !== '') $h .= '<p>' . cms_e($bs) . '</p>';
            $h .= $dkSearchForm . '</div></section>';
            if (count($imgs) > 1) {
                $h .= '<script>(function(){var w=document.querySelector(".dk-banner-img .dk-slides");if(!w)return;var sl=w.children;if(sl.length<2)return;sl[0].classList.add("on");var i=0;setInterval(function(){sl[i].classList.remove("on");i=(i+1)%sl.length;sl[i].classList.add("on")},4000)})();</script>';
            }
        } else {
            $h .= '<section class="dk-banner"><div class="dk-wrap">';
            $h .= '<h1>' . cms_e($bt) . '</h1>';
            if (!empty($bs)) $h .= '<p>' . cms_e($bs) . '</p>';
            $h .= $dkSearchForm . '</div></section>';
        }
    } else {
        // 极少数页面没有横幅：退化为头部下方的窄居中条
        $h .= "\n" . '<div class="dk-searchbar">' . $dkSearchForm . '</div>';
    }
    return $h;
}

function tpl_default_foot($vars) {
    $m = cms_site_meta();
    // v2026.09.18 站群继承：友链取「当前站 + 可继承祖先站 + 全局(0)」（数组）
    $linkScope = (isset($vars['scope_ids']) && is_array($vars['scope_ids']) && $vars['scope_ids'])
        ? array_map('intval', $vars['scope_ids'])
        : intval($vars['site_id'] ?? 0);
    // 表单归属站点必须是整数：之前误把数组传下去，intval(array)=1 会让询盘/举报全记到站点 #1
    $siteId = intval($vars['site_id'] ?? 0);
    $h = "\n</div>"; // 关闭 dk-main

    // 友情链接：每次随机抽取 30 条（约 10 行）展示，不全量输出，源码干净且每次刷新有变化
    $links = cms_friend_links($linkScope, 30);
    if (!empty($links)) {
        $items = '';
        foreach ($links as $l) $items .= '<a href="' . cms_e($l['url']) . '" target="_blank" rel="noopener">' . cms_e($l['name']) . '</a>' . "\n";
        $h .= "\n" . '<div class="dk-wrap">' . "\n" . '  <div class="dk-friends">' . "\n" . '    <div class="t">友情链接</div>' . "\n" . '    <div class="links">' . "\n" . $items . '    </div>' . "\n" . '  </div>' . "\n" . '</div>';
    }

    // 页脚
    $h .= "\n" . '<footer class="dk-footer">' . "\n" . '  <div class="dk-wrap">';
    $h .= "\n" . '    <div>© ' . date('Y') . ' ' . cms_e($m['company']);
    if ($m['contact'] !== '' || $m['phone'] !== '') {
        $h .= ' ｜ ' . cms_e($m['contact']) . ($m['phone'] !== '' ? ' ' . cms_e($m['phone']) : '');
    }
    $h .= '</div>';
    // v2026.09.19：SEO 文件链接跟随当前分站（路径模式 /{slug}/sitemap.xml，泛域名模式 子域/sitemap.xml）
    $dkSiteVars = $GLOBALS['_dk_vars'] ?? [];
    $dkHasSite = !empty($dkSiteVars['site_id']) && intval($dkSiteVars['site_id']) > 0;
    $seoSite = $dkHasSite ? ['domain' => (string)($dkSiteVars['site_domain'] ?? ''), 'slug' => (string)($dkSiteVars['site_slug'] ?? '')] : null;
    $h .= "\n" . '    <div class="seo">';
    // v2026.09.19：前台展示改为中文（原 Sitemap/LLMS/Robots 英文对普通访客不友好），title 保留文件名便于识别
    // v2026.10.24：网站地图区分两个入口——主站显示「网站地图（网页版）」（/sitemap.html 人工浏览，一页全展示）
    // 和「XML地图」（/sitemap.xml 搜索引擎用）；分站页脚只保留 XML 版（分站无 .html 路由）。
    // ⚠ 注意：主站页面的 site_id=1（主站自身），不能与「有分站」混淆——判断分站用 site_id>1
    $dkIsSub = !empty($dkSiteVars['site_id']) && intval($dkSiteVars['site_id']) > 1;
    if (!$dkIsSub) {
        $h .= "\n" . '      <a href="' . cms_e(cms_seo_file_url('sitemap.html')) . '" title="sitemap.html 网页版网站地图（人工浏览，一页全展示）">网站地图（网页版）</a>';
        $h .= "\n" . '      <a href="' . cms_e(cms_seo_file_url('sitemap.xml', $seoSite)) . '" title="sitemap.xml（搜索引擎用）">XML地图</a>';
    } else {
        $h .= "\n" . '      <a href="' . cms_e(cms_seo_file_url('sitemap.xml', $seoSite)) . '" title="sitemap.xml">网站地图</a>';
    }
    $h .= "\n" . '      <a href="' . cms_e(cms_seo_file_url('llms.txt', $seoSite)) . '" title="llms.txt">网站说明</a>';
    $h .= "\n" . '      <a href="' . cms_e(cms_seo_file_url('robots.txt', $seoSite)) . '" title="robots.txt">爬虫协议</a>';
    // v2026.10.19：ICP 备案号（后台基本设置 icp_beian；点击跳工信部备案系统）——全站所有页面页脚展示
    $__icp = trim((string)cms_setting('icp_beian', '皖ICP备20007850号-8'));
    if ($__icp !== '') {
        $h .= "\n" . '      <a href="https://beian.miit.gov.cn/" target="_blank" rel="noopener" title="ICP/IP地址/域名信息备案管理系统">' . cms_e($__icp) . '</a>';
    }
    $h .= "\n" . '    </div>';
    // 商业许可署名：免费使用，但必须保留页脚版权，禁止去除。
    $h .= "\n" . cms_footer_credit_html();
    $h .= "\n" . '  </div>' . "\n" . '</footer>';

    // v2026.11.06 内容声明 + 举报：放在页脚之后（移动端跟随文档流固定在页面最底部，不再悬浮遮挡画面；桌面仍固定悬浮）
    $h .= "\n" . cms_disclaimer_bar();

    // 询盘浮窗
    $h .= "\n" . tpl_default_inquiry($siteId, $m);

    // 举报弹窗 + 我的反馈弹窗
    $h .= "\n" . tpl_default_modals($siteId);

    // v2026.11.06 移动端右下角竖排悬浮图标：返回顶部（滚动超一屏出现）+ 在线留言（点击展开询盘浮窗）；桌面隐藏
    $h .= "\n" . '<div class="dk-fabs" id="dkFabs">'
        . '<button type="button" class="dk-top" id="dkTop" aria-label="返回顶部" onclick="window.scrollTo({top:0,behavior:\'smooth\'})">↑</button>'
        . '<button type="button" class="dk-inq-fab" id="dkInqFab" aria-label="在线咨询 / 留言" onclick="dkInqOpen()">💬</button>'
        . '</div>';

    // v2026.11.06 移动端底部固定条：首页 / 在线留言 / 电话咨询（参考同行站；桌面端 CSS 隐藏，仅 <640px 显示）
    // 有电话才渲染（纯导航无意义）；无内容声明条（dkDbar 不存在）时由这里的内联脚本负责腾出底部空间，
    // 有声明条时由声明条自带脚本统一计算（两处互斥，不会互相覆盖）
    if ($m['phone'] !== '') {
        $h .= "\n" . '<nav class="dk-mbar" id="dkMbar">';
        $h .= "\n" . '  <a class="home" href="' . cms_e(cms_home_url()) . '"><span class="i">🏠</span>首页</a>';
        $h .= "\n" . '  <a class="msg" href="javascript:void(0)" onclick="dkInqOpen()"><span class="i">💬</span>在线留言</a>';
        $h .= "\n" . '  <a class="tel" href="tel:' . cms_e($m['phone']) . '"><span class="i">📞</span>电话咨询</a>';
        $h .= "\n" . '</nav>';
        $h .= "\n" . '<script>(function(){var m=document.getElementById("dkMbar");if(!m||document.getElementById("dkDbar"))return;'
            . 'function s(){var h=m.offsetHeight;document.documentElement.style.setProperty("--mbar-h",h+"px");document.body.style.paddingBottom=(h+6)+"px"}'
            . 'if(document.readyState==="loading"){document.addEventListener("DOMContentLoaded",s)}else{s()};'
            . 'window.addEventListener("resize",s)})();</script>';
    }

    // 脚本
    $h .= "\n" . '<script>window.DK_BASE=' . json_encode(CMS_BASE_URL) . ';</script>';
    $h .= "\n" . '<script src="' . CMS_BASE_URL . '/assets/site.js?v=' . @filemtime(__DIR__ . '/assets/site.js') . '"></script>';
    $h .= "\n" . '</body>' . "\n" . '</html>';
    return $h;
}

function tpl_default_inquiry($siteId, $m) {
    $fields = cms_inquiry_fields();
    $h = "\n" . '<div class="dk-inq" id="dkInq" data-site="' . intval($siteId) . '">';
    $h .= "\n" . '  <div class="dk-inq-head" onclick="dkInqToggle()"><span>在线咨询 / 留言</span><button type="button" class="min" onclick="event.stopPropagation();dkInqToggle()">－</button></div>';
    $h .= "\n" . '  <div class="dk-inq-body">';
    // v2026.09.19：站点名旁标注服务地区，如「兜客AI（服务甘肃庆阳）」
    $dkArea = cms_service_area($GLOBALS['_dk_vars'] ?? []);
    $h .= "\n" . '    <div class="dk-inq-co">' . cms_e($m['company'])
        . ($dkArea !== '' ? '<span class="dk-inq-area">（服务' . cms_e($dkArea) . '）</span>' : '') . '</div>';
    $h .= "\n" . '    <div class="dk-inq-on"><i></i> 在线，欢迎咨询</div>';
    if ($m['contact'] !== '') $h .= "\n" . '    <div class="dk-inq-row"><b>联系人：</b><span style="color:#0f172a;font-weight:700">' . cms_e($m['contact']) . '</span></div>';
    if ($m['phone'] !== '') $h .= "\n" . '    <div class="dk-inq-row"><b>联系电话：</b><span>' . cms_e($m['phone']) . '</span></div>';
    $h .= "\n" . '    <div class="dk-inq-tip">请留下您的联系方式，我们会尽快与您联系。</div>';
    foreach ($fields as $f) {
        $k = $f['k'] ?? ''; $lab = $f['label'] ?? $k; $type = $f['type'] ?? 'text'; $req = !empty($f['required']) ? '1' : '0';
        if ($k === '') continue;
        if ($type === 'textarea') {
            $h .= "\n" . '    <textarea data-field="' . cms_e($k) . '" data-required="' . $req . '" rows="3" placeholder="' . cms_e($lab) . '"></textarea>';
        } else {
            $h .= "\n" . '    <input type="text" data-field="' . cms_e($k) . '" data-required="' . $req . '" placeholder="' . cms_e($lab) . '">';
        }
    }
    $h .= "\n" . '    <button type="button" class="submit" onclick="dkInqSubmit(this)">' . cms_t('提交', 'Submit') . '</button>';
    $h .= "\n" . '  </div>' . "\n" . '</div>';
    return $h;
}

function tpl_default_modals($siteId) {
    $types = ['标题党', '恶意刷屏', '内容质量差/不完整', '涉嫌抄袭', '历史虚无主义', '传播虚假信息、有害信息和虚假消息', '虚假营销', '赚取点击、利用网络暴力博流量等违规营利行为', '色情低俗', '宣扬仇恨', '涉未成年人的不良内容', '诈骗或非法，如网络兼职、刷单等', '侵权、盗版', '涉及个人隐私', '生活服务类不良信息', '其他'];
    $h = "\n" . '<div class="dk-modal" id="dkReport" data-site="' . intval($siteId) . '">';
    $h .= "\n" . '  <div class="dk-modal-box">';
    $h .= "\n" . '    <h3>内容举报 <button type="button" class="x" onclick="dkCloseReport()">×</button></h3>';
    $h .= "\n" . '    <div style="font-size:13.5px;font-weight:700;color:#334155;margin-bottom:8px">问题类型 *</div>';
    $h .= "\n" . '    <div class="dk-report-types">';
    foreach ($types as $i => $t) {
        $h .= "\n" . '      <label><input type="radio" name="rtype" value="' . cms_e($t) . '"' . ($i === 0 ? '' : '') . '> ' . cms_e($t) . '</label>';
    }
    $h .= "\n" . '    </div>';
    $h .= "\n" . '    <label>问题描述 *</label>';
    $h .= "\n" . '    <textarea name="content" rows="4" maxlength="300" placeholder="请描述您遇到的问题，我们将在 24 小时内审核处理。"></textarea>';
    $h .= "\n" . '    <label>联系方式（选填）</label>';
    $h .= "\n" . '    <input type="text" name="contact" placeholder="手机号或邮箱，便于反馈处理结果">';
    $h .= "\n" . '    <div style="margin-top:14px;display:flex;justify-content:space-between">';
    $h .= "\n" . '      <button type="button" class="dk-btn" onclick="dkSubmitReport(this)">' . cms_t('提交', 'Submit') . '</button>';
    $h .= "\n" . '      <button type="button" class="dk-btn gray" onclick="dkOpenFeedback()">我的反馈</button>';
    $h .= "\n" . '    </div>';
    $h .= "\n" . '  </div>' . "\n" . '</div>';

    $h .= "\n" . '<div class="dk-modal" id="dkFeedback">';
    $h .= "\n" . '  <div class="dk-modal-box">';
    $h .= "\n" . '    <h3>我的反馈 <button type="button" class="x" onclick="dkCloseFeedback()">×</button></h3>';
    $h .= "\n" . '    <div id="dkFbList"></div>';
    $h .= "\n" . '  </div>' . "\n" . '</div>';
    return $h;
}

// 通用右栏：填充列表 / 单页等页面的空右栏（最近发布或推荐 + 栏目导航 + 联系我们）
// $opts['first']：recent（默认）/ product / faq / news
function tpl_default_sidebar($vars, $opts = []) {
    $pdo = cms_db();
    // v2026.09.18 站群继承：取「当前站 + 可继承祖先站」的内容范围
    $scope = (isset($vars['scope_ids']) && is_array($vars['scope_ids']) && $vars['scope_ids'])
        ? array_map('intval', $vars['scope_ids'])
        : (intval($vars['site_id'] ?? 0) > 0 ? [intval($vars['site_id'])] : []);
    $first = $opts['first'] ?? ($GLOBALS['_dk_side_first'] ?? 'recent');
    $map = [
        'recent'  => ['最近发布', ''],
        'product' => ['推荐产品', 'product'],
        'faq'     => ['热门问答', 'faq'],
        'news'    => ['最新资讯', ''],
    ];
    list($title, $type) = $map[$first] ?? $map['recent'];
    $html = '';
    // 第一条：最近发布 / 推荐内容
    $sql = "SELECT id,title,title_en,url FROM articles WHERE status='publish' AND type<>'page'";
    $args = [];
    if ($type !== '') { $sql .= " AND type=?"; $args[] = $type; }
    if ($scope) { $sql .= " AND site_id IN (" . cms_scope_ph($scope) . ")"; $args = array_merge($args, $scope); }
    $sql .= " ORDER BY pinned DESC, id DESC LIMIT 8";
    try { $st = $pdo->prepare($sql); $st->execute($args); $rows = $st->fetchAll(); }
    catch (Exception $e) { $rows = []; }
    // v2026.09.30：侧栏列表标题按语言回退（此前只查 id,title,url，英文模式下标题仍是中文）
    foreach ($rows as &$r) { cms_art_i18n($r); }
    unset($r);
    if ($rows) {
        $html .= '<div class="dk-card"><h3>' . cms_e($title) . '</h3><ul class="dk-list">';
        foreach ($rows as $r) $html .= '<li><a href="' . cms_e(cms_url_for_site($r['url'], $vars)) . '">' . cms_e($r['title']) . '</a></li>';
        $html .= '</ul></div>';
    }
    // 第二条：栏目导航
    $m = cms_site_meta();
    if (!empty($m['nav'])) {
        $navs = '';
        foreach ($m['nav'] as $n) {
            if (empty($n['t']) || $n['t'] === '首页') continue;
            $navs .= '<li><a href="' . cms_e($n['u']) . '">' . cms_e($n['t']) . '</a></li>';
        }
        if ($navs !== '') $html .= '<div class="dk-card"><h3>栏目导航</h3><ul class="dk-list">' . $navs . '</ul></div>';
    }
    // 第三条：联系我们（企业名默认非空，保证右栏不会变空）
    $html .= '<div class="dk-card"><h3>联系我们</h3><div class="dk-kv">';
    $html .= '<span>企业：<b>' . cms_e($m['company']) . '</b></span>';
    if ($m['contact'] !== '') $html .= '<span>联系人：<b>' . cms_e($m['contact']) . '</b></span>';
    if ($m['phone'] !== '') $html .= '<span>电话：<b>' . cms_e($m['phone']) . '</b></span>';
    $html .= '</div></div>';
    return '<aside class="dk-side">' . $html . '</aside>';
}

// 组装：head + body + foot（未显式传入 $side 时自动填充通用右栏）
function tpl_default_wrap($headVars, $body, $footVars, $side = '') {
    if ($side === '') $side = tpl_default_sidebar($footVars);
    return tpl_default_head($headVars)
        . "\n" . '<main class="dk-main">'
        . "\n" . '  <div class="dk-wrap">'
        . "\n" . '    <div class="dk-layout">'
        . "\n" . '      <div class="dk-col-main">' . $body . '</div>'
        . "\n" . $side
        . "\n" . '    </div>'
        . "\n" . '  </div>'
        . "\n" . '</main>'
        . tpl_default_foot($footVars);
}
// v2026.11.23 首页专用全宽包装：head + 通栏 body + foot（无右栏），板块自己排布
function tpl_default_wrap_home($headVars, $body, $footVars) {
    return tpl_default_head($headVars)
        . "\n" . '<main class="dk-main dk-main-home">'
        . "\n" . '  <div class="dk-home">' . $body . '</div>'
        . "\n" . '</main>'
        . tpl_default_foot($footVars);
}

// v2026.09.22：文章列表多样式渲染（后台「系统参数 → 列表显示样式」可选，全站生效）
// classic=标题+日期+摘要（默认） text=纯文字标题 img_left=左缩略图右标题 img_right=左标题右缩略图
// img_top=上图下标题 date_left=左日期右标题 title_date=左标题右日期
function cms_art_list_html($arts, $style = '') {
    if ($style === '') $style = cms_setting('list_style', 'classic');
    if (!in_array($style, ['classic', 'text', 'img_left', 'img_right', 'img_top', 'date_left', 'title_date'], true)) $style = 'classic';
    $withSum = in_array($style, ['classic', 'img_left', 'img_right', 'img_top'], true);
    $cols = intval(cms_setting('list_cols', '1'));
    if (!in_array($cols, [1, 2, 3], true)) $cols = 1;
    $h = '<ul class="dk-list dk-list-art dk-ls-' . $style . ($cols > 1 ? ' dk-cols-' . $cols : '') . '">';
    foreach ((array)$arts as $a) {
        $url = (string)($a['url'] ?? '#');
        $title = (string)($a['title'] ?? '');
        $d = substr(cms_art_time($a), 0, 10);
        $sum = trim((string)($a['summary'] ?? ''));
        $cover = trim((string)($a['cover'] ?? ''));
        if ($cover === '') { // 封面兜底①：文章图集 images 的第一张
            $imgs = json_decode((string)($a['images'] ?? ''), true);
            if (is_array($imgs)) { $c0 = trim((string)($imgs[0] ?? '')); if ($c0 !== '') $cover = $c0; }
        }
        if ($cover === '') { // 封面兜底②：正文第一张图（无封面文章自动用首图当缩略图）
            $cover = cms_first_image((string)($a['content_head'] ?? ($a['content'] ?? '')));
        }
        $t = '<a class="tt" href="' . cms_e($url) . '">' . cms_e($title) . '</a>';
        $date = $d !== '' ? '<span class="date">' . cms_e($d) . '</span>' : '';
        $sumHtml = ($sum !== '' && $withSum) ? '<div class="dk-li-sum">' . cms_e(mb_substr($sum, 0, 90)) . '</div>' : '';
        $thumb = '<a class="thumb" href="' . cms_e($url) . '" aria-label="' . cms_e($title) . '">'
            . ($cover !== '' ? '<img src="' . cms_e($cover) . '" alt="' . cms_e($title) . '" loading="lazy">' : '<span class="noimg">' . cms_t('无图', 'No img') . '</span>')
            . '</a>';
        switch ($style) {
            case 'text':
                $h .= '<li>' . $t . '</li>';
                break;
            case 'img_left':
                $h .= '<li class="dk-li-media">' . $thumb . '<div class="tx">' . $t . $date . $sumHtml . '</div></li>';
                break;
            case 'img_right':
                $h .= '<li class="dk-li-media reverse">' . $thumb . '<div class="tx">' . $t . $date . $sumHtml . '</div></li>';
                break;
            case 'img_top':
                $h .= '<li class="dk-li-stack">' . $thumb . '<div class="tx">' . $t . $date . '</div></li>';
                break;
            case 'date_left':
                $h .= '<li class="dk-li-row">' . $date . $t . '</li>';
                break;
            case 'title_date':
                $h .= '<li class="dk-li-row">' . $t . $date . '</li>';
                break;
            default: // classic：保持原有结构（标题+日期+摘要）
                $h .= '<li>' . $t . $date . $sumHtml . '</li>';
        }
    }
    if (empty($arts)) $h .= '<li class="dk-muted">暂无内容</li>';
    return $h . '</ul>';
}

// v2026.11.23 首页改版：9 板块成品官网（Banner 由 head 输出，页脚/友链由 foot 输出）
// 板块：①Banner(head) ②核心服务 ③数据实力 ④最新资讯 ⑤产品/案例 ⑥地区分站 ⑦FAQ ⑧联系我们 ⑨页脚(foot)
function tpl_default_home($vars, $tree, $arts) {
    cms_page_type('home');
    $pdo = cms_db();
    $m = cms_site_meta();
    // 站群内容范围：当前站 + 可继承祖先站（与侧栏/文章页同口径）
    $scope = (isset($vars['scope_ids']) && is_array($vars['scope_ids']) && $vars['scope_ids'])
        ? array_map('intval', $vars['scope_ids'])
        : (intval($vars['site_id'] ?? 0) > 0 ? [intval($vars['site_id'])] : []);
    $scopePh = $scope ? cms_scope_ph($scope) : '';
    $body = '';

    // ②核心服务卡片（后台可填 / 占位默认）
    $svcs = cms_home_services();
    if ($svcs) {
        $body .= "\n" . '<section class="dk-sec" id="dkServices"><div class="dk-wrap">';
        $body .= '<h2 class="dk-sec-t">' . cms_t('核心服务', 'Our Services') . '</h2>';
        $body .= '<p class="dk-sec-sub">' . cms_t('从建设到运营，一站式解决', 'From building to operations') . '</p>';
        $body .= '<div class="dk-svc-grid">';
        foreach ($svcs as $s) {
            $body .= '<div class="dk-svc"><div class="ic">' . cms_e($s['icon']) . '</div>'
                . '<h3>' . cms_e($s['title']) . '</h3>'
                . ($s['desc'] !== '' ? '<p>' . cms_e($s['desc']) . '</p>' : '') . '</div>';
        }
        $body .= '</div></div></section>';
    }

    // ③数据实力条
    $stats = cms_home_stats();
    if ($stats) {
        $body .= "\n" . '<section class="dk-sec dk-stats"><div class="dk-wrap"><div class="dk-stat-grid">';
        foreach ($stats as $s) {
            $body .= '<div class="dk-stat"><div class="n">' . cms_e($s['num']) . '</div><div class="l">' . cms_e($s['label']) . '</div></div>';
        }
        $body .= '</div></div></section>';
    }

    // ④最新资讯（复用首页传入的 $arts，卡片流）
    if (!empty($arts)) {
        $body .= "\n" . '<section class="dk-sec" id="dkNews"><div class="dk-wrap">';
        $body .= '<h2 class="dk-sec-t">' . cms_t('最新资讯', 'Latest News') . '</h2>';
        $body .= '<div class="dk-news-grid">';
        foreach (array_slice($arts, 0, 6) as $a) {
            $url = (string)($a['url'] ?? '#');
            $cover = trim((string)($a['cover'] ?? ''));
            if ($cover === '') { $imgs = json_decode((string)($a['images'] ?? ''), true); if (is_array($imgs)) $cover = trim((string)($imgs[0] ?? '')); }
            if ($cover === '') $cover = cms_first_image((string)($a['content_head'] ?? ($a['content'] ?? '')));
            $body .= '<a class="dk-ncard" href="' . cms_e($url) . '">'
                . '<div class="thumb">' . ($cover !== '' ? '<img src="' . cms_e($cover) . '" alt="' . cms_e($a['title']) . '" loading="lazy">' : '<span class="noimg">' . cms_t('暂无图片', 'No image') . '</span>') . '</div>'
                . '<div class="tx"><h3>' . cms_e($a['title']) . '</h3>'
                . '<span class="d">' . cms_e(substr(cms_art_time($a), 0, 10)) . '</span></div></a>';
        }
        $body .= '</div>' . cms_front_more_html() . '</div></section>';
    }

    // ⑤产品 / 案例（读 type=product 的真实文章，有则显示）
    $prods = [];
    try {
        $sql = "SELECT id,title,title_en,url,summary,cover,extra FROM articles WHERE status='publish' AND type='product'";
        $pa = [];
        if ($scope) { $sql .= " AND site_id IN (" . $scopePh . ")"; $pa = array_merge($pa, $scope); }
        $sql .= " ORDER BY pinned DESC, id DESC LIMIT 6";
        $st = $pdo->prepare($sql); $st->execute($pa); $prods = $st->fetchAll();
    } catch (Exception $e) { $prods = []; }
    if ($prods) {
        foreach ($prods as &$r) { cms_art_i18n($r); $r['url'] = cms_url_for_site($r['url'], $vars); }
        unset($r);
        $body .= "\n" . '<section class="dk-sec dk-sec-alt" id="dkProducts"><div class="dk-wrap">';
        $body .= '<h2 class="dk-sec-t">' . cms_t('产品与案例', 'Products & Cases') . '</h2>';
        $body .= '<div class="dk-prod-grid">';
        foreach ($prods as $p) {
            $ex = cms_extra_arr($p['extra'] ?? '');
            $g = cms_gallery_urls($ex['gallery'] ?? '');
            $cover = trim((string)($p['cover'] ?? ''));
            if ($cover === '' && $g) $cover = $g[0];
            $body .= '<a class="dk-pcard" href="' . cms_e($p['url']) . '"><div class="thumb">'
                . ($cover !== '' ? '<img src="' . cms_e($cover) . '" alt="' . cms_e($p['title']) . '" loading="lazy">' : '<span class="noimg">' . cms_t('暂无图片', 'No image') . '</span>')
                . '</div><h3>' . cms_e($p['title']) . '</h3>'
                . (trim((string)($p['summary'] ?? '')) !== '' ? '<p>' . cms_e(mb_substr($p['summary'], 0, 50)) . '</p>' : '')
                . '</a>';
        }
        $body .= '</div></div></section>';
    }

    // ⑥地区分站：按顶层站分组的胶囊链接墙
    if (!empty($tree)) {
        $body .= "\n" . '<section class="dk-sec" id="dkSites"><div class="dk-wrap">';
        $body .= '<h2 class="dk-sec-t">' . cms_t('地区分站', 'Local Sites') . '</h2>';
        $body .= '<div class="dk-site-groups">';
        foreach ($tree as $top) {
            $kids = $top['children'] ?? [];
            $body .= '<div class="dk-site-group"><h3>' . cms_e($top['name']) . '</h3><div class="dk-chips">';
            if (!$kids) { $body .= '<a href="' . cms_e(cms_site_url($top['slug'])) . '">' . cms_e($top['name']) . '</a>'; }
            foreach ($kids as $c) {
                $body .= '<a href="' . cms_e(cms_site_url($c['slug'])) . '">' . cms_e($c['name']) . '</a>';
                if (!empty($c['children'])) foreach ($c['children'] as $d) {
                    $body .= '<a href="' . cms_e(cms_site_url($d['slug'])) . '">' . cms_e($d['name']) . '</a>';
                }
            }
            $body .= '</div></div>';
        }
        $body .= '</div></div></section>';
    }

    // ⑦FAQ：读 type=faq 的真实问答，手风琴 + FAQPage 结构化数据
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
        $body .= "\n" . '<section class="dk-sec dk-sec-alt" id="dkFaq"><div class="dk-wrap dk-wrap-narrow">';
        $body .= '<h2 class="dk-sec-t">' . cms_t('常见问题', 'FAQ') . '</h2><div class="dk-faqs">';
        foreach ($faqs as $q) {
            $body .= '<details class="dk-faq-item"><summary>' . cms_e($q['title']) . '</summary>'
                . '<div class="dk-a">' . cms_img_lazy(cms_render((string)($q['content'] ?? ''), $vars)) . '</div>'
                . '<div class="dk-a-more"><a href="' . cms_e($q['url']) . '">' . cms_t('查看详情', 'Details') . ' →</a></div></details>';
        }
        $body .= '</div></div></section>';
    }

    // ⑧关于我们 + 联系我们（企业信息来自基本设置 / SEO 实体信息）
    $about = cms_home_about();
    $aboutParas = array_filter(array_map('trim', preg_split('/[\r\n]+/', $about)));
    $entity = trim((string)cms_setting('entity_full_name', ''));
    $body .= "\n" . '<section class="dk-sec" id="dkAbout"><div class="dk-wrap dk-wrap-narrow">';
    $body .= '<h2 class="dk-sec-t">' . cms_t('关于我们', 'About Us') . '</h2>';
    foreach ($aboutParas as $para) $body .= '<p class="dk-about-p">' . cms_e($para) . '</p>';
    $body .= '<div class="dk-contact-box"><h3>' . cms_t('联系我们', 'Contact Us') . '</h3>';
    $body .= '<p><b>' . cms_e($m['company']) . '</b>' . ($entity !== '' && $entity !== $m['company'] ? '（' . cms_e($entity) . '）' : '') . '</p>';
    if ($m['contact'] !== '') $body .= '<p>' . cms_t('联系人', 'Contact') . '：' . cms_e($m['contact']) . '</p>';
    if ($m['phone'] !== '') $body .= '<p>' . cms_t('电话', 'Tel') . '：<a href="tel:' . cms_e($m['phone']) . '">' . cms_e($m['phone']) . '</a></p>';
    $addr = trim((string)cms_setting('entity_address', ''));
    if ($addr !== '') $body .= '<p>' . cms_t('地址', 'Address') . '：' . cms_e($addr) . '</p>';
    $body .= '<p><a class="dk-btn dk-btn-primary" href="#dkInquiry">' . cms_t('在线询盘', 'Send Inquiry') . ' →</a></p>';
    $body .= '</div></div></section>';

    // 首页 canonical 跟随语言；banner 由 head 输出（⑨页脚/友链由 foot 输出）
    $hv = array_merge($vars, [
        'page_title' => $vars['site_name'], 'page_keywords' => '', 'page_description' => '',
        'canonical' => cms_url_for_lang(CMS_BASE_URL . '/', cms_lang()), 'banner' => 1,
    ]);
    return tpl_default_wrap_home($hv, $body, $vars);
}

function tpl_default_site($vars, $site, $children, $arts) {
    cms_page_type('site');
    cms_set_crumb([
        ['name' => '首页', 'url' => cms_home_url($site)],
        ['name' => (string)$site['name'], 'url' => cms_url_for_site(cms_site_url($site['slug']), $site)],
    ]);
    $body = '<div class="dk-card"><h2>' . cms_e($site['name']) . '</h2>';
    if (!empty($children)) {
        $body .= '<div style="margin-top:10px"><b style="display:block;margin-bottom:6px;font-size:14.5px">覆盖地区</b><ul class="dk-list">';
        foreach ($children as $c) $body .= '<li><a href="' . cms_site_url($c['slug']) . '">' . cms_e($c['name']) . '</a></li>';
        $body .= '</ul></div>';
    }
    $body .= '</div>';
    $body .= '<div class="dk-card"><h2>站内文章</h2>' . cms_art_list_html($arts) . cms_front_more_html() . '</div>';
    $hv = array_merge($vars, [
        'page_title' => $site['name'],
        'page_keywords' => $site['tdk_keywords'] ?? '',
        'page_description' => $site['tdk_description'] ?? '',
        'canonical' => cms_url_for_site(cms_site_url($site) . '/', $vars),
        'banner' => 1,
    ]);
    return tpl_default_wrap($hv, $body, $vars);
}

// v2026.11.06 前台通用分页条（紧凑式：上一页 · 第 x/y 页 · 下一页，手机桌面都合适）
// $base：不带 page 参数的列表页地址（栏目地址已按当前站/语言改写）
function tpl_front_pager_html($page, $pages, $base) {
    $page = intval($page); $pages = intval($pages);
    if ($pages <= 1) return '';
    $mk = function ($p2) use ($base) { return $base . (strpos($base, '?') === false ? '?' : '&') . 'page=' . $p2; };
    $h = '<nav class="dk-pager" aria-label="分页">';
    $h .= $page > 1 ? '<a class="pk" rel="prev" href="' . cms_e($mk($page - 1)) . '">‹ 上一页</a>' : '<span class="pk dis">‹ 上一页</span>';
    $h .= '<span class="pg">第 ' . $page . ' / ' . $pages . ' 页</span>';
    $h .= $page < $pages ? '<a class="pk" rel="next" href="' . cms_e($mk($page + 1)) . '">下一页 ›</a>' : '<span class="pk dis">下一页 ›</span>';
    $h .= '</nav>';
    return $h;
}

function tpl_default_category($vars, $cat, $arts) {
    // 2026-12-11：$cat 为 false 时下面 $cat['name'] 会成片 Warning 刷爆 php-error.log，提前兜住
    if (!is_array($cat)) { http_response_code(404); return cms_404_page(cms_t('栏目不存在', 'Category not found')); }
    cms_page_type('category');
    cms_set_crumb([
        ['name' => '首页', 'url' => cms_home_url()],
        ['name' => (string)$cat['name'], 'url' => cms_cat_url($cat['slug'])],
    ]);
    $type = cms_content_type($cat['type'] ?? '', $cat['id'] ?? 0);
    // 不同类型栏目 → 不同前台形态（产品=产品墙，问答=问答手风琴，单页=正文页）
    if ($type === 'product') return tpl_default_cat_product($vars, $cat, $arts);
    if ($type === 'faq')     return tpl_default_cat_faq($vars, $cat, $arts);
    if ($type === 'page')    return tpl_default_cat_page($vars, $cat, $arts);

    // 文章 / 新闻：列表（样式由后台「系统参数 → 列表显示样式」控制）+ 分页条
    $body = '<div class="dk-card"><h2>' . cms_e($cat['name']) . '</h2>' . cms_art_list_html($arts)
        . ($GLOBALS['_dk_front_pager'] ?? '') . '</div>';
    $hv = array_merge($vars, [
        'page_title' => $cat['name'] . ' - ' . $vars['site_name'],
        'page_keywords' => $cat['tdk_keywords'] ?? '',
        'page_description' => $cat['tdk_description'] ?? '',
        'canonical' => cms_url_for_site(cms_cat_url($cat['slug']), $vars),
        'banner' => 1,
    ]);
    return tpl_default_wrap($hv, $body, $vars);
}

// 产品类型栏目：产品墙（主图 + 名称 + 价格 + 卖点），点进产品详情页
function tpl_default_cat_product($vars, $cat, $arts) {
    $GLOBALS['_dk_side_first'] = 'product';
    $body = '<div class="dk-card"><h2>' . cms_e($cat['name']) . '</h2>';
    if (empty($arts)) {
        $body .= '<p class="dk-muted">暂无产品</p></div>';
    } else {
        $body .= '<div class="dk-prods">';
        foreach ($arts as $a) {
            $ex = cms_extra_arr($a['extra'] ?? '');
            $g = cms_gallery_urls($ex['gallery'] ?? '');
            $cover = trim((string)($a['cover'] ?? ''));
            if ($cover === '' && !empty($g)) $cover = $g[0];
            $price = trim((string)($ex['price'] ?? ''));
            $unit = trim((string)($ex['unit'] ?? ''));
            $body .= '<a class="dk-prod" href="' . cms_e($a['url']) . '">';
            $body .= '<div class="ph">' . ($cover !== '' ? '<img src="' . cms_e($cover) . '" alt="' . cms_e($a['title']) . '" loading="lazy">' : '<span class="noimg">暂无图片</span>') . '</div>';
            $body .= '<div class="pb"><h3>' . cms_e($a['title']) . '</h3>';
            if ($price !== '') $body .= '<div class="pr">' . cms_price_html($price, $unit) . '</div>';
            $sm = trim((string)($a['summary'] ?? ''));
            if ($sm !== '') $body .= '<p class="dk-muted">' . cms_e(mb_substr($sm, 0, 46)) . '</p>';
            $body .= '</div></a>';
        }
        $body .= '</div>' . ($GLOBALS['_dk_front_pager'] ?? '') . '</div>';
    }
    $hv = array_merge($vars, [
        'page_title' => $cat['name'] . ' - ' . $vars['site_name'],
        'page_keywords' => $cat['tdk_keywords'] ?? '',
        'page_description' => $cat['tdk_description'] ?? '',
        'canonical' => cms_url_for_site(cms_cat_url($cat['slug']), $vars),
        'banner' => 1,
    ]);
    return tpl_default_wrap($hv, $body, $vars);
}

// 问答类型栏目：问答手风琴（问题可展开答案），并输出 FAQPage 结构化数据
function tpl_default_cat_faq($vars, $cat, $arts) {
    $GLOBALS['_dk_side_first'] = 'faq';
    $body = '<div class="dk-card"><h2>' . cms_e($cat['name']) . '</h2>';
    if (empty($arts)) {
        $body .= '<p class="dk-muted">暂无问答</p></div>';
    } else {
        $body .= '<div class="dk-faqs">';
        foreach ($arts as $a) {
            $ans = cms_img_lazy(cms_render((string)($a['content'] ?? ''), $vars));
            $body .= '<details class="dk-faq-item"><summary>' . cms_e($a['title']) . '</summary>';
            $body .= '<div class="dk-a">' . $ans . '</div>';
            $body .= '<div class="dk-a-more"><a href="' . cms_e($a['url']) . '">查看详情 →</a></div></details>';
        }
        $body .= '</div>' . ($GLOBALS['_dk_front_pager'] ?? '') . '</div>';
    }
    // FAQPage 结构化数据（最多 20 条，利于搜索引擎 / AI 问答抓取）
    $items = [];
    foreach (array_slice($arts, 0, 20) as $a) {
        $txt = trim(preg_replace('/\s+/u', ' ', strip_tags(cms_render((string)($a['content'] ?? ''), $vars))));
        if ($txt === '') continue;
        $items[] = [
            '@type' => 'Question',
            'name' => $a['title'],
            'acceptedAnswer' => ['@type' => 'Answer', 'text' => mb_substr($txt, 0, 500)],
        ];
    }
    $jsonld = '';
    if ($items) {
        $jsonld = "\n" . '<script type="application/ld+json">' . json_encode([
            '@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $items,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . '</script>';
    }
    $hv = array_merge($vars, [
        'page_title' => $cat['name'] . ' - ' . $vars['site_name'],
        'page_keywords' => $cat['tdk_keywords'] ?? '',
        'page_description' => $cat['tdk_description'] ?? '',
        'canonical' => cms_url_for_site(cms_cat_url($cat['slug']), $vars),
        'banner' => 1,
    ]);
    return tpl_default_wrap($hv, $body, $vars) . $jsonld;
}

// 单页类型栏目：栏目地址 /xxx 直接渲染该单页正文（导航点进去就是页面，不是列表）
function tpl_default_cat_page($vars, $cat, $arts) {
    if (empty($arts)) {
        $body = '<div class="dk-card"><h2>' . cms_e($cat['name']) . '</h2><p class="dk-muted">该页面还没有内容，请在后台「单页管理」中编辑。</p></div>';
        $hv = array_merge($vars, ['page_title' => $cat['name'] . ' - ' . $vars['site_name'], 'canonical' => cms_cat_url($cat['slug']), 'banner' => 1]);
        return tpl_default_wrap($hv, $body, $vars);
    }
    $pg = $arts[0];
    if (trim((string)$pg['title']) === '') $pg['title'] = $cat['name'];
    $pg['content'] = cms_render((string)($pg['content'] ?? ''), $vars);
    $hv = array_merge($vars, [
        'page_title' => $pg['title'] . ' - ' . $vars['site_name'],
        'canonical' => cms_url_for_site(cms_cat_url($cat['slug']), $vars),
        'banner' => 1,
    ]);
    $body = "\n" . '<article class="dk-card dk-article dk-page"><h1>' . cms_e($pg['title']) . '</h1><div class="dk-content">' . $pg['content'] . '</div></article>';
    return tpl_default_wrap($hv, $body, $vars);
}

// 单页详情：/p/{slug}.html（独立页面，无上下篇 / 无联系信息）
// v2026.11.06 站内搜索结果页（noindex；列表复用前台统一列表样式）
function tpl_default_search($vars, $arts, $kw) {
    cms_page_type('search');
    cms_set_crumb([
        ['name' => '首页', 'url' => cms_home_url()],
        ['name' => '搜索', 'url' => ''],
    ]);
    $body = '<div class="dk-card"><h2>「' . cms_e($kw) . '」的搜索结果</h2>';
    if (!empty($arts)) {
        $body .= '<p class="dk-muted">共找到 ' . count($arts) . ' 条相关内容</p>' . cms_art_list_html($arts);
    } else {
        $body .= '<p class="dk-muted">没有找到相关内容，换个关键词试试，或直接电话咨询我们。</p>';
    }
    $body .= '</div>';
    $hv = array_merge($vars, [
        'page_title' => '搜索 ' . $kw . ' - ' . $vars['site_name'],
        'page_keywords' => '',
        'page_description' => '',
        'canonical' => '',
        'banner' => 1,
        'noindex' => 1,
    ]);
    return tpl_default_wrap($hv, $body, $vars);
}

function tpl_default_page($vars, $pg) {
    cms_page_type('article');
    $GLOBALS['_dk_updated_at'] = cms_art_time($pg) ?: date('Y-m-d H:i:s');
    cms_set_crumb_from_art($pg);
    $tdk = json_decode($pg['tdk'] ?: '{}', true);
    $body = "\n" . '<article class="dk-card dk-article dk-page"><h1>' . cms_e($pg['title']) . '</h1><div class="dk-content">' . $pg['content'] . '</div></article>';
    $hv = array_merge($vars, [
        'page_title' => (($tdk['title'] ?? '') !== '') ? $tdk['title'] : $pg['title'],
        'page_keywords' => $tdk['keywords'] ?? '',
        'page_description' => (($tdk['description'] ?? '') !== '') ? $tdk['description'] : mb_substr(preg_replace('/\s+/u', ' ', strip_tags((string)$pg['content'])), 0, 110),
        'canonical' => cms_url_for_site($pg['url'], $vars),
        'banner' => 1,
    ]);
    return tpl_default_wrap($hv, $body, $vars);
}

function tpl_default_article($vars, $art) {
    // 详情页按内容类型分派：产品=产品详情，问答=问答详情，单页=独立页面，其余=文章详情
    $type = cms_content_type($art['type'] ?? '', $art['category_id'] ?? 0);
    // v2026.09.18：记录内容更新时间，供 head 输出「更新时间」类标记（AI/头条判断时效）
    $GLOBALS['_dk_updated_at'] = cms_art_time($art) ?: date('Y-m-d H:i:s');
    // v2026.09.19：面包屑（首页 > 栏目 > 标题），输出 BreadcrumbList 结构化数据
    cms_set_crumb_from_art($art);
    if ($type === 'product') return tpl_default_product($vars, $art);
    if ($type === 'faq')     return tpl_default_faq($vars, $art);
    if ($type === 'page')    return tpl_default_page($vars, $art);
    cms_page_type('article');
    $pdo = cms_db();
    // v2026.09.18 站群继承：相关文章/最近发布/上下篇都在「当前站 + 可继承祖先站」范围内取
    $scope = (isset($vars['scope_ids']) && is_array($vars['scope_ids']) && $vars['scope_ids'])
        ? array_map('intval', $vars['scope_ids'])
        : [intval($art['site_id'])];
    $scopePh = cms_scope_ph($scope);
    // 最近发布（同站/继承范围，取最新 8 篇）
    $sql = "SELECT id,title,title_en,url FROM articles WHERE status='publish' AND id<>?";
    $args = [intval($art['id'])];
    if ($scope) { $sql .= " AND site_id IN (" . $scopePh . ")"; $args = array_merge($args, $scope); }
    $sql .= " ORDER BY id DESC LIMIT 8";
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $recent = $st->fetchAll();
    $recentIds = array_values(array_filter(array_map('intval', array_column($recent, 'id'))));
    // 相关文章：按「关键词命中 + 同栏目」打分排序，再用 id 邻近度打破同分平局
    // v2026.11.05b：此前只按 id DESC 取同栏目文章，导致所有详情页的「相关文章」是同一批；
    // 现在结果围绕当前文章的主题与批次，同时仍排除「最近发布」已展示的文章
    $rel = [];
    $relKw = json_decode((string)($art['keywords'] ?? '') ?: '[]', true);
    if (!is_array($relKw) || !$relKw) {
        $relTdk = json_decode((string)($art['tdk'] ?? '') ?: '{}', true);
        $relRaw = trim((string)(is_array($relTdk) ? ($relTdk['keywords'] ?? '') : ''));
        $relKw = $relRaw !== '' ? preg_split('/[,，]/u', $relRaw) : [];
    }
    $relKw = array_values(array_filter(array_map('trim', (array)$relKw), function ($w) {
        return $w !== '' && mb_strlen($w, 'UTF-8') >= 2;
    }));
    $relKw = array_slice($relKw, 0, 3);
    $scoreParts = [];
    $scoreArgs = [];
    if (intval($art['category_id']) > 0) {
        $scoreParts[] = '(CASE WHEN category_id=? THEN 2 ELSE 0 END)';
        $scoreArgs[] = intval($art['category_id']);
    }
    foreach ($relKw as $w) {
        $scoreParts[] = '(CASE WHEN LOCATE(?, keywords)>0 THEN 3 ELSE 0 END)';
        $scoreArgs[] = $w;
        $scoreParts[] = '(CASE WHEN LOCATE(?, title)>0 THEN 2 ELSE 0 END)';
        $scoreArgs[] = $w;
    }
    if (!$scoreParts) $scoreParts[] = '0';
    $sql = "SELECT id,title,title_en,url, (" . implode(' + ', $scoreParts) . ") AS rel_score"
         . " FROM articles WHERE status='publish' AND id<>?";
    $args = [intval($art['id'])];
    if ($scope) { $sql .= " AND site_id IN (" . $scopePh . ")"; $args = array_merge($args, $scope); }
    if ($recentIds) {
        $sql .= " AND id NOT IN (" . cms_scope_ph($recentIds) . ")";
        $args = array_merge($args, $recentIds);
    }
    $sql .= " ORDER BY rel_score DESC, ABS(id - ?) ASC, id DESC LIMIT 8";
    $st = $pdo->prepare($sql);
    $st->execute(array_merge($scoreArgs, $args, [intval($art['id'])]));
    $rel = $st->fetchAll();
    // 上一篇 / 下一篇
    $sql = "SELECT id,title,title_en,url FROM articles WHERE status='publish' AND id<?";
    $args = [intval($art['id'])];
    if ($scope) { $sql .= " AND site_id IN (" . $scopePh . ")"; $args = array_merge($args, $scope); }
    $sql .= " ORDER BY id DESC LIMIT 1";
    $st = $pdo->prepare($sql); $st->execute($args); $prev = $st->fetch();
    $sql = "SELECT id,title,title_en,url FROM articles WHERE status='publish' AND id>?";
    $args = [intval($art['id'])];
    if ($scope) { $sql .= " AND site_id IN (" . $scopePh . ")"; $args = array_merge($args, $scope); }
    $sql .= " ORDER BY id ASC LIMIT 1";
    $st = $pdo->prepare($sql); $st->execute($args); $next = $st->fetch();
    // v2026.09.30：相关 / 最近发布 / 上一篇 / 下一篇的标题按语言回退（此前这些查询不取 title_en）
    foreach ($rel as &$r) { cms_art_i18n($r); }
    unset($r);
    foreach ($recent as &$r) { cms_art_i18n($r); }
    unset($r);
    if ($prev) cms_art_i18n($prev);
    if ($next) cms_art_i18n($next);
    foreach ($rel as &$r) { $r['url'] = cms_url_for_site($r['url'], $vars); }
    unset($r);
    foreach ($recent as &$r) { $r['url'] = cms_url_for_site($r['url'], $vars); }
    unset($r);
    if ($prev) $prev['url'] = cms_url_for_site($prev['url'], $vars);
    if ($next) $next['url'] = cms_url_for_site($next['url'], $vars);

    $tdk = json_decode($art['tdk'] ?: '{}', true);
    $m = cms_site_meta();

    // 正文
    $main = '<article class="dk-card dk-article"><h1>' . cms_e($art['title']) . '</h1>';
    // 标题下方信息：发布日期 / 城市（分站地区）/ 关键词
    $city = trim((string)($vars['city'] ?? ''));
    if ($city === '') $city = trim((string)($vars['district'] ?? ''));
    if ($city === '') $city = trim((string)($vars['province'] ?? ''));
    if ($city === '') $city = trim((string)($vars['site_name'] ?? ''));
    $kwArr = json_decode($art['keywords'] ?: '[]', true);
    if (!is_array($kwArr) || empty($kwArr)) {
        $kwRaw = trim((string)($tdk['keywords'] ?? ''));
        $kwArr = $kwRaw !== '' ? array_map('trim', preg_split('/[,，]/', $kwRaw)) : [];
    }
    $kwTxt = implode('、', array_values(array_filter(array_map('trim', $kwArr))));
    $main .= '<div class="dk-meta">';
    $main .= '<span>发布日期：' . cms_e(substr(cms_art_time($art) ?: date('Y-m-d H:i'), 0, 16)) . '</span>';
    if (!empty($art['author'])) $main .= '<span>作者：' . cms_e($art['author']) . '</span>';
    if ($city !== '') $main .= '<span>城市：' . cms_e($city) . '</span>';
    if ($kwTxt !== '') $main .= '<span>关键词：' . cms_e($kwTxt) . '</span>';
    $main .= '</div>';
    // v2026.11.05：摘要 / SEO 描述只在文章列表与 head 的 meta description / JSON-LD 中使用，
    // 文章详情页正文上方不再重复展示（与正文导语内容重复，影响阅读观感）
    // v2026.09.19：正文增强（图片 alt 自动补全 + 可见更新时间）+ FAQ 结构化（AI 问答引用）
    $artContent = cms_seo_content($art['content'], $art['title'], $GLOBALS['_dk_updated_at'] ?? '');
    $main .= '<div class="dk-content">' . $artContent . '</div>';
    $faqJson = cms_faq_jsonld_from_html($art['content']);
    if ($faqJson !== '') $main .= $faqJson;
    // 上下篇
    $main .= '<div class="dk-prevnext">';
    $main .= $prev ? '<a href="' . cms_e($prev['url']) . '">← 上一篇：' . cms_e($prev['title']) . '</a>' : '<a class="empty">—</a>';
    $main .= $next ? '<a href="' . cms_e($next['url']) . '" style="text-align:right">下一篇：' . cms_e($next['title']) . ' →</a>' : '<a class="empty">—</a>';
    $main .= '</div>';
    // 联系信息（原「分站信息」）：对访客而言这里是「本站联系方式 + 服务地区」，
    // 用「分站」这种内部叫法会让访客困惑，标题改为通用说法「联系我们」；
    // 地区词合并为自然的「服务地区：广东省 揭阳市 普宁市」保留在页面中（利于地区关键词与 AI 引用）。
    $main .= '<div class="dk-card dk-siteinfo" style="margin-top:18px"><h3>联系我们</h3>';
    $main .= '<div class="dk-kv">';
    $main .= '<span>企业名称：<b>' . cms_e($m['company']) . '</b></span>';
    $dkRegionParts = [];
    foreach (['province', 'city', 'district'] as $dkRk) {
        $dkRv = trim((string)($vars[$dkRk] ?? ''));
        if ($dkRv !== '') $dkRegionParts[] = $dkRv;
    }
    if ($dkRegionParts) $main .= '<span>服务地区：<b>' . cms_e(implode(' ', $dkRegionParts)) . '</b></span>';
    if ($m['contact'] !== '') $main .= '<span>联系人：<b>' . cms_e($m['contact']) . '</b></span>';
    if ($m['phone'] !== '') $main .= '<span>联系电话：<b>' . cms_e($m['phone']) . '</b></span>';
    $main .= '</div></div>';
    $main .= '</article>';

    // 右栏
    $side = '<aside class="dk-side">';
    if (!empty($rel)) {
        $side .= '<div class="dk-card"><h3>相关文章</h3><ul class="dk-list">';
        foreach ($rel as $r) $side .= '<li><a href="' . cms_e($r['url']) . '">' . cms_e($r['title']) . '</a></li>';
        $side .= '</ul></div>';
    }
    if (!empty($recent)) {
        $side .= '<div class="dk-card"><h3>最近发布</h3><ul class="dk-list">';
        foreach ($recent as $r) $side .= '<li><a href="' . cms_e($r['url']) . '">' . cms_e($r['title']) . '</a></li>';
        $side .= '</ul></div>';
    }
    $side .= '</aside>';

    $jsonld = json_encode([
        '@context' => 'https://schema.org', '@type' => 'Article',
        'headline' => $art['title'],
        'description' => $tdk['description'] ?? ($art['summary'] ?? ''),
        'datePublished' => cms_art_time($art) ?: date('c'),
        'author' => !empty($art['author'])
            ? ['@type' => 'Person', 'name' => $art['author']]
            : ['@type' => 'Organization', 'name' => $m['company'] ?? ''],
        'publisher' => ['@type' => 'Organization', 'name' => $m['company']],
        'mainEntityOfPage' => ['@type' => 'WebPage', '@id' => $art['url']],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

    $hv = array_merge($vars, [
        'page_title' => $tdk['title'] ?? $art['title'],
        'page_keywords' => $tdk['keywords'] ?? '',
        'page_description' => (trim((string)($tdk['description'] ?? '')) !== '' ? $tdk['description'] : (trim((string)($art['summary'] ?? '')) !== '' ? $art['summary'] : mb_substr(preg_replace('/\s+/u', ' ', strip_tags($art['content'] ?? '')), 0, 110))),
        'canonical' => cms_url_for_site($art['url'], $vars),
        'banner' => 1,
    ]);

    $body = "\n" . '<div class="dk-layout">' . $main . $side . '</div>' . "\n" . '<script type="application/ld+json">' . $jsonld . '</script>' . "\n";
    // 这里手动拼装：head + main(含两栏) + foot
    return tpl_default_head($hv) . '<main class="dk-main"><div class="dk-wrap">' . $body . '</div></main>' . tpl_default_foot($vars);
}

// ---------------- 产品详情（价格 / 图集 / 规格参数 / 详情 + 立即咨询）----------------
function tpl_default_product($vars, $art) {
    cms_page_type('article');
    $pdo = cms_db();
    // v2026.09.18 站群继承：相关产品在「当前站 + 可继承祖先站」范围内取
    $scope = (isset($vars['scope_ids']) && is_array($vars['scope_ids']) && $vars['scope_ids'])
        ? array_map('intval', $vars['scope_ids'])
        : [intval($art['site_id'])];
    $scopePh = cms_scope_ph($scope);
    $catId = intval($art['category_id']);
    $GLOBALS['_dk_updated_at'] = cms_art_time($art) ?: date('Y-m-d H:i:s');
    cms_set_crumb_from_art($art);
    $ex = cms_extra_arr($art['extra'] ?? '');
    $price = trim((string)($ex['price'] ?? ''));
    $unit = trim((string)($ex['unit'] ?? ''));
    $specs = cms_specs_rows($ex['specs'] ?? '');
    // v5.28.17：产品参数双语——/en 模式优先用英文规格参数，未填则回退中文
    if (cms_lang() === 'en') {
        $specsEn = cms_specs_rows($ex['specs_en'] ?? '');
        if ($specsEn) $specs = $specsEn;
    }
    $gallery = cms_gallery_urls($ex['gallery'] ?? '');
    $cover = trim((string)($art['cover'] ?? ''));
    if ($cover === '' && !empty($gallery)) $cover = $gallery[0];
    $imgs = [];
    if ($cover !== '') $imgs[] = $cover;
    foreach ($gallery as $g) if ($g !== $cover) $imgs[] = $g;

    // 同类产品 / 同站其他产品
    $rel = [];
    if ($catId > 0) {
        $st = $pdo->prepare("SELECT id,title,title_en,url,cover,extra FROM articles WHERE status='publish' AND type='product' AND category_id=? AND id<>? ORDER BY pinned DESC, id DESC LIMIT 8");
        $st->execute([$catId, intval($art['id'])]);
        $rel = $st->fetchAll();
    }
    if (empty($rel)) {
        $sql = "SELECT id,title,title_en,url,cover,extra FROM articles WHERE status='publish' AND type='product' AND id<>?";
        $args = [intval($art['id'])];
        if ($scope) { $sql .= " AND site_id IN (" . $scopePh . ")"; $args = array_merge($args, $scope); }
        $sql .= " ORDER BY id DESC LIMIT 8";
        $st = $pdo->prepare($sql);
        $st->execute($args);
        $rel = $st->fetchAll();
    }
    // v2026.09.30：相关产品标题按语言回退
    foreach ($rel as &$r) { cms_art_i18n($r); }
    unset($r);
    foreach ($rel as &$r) { $r['url'] = cms_url_for_site($r['url'], $vars); }
    unset($r);
    $m = cms_site_meta();

    $main = "\n" . '<article class="dk-card dk-prod-detail">';
    $main .= "\n" . '  <div class="dk-gallery">';
    $main .= "\n" . '    <div class="gd-main">' . ($imgs ? '<img id="dkGMain" src="' . cms_e($imgs[0]) . '" alt="' . cms_e($art['title']) . '">' : '<span class="noimg">暂无图片</span>') . '</div>';
    if (count($imgs) > 1) {
        $main .= "\n" . '    <div class="gd-thumbs">';
        foreach ($imgs as $i => $g) {
            $main .= '<img src="' . cms_e($g) . '" class="' . ($i === 0 ? 'on' : '') . '" onclick="dkProdImg(this)" alt="' . cms_e($art['title']) . '">';
        }
        $main .= '</div>';
    }
    $main .= "\n" . '  </div>';
    $main .= "\n" . '  <div class="dk-pinfo">';
    $main .= "\n" . '    <h1>' . cms_e($art['title']) . '</h1>';
    if ($price !== '') $main .= "\n" . '    <div class="dk-price">' . cms_price_html($price, $unit) . '</div>';
    if (!empty($art['summary'])) $main .= "\n" . '    <p class="dk-muted">' . cms_e($art['summary']) . '</p>';
    if ($specs) {
        $main .= "\n" . '    <table class="dk-specs"><tbody>';
        foreach ($specs as $s) {
            $main .= '<tr><td>' . cms_e($s['k']) . '</td><td>' . cms_e($s['v']) . '</td></tr>';
        }
        $main .= '</tbody></table>';
    }
    $main .= "\n" . '    <div class="dk-cta">';
    $main .= '<button type="button" class="dk-btn" onclick="if(typeof dkInqToggle===\'function\'){dkInqToggle()}">立即咨询</button>';
    if ($m['phone'] !== '') $main .= '<a class="dk-btn gray" href="tel:' . cms_e($m['phone']) . '">电话咨询 ' . cms_e($m['phone']) . '</a>';
    $main .= '</div>';
    $main .= "\n" . '  </div>';
    $main .= "\n" . '</article>';
    if (trim((string)$art['content']) !== '') {
        $main .= "\n" . '<div class="dk-card dk-article"><h3>产品详情</h3><div class="dk-content">' . cms_seo_content($art['content'], $art['title'], $GLOBALS['_dk_updated_at'] ?? '') . '</div></div>';
    }

    $side = '<aside class="dk-side">';
    if (!empty($rel)) {
        $side .= '<div class="dk-card"><h3>相关产品</h3><ul class="dk-list dk-list-prod">';
        foreach ($rel as $r) {
            $rex = cms_extra_arr($r['extra'] ?? '');
            $rc = trim((string)($r['cover'] ?? ''));
            $side .= '<li><a href="' . cms_e($r['url']) . '">' . ($rc !== '' ? '<img src="' . cms_e($rc) . '" alt="" loading="lazy">' : '') . '<span>' . cms_e($r['title']) . '</span>';
            if (trim((string)($rex['price'] ?? '')) !== '') $side .= '<em>￥' . cms_e($rex['price']) . '</em>';
            $side .= '</a></li>';
        }
        $side .= '</ul></div>';
    }
    // 产品分类导航（产品类型的栏目，便于在同类产品间跳转）
    $pCats = [];
    try {
        $sql = "SELECT name,slug FROM categories WHERE type='product' AND (site_id=0";
        $args = [];
        if ($scope) { $sql .= " OR site_id IN (" . $scopePh . ")"; $args = $scope; }
        $sql .= ") ORDER BY id LIMIT 12";
        $st = $pdo->prepare($sql);
        $st->execute($args);
        $pCats = $st->fetchAll();
    } catch (Exception $e) {}
    if (!empty($pCats)) {
        $side .= '<div class="dk-card"><h3>产品分类</h3><ul class="dk-list">';
        foreach ($pCats as $pc) $side .= '<li><a href="' . cms_e(cms_cat_url($pc['slug'])) . '">' . cms_e($pc['name']) . '</a></li>';
        $side .= '</ul></div>';
    }
    $side .= '<div class="dk-card"><h3>联系我们</h3><div class="dk-kv">';
    $side .= '<span>企业：<b>' . cms_e($m['company']) . '</b></span>';
    if ($m['contact'] !== '') $side .= '<span>联系人：<b>' . cms_e($m['contact']) . '</b></span>';
    if ($m['phone'] !== '') $side .= '<span>电话：<b>' . cms_e($m['phone']) . '</b></span>';
    $side .= '</div>';
    $side .= '<div style="margin-top:12px"><button type="button" class="dk-btn" style="width:100%" onclick="if(typeof dkInqToggle===\'function\'){dkInqToggle()}">立即咨询</button></div>';
    $side .= '</div></aside>';

    $jsonld = json_encode([
        '@context' => 'https://schema.org', '@type' => 'Product',
        'name' => $art['title'],
        'description' => $art['summary'] ?: mb_substr(preg_replace('/\s+/u', ' ', strip_tags((string)$art['content'])), 0, 160),
        'image' => $imgs,
        'brand' => ['@type' => 'Brand', 'name' => $m['company']],
        'offers' => [
            '@type' => 'Offer',
            'price' => $price !== '' ? $price : '0',
            'priceCurrency' => 'CNY',
            'availability' => 'https://schema.org/InStock',
            'url' => $art['url'],
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

    $tdk = json_decode($art['tdk'] ?: '{}', true);
    $hv = array_merge($vars, [
        'page_title' => (($tdk['title'] ?? '') !== '') ? $tdk['title'] : $art['title'],
        'page_keywords' => $tdk['keywords'] ?? '',
        'page_description' => (trim((string)($tdk['description'] ?? '')) !== '') ? $tdk['description'] : (trim((string)$art['summary']) !== '' ? $art['summary'] : mb_substr(preg_replace('/\s+/u', ' ', strip_tags((string)$art['content'])), 0, 110)),
        'canonical' => cms_url_for_site($art['url'], $vars),
        'banner' => 1,
    ]);
    $body = "\n" . '<div class="dk-layout"><div class="dk-col-main">' . $main . '</div>' . $side . '</div>'
        . "\n" . '<script type="application/ld+json">' . $jsonld . '</script>'
        . "\n" . '<script>function dkProdImg(el){var m=document.getElementById("dkGMain");if(!m)return;m.src=el.getAttribute("src");var p=el.parentNode.children;for(var i=0;i<p.length;i++)p[i].className=(p[i]===el?"on":"");}</script>' . "\n";
    return tpl_default_head($hv) . '<main class="dk-main"><div class="dk-wrap">' . $body . '</div></main>' . tpl_default_foot($vars);
}

// ---------------- 问答详情（问题 + 答案 + FAQPage 结构化数据）----------------
function tpl_default_faq($vars, $art) {
    cms_page_type('article');
    $pdo = cms_db();
    $GLOBALS['_dk_updated_at'] = cms_art_time($art) ?: date('Y-m-d H:i:s');
    cms_set_crumb_from_art($art);
    // v2026.09.18 站群继承：相关问答在「当前站 + 可继承祖先站」范围内取
    $scope = (isset($vars['scope_ids']) && is_array($vars['scope_ids']) && $vars['scope_ids'])
        ? array_map('intval', $vars['scope_ids'])
        : [intval($art['site_id'])];
    $scopePh = cms_scope_ph($scope);
    $catId = intval($art['category_id']);
    // 相关问答：同栏目（faq）→ 同栏目（不限类型，兼容旧数据）→ 同站其他问答
    $rel = [];
    if ($catId > 0) {
        $st = $pdo->prepare("SELECT id,title,title_en,url FROM articles WHERE status='publish' AND type='faq' AND category_id=? AND id<>? ORDER BY pinned DESC, id DESC LIMIT 8");
        $st->execute([$catId, intval($art['id'])]);
        $rel = $st->fetchAll();
        if (empty($rel)) {
            $st = $pdo->prepare("SELECT id,title,title_en,url FROM articles WHERE status='publish' AND category_id=? AND id<>? ORDER BY pinned DESC, id DESC LIMIT 8");
            $st->execute([$catId, intval($art['id'])]);
            $rel = $st->fetchAll();
        }
    }
    if (empty($rel)) {
        $sql = "SELECT id,title,title_en,url FROM articles WHERE status='publish' AND type='faq' AND id<>?";
        $args = [intval($art['id'])];
        if ($scope) { $sql .= " AND site_id IN (" . $scopePh . ")"; $args = array_merge($args, $scope); }
        $sql .= " ORDER BY pinned DESC, id DESC LIMIT 8";
        $st = $pdo->prepare($sql);
        $st->execute($args);
        $rel = $st->fetchAll();
    }
    // v2026.09.30：相关问答标题按语言回退
    foreach ($rel as &$r) { cms_art_i18n($r); }
    unset($r);
    foreach ($rel as &$r) { $r['url'] = cms_url_for_site($r['url'], $vars); }
    unset($r);
    $catSlug = '';
    if ($catId > 0) {
        $st = $pdo->prepare('SELECT name,slug FROM categories WHERE id=? LIMIT 1');
        $st->execute([$catId]);
        $cc = $st->fetch();
        if ($cc) $catSlug = (string)$cc['slug'];
    }
    $ansTxt = trim(preg_replace('/\s+/u', ' ', strip_tags((string)$art['content'])));

    $main = "\n" . '<article class="dk-card dk-article dk-faq-one">';
    $main .= "\n" . '  <h1>Q：' . cms_e($art['title']) . '</h1>';
    $main .= "\n" . '  <div class="dk-a-label">A：</div>';
    $main .= "\n" . '  <div class="dk-content">' . cms_seo_content($art['content'], $art['title'], $GLOBALS['_dk_updated_at'] ?? '') . '</div>';
    $main .= "\n" . '  <div class="dk-faq-cta">还有疑问？<button type="button" class="dk-btn" onclick="if(typeof dkInqToggle===\'function\'){dkInqToggle()}">在线咨询</button></div>';
    $main .= "\n" . '</article>';

    $side = '<aside class="dk-side">';
    $side .= '<div class="dk-card"><h3>相关问答</h3>';
    if (!empty($rel)) {
        $side .= '<ul class="dk-list">';
        foreach ($rel as $r) $side .= '<li><a href="' . cms_e($r['url']) . '">' . cms_e($r['title']) . '</a></li>';
        $side .= '</ul>';
    } else {
        $side .= '<p class="dk-muted">暂无更多相关问答</p>';
    }
    if ($catSlug !== '') $side .= '<p style="margin:12px 0 0"><a href="' . cms_e(cms_cat_url($catSlug)) . '">查看全部问答 →</a></p>';
    $side .= '</div>';
    $m = cms_site_meta();
    $side .= '<div class="dk-card"><h3>联系我们</h3><div class="dk-kv">';
    $side .= '<span>企业：<b>' . cms_e($m['company']) . '</b></span>';
    if ($m['contact'] !== '') $side .= '<span>联系人：<b>' . cms_e($m['contact']) . '</b></span>';
    if ($m['phone'] !== '') $side .= '<span>电话：<b>' . cms_e($m['phone']) . '</b></span>';
    $side .= '</div></div>';
    $side .= '</aside>';

    $jsonld = json_encode([
        '@context' => 'https://schema.org', '@type' => 'FAQPage',
        'mainEntity' => [[
            '@type' => 'Question',
            'name' => $art['title'],
            'acceptedAnswer' => ['@type' => 'Answer', 'text' => mb_substr($ansTxt, 0, 800)],
        ]],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

    $tdk = json_decode($art['tdk'] ?: '{}', true);
    $hv = array_merge($vars, [
        'page_title' => (($tdk['title'] ?? '') !== '') ? $tdk['title'] : $art['title'],
        'page_keywords' => $tdk['keywords'] ?? '',
        'page_description' => (trim((string)($tdk['description'] ?? '')) !== '') ? $tdk['description'] : mb_substr($ansTxt, 0, 110),
        'canonical' => cms_url_for_site($art['url'], $vars),
        'banner' => 1,
    ]);
    $body = "\n" . '<div class="dk-layout">' . $main . $side . '</div>' . "\n" . '<script type="application/ld+json">' . $jsonld . '</script>' . "\n";
    return tpl_default_head($hv) . '<main class="dk-main"><div class="dk-wrap">' . $body . '</div></main>' . tpl_default_foot($vars);
}
