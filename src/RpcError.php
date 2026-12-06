<?php
namespace Mcp;

/** JSON-RPC error — new RpcError(code, message) */
final class RpcError extends \Exception
{
    public function __construct(int $code, string $message)
    {
        parent::__construct($message, $code);
    }
}
