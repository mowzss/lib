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
 * 表单参数（字段管理 → 表单参数，JSON）：
 * {
 *   "fields": [
 *     {"name": "number",   "label": "备案号",   "type": "text",  "width": 6, "placeholder": "如：粤ICP备12345678号-1"},
 *     {"name": "company",  "label": "主办单位", "type": "text",  "width": 6},
 *     {"name": "type",     "label": "主体类型", "type": "select","width": 4, "options": ["企业", "个人", "政府机关", "事业单位", "社会团体"]},
 *     {"name": "site_name","label": "网站名称", "type": "text",  "width": 4},
 *     {"name": "time",     "label": "审核时间", "type": "date",  "width": 4}
 *   ],
 *   "columns": 3,
 *   "separator": ""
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
        'empty' => '',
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
        if ($config['fields'] === []) {
            return '<span class="layui-badge layui-bg-orange">JSON 字段未配置子字段（表单参数 fields）</span>'
                . '<input type="hidden" name="' . htmlspecialchars($name) . '" value="' . htmlspecialchars($this->encodeValue($value)) . '">';
        }

        $data = $this->decodeValue($value);
        $columns = max(1, min(4, (int)$config['columns']));
        $domId = 'json-' . preg_replace('/[^A-Za-z0-9_\-]/', '-', $name);

        $html = '<div class="happy-json-group" id="' . $domId . '" data-name="' . htmlspecialchars($name) . '">';
        $html .= '<div class="layui-row layui-col-space10">';
        foreach ($config['fields'] as $sub) {
            if (!is_array($sub) || empty($sub['name'])) {
                continue;
            }
            $subName = (string)$sub['name'];
            $width = max(1, min(12, (int)($sub['width'] ?? (int)floor(12 / $columns))));
            $subValue = $data[$subName] ?? ($sub['default'] ?? '');
            $html .= '<div class="layui-col-md' . $width . '">';
            $html .= $this->renderSub($sub, $subName, $subValue, (bool)$disabled);
            $html .= '</div>';
        }
        $html .= '</div>';
        $html .= '<input type="hidden" name="' . htmlspecialchars($name) . '" value="' . htmlspecialchars($this->encodeValue($data)) . '">';
        $html .= '</div>';
        $html .= $this->renderScript($domId);
        return $html;
    }

    /**
     * 渲染单个子字段
     * @param array $sub
     * @param string $subName
     * @param mixed $value
     * @param bool $disabled
     * @return string
     */
    protected function renderSub(array $sub, string $subName, mixed $value, bool $disabled): string
    {
        $type = strtolower((string)($sub['type'] ?? 'text'));
        if (!in_array($type, $this->subTypes, true)) {
            $type = 'text';
        }
        $title = (string)($sub['label'] ?? $subName);
        $required = !empty($sub['required']) ? ' <span style="color:#f56c6c">*</span>' : '';
        $placeholder = $this->e((string)($sub['placeholder'] ?? ''));
        $extra = $this->e((string)($sub['extra'] ?? ''));
        $disabledHtml = $disabled ? ' disabled' : '';
        $val = is_array($value) ? '' : (string)$value;
        $help = (string)($sub['help'] ?? '');

        $html = '<div style="margin-bottom:6px;">';
        $html .= '<div style="font-size:12px;line-height:20px;color:#5f5f5f;margin-bottom:4px;">' . $this->e($title) . $required . '</div>';

        switch ($type) {
            case 'textarea':
                $html .= '<textarea class="layui-input" rows="' . max(1, (int)($sub['rows'] ?? 2)) . '" data-json-key="' . $this->e($subName) . '"'
                    . ' placeholder="' . $placeholder . '"' . $disabledHtml . ' style="height:auto;padding:6px 8px;">' . $this->e($val) . '</textarea>';
                break;
            case 'number':
                $html .= '<input type="number" class="layui-input" data-json-key="' . $this->e($subName) . '" value="' . $this->e($val) . '"'
                    . ' placeholder="' . $placeholder . '"' . $disabledHtml . '>';
                break;
            case 'select':
                $options = $sub['options'] ?? [];
                // ["企业","个人"] 这类纯文本列表：值即文本，避免被解析成 0/1/2 下标
                if (is_array($options) && $options !== [] && array_is_list($options) && !is_array($options[0])) {
                    $map = [];
                    foreach ($options as $option) {
                        if (is_scalar($option)) {
                            $map[(string)$option] = (string)$option;
                        }
                    }
                    $options = $map;
                } else {
                    $options = OptionResolver::resolveKeyValue($options);
                }
                $html .= '<select class="layui-input" data-json-key="' . $this->e($subName) . '"' . $disabledHtml . ' style="height:38px;">';
                $html .= '<option value="">' . ($placeholder !== '' ? $placeholder : '请选择') . '</option>';
                foreach ($options as $key => $text) {
                    $selected = (string)$key === $val ? ' selected' : '';
                    $html .= '<option value="' . $this->e((string)$key) . '"' . $selected . '>' . $this->e((string)$text) . '</option>';
                }
                $html .= '</select>';
                break;
            case 'date':
                $html .= '<input type="text" class="layui-input" data-json-key="' . $this->e($subName) . '" data-json-date="1" value="' . $this->e($val) . '"'
                    . ' placeholder="' . ($placeholder !== '' ? $placeholder : '选择日期') . '" autocomplete="off"' . $disabledHtml . '>';
                break;
            case 'switchs':
                $checked = (string)$val === '1' ? ' checked' : '';
                $html .= '<div class="layui-form"><input type="checkbox" lay-skin="switch" lay-text="是|否" data-json-key="' . $this->e($subName) . '"'
                    . ' data-json-switch="1"' . $checked . $disabledHtml . '></div>';
                break;
            default:
                $html .= '<input type="text" class="layui-input" data-json-key="' . $this->e($subName) . '" value="' . $this->e($val) . '"'
                    . ' placeholder="' . $placeholder . '"' . $disabledHtml . '>' . ($extra !== '' ? ' ' . $extra : '');
                break;
        }

        if ($help !== '') {
            $html .= '<div style="font-size:12px;line-height:18px;color:#999;margin-top:2px;">' . $this->e($help) . '</div>';
        }
        return $html . '</div>';
    }

    /**
     * 前端同步脚本：子字段变化时把整组序列化为 JSON 写入隐藏域
     * @param string $domId
     * @return string
     */
    protected function renderScript(string $domId): string
    {
        return <<<HTML
<script>
(function () {
    var box = document.getElementById('{$domId}');
    if (!box || box.dataset.bound === '1') { return; }
    box.dataset.bound = '1';
    var hidden = box.querySelector('input[type="hidden"]');
    var items = box.querySelectorAll('[data-json-key]');
    if (!hidden || !items.length) { return; }

    function sync() {
        var data = {};
        Array.prototype.forEach.call(items, function (el) {
            var key = el.dataset.jsonKey;
            if (!key) { return; }
            if (el.dataset.jsonSwitch === '1') {
                data[key] = el.checked ? 1 : 0;
                return;
            }
            var val = typeof el.value === 'string' ? el.value : '';
            if (val !== '') { data[key] = val; }
        });
        hidden.value = JSON.stringify(data) === '{}' ? '' : JSON.stringify(data);
    }

    Array.prototype.forEach.call(items, function (el) {
        el.addEventListener('input', sync);
        el.addEventListener('change', sync);
        if (el.dataset.jsonDate === '1' && window.layui && layui.laydate) {
            try { layui.laydate.render({ elem: el, type: 'date', format: 'yyyy-MM-dd' }); } catch (e) { /* 忽略 */ }
        }
    });

    if (window.layui && layui.form && typeof layui.form.render === 'function') {
        try { layui.form.render(); } catch (e) { /* 忽略 */ }
    }
    sync();
})();
</script>
HTML;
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

    /**
     * HTML 转义
     * @param string $value
     * @return string
     */
    protected function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
