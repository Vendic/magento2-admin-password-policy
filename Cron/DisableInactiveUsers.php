<?php declare(strict_types=1);
/**
 * @copyright   Copyright (c) Vendic B.V https://vendic.nl/
 */

namespace Vendic\AdminPasswordPolicy\Cron;

use DateTime;
use DateTimeZone;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Stdlib\DateTime as MagentoDateTime;
use Magento\Integration\Api\AdminTokenServiceInterface;
use Psr\Log\LoggerInterface;
use Throwable;
use Vendic\AdminPasswordPolicy\Model\Config;

/**
 * Disables active admin users that have not logged in (or, if they never did, were not created) within the
 * configured number of days. Off by default; see the Password Policy settings under Stores > Configuration >
 * Advanced > Admin.
 */
class DisableInactiveUsers
{
    private const USER_TABLE = 'admin_user';

    public function __construct(
        private ResourceConnection $resourceConnection,
        private MagentoDateTime $dateTime,
        private Config $config,
        private AdminTokenServiceInterface $adminTokenService,
        private LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        if (!$this->config->isDisableInactiveUsersEnabled()) {
            return;
        }

        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::USER_TABLE);
        $days = $this->config->getInactiveDays();
        $users = $this->getInactiveUsers($connection, $table, $days);
        if ($users === []) {
            return;
        }

        $activeCount = (int)$connection->fetchOne(
            $connection->select()->from($table, ['COUNT(*)'])->where('is_active = ?', 1)
        );
        if (count($users) >= $activeCount) {
            // Never lock everyone out: the most recently active admin stays active.
            $keptUsername = array_pop($users);
            $this->logger->warning(sprintf(
                'Admin password policy: kept admin user "%s" active although it has been inactive for more than '
                . '%d days, because it is the last active admin user.',
                $keptUsername,
                $days
            ));
        }

        if ($users === []) {
            return;
        }

        $usernames = implode('", "', $users);
        if ($this->config->isInactiveUsersReportOnly()) {
            $this->logger->info(sprintf(
                'Admin password policy (report only): would disable admin users inactive for more than %d days: "%s"',
                $days,
                $usernames
            ));
            return;
        }

        $userIds = array_keys($users);
        $connection->update($table, ['is_active' => 0], ['user_id IN (?)' => $userIds]);
        foreach ($userIds as $userId) {
            $this->revokeTokens((int)$userId, (string)$users[$userId]);
        }

        $this->logger->info(sprintf(
            'Admin password policy: disabled admin users inactive for more than %d days: "%s"',
            $days,
            $usernames
        ));
    }

    /**
     * @return array<int, string> Usernames by user ID, least recently active first.
     */
    private function getInactiveUsers(AdapterInterface $connection, string $table, int $days): array
    {
        $expiredDate = (new DateTime('now', new DateTimeZone('UTC')))->modify(sprintf('-%d days', $days));
        $lastActivity = 'COALESCE(logdate, created)';

        $select = $connection->select()
            ->from($table, ['user_id', 'username'])
            ->where('is_active = ?', 1)
            ->where($lastActivity . ' <= ?', $this->dateTime->formatDate($expiredDate))
            ->order($lastActivity . ' ASC')
            ->order('user_id ASC');

        $whitelistIds = $this->config->getInactiveUsersWhitelist();
        if ($whitelistIds !== []) {
            $select->where('user_id NOT IN (?)', $whitelistIds);
        }

        return $connection->fetchPairs($select);
    }

    /**
     * Saving the user model revokes its admin tokens; this direct update has to do it itself.
     */
    private function revokeTokens(int $userId, string $username): void
    {
        try {
            $this->adminTokenService->revokeAdminAccessToken($userId);
        } catch (Throwable $exception) {
            $this->logger->error(sprintf(
                'Admin password policy: could not revoke the admin tokens of disabled admin user "%s": %s',
                $username,
                $exception->getMessage()
            ));
        }
    }
}
