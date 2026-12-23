<?php declare(strict_types=1);
/**
 * @copyright   Copyright (c) Vendic B.V https://vendic.nl/
 */

namespace Vendic\AdminPasswordPolicy\Rules;

use Magento\Framework\Phrase;
use Magento\User\Model\User;

class DoesNotHaveEmail implements RuleInterface
{
    public function validate(User $user): ?Phrase
    {
        $password = mb_strtolower((string)$user->getPassword());
        $email = mb_strtolower(trim((string)$user->getEmail()));

        if ($email === '' || !str_contains($password, $email)) {
            return null;
        }

        return __('Password should not contain your email.');
    }
}
