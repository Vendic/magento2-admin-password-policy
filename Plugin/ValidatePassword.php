<?php declare(strict_types=1);
/**
 * @copyright   Copyright (c) Vendic B.V https://vendic.nl/
 */

namespace Vendic\AdminPasswordPolicy\Plugin;

use Magento\Framework\Validator\DataObject;
use Magento\User\Model\UserValidationRules;
use Vendic\AdminPasswordPolicy\Model\Validator\PasswordPolicyFactory;
use Vendic\AdminPasswordPolicy\Rules\RuleInterface;

/**
 * Adds the password policy rules to the rules Magento applies when an admin password is saved.
 *
 * Magento only calls addPasswordRules() when a user's password is set or changed, so saves that
 * leave the password alone (reset tokens, role changes, account details) are not validated.
 */
class ValidatePassword
{
    /**
     * @param PasswordPolicyFactory $passwordPolicyFactory
     * @param RuleInterface[] $rules
     */
    public function __construct(
        private PasswordPolicyFactory $passwordPolicyFactory,
        private array $rules = []
    ) {
    }

    /**
     * @param UserValidationRules $subject
     * @param DataObject $result
     * @return DataObject
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterAddPasswordRules(
        UserValidationRules $subject,
        DataObject $result
    ): DataObject {
        $result->addRule(
            $this->passwordPolicyFactory->create(['rules' => $this->rules])
        );

        return $result;
    }
}
