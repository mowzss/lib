<?php
declare(strict_types=1);


namespace happy\admin\libs\forms\field;

use happy\admin\libs\forms\FormFieldRenderer;
use happy\admin\libs\forms\OptionResolver;
use happy\admin\libs\forms\RendererInterface;

/**
 * 级联选择字段（省 / 市 / 区，或任意 pid 树形数据）
 *
 * 存储结构：单个字段保存最末级节点的值（与旧的 area_id 一致）
 *
 * 表单参数（字段管理 → 表单参数，JSON 或数组）：
 * {
 *   "table": "sites_area",         // 数据表（自动补站点前缀）
 *   "value": "id",                 // 值字段
 *   "label": "title",              // 显示字段
 *   "pid": "pid",                  // 父级字段
 *   "root": 0,                     // 根节点的 pid 值
 *   "levels": 3,                   // 层级数量，2 = 省市，3 = 省市区
 *   "labels": ["省份", "城市", "区县"],
 *   "placeholder": ["请选择省份", "请选择城市", "请选择区县"],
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
        'labels' => [],
        'placeholder' => [],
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
        $levels = max(1, (int)$config['levels']);
        $rows = $this->loadRows($config);
        $current = is_array($value) ? '' : (string)$value;
        if ($rows === []) {
            return '<span class="layui-badge layui-bg-orange">级联数据未配置：' . htmlspecialchars($config['table']) . '</span>'
                . '<input type="hidden" name="' . htmlspecialchars($name) . '" value="' . htmlspecialchars($current) . '">';
        }

        $tree = $this->buildTree($rows, $config, $levels);
        $chain = $this->resolveChain($tree['parents'], $current, $levels);

        $domId = 'cascade-' . preg_replace('/[^A-Za-z0-9_\-]/', '-', $name);
        $json = json_encode([
            'children' => $tree['children'],
            'placeholder' => $this->placeholderList($config, $levels),
            'chain' => $chain,
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);

        $html = '<div class="happy-cascade" id="' . $domId . '" data-config="' . htmlspecialchars((string)$json, ENT_QUOTES) . '">';
        $html .= '<div style="display:flex;gap:8px;flex-wrap:wrap;">';

        // 首级为根节点的子节点
        for ($level = 0; $level < $levels; $level++) {
            $parent = $level === 0 ? (string)$config['root'] : ($chain[$level - 1] ?? '');
            $items = $parent === '' ? [] : ($tree['children'][$parent] ?? []);
            $selected = $chain[$level] ?? '';
            $html .= $this->renderSelect($level, $items, $selected, $this->placeholderAt($config, $level), $levels);
        }

        $html .= '</div>';
        $html .= '<input type="hidden" name="' . htmlspecialchars($name) . '" value="' . htmlspecialchars($current) . '"' . ($disabled ? ' disabled' : '') . '>';
        $html .= '</div>';
        $html .= $this->renderScript($domId);
        return $html;
    }

    /**
     * 渲染单个下拉
     * @param int $level
     * @param array $items [[value, title], ...]
     * @param string $selected
     * @param string $placeholder
     * @param int $levels
     * @return string
     */
    protected function renderSelect(int $level, array $items, string $selected = '', string $placeholder = '请选择', int $levels = 3): string
    {
        $width = $levels >= 3 ? '30%' : '47%';
        // 外层容器承载 flex 宽度，layui.form.render('select') 生成的层可自适应 100%
        $html = '<div class="happy-cascade-item" style="flex:1 1 ' . $width . ';min-width:120px;">';
        $html .= '<select class="happy-cascade-select" data-level="' . $level . '"'
            . ' style="width:100%;height:38px;border:1px solid #e6e6e6;border-radius:2px;padding:0 8px;background:#fff;">';
        $html .= '<option value="">' . htmlspecialchars($placeholder) . '</option>';
        foreach ($items as $item) {
            $val = (string)$item[0];
            $isSelected = $selected !== '' && $selected === $val ? ' selected' : '';
            $html .= '<option value="' . htmlspecialchars($val) . '"' . $isSelected . '>' . htmlspecialchars((string)$item[1]) . '</option>';
        }
        return $html . '</select></div>';
    }

    /**
     * 前端联动脚本（无 jQuery / layui 依赖，layui 存在时刷新样式）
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
    var cfg = {};
    try { cfg = JSON.parse(box.getAttribute('data-config') || '{}'); } catch (e) { cfg = {}; }
    var children = cfg.children || {};
    var placeholder = cfg.placeholder || [];
    var selects = box.querySelectorAll('select[data-level]');
    var hidden = box.querySelector('input[type="hidden"]');
    if (!selects.length || !hidden) { return; }

    function options(select, list, selected) {
        select.innerHTML = '';
        var empty = document.createElement('option');
        empty.value = '';
        empty.textContent = placeholder[select.dataset.level] || '请选择';
        select.appendChild(empty);
        (list || []).forEach(function (item) {
            var option = document.createElement('option');
            option.value = item[0];
            option.textContent = item[1];
            if (String(selected || '') === String(item[0])) { option.selected = true; }
            select.appendChild(option);
        });
    }

    function refreshLayui() {
        if (window.layui && layui.form && typeof layui.form.render === 'function') {
            try { layui.form.render('select'); } catch (e) { /* 忽略 */ }
        }
    }

    function sync() {
        var val = '';
        for (var i = 0; i < selects.length; i++) {
            if (!selects[i].value) { break; }
            val = selects[i].value;
        }
        hidden.value = val;
    }

    Array.prototype.forEach.call(selects, function (select, level) {
        select.addEventListener('change', function () {
            var next = level + 1;
            for (var j = next; j < selects.length; j++) { options(selects[j], [], ''); }
            if (this.value && selects[next]) { options(selects[next], children[this.value] || [], ''); }
            sync();
            refreshLayui();
        });
    });

    sync();
    refreshLayui();
})();
</script>
HTML;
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
     * 构建父子索引
     * @param array $rows
     * @param array $config
     * @param int $levels
     * @return array{children: array<string, array>, parents: array<string, string>}
     */
    protected function buildTree(array $rows, array $config, int $levels): array
    {
        $valueKey = (string)$config['value'];
        $labelKey = (string)$config['label'];
        $pidKey = (string)$config['pid'];

        $children = [];
        $parents = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (string)($row[$valueKey] ?? '');
            if ($id === '') {
                continue;
            }
            $pid = (string)($row[$pidKey] ?? $config['root']);
            $title = (string)($row[$labelKey] ?? $id);
            $children[$pid][] = [$id, $title];
            $parents[$id] = $pid;
        }
        return ['children' => $children, 'parents' => $parents];
    }

    /**
     * 由叶子值回溯出整条链（根 → 叶），长度不超过层级数
     * @param array $parents id => pid
     * @param string $value
     * @param int $levels
     * @return array
     */
    protected function resolveChain(array $parents, string $value, int $levels): array
    {
        if ($value === '' || !isset($parents[$value])) {
            return [];
        }
        $chain = [$value];
        $cursor = $value;
        $guard = 0;
        while (isset($parents[$cursor]) && $guard++ < 10) {
            $pid = (string)$parents[$cursor];
            if ($pid === '' || $pid === '0' || !isset($parents[$pid])) {
                break;
            }
            array_unshift($chain, $pid);
            $cursor = $pid;
        }
        // 超过层级时保留末级
        if (count($chain) > $levels) {
            $chain = array_slice($chain, -$levels);
        }
        return array_values($chain);
    }

    /**
     * 占位文案列表
     * @param array $config
     * @param int $levels
     * @return array
     */
    protected function placeholderList(array $config, int $levels): array
    {
        $list = [];
        for ($i = 0; $i < $levels; $i++) {
            $list[$i] = $this->placeholderAt($config, $i);
        }
        return $list;
    }

    /**
     * 单级占位文案
     * @param array $config
     * @param int $level
     * @return string
     */
    protected function placeholderAt(array $config, int $level): string
    {
        $placeholder = $config['placeholder'];
        if (is_array($placeholder) && isset($placeholder[$level])) {
            return (string)$placeholder[$level];
        }
        if (is_string($placeholder) && $placeholder !== '') {
            return $placeholder;
        }
        $labels = is_array($config['labels']) ? $config['labels'] : [];
        if (isset($labels[$level])) {
            return '请选择' . $labels[$level];
        }
        return '请选择';
    }
}
