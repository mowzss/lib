<?php
declare(strict_types=1);


namespace happy\admin\libs\forms\field;

use happy\admin\libs\forms\FormFieldRenderer;
use happy\admin\libs\forms\OptionResolver;
use happy\admin\libs\forms\RendererInterface;

/**
 * JSON 分组字段
 *
 * 用于把一组子字段（如 ICP 备案：备案号 / 主办单位 / 主体类型 / 网站名称 / 审核时间）
 * 合并保存到同一个文本列中，存储格式为 JSON 字符串。
 *
 * 子字段序列化与同步逻辑统一在 layui_exts/forms/formsBuild.js 中处理。
 *
 * 表单参数（字段管理 → 表单参数，JSON）：
 * {
 *   "fields": [
 *     {"name": "number",   "label": "备案号",   "type": "text",  "width": 6, "placeholder": "如：粤ICP备12345678号-1"},
 *     {"name": "company",  "label": "主办单位", "type": "text",  "width": 6},
 *     {"name": "type",     "label": "主体类型", "type": "select","width": 4, "options": ["企业", "个人", "政府机关", "事业单位", "社会团体"]},
 *     {"name": "site_name","label": "网站名称", "type": "text",  "width": 4},
 *     {"name": "time",     "label": "审核时间", "type": "date",  "width": 4}
 *   ],
 *   "columns": 3
 * }
 *
 * 支持子字段类型：text / textarea / number / select / date / switchs
 */
class Json extends FormFieldRenderer implements RendererInterface
{
    /**
     * 默认配置
     * @var array
     */
    protected array $defaults = [
        'fields' => [],
        'columns' => 3,
    ];

    /**
     * 允许的子字段类型
     * @var array
     */
    protected array $subTypes = ['text', 'textarea', 'number', 'select', 'date', 'switchs'];

    /**
     * 渲染表单
     * @param string $name
     * @param string $label
     * @param mixed $value
     * @param mixed $option
     * @param bool $required
     * @param mixed $disabled
     * @param mixed $extra
     * @return string
     */
    public function render(string $name, string $label, mixed $value, mixed $option, bool $required, mixed $disabled, mixed $extra): string
    {
        $config = $this->resolveConfig($option, $extra);
        $data = $this->decodeValue($value);

        return $this->fetch('json', [
            'name' => $name,
            'fields' => $this->normalizeFields($config, $data, (bool)$disabled),
            'value' => $this->encodeValue($value),
        ]);
    }

    /**
     * 归一化子字段配置，供模板直接渲染
     * @param array $config
     * @param array $data 当前值
     * @param bool $disabled
     * @return array
     */
    protected function normalizeFields(array $config, array $data, bool $disabled): array
    {
        $columns = max(1, min(4, (int)$config['columns']));
        $defaultWidth = max(1, min(12, (int)floor(12 / $columns)));
        $list = [];

        foreach ($config['fields'] as $sub) {
            if (!is_array($sub) || empty($sub['name'])) {
                continue;
            }
            $name = (string)$sub['name'];
            $type = strtolower((string)($sub['type'] ?? 'text'));
            if (!in_array($type, $this->subTypes, true)) {
                $type = 'text';
            }
            $current = $data[$name] ?? ($sub['default'] ?? '');
            $current = is_scalar($current) ? (string)$current : '';

            $list[] = [
                'name' => $name,
                'type' => $type,
                'label' => (string)($sub['label'] ?? $name),
                'required' => !empty($sub['required']) ? 1 : 0,
                'placeholder' => (string)($sub['placeholder'] ?? ''),
                'value' => $current,
                'width' => max(1, min(12, (int)($sub['width'] ?? $defaultWidth))),
                'rows' => max(1, (int)($sub['rows'] ?? 2)),
                'options' => $type === 'select' ? $this->resolveOptions($sub['options'] ?? []) : [],
                'help' => (string)($sub['help'] ?? ''),
                'extra' => (string)($sub['extra'] ?? ''),
                'disabled' => $disabled ? 'disabled' : '',
            ];
        }
        return $list;
    }

    /**
     * 解析下拉子字段选项，纯文本列表的值即文本
     * @param mixed $options
     * @return array
     */
    protected function resolveOptions(mixed $options): array
    {
        if (is_array($options) && $options !== [] && array_is_list($options) && !is_array($options[0])) {
            $map = [];
            foreach ($options as $option) {
                if (is_scalar($option)) {
                    $map[(string)$option] = (string)$option;
                }
            }
            return $map;
        }
        return OptionResolver::resolveKeyValue($options);
    }

    /**
     * 解析字段配置
     * @param mixed $option
     * @param mixed $extra
     * @return array
     */
    protected function resolveConfig(mixed $option, mixed $extra): array
    {
        $config = [];
        if (is_array($option)) {
            $config = $option;
        } elseif (is_string($option) && trim($option) !== '') {
            $decoded = json_decode(trim($option), true);
            if (is_array($decoded)) {
                $config = $decoded;
            }
        }
        if (is_array($extra)) {
            if (isset($extra['json']) && is_array($extra['json'])) {
                $config = array_merge($config, $extra['json']);
            }
            foreach (array_keys($this->defaults) as $key) {
                if (!isset($config[$key]) && isset($extra[$key])) {
                    $config[$key] = $extra[$key];
                }
            }
        }
        $config = array_merge($this->defaults, $config);
        $config['fields'] = is_array($config['fields']) ? array_values($config['fields']) : [];
        $config['columns'] = max(1, min(4, (int)$config['columns']));
        return $config;
    }

    /**
     * 解析当前值（数组或 JSON 字符串）
     * @param mixed $value
     * @return array
     */
    protected function decodeValue(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (is_string($value)) {
            $trim = trim($value);
            if ($trim === '') {
                return [];
            }
            $decoded = json_decode($trim, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return [];
    }

    /**
     * 编码为存储值（空数据返回空字符串，避免写入 "{}" 影响判空）
     * @param mixed $value
     * @return string
     */
    protected function encodeValue(mixed $value): string
    {
        $data = $this->decodeValue($value);
        if ($data === []) {
            return '';
        }
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
