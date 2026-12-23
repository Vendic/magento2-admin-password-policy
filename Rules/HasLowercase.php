<?php declare(strict_types=1);
/**
 * @copyright   Copyright (c) Vendic B.V https://vendic.nl/
 */

namespace Vendic\AdminPasswordPolicy\Rules;

use Magento\Framework\Phrase;
use Magento\User\Model\User;
use Vendic\AdminPasswordPolicy\Rules\RuleInterface;

class HasLowercase implements RuleInterface
{

    public function validate(User $user): ?Phrase
    {
        $password = (string)$user->getPassword();
        if (preg_match('/[a-z]/', $password)) {
            return null;
        }

        return __('Password should contain at least one lowercase letter.');
    }
}
