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
 * Rejects every password; stands in for a rule a store adds in etc/adminhtml/di.xml.
 */
class AreaExtensionRule implements RuleInterface
{
    public const MESSAGE = 'Rejected by the area extension rule.';

    public function validate(User $user): ?Phrase
    {
        return __('Rejected by the area extension rule.');
    }
}
