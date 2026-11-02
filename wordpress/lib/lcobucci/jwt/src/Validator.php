<?php

declare (strict_types=1);
namespace MoeVibeVendor\Lcobucci\JWT;

use MoeVibeVendor\Lcobucci\JWT\Validation\Constraint;
use MoeVibeVendor\Lcobucci\JWT\Validation\NoConstraintsGiven;
use MoeVibeVendor\Lcobucci\JWT\Validation\RequiredConstraintsViolated;
interface Validator
{
    /**
     * @throws RequiredConstraintsViolated
     * @throws NoConstraintsGiven
     */
    public function assert(Token $token, Constraint ...$constraints): void;
    /** @throws NoConstraintsGiven */
    public function validate(Token $token, Constraint ...$constraints): bool;
}
