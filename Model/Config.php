<?php declare(strict_types=1);
/**
 * @copyright   Copyright (c) Vendic B.V https://vendic.nl/
 */

namespace Vendic\AdminPasswordPolicy\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Serialize\SerializerInterface;

/**
 * The settings live in the admin section, which Magento only shows at default scope.
 */
class Config
{
    public const XML_PATH_INACTIVE_USERS_ENABLED = 'admin/password_policy/disable_inactive_users';
    public const XML_PATH_INACTIVE_USERS_REPORT_ONLY = 'admin/password_policy/inactive_users_report_only';
    public const XML_PATH_INACTIVE_USERS_DAYS = 'admin/password_policy/inactive_days';
    public const XML_PATH_INACTIVE_USERS_NEVER_LOGGED_IN = 'admin/password_policy/disable_never_logged_in_users';
    public const XML_PATH_INACTIVE_USERS_WHITELIST = 'admin/password_policy/inactive_user_whitelist';
    public const XML_PATH_FORBIDDEN_WORDS = 'admin/password_policy/forbidden_words';
    public const DEFAULT_INACTIVE_DAYS = 90;

    public function __construct(
        private ScopeConfigInterface $scopeConfig,
        private SerializerInterface $serialize
    ) {
    }

    public function isDisableInactiveUsersEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_INACTIVE_USERS_ENABLED);
    }

    public function isInactiveUsersReportOnly(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_INACTIVE_USERS_REPORT_ONLY);
    }

    public function getInactiveDays(): int
    {
        $days = (int)$this->scopeConfig->getValue(self::XML_PATH_INACTIVE_USERS_DAYS);

        return $days > 0 ? $days : self::DEFAULT_INACTIVE_DAYS;
    }

    /**
     * Whether users that never logged in are disabled too, counting from their creation date.
     */
    public function isDisableNeverLoggedInUsersEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_INACTIVE_USERS_NEVER_LOGGED_IN);
    }

    /**
     * @return int[]
     */
    public function getInactiveUsersWhitelist(): array
    {
        $users = (string)$this->scopeConfig->getValue(self::XML_PATH_INACTIVE_USERS_WHITELIST);
        $userIds = array_map('intval', explode(',', $users));

        return array_values(array_filter($userIds));
    }

    /**
     * @return string[] Trimmed and without empty values, so an empty row never rejects every password.
     */
    public function getForbiddenWords(): array
    {
        $wordItems = $this->scopeConfig->getValue(self::XML_PATH_FORBIDDEN_WORDS);

        if (empty($wordItems)) {
            return [];
        }

        if (is_string($wordItems)) {
            $wordItems = $this->serialize->unserialize($wordItems);
        }

        if (!is_array($wordItems)) {
            return [];
        }

        $words = [];
        foreach ($wordItems as $data) {
            $word = trim((string)(is_array($data) ? ($data['word'] ?? '') : ''));
            if ($word !== '') {
                $words[] = $word;
            }
        }

        return $words;
    }
}
