<?php declare(strict_types=1);
/**
 * @copyright   Copyright (c) Vendic B.V https://vendic.nl/
 */

namespace Vendic\AdminPasswordPolicy\Exception;

use Magento\Framework\Validator\Exception;

/**
 * @deprecated No longer thrown: a password that breaks the policy now fails Magento's own validation, which throws
 *     the parent class with one message per broken rule.
 * @see \Magento\Framework\Validator\Exception
 */
class InvalidPasswordException extends Exception
{
}
