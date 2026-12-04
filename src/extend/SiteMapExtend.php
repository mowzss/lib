<?php
declare(strict_types=1);

namespace happy\admin\libs\extend;

use RuntimeException;

class SiteMapExtend
{
    private array $items = [];
    private array $config = [];
    
    public function __construct(array $config = [])
    {
        $this->config = array_merge([
            'path' => './',
            'pathurl' => request()->domain(), // 注意：CLI下request()可能为空，建议在Command中显式传入
            'title' => '网站地图',
            'tpl_path' => __DIR__ . '/tpl/',
        ], $config);
        
        if (!is_dir($this->config['path'])) {
            if (!mkdir($this->config['path'], 0755, true) && !is_dir($this->config['path'])) {
                throw new RuntimeException("Sitemap目录创建失败: {$this->config['path']}");
            }
        }
    }

    /** sitemap 协议允许的 changefreq 取值 */
    private const CHANGEFREQ_VALUES = ['always', 'hourly', 'daily', 'weekly', 'monthly', 'yearly', 'never'];

    /**
     * 添加节点
     * @param string $url 页面地址
     * @param string|int|null $lastmod 最后修改时间（ISO8601 / Y-m-d / Unix 时间戳）
     * @param string|null $changefreq 更新频率，协议取值之一
     * @param string|float|null $priority 优先级 0.0—1.0
     */
    public function addItem(string $url, string|int|null $lastmod = null, ?string $changefreq = null, string|float|null $priority = null): void
    {
        $this->items[] = [
            'url' => $url,
            'lastmod' => $this->normalizeLastmod($lastmod),
            'changefreq' => $this->normalizeChangefreq($changefreq),
            'priority' => $this->normalizePriority($priority),
        ];
    }

    /**
     * 最后修改时间：空值回退到当天，时间戳转为 Y-m-d
     */
    private function normalizeLastmod(string|int|null $lastmod): string
    {
        if (is_int($lastmod) && $lastmod > 0) {
            return date('Y-m-d', $lastmod);
        }
        $lastmod = trim((string)$lastmod);
        if ($lastmod === '') {
            return date('Y-m-d');
        }
        if (ctype_digit($lastmod) && (int)$lastmod > 0) {
            return date('Y-m-d', (int)$lastmod);
        }
        return $lastmod;
    }

    /**
     * changefreq 必须落在协议枚举内，否则使用 weekly
     */
    private function normalizeChangefreq(?string $changefreq): string
    {
        $changefreq = strtolower(trim((string)$changefreq));
        return in_array($changefreq, self::CHANGEFREQ_VALUES, true) ? $changefreq : 'weekly';
    }

    /**
     * priority 限制在 0.0—1.0，保留一位小数
     */
    private function normalizePriority(string|float|null $priority): string
    {
        if ($priority === null || $priority === '') {
            return '0.5';
        }
        $value = (float)$priority;
        if ($value < 0) {
            $value = 0;
        }
        if ($value > 1) {
            $value = 1;
        }
        return number_format($value, 1, '.', '');
    }
    
    /**
     * 生成文件并返回访问URL
     * @throws RuntimeException
     */
    public function generated(string $type, string $name = 'sitemap'): string
    {
        if (empty($this->items)) {
            throw new RuntimeException('Sitemap生成失败：未添加任何数据 (addItem)');
        }
        if (empty($this->config['path'])) {
            throw new RuntimeException('Sitemap生成失败：未设置文件存放路径');
        }
        
        $functionType = 'handle' . ucfirst($type);
        if (!method_exists($this, $functionType)) {
            throw new RuntimeException("不支持的Sitemap类型: {$type}");
        }
        
        // 【修复】移除内部的 array_chunk，分片逻辑应由 Command 层控制
        // 避免 Command 已经按 5000 条分片后，这里又意外触发二次分片导致文件名错乱
        $data = $this->$functionType($this->items);
        
        $fileName = $name . '.' . $type;
        $this->saveFile($fileName, $data);
        
        // 清空当前实例的数据，防止复用实例时数据污染
        $this->items = [];
        
        return rtrim($this->config['pathurl'], '/') . '/' . $fileName;
    }
    
    private function saveFile(string $fileName, string $data): void
    {
        $filePath = rtrim($this->config['path'], DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $fileName;
        
        // 使用 file_put_contents 替代 fopen/fwrite，更原子化且不易出错
        $result = file_put_contents($filePath, $data, LOCK_EX);
        if ($result === false) {
            throw new RuntimeException("Sitemap文件写入失败: {$filePath}");
        }
    }

    /**
     * 获取命令使用的 Web 根目录。
     * wap 模式且存在 m_public 时使用 m_public，否则回退 public，保证无移动目录的站点不受影响。
     */
    public static function getPublicRoot(string $appRoot, string $domainType): string
    {
        $appRoot = rtrim($appRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if ($domainType === 'wap') {
            $mobileRoot = $appRoot . 'm_public' . DIRECTORY_SEPARATOR;
            if (is_dir($mobileRoot)) {
                return $mobileRoot;
            }
        }
        return $appRoot . 'public' . DIRECTORY_SEPARATOR;
    }

    /**
     * wap 模式是否真正落到 m_public（用于决定是否给目录加 _m 后缀）
     */
    public static function hasMobileRoot(string $appRoot, string $domainType): bool
    {
        return $domainType === 'wap' && is_dir(rtrim($appRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'm_public');
    }

    /**
     * 获取当前已添加的条目数
     */
    public function count(): int
    {
        return count($this->items);
    }
    
    // ==================== 格式处理器 ====================
    
    private function handleXml(array $arr): string
    {
        $templatePath = $this->config['tpl_path'] . 'xml.tpl';
        if (!file_exists($templatePath)) {
            throw new RuntimeException("XML模板文件不存在: {$templatePath}");
        }
        
        return strtr(file_get_contents($templatePath), [
            '{{items}}' => $this->generateXmlItems($arr),
        ]);
    }
    
    private function generateXmlItems(array $arr): string
    {
        $xml = '';
        foreach ($arr as $item) {
            $xml .= "\t\t<url>\n";
            $xml .= "\t\t\t<loc>" . htmlspecialchars($item['url'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</loc>\n";
            $xml .= "\t\t\t<lastmod>" . htmlspecialchars((string)$item['lastmod'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</lastmod>\n";
            $xml .= "\t\t\t<changefreq>" . htmlspecialchars((string)$item['changefreq'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</changefreq>\n";
            $xml .= "\t\t\t<priority>" . htmlspecialchars((string)$item['priority'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</priority>\n";
            $xml .= "\t\t</url>\n";
        }
        return $xml;
    }
    
    private function handleTxt(array $arr): string
    {
        $lines = array_column($arr, 'url');
        return implode("\n", $lines) . "\n";
    }
    
    private function handleHtml(array $arr): string
    {
        $templatePath = $this->config['tpl_path'] . 'html.tpl';
        if (!file_exists($templatePath)) {
            throw new RuntimeException("HTML模板文件不存在: {$templatePath}");
        }
        
        return strtr(file_get_contents($templatePath), [
            '{{title}}' => htmlspecialchars($this->config['title'], ENT_QUOTES, 'UTF-8'),
            '{{items}}' => $this->generateHtmlItems($arr),
        ]);
    }
    
    private function generateHtmlItems(array $arr): string
    {
        $html = '';
        foreach ($arr as $item) {
            $safeUrl = htmlspecialchars($item['url'], ENT_QUOTES, 'UTF-8');
            $html .= "<a href=\"{$safeUrl}\">{$safeUrl}</a>\n";
        }
        return $html;
    }
}
