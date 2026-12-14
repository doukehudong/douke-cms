<?php
// 兜客AI 官网落地页模板（home）
// 素材：templates/doukai/page.html（由官网 index.html 复制而来）
// 机制：首页渲染时读取 page.html，在 <footer> 前注入「最新文章」区块，
//       CMS 一发布文章，首页即自动出现，无需手动改 HTML。
// 删除本目录即可回退默认模板；article/site/category 页未在此定义，自动回退默认模板。

define('DOUKAI_PAGE', __DIR__ . '/page.html');

function tpl_doukai_news_html($arts) {
    if (empty($arts)) return '';
    // v2026.09.30：文章链接按当前语言加 /en 前缀（此前落地页直接用库里的中文版地址）
    $url   = static function ($a) { return htmlspecialchars(cms_url_for_lang((string)($a['url'] ?? ''), cms_lang()), ENT_QUOTES); };
    $title = static function ($a) { return htmlspecialchars($a['title'] ?? '', ENT_QUOTES); };
    // v2026.09.22：接入「系统参数 → 列表显示样式」。
    // classic（默认）保持落地页原有的三列标题卡片；其余样式用与前台一致的列表渲染，包在白卡片容器里。
    $style = cms_setting('list_style', 'classic');
    if (!in_array($style, ['classic', 'text', 'img_left', 'img_right', 'img_top', 'date_left', 'title_date'], true)) $style = 'classic';
    $newsH2 = htmlspecialchars(cms_t('最新文章', 'Latest Articles'), ENT_QUOTES);
    $newsSub = htmlspecialchars(cms_t('由兜客AI CMS 自动更新发布 · GEO / SEO 内容', 'Auto-updated by DoukeAI CMS · GEO / SEO content'), ENT_QUOTES);
    $moreHtml = cms_front_more_html();
    $moreCss = '<style>#cms-news .dk-news-more{text-align:center;margin:18px 0 0}#cms-news .dk-news-more a{display:inline-block;padding:9px 26px;border:1px solid #c7d2fe;border-radius:999px;color:#2563eb;background:#fff;font-weight:800;font-size:14px;text-decoration:none}#cms-news .dk-news-more a:hover{background:#eff6ff}</style>';
    if ($style !== 'classic') {
        // 落地页不加载前台 site.css，列表样式需要内嵌一份（与前台同款观感）
        $inner = cms_art_list_html($arts, $style);
        $lsCss = <<<'CSS'
<style>
#cms-news .dk-list{list-style:none;margin:0;padding:0}
#cms-news .dk-list li{padding:14px 0;border-bottom:1px dashed #e5e7eb;font-size:15.5px;line-height:1.6}
#cms-news .dk-list li:last-child{border-bottom:none}
#cms-news .dk-list a{color:#0f172a;text-decoration:none}
#cms-news .dk-list a:hover{color:#2563eb}
#cms-news .dk-list .tt{color:inherit;font-weight:600}
#cms-news .dk-list li .date{color:#64748b;font-size:12.5px;margin-left:8px}
#cms-news .dk-li-sum{color:#64748b;font-size:13.5px;margin-top:4px;line-height:1.7}
#cms-news .dk-li-media{display:flex;gap:14px;align-items:flex-start}
#cms-news .dk-li-media .thumb{flex:0 0 auto;width:150px;height:100px;border-radius:10px;overflow:hidden;background:#f1f5f9;display:flex;align-items:center;justify-content:center;color:#94a3b8;font-size:12.5px}
#cms-news .dk-li-media .thumb img{width:100%;height:100%;object-fit:cover;display:block}
#cms-news .dk-li-media .tx{flex:1;min-width:0}
#cms-news .dk-li-media.reverse .thumb{order:2}
#cms-news .dk-li-media.reverse .tx{order:1}
#cms-news .dk-li-media .tx .date,#cms-news .dk-li-stack .tx .date{display:inline-block;margin:6px 0 0;color:#64748b;font-size:12.5px}
#cms-news .dk-li-stack .thumb{display:flex;height:180px;border-radius:10px;overflow:hidden;background:#f1f5f9;margin-bottom:10px;align-items:center;justify-content:center;color:#94a3b8;font-size:12.5px}
#cms-news .dk-li-stack .thumb img{width:100%;height:100%;object-fit:cover;display:block}
#cms-news .dk-li-row{display:flex;align-items:baseline;gap:12px}
#cms-news .dk-li-row .date{flex:0 0 auto;margin:0;color:#64748b;font-size:13px;white-space:nowrap}
#cms-news .dk-li-row .tt{flex:1;min-width:0}
#cms-news .dk-cols-2,#cms-news .dk-cols-3{display:grid;gap:2px 32px;align-items:start}
#cms-news .dk-cols-2{grid-template-columns:repeat(2,1fr)}
#cms-news .dk-cols-3{grid-template-columns:repeat(3,1fr)}
@media (max-width:900px){#cms-news .dk-cols-3{grid-template-columns:repeat(2,1fr)}}
@media (max-width:640px){
  #cms-news .dk-cols-2,#cms-news .dk-cols-3{grid-template-columns:1fr}
  /* 移动端文章描述压到 1 行，避免大段文字撑得列表比例失调 */
  #cms-news .dk-li-sum{display:-webkit-box;-webkit-line-clamp:1;-webkit-box-orient:vertical;overflow:hidden;white-space:normal}
}
</style>
CSS;
        $cols = intval(cms_setting('list_cols', '1'));
        if (!in_array($cols, [1, 2, 3], true)) $cols = 1;
        $boxW = $cols > 1 ? '1080px' : '860px';
        // v5.28.15【修复】：heredoc 是字符串字面量，PHP 不会二次解析写在里面的短输出标签。
        // 原写法把整段标签原样输出进 HTML，浏览器会把开头的尖括号问号当成 bogus comment
        // 一直吞到下一个大于号，于是「最新文章」的标题与副标题实际渲染成空的 h2/p（两个分支都中招），
        // 同时还把内部函数名泄漏进了页面源码。正确做法：值先在 PHP 里算好，再在 heredoc 里插值。
        // ⚠️ 本注释刻意不写出那对尖括号标签：PHP 单行注释里出现"PHP 结束标记"会立刻退出 PHP 模式，
        //    后面的内容被当成 HTML（其中的"开始标记"又会重新进入 PHP 模式并被当代码解析），
        //    直接导致 Parse error —— 本次线上白屏就是这样踩出来的，注释里也绝不能写那对标签。
        return <<<HTML
<section id="cms-news" class="adv">
  <div class="wrap">
    <div class="sec-head">
      <div class="kicker">LATEST ARTICLES</div>
      <h2>{$newsH2}</h2>
      <p>{$newsSub}</p>
    </div>
{$lsCss}{$moreCss}
    <div style="max-width:{$boxW};margin:0 auto;background:#fff;border:1px solid #e5e7eb;border-radius:16px;padding:8px 30px;box-shadow:0 1px 3px rgba(15,23,42,.05)">{$inner}</div>
    {$moreHtml}
  </div>
</section>
HTML;
    }
    $cards = '';
    foreach ($arts as $a) {
        $u = $url($a); $t = $title($a);
        if ($u === '' || $t === '') continue;
        $cards .= '<div class="card"><h3 style="font-size:16.5px"><a href="' . $u . '" style="color:inherit">' . $t . '</a></h3></div>';
    }
    if ($cards === '') return '';
    return <<<HTML
<section id="cms-news" class="adv">
  <div class="wrap">
    <div class="sec-head">
      <div class="kicker">LATEST ARTICLES</div>
      <h2>{$newsH2}</h2>
      <p>{$newsSub}</p>
    </div>
    <div class="grid">{$cards}</div>
{$moreCss}
    {$moreHtml}
  </div>
</section>
HTML;
}

// v2026.11.14：首页「常见问题」板块尾部追加 CMS 问答（type=faq，取最新若干条）。
// 样式与 page.html 静态 .qa 条目一致；标题带链接指向问答详情页，底部给「查看全部」入口。
// 数据异常时返回空串，不影响首页其余区块渲染。
function tpl_doukai_faq_html() {
    try {
        $pdo = cms_db();
        $st = $pdo->query("SELECT id,title,url,summary,SUBSTRING(content,1,500) AS content_head FROM articles WHERE status='publish' AND type='faq' ORDER BY pinned DESC, id DESC LIMIT 10");
        $rows = $st ? $st->fetchAll() : [];
    } catch (Exception $e) {
        return '';
    }
    if (empty($rows)) return '';
    $out = '';
    foreach ($rows as $a) {
        $t = trim((string)($a['title'] ?? ''));
        if ($t === '') continue;
        $u = htmlspecialchars(cms_url_for_lang((string)($a['url'] ?? ''), cms_lang()), ENT_QUOTES);
        $s = trim((string)($a['summary'] ?? ''));
        if ($s === '') {
            $s = trim(preg_replace('/\s+/u', ' ', strip_tags((string)($a['content_head'] ?? ''))));
        }
        if (mb_strlen($s) > 120) $s = mb_substr($s, 0, 120) . '……';
        $out .= '<div class="qa"><h4><span class="q">Q</span> <a href="' . $u . '" style="color:inherit;text-decoration:none">'
              . htmlspecialchars($t, ENT_QUOTES) . '</a></h4><p>' . htmlspecialchars($s, ENT_QUOTES) . '</p></div>';
    }
    if ($out === '') return '';
    $out .= '<div style="text-align:center;margin-top:16px"><a href="' . htmlspecialchars(cms_url_for_lang('/faq', cms_lang()), ENT_QUOTES)
          . '" style="display:inline-block;padding:9px 26px;border:1px solid #c7d2fe;border-radius:999px;color:#2563eb;background:#fff;font-weight:800;font-size:14px;text-decoration:none">查看全部问答 →</a></div>';
    return $out;
}

function tpl_doukai_home($vars, $tree, $arts) {
    cms_page_type('home');
    // v2026.09.30：落地页只服务「中文首页」。
    // 英文版 /en/ 不再渲染这份写死的中文营销文案（它不参与多语言，切了也不变，
    // 还会让搜索引擎把中文页当成英文页），改走通用模板 —— 得到一个真正可切换、有英文内容的站点首页。
    if (cms_lang() === 'en') return tpl_default_home($vars, $tree, $arts);
    $html = is_file(DOUKAI_PAGE) ? @file_get_contents(DOUKAI_PAGE) : '';
    if ($html === false || $html === '') {
        // 素材丢失时回退默认首页，保证不白屏
        return tpl_default_home($vars, $tree, $arts);
    }
    $news = tpl_doukai_news_html($arts);
    // v2026.11.14：CMS 问答插入「常见问题」板块最底部（page.html 的 <!-- DK_CMS_FAQ --> 标记处）。
    // 标记缺失（如 page.html 被官网同步流程改写）时静默跳过，不报错。
    $dkFaq = tpl_doukai_faq_html();
    if ($dkFaq !== '' && strpos($html, '<!-- DK_CMS_FAQ -->') !== false) {
        $html = str_replace('<!-- DK_CMS_FAQ -->', $dkFaq, $html);
    }
    // v2026.10.20：官网首页 TDK 由后台「搜索 / AI 优化 → 官网/教程页 TDK」控制。
    // 用占位标记 <!-- DK_TDK --> 整块替换，保证 title / description / keywords / favicon 连续四行输出（SEO 友好）。
    // 后台留空则用下方默认文案兜底。
    $__ht = trim((string)cms_setting('home_title', ''));
    $__hd = trim((string)cms_setting('home_desc', ''));
    $__hk = trim((string)cms_setting('home_kw', ''));
    $__fav = cms_favicon();
    if ($__fav === '') $__fav = 'https://22044679.s21i.faiusr.com/5/ABUIABAFGAAgpZ_G0wYohZD0nwQwIDgg.ico';
    $__htDef = '兜客AI·自动化内容运营平台 · 双模式（平台托管 / 自营）· 开箱即用或自接无限【官网】';
    $__hdDef = '兜客AI·自动化内容运营平台：默认平台托管模式，平台已内置多家主流大模型与图床（兜客图库），免配置开箱即用；输入买断版激活码即切换为自营模式，自接大模型与对象存储、配置可编辑、文章图片无限额度。支持23平台账号管理、AI拓词、知识库精准写作、批量生成、自动登录。';
    $__hkDef = 'AI写作,AI智能写作,批量发布,多平台发布,自媒体运营,内容运营,CMS站群,GEO优化,SEO优化,一键发布';
    $__hTitle = $__ht !== '' ? $__ht : $__htDef;
    $__hDesc  = $__hd !== '' ? $__hd : $__hdDef;
    $__hKw    = $__hk !== '' ? $__hk : $__hkDef;
    $dkCanon  = cms_url_for_lang(rtrim(cms_base_url(), '/') . '/', cms_lang());
    // v2026.12.01：SEO / AI 标记紧跟 TDK 输出（在大段 CSS 之前），让搜索引擎和 AI 优先读到关键信息
    $__tdk  = '<title>' . htmlspecialchars($__hTitle, ENT_QUOTES) . '</title>' . "\n"
            . '<meta name="description" content="' . htmlspecialchars($__hDesc, ENT_QUOTES) . '">' . "\n"
            . '<meta name="keywords" content="' . htmlspecialchars($__hKw, ENT_QUOTES) . '">' . "\n"
            . '<link rel="icon" href="' . htmlspecialchars($__fav, ENT_QUOTES) . '" type="image/x-icon">' . "\n"
            . '<link rel="canonical" href="' . htmlspecialchars($dkCanon, ENT_QUOTES) . '">' . "\n"
            . cms_hreflang_links($dkCanon);
    $__homeHv = [
        'page_title'       => $__hTitle,
        'title_plain'      => $__hTitle,
        'page_description' => $__hDesc,
        'page_keywords'    => $__hKw,
        'canonical'        => $dkCanon,
        'site_vars'        => $vars,
    ];
    $__oldCrumb = $GLOBALS['_dk_crumb'] ?? null;
    $GLOBALS['_dk_crumb'] = [['name' => cms_t('首页', 'Home'), 'url' => $dkCanon]];
    $__tdk .= "\n" . cms_head_extra($__homeHv) . cms_head_jsonld($__homeHv);
    if ($__oldCrumb === null) unset($GLOBALS['_dk_crumb']); else $GLOBALS['_dk_crumb'] = $__oldCrumb;
    $html = str_replace('<!-- DK_TDK -->', $__tdk, $html);
    // 在页脚前插入文章区块；若未来你自己改版，把区块挪到任意位置都行
    $html = str_replace('<footer>', $news . '<footer>', $html);
    // v2026.12.01：首页友情链接独立配置（后台「首页板块配置」，与全站友链表无关）
    $dkFlRaw = trim((string)cms_setting('home_friend_links', ''));
    if ($dkFlRaw !== '' && strpos($html, '</footer>') !== false) {
        $dkFlItems = '';
        foreach (preg_split('/\r\n|\r|\n/', $dkFlRaw) as $ln) {
            $ln = trim((string)$ln);
            if ($ln === '') continue;
            $pt = array_map('trim', explode('|', $ln, 2));
            if (count($pt) < 2 || $pt[0] === '' || $pt[1] === '') continue;
            $u = $pt[1];
            if (!preg_match('#^https?://#i', $u)) $u = 'https://' . $u;
            $dkFlItems .= '<a href="' . htmlspecialchars($u, ENT_QUOTES) . '" target="_blank" rel="noopener noreferrer">' . htmlspecialchars($pt[0], ENT_QUOTES) . '</a>';
        }
        if ($dkFlItems !== '') {
            $html = str_replace('</footer>', '<div class="dk-flinks"><span class="dk-flinks-t">友情链接：</span><span class="dk-flinks-l">' . $dkFlItems . '</span></div></footer>', $html);
        }
    }
    // 商业许可署名：首页页脚也必须保留，禁止去除。
    if (strpos($html, '</footer>') !== false) {
        $html = str_replace('</footer>', cms_footer_credit_html() . '</footer>', $html);
    }
    // v2026.09.29：多语言 —— <html lang> 按当前语言输出（英文模式为 en）。
    // 用宽容正则：线上 page.html 可能被官网同步流程改写（如带 style 属性或大小写不同），
    // 固定字符串 str_ireplace('＜html lang="zh-CN"＞') 匹配不到时英文模式的 lang 会漏改
    $html = preg_replace('/(<html[^>]*?)lang=["\']zh-CN["\']/i', '$1lang="' . cms_lang_attr() . '"', $html, 1);
    // v2026.09.30：落地页**不再注入「中文 / EN」切换按钮**。
    // 原因：这份落地页是写死的中文官网营销文案，点了切换按钮内容完全相同（纯误导）；
    // 且上面已让 /en/ 走通用模板，落地页只出现在中文首页，本就不需要切换入口。
    // 网站图标 favicon（全站统一，注入落地页 head）
    $ico = cms_favicon();
    if ($ico !== '' && stripos($html, 'rel="icon"') === false && stripos($html, '</head>') !== false) {
        $html = str_ireplace('</head>', '<link rel="icon" href="' . htmlspecialchars($ico, ENT_QUOTES) . '" type="image/x-icon"></head>', $html);
    }
    // 兜底：若 page.html 被外部同步改写成没有 <!-- DK_TDK --> 标记，整块 SEO 标记改在 </head> 前输出
    if (stripos($html, 'rel="canonical"') === false && stripos($html, '</head>') !== false) {
        $html = str_ireplace('</head>', $__tdk . '</head>', $html);
    }
    // 内容声明：悬浮固定在网页底部（随滚动常驻）
    $dkFoot = cms_disclaimer_bar();
    // v2026.09.29：站内链接一律新标签页打开（与 site.js 同款规则；落地页不加载 site.js，这里内联注入）
    $dkFoot .= "\n" . '<script>(function(){function dkNT(){var L=document.querySelectorAll("a[href]");for(var i=0;i<L.length;i++){var a=L[i],h=a.getAttribute("href")||"";if(h===""||h.charAt(0)==="#")continue;if(a.classList.contains("dk-lang"))continue;if(a.target)continue;if(/^https?:\\/\\//i.test(h)&&h.indexOf(location.hostname)===-1)continue;a.target="_blank";}}if(document.readyState==="loading"){document.addEventListener("DOMContentLoaded",dkNT);}else{dkNT();}})();</script>';
    if (strpos($html, '</body>') !== false) {
        $html = str_replace('</body>', "\n" . $dkFoot . "\n</body>", $html);
    } else {
        $html .= "\n" . $dkFoot;
    }
    // 落地页 logo 原指向根目录 /，改为当前目录 ./，避免离开 CMS
    $html = str_replace('href="/"', 'href="./"', $html);
    return $html;
}
