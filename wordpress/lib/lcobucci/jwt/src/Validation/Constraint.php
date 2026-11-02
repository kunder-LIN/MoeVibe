<?php

declare (strict_types=1);
namespace MoeVibeVendor\Lcobucci\JWT\Validation;

use MoeVibeVendor\Lcobucci\JWT\Token;
interface Constraint
{
    /** @throws ConstraintViolation */
    public function assert(Token $token): void;
}
