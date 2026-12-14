<?php
declare(strict_types=1);

namespace happy\admin\libs\jwt;

use Firebase\JWT\BeforeValidException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT as FirebaseJwt;
use Firebase\JWT\Key;
use Firebase\JWT\SignatureInvalidException;
use think\Request;

/**
 * JWT 签发与校验（HS256/HS384/HS512）。
 *
 * 设计要点：
 * - 仅依赖 firebase/php-jwt，无框架耦合、无 Carbon 依赖；
 * - 配置沿用 config/jwt.php：根配置 + scene 覆盖，scene 必须包含 default；
 * - payload 约定：自定义 claims 原样保留，另加 jwt_scene / iss / iat / nbf / exp / jti；
 * - 单点登录（login_type=sso）用「uid → 当前 jti」的缓存映射实现，新登录即踢掉旧 token；
 * - 注销/刷新把 jti 写入黑名单缓存，键含 jti 与剩余有效期，过期自动清理。
 */
class Jwt
{
    /** 场景声明字段（与历史 payload 保持一致，便于前端/网关透传） */
    public const CLAIM_SCENE = 'jwt_scene';

    /** 支持的对称算法 */
    private const ALGORITHMS = ['HS256', 'HS384', 'HS512'];

    /** @var array 根配置 */
    protected array $config;

    /** @var array<string, array> 合并后的各场景配置 */
    protected array $scenes = [];

    /** @var object 缓存驱动（think\Cache 实例或测试替身） */
    protected object $cache;

    /** @var string 当前场景 */
    protected string $scene = 'default';

    /**
     * @param array|null $config 显式传入配置（缺省读取 config/jwt.php）
     * @param object|null $cache 缓存驱动（缺省取 app('cache')）
     */
    public function __construct(?array $config = null, ?object $cache = null)
    {
        $config = $config ?? (array)config('jwt');
        if (empty($config['scene'])) {
            throw new JwtException('JWT 配置缺失：请确认 config/jwt.php 存在且包含 scene', 500);
        }

        $this->config = $config;
        foreach ((array)$config['scene'] as $name => $scene) {
            // scene 覆盖根配置，但不继承根上的 scene 列表与 keys，避免配置膨胀
            $merged = array_merge($config, (array)$scene);
            unset($merged['scene'], $merged['keys']);
            $merged['scene'] = (string)$name;
            $this->scenes[(string)$name] = $merged;
        }

        $this->cache = $cache ?? app('cache');
    }

    /**
     * 从请求头提取 token（Authorization: Bearer xxx），无 token 返回 null
     */
    public static function tokenFromRequest(?Request $request = null): ?string
    {
        $request = $request ?? app('request');
        $authorization = $request->header('authorization')
            ?: $request->header('http_authorization')
                ?: $request->header('redirect_http_authorization');
        if (!is_string($authorization) || trim($authorization) === '') {
            return null;
        }
        if (preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $authorization, $match)) {
            return $match[1];
        }
        return null;
    }

    /**
     * 切换默认场景（链式）
     */
    public function scene(string $scene): static
    {
        $this->sceneConfig($scene);
        $this->scene = $scene;
        return $this;
    }

    /**
     * 获取场景配置（根配置 + 场景覆盖）
     */
    public function sceneConfig(?string $scene = null): array
    {
        $scene = $scene ?? $this->scene;
        if (!isset($this->scenes[$scene])) {
            throw new JwtException("JWT 场景 [{$scene}] 未配置", 500);
        }
        return $this->scenes[$scene];
    }

    /**
     * 当前场景
     */
    public function getScene(): string
    {
        return $this->scene;
    }

    /**
     * 仅解码并校验签名/有效期，不校验场景与黑名单（用于读取 token 元信息）
     */
    public function parse(string $token, ?string $scene = null): array
    {
        return $this->decode($token, $this->sceneConfig($scene ?? $this->scene));
    }

    /**
     * 校验签名与有效期
     */
    protected function decode(string $token, array $config): array
    {
        try {
            $payload = FirebaseJwt::decode($token, new Key($this->secret($config), $this->algorithm($config)));
        } catch (ExpiredException $e) {
            throw new JwtException('token 已过期', 401, $e);
        } catch (BeforeValidException $e) {
            throw new JwtException('token 尚未生效', 401, $e);
        } catch (SignatureInvalidException $e) {
            throw new JwtException('token 签名无效', 401, $e);
        } catch (\Throwable $e) {
            throw new JwtException('token 无效', 401, $e);
        }

        // 统一成数组，避免嵌套 claim 残留 stdClass
        return (array)json_decode((string)json_encode($payload), true);
    }

    /**
     * 签名密钥：不足算法要求长度时按 SHA-256 分块派生，满足 firebase/php-jwt 的长度校验
     * （HS256=32 字节、HS384=48 字节、HS512=64 字节）
     */
    protected function secret(array $config): string
    {
        $secret = (string)($config['secret'] ?? '');
        if ($secret === '') {
            throw new JwtException('JWT 场景未配置 secret', 500);
        }

        $need = intdiv((int)substr($this->algorithm($config), 2), 8);
        if (strlen($secret) >= $need) {
            return $secret;
        }

        $derived = '';
        for ($i = 1; strlen($derived) < $need; $i++) {
            $derived .= hash('sha256', $secret . '|happy-jwt|' . $i, true);
        }
        return substr($derived, 0, $need);
    }

    /**
     * 算法（仅对称算法，配置为非对称时明确报错而非静默降级）
     */
    protected function algorithm(array $config): string
    {
        $algorithm = strtoupper((string)($config['alg'] ?? 'HS256'));
        if (!in_array($algorithm, self::ALGORITHMS, true)) {
            throw new JwtException("JWT 算法 [{$algorithm}] 不受支持，请设置 JWT_ALG 为 HS256/HS384/HS512", 500);
        }
        return $algorithm;
    }

    /**
     * token 对应的有效时长（秒），按 token 自身场景取值
     */
    public function ttl(string $token): int
    {
        $scene = (string)($this->payload($token)[self::CLAIM_SCENE] ?? $this->scene);
        return max(0, (int)($this->sceneConfig($scene)['ttl'] ?? 0));
    }

    /**
     * 读取 payload（不验证签名，仅用于取场景/过期时间等元信息）
     */
    protected function payload(string $token): array
    {
        $segments = explode('.', $token);
        if (count($segments) !== 3) {
            throw new JwtException('token 格式不正确');
        }
        $json = base64_decode(strtr($segments[1], '-_', '+/'), true);
        $claims = $json === false ? null : json_decode($json, true);
        if (!is_array($claims)) {
            throw new JwtException('token payload 解析失败');
        }
        return $claims;
    }

    /**
     * 刷新 token：校验旧 token → 旧 jti 入黑名单 → 用原业务 claims 重新签发
     */
    public function refresh(string $token, ?string $scene = null): string
    {
        $scene = $scene ?? (string)($this->payload($token)[self::CLAIM_SCENE] ?? $this->scene);
        $claims = $this->verify($token, $scene);
        foreach (['iss', 'iat', 'nbf', 'exp', 'jti', self::CLAIM_SCENE] as $key) {
            unset($claims[$key]);
        }
        $this->logout($token);
        return $this->issue($claims, $scene);
    }

    /**
     * 校验 token 并返回 claims
     *
     * @param string $token 原始 token（不含 Bearer 前缀）
     * @param string|null $scene 期望场景，缺省为当前场景
     * @throws JwtException 签名无效、已过期、场景不符、已注销、被顶号
     */
    public function verify(string $token, ?string $scene = null): array
    {
        $scene = $scene ?? $this->scene;
        $config = $this->sceneConfig($scene);
        $claims = $this->decode($token, $config);

        if ((string)($claims[self::CLAIM_SCENE] ?? '') !== $scene) {
            throw new JwtException('token 场景不匹配');
        }

        $jti = (string)($claims['jti'] ?? '');
        if ($this->blacklistEnabled($config) && $jti !== '') {
            if ($this->cache->get($this->blacklistKey($jti)) !== null) {
                throw new JwtException('token 已注销');
            }
            if ($this->isSso($config)) {
                $uid = $this->ssoValue($claims, $config);
                $current = $this->cache->get($this->ssoCacheKey($scene, $uid));
                if ($current === null || (string)$current !== $jti) {
                    throw new JwtException('账号已在其他端登录，请重新登录');
                }
            }
        }

        return $claims;
    }

    protected function blacklistEnabled(array $config): bool
    {
        return (bool)($config['blacklist_enabled'] ?? true);
    }

    protected function blacklistKey(string $jti): string
    {
        return $this->prefix() . ':black:' . $jti;
    }

    protected function prefix(): string
    {
        return (string)($this->config['cache_prefix'] ?? 'happy-jwt');
    }

    protected function isSso(array $config): bool
    {
        return strtolower((string)($config['login_type'] ?? 'mpop')) === 'sso';
    }

    /**
     * 取 sso 标识（缺省取 claims.uid），统一转字符串
     */
    protected function ssoValue(array $claims, array $config): string
    {
        $value = $claims[$this->ssoKey($config)] ?? '';
        return is_scalar($value) ? (string)$value : '';
    }

    protected function ssoKey(array $config): string
    {
        return (string)($config['sso_key'] ?? 'uid');
    }

    protected function ssoCacheKey(string $scene, string $uid): string
    {
        return $this->prefix() . ':sso:' . $scene . ':' . $uid;
    }

    /**
     * 注销 token（写入黑名单；sso 场景同时清除在线映射）
     */
    public function logout(string $token): bool
    {
        $claims = $this->payload($token);
        $scene = (string)($claims[self::CLAIM_SCENE] ?? $this->scene);
        $config = $this->sceneConfig($scene);
        $jti = (string)($claims['jti'] ?? '');
        if ($jti === '') {
            return false;
        }

        $remain = (int)($claims['exp'] ?? 0) - time();
        if ($this->blacklistEnabled($config) && $remain > 0) {
            $this->cache->set($this->blacklistKey($jti), 1, $remain);
        }

        if ($this->isSso($config) && $this->blacklistEnabled($config)) {
            $uid = $this->ssoValue($claims, $config);
            if ($uid !== '' && (string)$this->cache->get($this->ssoCacheKey($scene, $uid)) === $jti) {
                $this->cache->delete($this->ssoCacheKey($scene, $uid));
            }
        }

        return true;
    }

    /**
     * 签发 token
     *
     * @param array $claims 业务 claims（如 uid/username/id），registered claims 会被重新生成
     * @param string|null $scene 场景，缺省为当前场景
     */
    public function issue(array $claims, ?string $scene = null): string
    {
        $scene = $scene ?? $this->scene;
        $config = $this->sceneConfig($scene);

        $now = time();
        $ttl = max(1, (int)($config['ttl'] ?? 7200));

        // 业务 claims 优先，registered claims 由服务端生成，不接受外部传入
        unset($claims['iss'], $claims['iat'], $claims['nbf'], $claims['exp'], $claims['jti'], $claims[self::CLAIM_SCENE]);

        $payload = $claims;
        $payload[self::CLAIM_SCENE] = $scene;
        $payload['iss'] = (string)($config['issued_by'] ?? 'happy-jwt');
        $payload['iat'] = $now;
        $payload['nbf'] = $now;
        $payload['exp'] = $now + $ttl;
        $payload['jti'] = $scene . ':' . uniqid('', true);

        if ($this->isSso($config) && $this->blacklistEnabled($config)) {
            $uid = $this->ssoValue($claims, $config);
            if ($uid === '') {
                throw new JwtException("单点登录场景 [{$scene}] 的 claims 缺少 {$this->ssoKey($config)}", 500);
            }
            // 新登录写入当前 jti，旧 token 校验时不再匹配即失效
            $this->cache->set($this->ssoCacheKey($scene, $uid), $payload['jti'], $ttl);
        }

        return FirebaseJwt::encode($payload, $this->secret($config), $this->algorithm($config));
    }

    /**
     * 按场景配置解析登录用户（user_model 回调）
     */
    public function user(array $claims, ?string $scene = null): mixed
    {
        $config = $this->sceneConfig($scene ?? $this->scene);
        $model = $config['user_model'] ?? null;
        if (!is_callable($model)) {
            return null;
        }
        $uid = $this->ssoValue($claims, $config);
        return $model($uid === '' ? null : $uid) ?? [];
    }
}
