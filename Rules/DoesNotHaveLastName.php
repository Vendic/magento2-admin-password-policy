<?php declare(strict_types=1);
/**
 * @copyright   Copyright (c) Vendic B.V https://vendic.nl/
 */

namespace Vendic\AdminPasswordPolicy\Rules;

use Magento\Framework\Phrase;
use Magento\User\Model\User;

class DoesNotHaveLastName implements RuleInterface
{
    /**
     * Shorter values are skipped: they would reject too many passwords, and an empty value would reject all of them.
     */
    private const MIN_LENGTH = 3;

    public function validate(User $user): ?Phrase
    {
        $password = mb_strtolower((string)$user->getPassword());
        $lastName = mb_strtolower(trim((string)$user->getLastName()));

        if (mb_strlen($lastName) < self::MIN_LENGTH || !str_contains($password, $lastName)) {
            return null;
        }

        return __('Password should not contain your last name.');
    }
}
