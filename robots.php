<?php
// 动态 robots.txt
// v2026.09.19：分站（子域 / 路径式）输出各自的 sitemap 地址，便于各分站分别被收录
require_once __DIR__ . '/lib.php';
header('Content-Type: text/plain; charset=utf-8');
// v2026.09.23：屏蔽海外 AI 爬虫（Amazon AI 等抓取量过大）——只允许国内 AI 抓取。
// 守 robots 协议的爬虫会自觉不再抓取；不守协议的由 lib.php 的 UA 403 拦截兜底。
$dkForeignAiBots = [
    'Amazonbot',            // Amazon AI
    'GPTBot', 'OAI-SearchBot', 'ChatGPT-User',   // OpenAI / ChatGPT
    'ClaudeBot', 'Claude-Web', 'anthropic-ai',   // Claude
    'PerplexityBot', 'Perplexity-User',          // Perplexity
    'CCBot',                // Common Crawl
    'meta-externalagent', 'FacebookBot',         // Meta AI
    'YouBot', 'cohere-ai', 'Diffbot', 'ImagesiftBot',
    'Applebot-Extended',    // Apple 智能
    'Google-Extended',      // Google Gemini（训练数据控制）
];
foreach ($dkForeignAiBots as $dkb) {
    echo "User-agent: " . $dkb . "\nDisallow: /\n\n";
}
echo "User-agent: *\n";
// 2026-12-10：只保留「不希望被收录的公开路径」（搜索结果页），不再公示后台/接口路径。
// robots 里列 /api.php /admin.php /sql/ 等等于给扫描器发目录清单；真正的防护交给
// .htaccess 的 403（config.php / runtime/ / *.bak / *.sql 等）与 lib.php 的 UA 拦截。
echo "Disallow: /search/\n";
echo "Disallow: /?s=\n";
echo "Disallow: /*?s=\n";
echo "Crawl-delay: 5\n";
echo "Allow: /\n";
// 分站（子域 / 绑定域名 / 路径式 /{slug}/robots.txt）→ 指向该分站自己的 sitemap
$site = cms_site_by_host();
if (!$site && !empty($_GET['site'])) $site = cms_site_by_slug((string)$_GET['site']);
if ($site) {
    echo 'Sitemap: ' . cms_seo_file_url('sitemap.xml', $site) . "\n";
} else {
    echo 'Sitemap: ' . rtrim(CMS_BASE_URL, '/') . "/sitemap.xml\n";
    echo "# 每个分站也有独立 sitemap：/{分站路径名}/sitemap.xml\n";
}
