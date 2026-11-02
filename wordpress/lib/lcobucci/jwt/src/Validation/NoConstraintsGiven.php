<?php

declare (strict_types=1);
namespace MoeVibeVendor\Lcobucci\JWT\Validation;

use MoeVibeVendor\Lcobucci\JWT\Exception;
use RuntimeException;
final class NoConstraintsGiven extends RuntimeException implements Exception
{
}
