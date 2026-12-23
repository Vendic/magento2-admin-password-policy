<?php declare(strict_types=1);
/**
 * @copyright   Copyright (c) Vendic B.V https://vendic.nl/
 */

namespace Vendic\AdminPasswordPolicy\Model\Validator;

use Laminas\Validator\ValidatorInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\User\Model\User;
use Vendic\AdminPasswordPolicy\Rules\RuleInterface;

/**
 * Runs the password policy rules against an admin user whose password is being saved.
 */
class PasswordPolicy implements ValidatorInterface
{
    /**
     * @var string[]
     */
    private array $messages = [];

    /**
     * @param EncryptorInterface $encryptor
     * @param RuleInterface[] $rules
     */
    public function __construct(
        private EncryptorInterface $encryptor,
        private array $rules = []
    ) {
    }

    /**
     * Validates the password of a user model that is being saved.
     *
     * Anything else is accepted: the setup commands (setup:install, admin:user:create) validate a
     * plain data object, and those keep Magento's own password rules only.
     *
     * @param mixed $value
     * @return bool
     */
    public function isValid($value): bool
    {
        $this->messages = [];

        if (!$value instanceof User) {
            return true;
        }

        // Magento builds a user's validation rules once and reuses them for later saves of the same
        // instance, so check here too that this save sets a password, like User::_willSavePassword().
        if (!$this->willSavePassword($value)) {
            return true;
        }

        // At login Magento re-saves the current password to upgrade an old hash: not a new password.
        if ($value->getData('force_new_password') && $this->isCurrentPassword($value)) {
            return true;
        }

        // An empty password is reported by Magento's own "Password is required" rule.
        if ((string)$value->getPassword() === '') {
            return true;
        }

        foreach ($this->rules as $code => $rule) {
            $message = $rule->validate($value);
            if ($message !== null) {
                $this->messages[(string)$code] = (string)$message;
            }
        }

        return $this->messages === [];
    }

    /**
     * @return string[]
     */
    public function getMessages(): array
    {
        return $this->messages;
    }

    private function willSavePassword(User $user): bool
    {
        return $user->isObjectNew() || ($user->hasData('password') && $user->dataHasChangedFor('password'));
    }

    /**
     * Whether the password being saved is the one the existing user already has.
     */
    private function isCurrentPassword(User $user): bool
    {
        $currentHash = (string)$user->getOrigData('password');
        if ($user->isObjectNew() || $currentHash === '') {
            return false;
        }

        return $this->encryptor->isValidHash((string)$user->getPassword(), $currentHash);
    }
}
