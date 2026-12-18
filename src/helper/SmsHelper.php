<?php
declare(strict_types=1);


namespace happy\admin\libs\helper;

use AlibabaCloud\SDK\Dypnsapi\V20170525\Dypnsapi;
use AlibabaCloud\SDK\Dypnsapi\V20170525\Models\CheckSmsVerifyCodeRequest;
use AlibabaCloud\SDK\Dypnsapi\V20170525\Models\SendSmsVerifyCodeRequest;
use Darabonba\OpenApi\Models\Config;
use happy\admin\libs\Helper;
use think\facade\Log;

/**
 * 短信验证码助手（阿里云号码认证服务 / 短信认证 API 版）
 *
 * 方案说明：
 * - 验证码由阿里云生成（TemplateParam 传 ##code##），本站不保存明文验证码；
 * - 核验统一调用 CheckSmsVerifyCode，核验服务免费，不产生额外费用；
 * - 仅按运营商回执成功的短信条数计费。
 */
class SmsHelper extends Helper
{
    private const DEFAULT_ENDPOINT = 'dypnsapi.aliyuncs.com';
    private const DEFAULT_REGION = 'cn-hangzhou';

    /**
     * 后台短信配置是否完整
     * @return bool
     */
    public function isConfigured(): bool
    {
        foreach (['sms_access_key_id', 'sms_access_key_secret', 'sms_sign_name', 'sms_code_template'] as $name) {
            if ($this->config($name) === '') {
                return false;
            }
        }
        return true;
    }

    /**
     * 发送短信验证码
     *
     * @param string $mobile 手机号
     * @param array $options template_param 可覆盖模板参数，默认 {"code":"##code##"}
     * @return array{success: bool, msg: string, request_id?: string}
     */
    public function send(string $mobile, array $options = []): array
    {
        $mobile = $this->normalizeMobile($mobile);
        if ($mobile === '') {
            return $this->fail('手机号码格式错误');
        }
        if (!$this->isConfigured()) {
            return $this->fail('短信服务尚未配置完整，请联系管理员');
        }

        $templateParam = trim((string)($options['template_param'] ?? ''));
        if ($templateParam === '') {
            // 变量 code 需与阿里云赠送模板中的变量保持一致
            $templateParam = '{"code":"##code##"}';
        }

        $request = new SendSmsVerifyCodeRequest();
        $request->phoneNumber = $mobile;
        $request->signName = $this->config('sms_sign_name');
        $request->templateCode = $this->config('sms_code_template');
        $request->templateParam = $templateParam;
        $request->countryCode = '86';
        $request->codeType = 1;                 // 纯数字验证码
        $request->codeLength = $this->intConfig('sms_code_length', 6, 4, 8);
        $request->validTime = $this->intConfig('sms_valid_time', 300, 60, 3600);
        $request->interval = 60;                // 阿里云侧发送间隔（秒）
        $request->duplicatePolicy = 1;          // 重复发送覆盖旧验证码
        $request->returnVerifyCode = false;     // 生产环境绝不回传验证码
        $schemeName = $this->config('sms_scheme_name');
        if ($schemeName !== '') {
            $request->schemeName = $schemeName;
        }

        try {
            $response = $this->client()->sendSmsVerifyCode($request);
            $body = $response->body ?? null;
            $code = (string)($body->code ?? '');
            if ($code !== 'OK' || empty($body->success)) {
                $message = (string)($body->message ?? '短信发送失败');
                Log::write('[SmsHelper] send failed: ' . $code . ' ' . $message, 'error');
                return $this->fail($this->friendlyMessage($message, $code));
            }

            $requestId = (string)($body->requestId ?? '');
            Log::write('[SmsHelper] sent to ' . $this->maskMobile($mobile) . ', requestId=' . $requestId, 'info');
            return ['success' => true, 'msg' => '验证码已发送', 'request_id' => $requestId];
        } catch (\Throwable $e) {
            Log::write('[SmsHelper] send exception: ' . $e->getMessage(), 'error');
            return $this->fail($this->friendlyMessage($e->getMessage()));
        }
    }

    /**
     * 核验短信验证码
     *
     * @param string $mobile 手机号
     * @param string $code 用户输入的验证码
     * @return array{success: bool, msg: string}
     */
    public function verify(string $mobile, string $code): array
    {
        $mobile = $this->normalizeMobile($mobile);
        $code = trim($code);
        if ($mobile === '' || !preg_match('/^\d{4,8}$/', $code)) {
            return $this->fail('验证码格式不正确');
        }
        if (!$this->isConfigured()) {
            return $this->fail('短信服务尚未配置完整，请联系管理员');
        }

        $request = new CheckSmsVerifyCodeRequest();
        $request->phoneNumber = $mobile;
        $request->verifyCode = $code;
        $request->countryCode = '86';
        $schemeName = $this->config('sms_scheme_name');
        if ($schemeName !== '') {
            $request->schemeName = $schemeName;
        }

        try {
            $response = $this->client()->checkSmsVerifyCode($request);
            $body = $response->body ?? null;
            if ((string)($body->code ?? '') !== 'OK') {
                $message = (string)($body->message ?? '验证码核验失败');
                Log::write('[SmsHelper] check failed: ' . $message, 'error');
                return $this->fail($this->friendlyMessage($message));
            }
            // 接口调用成功不代表核验通过，必须以 VerifyResult 为准：PASS 成功 / UNKNOWN 失败
            $result = (string)($body->model->verifyResult ?? '');
            if ($result !== 'PASS') {
                return $this->fail('验证码错误或已失效');
            }
            return ['success' => true, 'msg' => '验证码核验通过'];
        } catch (\Throwable $e) {
            Log::write('[SmsHelper] check exception: ' . $e->getMessage(), 'error');
            return $this->fail('验证码核验失败，请稍后重试');
        }
    }

    /**
     * 创建 SDK 客户端
     * @return Dypnsapi
     */
    private function client(): Dypnsapi
    {
        $config = new Config();
        $config->accessKeyId = $this->config('sms_access_key_id');
        $config->accessKeySecret = $this->config('sms_access_key_secret');
        $config->regionId = $this->config('sms_region_id') ?: self::DEFAULT_REGION;
        $config->endpoint = $this->config('sms_endpoint') ?: self::DEFAULT_ENDPOINT;
        return new Dypnsapi($config);
    }

    /**
     * 读取系统配置（兼容旧配置名尾部空格的历史数据）
     * @param string $name
     * @return string
     */
    private function config(string $name): string
    {
        $value = trim((string)sys_config($name, ''));
        if ($value === '' && $name === 'sms_access_key_id') {
            $value = trim((string)sys_config('sms_access_key_id ', ''));
        }
        return $value;
    }

    /**
     * @param string $name
     * @param int $default
     * @param int $min
     * @param int $max
     * @return int
     */
    private function intConfig(string $name, int $default, int $min, int $max): int
    {
        $value = (int)$this->config($name);
        return $value >= $min && $value <= $max ? $value : $default;
    }

    /**
     * @param string $mobile
     * @return string
     */
    private function normalizeMobile(string $mobile): string
    {
        $mobile = trim($mobile);
        $mobile = preg_replace('/^\+?86[-\s]?/', '', $mobile) ?? $mobile;
        return preg_match('/^1[3-9]\d{9}$/', $mobile) ? $mobile : '';
    }

    /**
     * @param string $mobile
     * @return string
     */
    private function maskMobile(string $mobile): string
    {
        return substr($mobile, 0, 3) . '****' . substr($mobile, -4);
    }

    /**
     * @param string $message
     * @param string $code
     * @return string
     */
    private function friendlyMessage(string $message, string $code = ''): string
    {
        $text = $message . ' ' . $code;
        return match (true) {
            str_contains($text, 'MOBILE_NUMBER_ILLEGAL') => '手机号码格式错误',
            str_contains($text, 'BUSINESS_LIMIT_CONTROL'), str_contains($text, 'FREQUENCY_FAIL') => '发送过于频繁，请稍后再试',
            str_contains($text, 'FUNCTION_NOT_OPENED') => '短信认证服务未开通，请联系管理员',
            str_contains($text, 'INVALID_PARAMETERS'), str_contains($text, 'Signature') => '短信服务配置有误，请联系管理员',
            default => '短信发送失败，请稍后重试',
        };
    }

    /**
     * @param string $msg
     * @return array{success: bool, msg: string}
     */
    private function fail(string $msg): array
    {
        return ['success' => false, 'msg' => $msg];
    }
}
