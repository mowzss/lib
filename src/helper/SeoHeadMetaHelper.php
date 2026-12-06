<?php
declare(strict_types=1);


namespace happy\admin\libs\helper;

use happy\admin\libs\Helper;

/**
 * SEO 头部元信息生成（Open Graph / Twitter / 字节跳动 / JSON-LD）
 *
 * 由 common.php 中的 seo_head_meta() 全局函数委托调用，
 * 模板通过 {:seo_head_meta(...)} 直接使用。
 */
class SeoHeadMetaHelper extends Helper
{
    /**
     * 渲染 SEO 头部元信息
     *
     * @param mixed  $info       当前页面实体（详情/栏目/工具配置）
     * @param mixed  $list       当前列表数据
     * @param mixed  $total      列表总数
     * @param mixed  $web_config 全站配置
     * @param string $type       输出类型：all|og|json_ld
     * @return string
     */
    public function render(mixed $info = [], mixed $list = [], mixed $total = 0, mixed $web_config = [], string $type = 'all'): string
    {
        $info = $this->toArray($info);
        $config = $this->toArray($web_config);
        $request = $this->app->request;

        $system = $this->toArray($config['system'] ?? []);
        $layer = $request->layer(true);
        $module = $this->toArray($config[$layer] ?? []);

        $siteName = trim((string)($system['site_name'] ?? ''));
        // 实体地址一律取自后台配置域名，协议按后台设置原样保留；仅去掉尾部斜杠避免拼接出 //
        $siteDomain = rtrim(trim((string)($system['site_domain'] ?? '')), '/');
        // OpenGraph 默认图优先取独立设置；留空时回退到方形 LOGO。
        // 注意用 ?: 而非 ??：配置项新增后值为空字符串，?? 不会触发回退会导致 og:image 缺失。
        $siteLogo = (string)($system['site_logo_image'] ?? '') ?: (string)($system['square_logo'] ?? '');
        $siteDescription = (string)($system['seo_description'] ?? '');
        // 页面地址只用后台域名 + 请求路径，避免把 CDN 回源的 http 域名写进结构化数据
        $pageUrl = $siteDomain . (string)$request->url();

        $title = trim((string)($info['seo_title'] ?? '')) ?: trim((string)($info['title'] ?? ''));
        if ($title === '') {
            $title = trim((string)($system['seo_title'] ?? '')) ?: $siteName;
        }

        $description = (string)($info['seo_description'] ?? '');
        if ($description === '') {
            $description = (string)($info['description'] ?? '');
        }
        if ($description === '') {
            $description = (string)($info['content'] ?? '');
        }
        if ($description === '') {
            $description = (string)($system['seo_description'] ?? ($module['seo_description'] ?? ''));
        }
        $description = get_word(del_html($description), 120);

        $image = (string)($info['image'] ?? '') ?: $siteLogo;

        $listItems = $this->buildListItems($list, $siteDomain);
        // GEO 扩展数据：FAQ / HowTo（与页面可见内容同源，由控制器写入 $info['_seo_faq'] / $info['_seo_howto']）
        $faqItems = $this->normalizeFaq($info['_seo_faq'] ?? []);
        $howto = $this->normalizeHowTo($info['_seo_howto'] ?? []);

        // 分页页标题补充"第N页"，与 <title> 保持一致
        $page = (int)$request->get('page', 1);
        if ($page > 1) {
            $title .= ' - 第' . $page . '页';
        }

        // 详情页判定：实体的 cid 表明它属于某个栏目；工具/栏目配置没有 cid
        // 工具页判定：实体来自 tools_content_1（含 node），且没有栏目关系
        $isTool = empty($info['column']) && !empty($info['node']);
        $isDetail = !empty($info['id']) && !empty($info['cid']) && !$isTool;
        // 频道首页等聚合页没有列表实体，由控制器显式声明为 collection
        $isCollection = strtolower(trim((string)($info['_seo_page_type'] ?? ''))) === 'collection';
        $isList = !$isDetail && !$isTool && (count($listItems) > 0 || $isCollection);

        $ogHtml = $this->buildOgHtml($info, $siteName, $title, $description, $pageUrl, $image, $isDetail);
        $jsonLdHtml = $this->buildJsonLdHtml(
            $info, $siteName, $siteDomain, $siteLogo, $siteDescription, $pageUrl,
            $title, $description, $image, $listItems, $total, $isDetail, $isList, $isTool,
            $faqItems, $howto
        );

        $type = strtolower($type);
        if ($type === 'og') {
            return $ogHtml;
        }
        if ($type === 'json_ld' || $type === 'jsonld') {
            return $jsonLdHtml;
        }

        return $ogHtml . $jsonLdHtml;
    }

    /**
     * 构建 Open Graph / Twitter / 字节跳动 meta 标签
     */
    private function buildOgHtml(array $info, string $siteName, string $title, string $description, string $pageUrl, string $image, bool $isDetail): string
    {
        $og = [
            'og:type' => $isDetail ? 'article' : 'website',
            'og:site_name' => $siteName,
            'og:title' => $title,
            'og:description' => $description,
            'og:url' => $pageUrl,
        ];
        if ($image !== '') {
            $og['og:image'] = $image;
        }
        if ($isDetail && !empty($info['create_time'])) {
            $og['article:published_time'] = $this->dateIso($info['create_time']);
        }

        $html = '';
        foreach ($og as $property => $content) {
            if ($content === '') {
                continue;
            }
            $html .= '<meta property="' . $this->escape($property) . '" content="' . $this->escape($content) . '"/>' . "\n";
        }
        foreach (['title' => $title, 'description' => $description, 'image' => $image] as $name => $content) {
            if ($content === '') {
                continue;
            }
            $html .= '<meta name="twitter:' . $this->escape($name) . '" content="' . $this->escape($content) . '"/>' . "\n";
        }
        $html .= '<meta name="twitter:card" content="summary_large_image"/>' . "\n";

        // 字节跳动搜索：详情页发布/更新时间
        if ($isDetail) {
            $published = $this->dateIso($info['create_time'] ?? '');
            if ($published !== '') {
                $html .= '<meta property="bytedance:published_time" content="' . $this->escape($published) . '"/>' . "\n";
                $dateModified = $this->dateIso($info['update_time'] ?? ($info['create_time'] ?? ''));
                $html .= '<meta property="bytedance:updated_time" content="' . $this->escape($dateModified !== '' ? $dateModified : $published) . '"/>' . "\n";
            }
        }

        return $html;
    }

    /**
     * 构建 JSON-LD 结构化数据脚本
     */
    private function buildJsonLdHtml(
        array $info, string $siteName, string $siteDomain, string $siteLogo, string $siteDescription, string $pageUrl,
        string $title, string $description, string $image, array $listItems, mixed $total,
        bool  $isDetail, bool $isList, bool $isTool = false,
        array $faqItems = [], array $howto = []
    ): string {
        $organization = [
            '@type' => 'Organization',
            '@id' => $siteDomain . '/#organization',
            'name' => $siteName,
            'url' => $siteDomain . '/',
        ];
        if ($siteLogo !== '') {
            $organization['logo'] = ['@type' => 'ImageObject', 'url' => $siteLogo];
        }

        $website = [
            '@type' => 'WebSite',
            '@id' => $siteDomain . '/#website',
            'url' => $siteDomain . '/',
            'name' => $siteName,
            'inLanguage' => 'zh-CN',
            'publisher' => ['@id' => $siteDomain . '/#organization'],
        ];
        if ($siteDescription !== '') {
            $website['description'] = $siteDescription;
        }
        if ($siteDomain !== '') {
            $website['potentialAction'] = [
                '@type' => 'SearchAction',
                'target' => [
                    '@type' => 'EntryPoint',
                    'urlTemplate' => $siteDomain . '/search.html?query={search_term_string}',
                ],
                'query-input' => 'required name=search_term_string',
            ];
        }

        $graph = [$organization, $website];

        $webPage = [
            '@type' => 'WebPage',
            '@id' => $pageUrl . '#webpage',
            'url' => $pageUrl,
            'name' => $title,
            'isPartOf' => ['@id' => $siteDomain . '/#website'],
            'inLanguage' => 'zh-CN',
        ];
        if ($description !== '') {
            $webPage['description'] = $description;
        }

        if ($isDetail) {
            $article = [
                '@type' => 'Article',
                '@id' => $pageUrl . '#article',
                'headline' => $title,
                'url' => $pageUrl,
                'mainEntityOfPage' => ['@type' => 'WebPage', '@id' => $pageUrl],
                'isPartOf' => ['@id' => $siteDomain . '/#website'],
            ];
            if ($description !== '') {
                $article['description'] = $description;
            }
            if ($image !== '') {
                $article['image'] = $image;
            }
            $published = $this->dateIso($info['create_time'] ?? '');
            if ($published !== '') {
                $article['datePublished'] = $published;
                $dateModified = $this->dateIso($info['update_time'] ?? ($info['create_time'] ?? ''));
                $article['dateModified'] = $dateModified !== '' ? $dateModified : $published;
            }
            $article['author'] = [
                '@type' => 'Person',
                'name' => (string)($info['author_name'] ?? '') ?: $siteName,
            ];
            $article['publisher'] = ['@id' => $siteDomain . '/#organization'];

            $crumbs = [
                ['@type' => 'ListItem', 'position' => 1, 'name' => $siteName ?: '首页', 'item' => $siteDomain . '/'],
            ];
            $column = $this->toArray($info['column'] ?? []);
            if (!empty($column['title']) && !empty($info['cid'])) {
                $crumbs[] = [
                    '@type' => 'ListItem',
                    'position' => 2,
                    'name' => (string)$column['title'],
                    'item' => $this->siteUrl(urls('columns/index', ['id' => $info['cid']], true, true), $siteDomain),
                ];
            }
            $crumbs[] = [
                '@type' => 'ListItem',
                'position' => count($crumbs) + 1,
                'name' => $title,
                'item' => $pageUrl,
            ];

            $graph[] = $article;
            $graph[] = [
                '@type' => 'BreadcrumbList',
                'itemListElement' => $crumbs,
            ];
        } elseif ($isTool) {
            // 工具/计算器页：WebApplication，而非 Article
            $graph[] = $webPage;
            $application = [
                '@type' => 'WebApplication',
                '@id' => $pageUrl . '#application',
                'name' => $title,
                'url' => $pageUrl,
                'isPartOf' => ['@id' => $siteDomain . '/#website'],
                'applicationCategory' => 'UtilitiesApplication',
                'operatingSystem' => 'All',
                'inLanguage' => 'zh-CN',
                'offers' => [
                    '@type' => 'Offer',
                    'price' => '0',
                    'priceCurrency' => 'CNY',
                ],
            ];
            if ($description !== '') {
                $application['description'] = $description;
            }
            if ($image !== '') {
                $application['image'] = $image;
            }
            $graph[] = $application;
            // 面包屑：默认 首页 → 工具页 两级；控制器可通过 $info['_seo_crumbs']
            // 提供完整层级（如 首页 → 实用工具 → 工具名），与页面可见面包屑保持一致
            $toolCrumbs = $this->normalizeCrumbs(
                $info['_seo_crumbs'] ?? [],
                $siteName, $siteDomain, $title, $pageUrl,
                [
                    ['name' => $siteName ?: '首页', 'item' => $siteDomain . '/'],
                    ['name' => $title, 'item' => $pageUrl],
                ]
            );
            $graph[] = [
                '@type' => 'BreadcrumbList',
                'itemListElement' => $toolCrumbs,
            ];
        } elseif ($isList) {
            $graph[] = $webPage;
            $graph[] = [
                '@type' => 'CollectionPage',
                '@id' => $pageUrl . '#collection',
                'url' => $pageUrl,
                'name' => $title,
                'isPartOf' => ['@id' => $siteDomain . '/#website'],
                'inLanguage' => 'zh-CN',
            ];
            // 聚合频道没有列表实体时只输出 CollectionPage，避免空 ItemList
            if (!empty($listItems)) {
                $graph[] = [
                    '@type' => 'ItemList',
                    'itemListElement' => $listItems,
                    'numberOfItems' => (int)$total > 0 ? (int)$total : count($listItems),
                ];
            }
            // 面包屑优先使用页面可见标题，与模板 page_map 层级保持一致
            $crumbName = trim((string)($info['title'] ?? '')) ?: $title;
            $graph[] = [
                '@type' => 'BreadcrumbList',
                'itemListElement' => [
                    ['@type' => 'ListItem', 'position' => 1, 'name' => $siteName ?: '首页', 'item' => $siteDomain . '/'],
                    ['@type' => 'ListItem', 'position' => 2, 'name' => $crumbName, 'item' => $pageUrl],
                ],
            ];
        } else {
            $graph[] = $webPage;
        }

        // GEO 扩展节点：FAQPage / HowTo（仅在控制器提供了对应数据时输出）
        $faqNode = $this->buildFaqNode($faqItems, $pageUrl);
        if ($faqNode !== []) {
            $graph[] = $faqNode;
        }
        $howtoNode = $this->buildHowToNode($howto, $pageUrl, $title, $image);
        if ($howtoNode !== []) {
            $graph[] = $howtoNode;
        }

        $json = json_encode(
            ['@context' => 'https://schema.org', '@graph' => $graph],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );

        return $json === false
            ? ''
            : '<script type="application/ld+json">' . $json . '</script>' . "\n";
    }

    /**
     * 规范化 FAQ 数据：[['question' => '', 'answer' => ''], ...]
     * 过滤空项并转为纯文本，保证与页面可见内容同源
     */
    private function normalizeFaq(mixed $faq): array
    {
        $items = [];
        foreach ($this->toArray($faq) as $row) {
            $row = $this->toArray($row);
            $question = trim((string)($row['question'] ?? ''));
            $answer = trim((string)($row['answer'] ?? ''));
            if ($question === '' || $answer === '') {
                continue;
            }
            $items[] = [
                'question' => get_word(del_html($question), 200),
                'answer' => get_word(del_html($answer), 500),
            ];
        }
        return $items;
    }

    /**
     * 规范化 HowTo 数据：['name' => '', 'description' => '', 'steps' => [['name' => '', 'text' => ''], ...]]
     */
    private function normalizeHowTo(mixed $howto): array
    {
        $howto = $this->toArray($howto);
        $steps = [];
        foreach ($this->toArray($howto['steps'] ?? []) as $row) {
            $row = $this->toArray($row);
            $name = trim((string)($row['name'] ?? ''));
            $text = trim((string)($row['text'] ?? ''));
            if ($name === '' || $text === '') {
                continue;
            }
            $steps[] = [
                'name' => get_word(del_html($name), 100),
                'text' => get_word(del_html($text), 300),
            ];
        }
        if (count($steps) === 0) {
            return [];
        }
        return [
            'name' => trim((string)($howto['name'] ?? '')),
            'description' => get_word(del_html(trim((string)($howto['description'] ?? ''))), 120),
            'steps' => $steps,
        ];
    }

    /**
     * 规范化面包屑层级：[['name' => '', 'item' => ''], ...]
     * 空配置时回退到默认层级
     */
    private function normalizeCrumbs(mixed $crumbs, string $siteName, string $siteDomain, string $title, string $pageUrl, array $fallback): array
    {
        $items = [];
        foreach ($this->toArray($crumbs) as $row) {
            $row = $this->toArray($row);
            $name = trim((string)($row['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $items[] = [
                'name' => $name,
                'item' => $this->absoluteUrl(trim((string)($row['item'] ?? '')), $siteDomain),
            ];
        }
        if (count($items) < 2) {
            return array_map(fn(array $item, int $index) => [
                '@type' => 'ListItem',
                'position' => $index + 1,
                'name' => $item['name'],
                'item' => $item['item'],
            ], $fallback, array_keys($fallback));
        }
        // 末项缺 URL 时回退为当前页地址
        $last = count($items) - 1;
        if ($items[$last]['item'] === '') {
            $items[$last]['item'] = $pageUrl;
        }
        return array_map(fn(array $item, int $index) => [
            '@type' => 'ListItem',
            'position' => $index + 1,
            'name' => $item['name'],
            'item' => $item['item'],
        ], $items, array_keys($items));
    }

    /**
     * 构建 FAQPage 节点（GEO：AI 搜索高频引用形式）
     */
    private function buildFaqNode(array $faqItems, string $pageUrl): array
    {
        if (count($faqItems) === 0) {
            return [];
        }
        $mainEntity = [];
        foreach ($faqItems as $item) {
            $mainEntity[] = [
                '@type' => 'Question',
                'name' => $item['question'],
                'acceptedAnswer' => [
                    '@type' => 'Answer',
                    'text' => $item['answer'],
                ],
            ];
        }
        return [
            '@type' => 'FAQPage',
            '@id' => $pageUrl . '#faq',
            'url' => $pageUrl,
            'inLanguage' => 'zh-CN',
            'mainEntity' => $mainEntity,
        ];
    }

    /**
     * 构建 HowTo 节点（GEO：工具类操作步骤，与页面「使用步骤」区块同源）
     */
    private function buildHowToNode(array $howto, string $pageUrl, string $title, string $image): array
    {
        if (empty($howto['steps'])) {
            return [];
        }
        $name = trim((string)($howto['name'] ?? '')) ?: $title;
        $node = [
            '@type' => 'HowTo',
            '@id' => $pageUrl . '#howto',
            'name' => $name,
            'inLanguage' => 'zh-CN',
        ];
        if (!empty($howto['description'])) {
            $node['description'] = $howto['description'];
        }
        if ($image !== '') {
            $node['image'] = $image;
        }
        $steps = [];
        foreach ($howto['steps'] as $index => $step) {
            $steps[] = [
                '@type' => 'HowToStep',
                'position' => $index + 1,
                'name' => $step['name'],
                'text' => $step['text'],
                'url' => $pageUrl . '#step-' . ($index + 1),
            ];
        }
        $node['step'] = $steps;
        return $node;
    }

    /**
     * 构建 ItemList 列表项
     */
    private function buildListItems(mixed $list, string $siteDomain): array
    {
        $items = [];
        foreach ($this->flattenListRows($list) as $row) {
            $name = trim((string)($row['title'] ?? ($row['name'] ?? '')));
            $itemUrl = $this->absoluteUrl(trim((string)($row['url'] ?? '')), $siteDomain);
            if ($name === '' || $itemUrl === '') {
                continue;
            }
            $items[] = [
                '@type' => 'ListItem',
                'position' => count($items) + 1,
                'name' => $name,
                'url' => $itemUrl,
            ];
        }
        return $items;
    }

    /**
     * 展平列表数据（兼容按月分组的结构）
     */
    private function flattenListRows(mixed $list): array
    {
        $rows = [];
        if (!is_iterable($list)) {
            return $rows;
        }
        foreach ($list as $row) {
            $row = $this->toArray($row);
            if (is_iterable($row['items'] ?? null)) {
                array_push($rows, ...$this->flattenListRows($row['items']));
                continue;
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * 混合值转数组
     */
    private function toArray(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (is_object($value)) {
            if (method_exists($value, 'toArray')) {
                return (array)$value->toArray();
            }
            if ($value instanceof \Traversable) {
                return iterator_to_array($value);
            }
            return (array)$value;
        }
        return [];
    }

    /**
     * HTML 属性转义
     */
    private function escape(mixed $value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }

    /**
     * 日期转 ISO 8601
     */
    private function dateIso(mixed $value): string
    {
        if (empty($value)) {
            return '';
        }
        $timestamp = is_numeric($value) ? (int)$value : strtotime((string)$value);
        return $timestamp ? date('c', $timestamp) : '';
    }

    /**
     * 把任意站内 URL 统一改写到后台配置域名（https）
     */
    private function siteUrl(string $value, string $domain): string
    {
        if ($value === '' || $domain === '') {
            return $value;
        }
        if (preg_match('#^https?://#i', $value)) {
            $parts = parse_url($value);
            $path = (string)($parts['path'] ?? '/');
            return $domain . $path . (isset($parts['query']) ? '?' . $parts['query'] : '');
        }
        return $domain . '/' . ltrim($value, '/');
    }

    /**
     * 相对 URL 补全为绝对 URL
     */
    private function absoluteUrl(string $value, string $domain): string
    {
        if ($value === '' || preg_match('#^https?://#i', $value)) {
            return $value;
        }
        return $domain . '/' . ltrim($value, '/');
    }


}
