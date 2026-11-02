<?php

declare (strict_types=1);
namespace MoeVibeVendor\Lcobucci\JWT\Signer\Hmac;

use MoeVibeVendor\Lcobucci\JWT\Signer\Hmac;
final class Sha256 extends Hmac
{
    public function algorithmId(): string
    {
        return 'HS256';
    }
    public function algorithm(): string
    {
        return 'sha256';
    }
    public function minimumBitsLengthForKey(): int
    {
        return 256;
    }
}
