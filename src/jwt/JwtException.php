<?php
declare(strict_types=1);

namespace happy\admin\libs\jwt;

/**
 * JWT 业务异常。
 *
 * 统一在鉴权边界抛出，由调用方（基类/中间件）转换为 401 响应，
 * 不向上层泄露签名、密钥、缓存键等内部细节。
 */
class JwtException extends \RuntimeException
{
    /**
     * @param string $message 面向调用方的简短原因
     * @param int $code 业务状态码，默认 401
     * @param \Throwable|null $previous 原始异常（仅用于日志）
     */
    public function __construct(string $message, int $code = 401, ?\Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }
}
