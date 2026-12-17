<?php
declare (strict_types=1);


namespace happy\admin\libs;

use happy\admin\libs\Exception\FormsException;
use happy\admin\libs\forms\FormFieldRenderer;
use think\Exception;
use think\exception\HttpResponseException;
use think\facade\Request;
use think\facade\View;

/**
 * 表单构建类
 */
class Forms
{
    /**
     * 表单默认值
     * @var array|mixed
     */
    protected array $value = [];
    /**
     * 提交地址
     * @var string|mixed
     */
    protected string $action;
    /**
     * 表单提交类型
     * @var string|mixed
     */
    protected string $method = 'post';
    /**
     * 表单数组
     * @var array|mixed
     */
    protected array $inputData = [];
    /**
     * 表单字段处理类
     * @var FormFieldRenderer
     */
    protected FormFieldRenderer $renderer;
    /**
     * 表单主键
     * @var string|mixed|null
     */
    protected ?string $pk = 'id'; // 主键名，默认为 'id'
    /**
     * 表单附加说明
     * @var string|mixed
     */
    protected string $description = ''; // 表单说明介绍
    /**
     * 输出模式 page为直接渲染页面 code 返回html代码
     * @var string|mixed
     */
    protected string $outputMode = 'page'; // 输出模式，默认为 'page'
    /**
     * 提交按钮
     * @var array
     */
    protected array $submit = [];
    /**
     * layui选择器
     * @var mixed|string
     */
    protected mixed $lay_filter = '';
    /**
     * @var \think\Template
     */
    protected \think\Template $view;
    /**
     * @var array|mixed
     */
    protected mixed $old_view_config;
    /**
     * @var string 渲染页面模版路径
     */
    protected string $out_template;
    /**
     * @var mixed|string
     */
    protected mixed $form_html;
    /**
     * 联动菜单
     * @var array|Forms
     */
    protected array|Forms $trigger = [];

    /**
     * @param array $options
     * @throws Exception
     * @throws FormsException
     */
    public function __construct(array $options = [])
    {
        $this->setFormsViewPath($options['theme'] ?? null);
        $this->action = $options['action'] ?? urls(Request::action(), Request::get());
        $this->method = $options['method'] ?? 'post';
        $this->value = $options['value'] ?? [];
        $this->inputData = $options['inputData'] ?? [];
        $this->pk = $options['pk'] ?? 'id';                   // 初始化主键名，默认为 'id'
        $this->description = $options['description'] ?? '';   // 表单说明介绍
        $this->outputMode = $options['outputMode'] ?? 'page'; // 初始化输出模式，默认为 'page'
        $this->renderer = new FormFieldRenderer();
        $this->lay_filter = $options['lay_filter'] ?? 'filter' . md5(time() . Request::url(true));
        $this->out_template = 'form';
        $this->form_html = isset($options['form_html']) ? $this->setFormHtml($options['form_html']) : '';
        $this->trigger = isset($options['trigger']) ? $this->setTriggers($options['trigger']) : [];
    }

    /**
     * 设置联动显示隐藏效果
     *
     * @param string $name 字段
     * @param mixed $value 触发值，可以是字符串、数组等
     * @param array|string $field 触发字段，多个使用数组或逗号分隔
     * @return $this
     * @throws FormsException
     */
    public function setTrigger(string $name, mixed $value, array|string $field): static
    {
        // 将 $field 转换为数组
        if (is_string($field)) {
            $field = explode(',', $field);
        }

        // 确保 $field 是一个数组
        if (!is_array($field)) {
            throw new FormsException('触发字段必须是字符串或数组');
        }

        // 查找已存在的 trigger，如果有则合并 value 和 field
        foreach ($this->trigger as &$existingTrigger) {
            if ($existingTrigger['name'] === $name) {
                // 如果已经存在该 name 的 trigger，则添加新的 value 和 field
                $existingTrigger['values'][] = [
                    'value' => $value,
                    'field' => $field,
                ];
                unset($existingTrigger);
                return $this;
            }
        }

        // 关键：循环未 `return`，说明未找到同名项，也需取消设置引用变量（以防 $this->trigger 为空数组）
        // 在 foreach 结束后，如果循环体从未执行，$existingTrigger 可能不存在，
        // 但执行 unset 也不会报错，所以这是安全的。
        unset($existingTrigger);

        // 如果没有找到已存在的 trigger，则创建一个新的
        $this->trigger[] = [
            'name' => $name,
            'values' => [
                [
                    'value' => $value,
                    'field' => $field,
                ],
            ],
        ];

        return $this;
    }

    /**
     * 批量设置联动显示隐藏效果
     *
     * @param array $triggers 多个触发条件的数组
     * @return $this
     * @throws FormsException|Exception
     */
    public function setTriggers(array $triggers): static
    {
        foreach ($triggers as $trigger) {
            if (!isset($trigger['name'], $trigger['values'])) {
                throw new FormsException('每个触发条件必须包含 name 和 values');
            }

            // 确保 values 是一个数组
            if (!is_array($trigger['values'])) {
                throw new FormsException('触发条件的 values 必须是一个数组');
            }

            // 遍历 values 数组，调用 setTrigger 方法来设置每个触发条件
            foreach ($trigger['values'] as $valueConfig) {
                if (!isset($valueConfig['value'], $valueConfig['field'])) {
                    throw new FormsException('每个 valueConfig 必须包含 value 和 field');
                }

                $this->setTrigger(
                    $trigger['name'],
                    $valueConfig['value'],
                    $valueConfig['field']
                );
            }
        }

        return $this;
    }

    /**
     * 获取所有触发条件
     *
     * @param array $field
     * @return void
     * |FormsException
     * @throws Exception
     * @throws FormsException
     */
    protected function getTriggers(array $field = []): void
    {
        if (empty($field)) {
            $field = $this->inputData;
        }

        // 解析字段数据并生成触发条件
        foreach ($field as $item) {
            if (!empty($item['options'])) {
                $this->parseOptionsTriggers($item);
            }
        }

        // 将触发条件传递给视图层
        View::assign('trigger', $this->trigger);
    }

    /**
     * 解析 options 字段并生成触发条件
     *
     * @param array $item 字段数据
     * @return false|void
     * @throws Exception
     * @throws FormsException
     */
    protected function parseOptionsTriggers(array $item)
    {
        if (is_array($item['options'])) {
            return false;
        }
        // 解析 options 字段
        $options = array_filter(explode("\n", trim($item['options'])));
        foreach ($options as $option) {
            $parts = array_map('trim', explode('|', $option));
            if (count($parts) < 2) {
                continue;  // 忽略无效的选项
            }

            $value = $parts[0];
            $dependentFields = isset($parts[2]) ? explode(',', $parts[2]) : [];

            // 如果有依赖字段，则设置触发条件
            if (!empty($dependentFields)) {
                $this->setTrigger(
                    $item['name'],    // 触发字段
                    $value,           // 触发值
                    $dependentFields, // 依赖字段
                );
            }
        }
    }


    /**
     * 静态实例化
     * @param array $options
     * @return static
     * @throws Exception
     */
    public static function instance(array $options = []): static
    {
        return new static($options);
    }

    /**
     * 设置默认值
     * @param array $value
     * @return $this
     */
    public function setValue(array $value = []): static
    {
        $this->value = $value;
        return $this;
    }

    /**
     * 设置提交地址
     * @param string $action
     * @return $this
     */
    public function setAction(string $action = ''): static
    {
        $this->action = $action;
        return $this;
    }

    /**
     * 设置提交方式
     * @param string $method
     * @return $this
     */
    public function setMethod(string $method = ''): static
    {
        $this->method = $method;
        return $this;
    }

    /**
     * 设置主键
     * @param string|null $pk
     * @return $this
     */
    public function setPk(?string $pk = 'id'): static
    {
        $this->pk = $pk;
        return $this;
    }

    /**
     * 设置说明提示
     * @param string $description
     * @return $this
     */
    public function setDescription(string $description = ''): static
    {
        $this->description = $description;
        return $this;
    }

    /**
     * 设置输出方式
     * @param string $outputMode
     * @return $this
     */
    public function setOutputMode(string $outputMode = 'page'): static
    {
        $this->outputMode = in_array($outputMode, ['page', 'tpl']) ? $outputMode : 'page';
        return $this;
    }

    /**
     * 设置按钮
     * @param string $title
     * @return Forms
     */
    public function setReset(string $title = '清空'): static
    {
        $this->submit[] = $this->setButton('reset', $title, 'layui-btn layui-btn-primary');
        return $this;
    }

    /**
     * 提交按钮
     * @param string $title
     * @param string $class
     * @return Forms
     */
    public function setSubmit(string $title = '立即提交', string $class = 'layui-btn'): static
    {
        $this->submit[] = $this->setButton('submit', $title, $class, true);
        return $this;
    }

    /**
     * 设置按钮
     * @param string $type 按钮类型
     * @param string $title 按钮名称
     * @param string $class 按钮css类
     * @param bool $lay_filter lay_filter
     * @return string
     */
    protected function setButton(string $type = '', string $title = '', string $class = 'layui-btn', bool $lay_filter = false): string
    {
        $lay_submit = $type === 'submit' ? 'lay-submit=""' : '';
        $lay_filter_html = $lay_filter ? 'lay-filter="' . $this->lay_filter . '"' : '';
        return $this->fetch('button', ['btn' => [
            'title' => $title,
            'class' => $class,
            'lay_filter' => $lay_filter_html,
            'type' => $type,
            'lay_submit' => $lay_submit,
        ]]);
    }

    /**
     * 设置表单字段
     * @param mixed $type
     * @param string|null $name
     * @param string|null $label
     * @param string|null $value
     * @param array|null $options
     * @param string|null $help
     * @param bool $required
     * @param mixed|null $default_value
     * @param bool $disabled
     * @param mixed|null $extra
     * @return $this
     */
    public function setInput(mixed $type, ?string $name = null, ?string $label = null, ?string $value = null, ?array $options = null, ?string $help = null, bool $required = false, mixed $default_value = null, $disabled = false, mixed $extra = null): static
    {
        if (is_array($type)) {
            // 如果传入的是数组，则直接添加到输入数据中
            $this->inputData[] = $type;
        } else {
            // 如果传入的是单独的参数，则构建一个字段数组
            $this->inputData[] = [
                'type' => $type,
                'name' => $name,
                'label' => $label,
                'value' => $value,
                'options' => $options ?? [],
                'help' => $help ?? '',
                'required' => $required,
                'default_value' => $default_value,
                'disabled' => $disabled,
                'extra' => $extra,
            ];
        }
        return $this;
    }

    /**
     * 设置多个表单字段
     * @param array $fields
     * @return $this
     */
    public function setInputs(array $fields): static
    {
        foreach ($fields as $field) {
            $this->inputData[] = $field;
        }
        return $this;
    }

    /**
     * 合并字段值
     * @param array $field
     * @return array
     */
    protected function mergeValue(array $field): array
    {
        $name = $field['name'] ?? '';
        $value = $field['value'] ?? null;

        // 如果字段名包含方括号，则尝试解析为嵌套数组
        if (str_contains($name, '[') && str_contains($name, ']')) {
            // 去掉方括号并分割成键数组
            $parts = explode('[', str_replace(']', '', $name));

            // 从 this->value 中获取最深层的值
            $tempValue = $this->value;
            foreach ($parts as $part) {
                if (isset($tempValue[$part])) {
                    $tempValue = $tempValue[$part];
                } else {
                    $tempValue = null;  // 如果路径中的某个部分不存在，则返回null
                    break;
                }
            }

            if ($tempValue !== null) {
                $field['value'] = $tempValue;
            } elseif ($value !== null) {
                $field['value'] = $value;
            }
        } else {
            // 对于非嵌套的字段名，直接从 this->value 获取值
            if (isset($this->value[$name])) {
                $field['value'] = $this->value[$name];
            } elseif ($value !== null) {
                $field['value'] = $value;
            }
        }

        return $field;
    }

    /**
     * 渲染表单
     * @param array $data 覆盖或合并的数据
     * @param string $template 渲染模版
     * @param string|null $outputMode 输出模式，默认为 null（使用类中的 outputMode）
     * @return mixed|string|\think\response\View
     * @throws FormsException|\think\Exception
     */
    public function render(array $data = [], string $template = '', ?string $outputMode = null): mixed
    {

        $this->outputMode = $outputMode ?? $this->outputMode;
        // 处理传入的数据
        $fields = array_merge($this->inputData, $data);

        if (empty($fields)) {
            return $this->outputMode();
        }
        //渲染字段
        $this->renderField($fields);
        $this->getTriggers($fields);
        $html = $this->fetch($template ?: $this->out_template, [
            'action' => $this->action,
            'method' => $this->method,
            'submit' => $this->renderSubmit(),
            'description' => $this->description,
            'lay_filter' => $this->lay_filter,
            'form_html' => $this->form_html,
        ]);
        return $this->outputMode($html);
    }

    public function setFormHtml(string|array $html = ''): static
    {
        if (is_array($html)) {
            // 如果参数是数组，则生成HTML属性对
            $attributes = [];
            foreach ($html as $key => $value) {
                // 确保键和值都是有效的字符串
                if (is_string($key) && is_string($value)) {
                    // 使用 htmlspecialchars 来防止XSS攻击，确保输出安全
                    $attributes[] = htmlspecialchars($key) . '="' . htmlspecialchars($value, ENT_QUOTES) . '"';
                }
            }
            // 将所有属性连接成一个字符串
            $html = implode(' ', $attributes);
        }

        // 追加生成的HTML或原始字符串到form_html属性中
        $this->form_html .= $html;

        return $this;
    }

    /**
     * 输出模式
     * @param string $html
     * @return mixed|string|\think\response\View
     */
    protected function outputMode(mixed $html = ''): mixed
    {
        if ($this->outputMode === 'page') {
            throw new HttpResponseException(display($html));
        }
        $config = array_merge($this->old_view_config, ['view_path' => '']);
        View::config($config);
        Helper::instance()->app->config->set($config, 'view');
        return $html;
    }

    /**
     * 生成提交按钮
     * @return string
     */
    protected function renderSubmit(): string
    {
        // 如果没有提交按钮和重置按钮，设置默认值
        if (empty($this->submit)) {
            $this->setSubmit();
            $this->setReset();
        }
        // 生成提交按钮
        return implode('', $this->submit);
    }

    /**
     * @param array $fields
     * @return $this
     */
    protected function renderField(array $fields): static
    {
        // 如果 value 中包含主键值，将其添加到 inputData 中
        if ($this->pk && isset($this->value[$this->pk])) {
            $fields[] = [
                'type' => 'hidden',
                'name' => $this->pk,
                'value' => $this->value[$this->pk],
            ];
        }
        foreach ($fields as &$field) {
            $field = $this->mergeValue($field);
        }
        View::assign([
            'fields' => $fields,
            'renderer' => $this->renderer,
        ]);
        return $this;
    }

    /**
     * 获取模板目录
     * @param string|null $theme_name
     * @return string
     */
    protected function getFormsViewPath(?string $theme_name = null): string
    {
        $path = 'forms_style';
        $root = Helper::instance()->app->getRootPath() . 'view' . DIRECTORY_SEPARATOR . $path . DIRECTORY_SEPARATOR;
        if (Helper::instance()->app->env->get('CONTROLLER_LAYER') !== 'admin' && Helper::instance()->app->request->isMobile()) {
            $theme = 'wap_default';
            Helper::instance()->app->config->set(['cache_prefix' => 'wap_',], 'view');
            // 多数站点只维护 default 一套表单模板；移动端未单独提供 wap_default 时回退，
            // 否则前台表单（会员资料/投稿）在移动端会因模板不存在而 500。
            if (!is_dir($root . $theme)) {
                $theme = 'default';
            }
        } else {
            $theme = 'default';
        }
        $theme = $theme_name ?: $theme;
        return $root . $theme . DIRECTORY_SEPARATOR;
    }

    /**
     * 设置模板风格路径
     * @param string|null $theme
     * @return void
     */
    protected function setFormsViewPath(?string $theme = null): void
    {
        $this->old_view_config = Helper::instance()->app->config->get('view');
        View::config(['view_path' => $this->getFormsViewPath($theme)]);
        Helper::instance()->app->config->set(['view_path' => $this->getFormsViewPath($theme)], 'view');
    }

    /**
     * 渲染模板
     * @param string $template
     * @param array $vars
     * @param string $prefix
     * @return string
     */
    protected function fetch(string $template = '', array $vars = [], string $prefix = '/index/'): string
    {
        $template = $prefix . $template;
        $app = Helper::instance()->app;
        // wap_default 主题通常只覆盖少量 index/field 模板，其余回退 default，
        // 避免为一套表单复制全部模板；button/form_search 等未覆盖时尤其需要。
        $viewPath = (string)$app->config->get('view.view_path', '');
        if ($viewPath && $this->isSubTheme($viewPath)) {
            $relative = ltrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $template), DIRECTORY_SEPARATOR);
            $custom = rtrim($viewPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative . '.html';
            if (!is_file($custom)) {
                $defaultPath = dirname(rtrim($viewPath, DIRECTORY_SEPARATOR)) . DIRECTORY_SEPARATOR . 'default' . DIRECTORY_SEPARATOR;
                if (is_file($defaultPath . $relative . '.html')) {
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
     * 当前主题是否为 forms_style 下的子主题（如 wap_default），需要模板回退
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
