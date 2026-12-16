<?php
declare(strict_types=1);


namespace happy\admin\libs\forms\field;

use happy\admin\libs\forms\FormFieldRenderer;
use happy\admin\libs\forms\OptionResolver;
use happy\admin\libs\forms\RendererInterface;

/**
 * 级联选择字段（省 / 市 / 区，或任意 pid 树形数据）
 *
 * 前端使用 layui 扩展 lay_cascader（layui_exts/lay_cascader/cascader.js），
 * 交互与初始化逻辑统一在 layui_exts/forms/formsBuild.js 中处理。
 *
 * 存储结构：单个字段保存最末级节点的值
 *
 * 表单参数（字段管理 → 表单参数，JSON 或数组）：
 * {
 *   "table": "sites_area",         // 数据表（自动补站点前缀）
 *   "value": "id",                 // 值字段
 *   "label": "title",              // 显示字段
 *   "pid": "pid",                  // 父级字段
 *   "root": 0,                     // 根节点的 pid 值
 *   "levels": 3,                   // 最多层级，2 = 省市，3 = 省市区
 *   "placeholder": "请选择地区",    // 输入框占位文本（可选）
 *   "separator": " / ",            // 完整路径分隔符（可选）
 *   "filterable": true,            // 是否可搜索（可选）
 *   "showAllLevels": true,         // 是否显示完整路径（可选）
 *   "clearable": true,             // 是否可清空（可选）
 *   "order": "list desc,id asc",   // 排序（可选）
 *   "where": {"status": 1},        // 过滤条件（可选）
 *   "limit": 2000                  // 读取上限（可选）
 * }
 *
 * 也支持直接给数据：{"data": [{"id":1,"pid":0,"title":"北京"}, ...]}
 * 或使用统一数据源写法：{"source": {"type": "table", "table": "sites_area", ...}}
 */
class Cascade extends FormFieldRenderer implements RendererInterface
{
    /**
     * 默认配置
     * @var array
     */
    protected array $defaults = [
        'table' => '',
        'value' => 'id',
        'label' => 'title',
        'pid' => 'pid',
        'root' => 0,
        'levels' => 3,
        'placeholder' => '',
        'separator' => ' / ',
        'filterable' => true,
        'showAllLevels' => true,
        'clearable' => true,
        'order' => '',
        'where' => [],
        'data' => [],
        'limit' => 0,
    ];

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
        $rows = $this->loadRows($config);
        $current = is_array($value) ? '' : (string)$value;

        return $this->fetch('cascade', [
            'name' => $name,
            'table' => (string)$config['table'],
            'value' => $current,
            'required' => ($required && !$disabled) ? 'required lay-verify="required"' : '',
            'disabled' => $disabled ? 'disabled' : '',
            'option' => [
                'props' => array_merge(
                    ['value' => 'value', 'label' => 'label', 'children' => 'children', 'disabled' => 'disabled'],
                    is_array($config['props'] ?? null) ? $config['props'] : []
                ),
                'placeholder' => $this->placeholder($config),
                'separator' => (string)$config['separator'],
                'showAllLevels' => (bool)$config['showAllLevels'],
                'filterable' => (bool)$config['filterable'],
                'clearable' => (bool)$config['clearable'],
                'disabled' => (bool)$disabled,
            ],
            'data' => $this->buildTree($rows, $config, max(1, (int)$config['levels'])),
        ]);
    }

    /**
     * 解析字段配置
     * @param mixed $option 表单参数
     * @param mixed $extra 扩展参数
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
            if (isset($extra['cascade']) && is_array($extra['cascade'])) {
                $config = array_merge($config, $extra['cascade']);
            }
            foreach (array_keys($this->defaults) as $key) {
                if (!isset($config[$key]) && isset($extra[$key])) {
                    $config[$key] = $extra[$key];
                }
            }
        }
        // 统一数据源写法
        if (isset($config['source']) && is_array($config['source'])) {
            foreach (['table', 'value', 'label', 'where', 'order', 'limit'] as $key) {
                if (!isset($config[$key]) && isset($config['source'][$key])) {
                    $config[$key] = $config['source'][$key];
                }
            }
        }
        $config = array_merge($this->defaults, $config);
        $config['levels'] = max(1, min(4, (int)$config['levels']));
        $config['where'] = is_array($config['where']) ? $config['where'] : [];
        return $config;
    }

    /**
     * 读取数据行
     * @param array $config
     * @return array
     */
    protected function loadRows(array $config): array
    {
        if (!empty($config['data']) && is_array($config['data'])) {
            return array_values($config['data']);
        }
        if ((string)$config['table'] === '') {
            return [];
        }
        $options = [
            'source' => [
                'type' => 'table',
                'table' => (string)$config['table'],
                'value' => (string)$config['value'],
                'label' => (string)$config['label'],
                'where' => $config['where'],
                'order' => (string)$config['order'],
                'limit' => (int)$config['limit'] > 0 ? (int)$config['limit'] : 5000,
            ],
        ];
        $columns = [(string)$config['value'], (string)$config['label'], (string)$config['pid']];
        return OptionResolver::rows($options, $columns, (int)$config['limit']);
    }

    /**
     * 构建级联选项树（最多 levels 层）
     * @param array $rows
     * @param array $config
     * @param int $levels
     * @return array
     */
    protected function buildTree(array $rows, array $config, int $levels): array
    {
        $valueKey = (string)$config['value'];
        $labelKey = (string)$config['label'];
        $pidKey = (string)$config['pid'];

        $children = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (string)($row[$valueKey] ?? '');
            if ($id === '') {
                continue;
            }
            $pid = (string)($row[$pidKey] ?? $config['root']);
            $node = [
                'value' => $id,
                'label' => (string)($row[$labelKey] ?? $id),
            ];
            // 保留禁用/叶子标记，供 layCascader 的 props.disabled / props.leaf 使用
            foreach (['disabled', 'leaf'] as $flag) {
                if (array_key_exists($flag, $row)) {
                    $node[$flag] = (bool)$row[$flag];
                }
            }
            $children[$pid][] = $node;
        }
        return $this->buildLevel($children, (string)$config['root'], 1, $levels);
    }

    /**
     * 递归构建某一层级
     * @param array $children pid => 节点列表
     * @param string $pid
     * @param int $depth 当前层级，从 1 开始
     * @param int $levels
     * @return array
     */
    protected function buildLevel(array $children, string $pid, int $depth, int $levels): array
    {
        $list = [];
        foreach ($children[$pid] ?? [] as $node) {
            if ($depth < $levels && !empty($children[$node['value']])) {
                $node['children'] = $this->buildLevel($children, $node['value'], $depth + 1, $levels);
            }
            $list[] = $node;
        }
        return $list;
    }

    /**
     * 输入框占位文案
     * @param array $config
     * @return string
     */
    protected function placeholder(array $config): string
    {
        $placeholder = $config['placeholder'];
        if (is_array($placeholder)) {
            $placeholder = (string)reset($placeholder);
        }
        $placeholder = trim((string)$placeholder);
        return $placeholder !== '' ? $placeholder : '请选择';
    }
}
