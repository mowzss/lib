<?php
declare(strict_types=1);


namespace happy\admin\libs\forms;

use think\facade\Log;
use think\facade\View;
use happy\admin\libs\Helper;
use happy\admin\libs\forms\field\Text;

class FormFieldRenderer
{
    private static array $renderers = [];
    
    /**
     * 渲染表单字段
     * @param array $field
     * @return string
     */
    public function renderField(array $field = []): string
    {
        
        $type = $field['type'] ?? 'text';
        $name = $field['name'] ?? '';
        $label = $field['label'] ?? '';
        $value = $field['value'] ?? $field['default_value'] ?? '';
        $option = $field['options'] ?? [];
        $required = $field['required'] ?? false;
        $ext = $field['ext'] ?? [];
        $disabled = $field['disabled'] ?? false;
        if (is_string($ext)) {
            $ext = FormatFieldOption::strToArray($ext, true);
        }
        try {
            return self::create($type)->render($name, $label, $value, $option, (bool)$required, (bool)$disabled, $ext);
        } catch (\Exception $e) {
            // 记录错误日志并返回空字符串或默认渲染
            Log::error("Error rendering field: " . $e->getMessage());
            return '';
        }
    }
    
    /**
     * 创建渲染器实例
     * @param string $type
     * @return mixed
     */
    protected static function create(string $type): mixed
    {
        // 初始化表单字段渲染器
        self::initRenderers();
        $class = self::$renderers[$type] ?? Text::class; // 默认为文本输入框
        return new $class();
    }
    
    /**
     * 初始化渲染器映射
     */
    public static function initRenderers(): void
    {
        // 从配置文件中加载表单字段类型
        $formConfig = FormFieldConfig::get();
        // 动态生成渲染器映射
        foreach ($formConfig as $type => $label) {
            // 假设渲染器类名与字段类型相同，并位于 `Mowzs\Libs\forms\field` 命名空间下
            $className = 'happy\\admin\\libs\\forms\\field\\' . ucfirst($type);
            // 检查类是否存在
            if (class_exists($className)) {
                self::$renderers[$type] = $className;
            } else {
                // 如果类不存在，记录日志或使用默认的 Text 渲染器
                Log::warning("Renderer class not found for type: {$type}");
                self::$renderers[$type] = Text::class;
            }
        }
    }
    
    /**
     * 渲染模板
     * @param string $template
     * @param array $vars
     * @return string
     */
    protected function fetch(string $template = '', array $vars = []): string
    {
        $template = 'field/' . $template;
        $app = Helper::instance()->app;
        // 移动端主题（wap_default）通常只覆盖少量字段模板，其余回退到 default，
        // 避免为一套表单复制全部 field 模板。
        $viewPath = (string)$app->config->get('view.view_path', '');
        if ($viewPath && $this->isSubTheme($viewPath)) {
            $custom = rtrim($viewPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $template . '.html';
            if (!is_file($custom)) {
                $defaultPath = dirname(rtrim($viewPath, DIRECTORY_SEPARATOR)) . DIRECTORY_SEPARATOR . 'default' . DIRECTORY_SEPARATOR;
                if (is_file($defaultPath . $template . '.html')) {
                    View::config(['view_path' => $defaultPath]);
                    $app->config->set(['view_path' => $defaultPath], 'view');
                    try {
                        return View::fetch($template, $vars);
                    } finally {
                        View::config(['view_path' => $viewPath]);
                        $app->config->set(['view_path' => $viewPath], 'view');
                    }
                }
            }
        }
        return View::fetch($template, $vars);
    }

    /**
     * 当前主题是否为 forms_style 下的子主题（如 wap_default），需要字段模板回退
     */
    protected function isSubTheme(string $viewPath): bool
    {
        $normalized = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $viewPath);
        $segment = DIRECTORY_SEPARATOR . 'forms_style' . DIRECTORY_SEPARATOR;
        $pos = strpos($normalized, $segment);
        if ($pos === false) {
            return false;
        }
        $rest = substr($normalized, $pos + strlen($segment));
        $theme = trim(strtok($rest, DIRECTORY_SEPARATOR));
        return $theme !== '' && $theme !== 'default';
    }
}
