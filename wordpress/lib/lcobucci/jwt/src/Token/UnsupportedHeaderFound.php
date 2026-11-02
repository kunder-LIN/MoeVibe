<?php

declare (strict_types=1);
namespace MoeVibeVendor\Lcobucci\JWT\Token;

use InvalidArgumentException;
use MoeVibeVendor\Lcobucci\JWT\Exception;
final class UnsupportedHeaderFound extends InvalidArgumentException implements Exception
{
    public static function encryption(): self
    {
        return new self('Encryption is not supported yet');
    }
}
