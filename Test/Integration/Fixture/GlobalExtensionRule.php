<?php

/**
 * @copyright   Copyright (c) Vendic B.V https://vendic.nl/
 */

declare(strict_types=1);

namespace Vendic\AdminPasswordPolicy\Test\Integration\Fixture;

use Magento\Framework\Phrase;
use Magento\User\Model\User;
use Vendic\AdminPasswordPolicy\Rules\RuleInterface;

/**
 * Rejects every password; stands in for a rule a store adds in a global etc/di.xml.
 */
class GlobalExtensionRule implements RuleInterface
{
    public const MESSAGE = 'Rejected by the global extension rule.';

    public function validate(User $user): ?Phrase
    {
        return __('Rejected by the global extension rule.');
    }
}
