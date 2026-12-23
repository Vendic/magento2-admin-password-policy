<?php declare(strict_types=1);
/**
 * @copyright   Copyright (c) Vendic B.V https://vendic.nl/
 */

namespace Vendic\AdminPasswordPolicy\Cron;

use DateTime;
use DateTimeZone;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Stdlib\DateTime as MagentoDateTime;
use Magento\Integration\Api\AdminTokenServiceInterface;
use Psr\Log\LoggerInterface;
use Throwable;
use Vendic\AdminPasswordPolicy\Model\Config;

/**
 * Disables active admin users that have not logged in within the configured number of days. Users that never logged
 * in are left alone, unless the never-logged-in setting is on: then they count from their creation date. On by
 * default, like the job in 1.0.x; see the Password Policy settings under Stores > Configuration > Advanced > Admin.
 */
class DisableInactiveUsers
{
    private const USER_TABLE = 'admin_user';
    private const ROLE_TABLE = 'authorization_role';
    private const RULE_TABLE = 'authorization_rule';
    private const FULL_ACCESS_RESOURCE = 'Magento_Backend::all';
    private const LAST_LOGIN = 'logdate';
    private const LAST_ACTIVITY = 'COALESCE(logdate, created)';

    public function __construct(
        private ResourceConnection $resourceConnection,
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
        $days = $this->config->getInactiveDays();
        $cutoff = (new DateTime('now', new DateTimeZone('UTC')))
            ->modify(sprintf('-%d days', $days))
            ->format(MagentoDateTime::DATETIME_PHP_FORMAT);
        // A NULL logdate never matches the cutoff, so without the setting users that never logged in stay active.
        $inactivity = $this->config->isDisableNeverLoggedInUsersEnabled() ? self::LAST_ACTIVITY : self::LAST_LOGIN;

        if ($this->config->isInactiveUsersReportOnly()) {
            $users = $this->selectUsersToDisable($connection, $inactivity, $cutoff, $days, true);
            if ($users !== []) {
                $this->logger->info(sprintf(
                    'Admin password policy (report only): would disable admin users inactive for more than %d '
                    . 'days: "%s"',
                    $days,
                    implode('", "', $users)
                ));
            }
            return;
        }

        $disabled = [];
        $connection->beginTransaction();
        try {
            $users = $this->selectUsersToDisable($connection, $inactivity, $cutoff, $days, false);
            foreach ($users as $userId => $username) {
                // Only if the user is still active and inactive, should anything have changed since the selection.
                $affected = $connection->update(
                    $this->getTable(self::USER_TABLE),
                    ['is_active' => 0],
                    [
                        'user_id = ?' => $userId,
                        'is_active = ?' => 1,
                        $inactivity . ' <= ?' => $cutoff,
                    ]
                );
                if ($affected === 1) {
                    $disabled[$userId] = $username;
                }
            }
            $connection->commit();
        } catch (Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }

        if ($disabled === []) {
            return;
        }

        $this->logger->info(sprintf(
            'Admin password policy: disabled admin users inactive for more than %d days: "%s"',
            $days,
            implode('", "', $disabled)
        ));
        foreach ($disabled as $userId => $username) {
            $this->revokeTokens((int)$userId, (string)$username);
        }
    }

    /**
     * Selects the active admin users that have been inactive since the cutoff, except the whitelisted ones and the
     * last member of the protected group.
     *
     * Of the active users, the ones with full access (an administrator role) are protected, or the ones with any
     * role when no active user has full access, or all of them when none has a role. When the run would disable
     * every protected user, the most recently active one of them stays active.
     *
     * In report-only mode nothing is locked; otherwise the selected rows stay locked until the transaction ends.
     *
     * @param AdapterInterface $connection
     * @param string $inactivity The column or expression compared with the cutoff: the last login, or the last
     *     login or else the creation date.
     * @param string $cutoff
     * @param int $days
     * @param bool $reportOnly
     * @return array<int, string> Usernames by user ID, least recently active first.
     */
    private function selectUsersToDisable(
        AdapterInterface $connection,
        string $inactivity,
        string $cutoff,
        int $days,
        bool $reportOnly
    ): array {
        $select = $connection->select()
            ->from($this->getTable(self::USER_TABLE), [
                'user_id',
                'username',
                'is_inactive' => new Expression($connection->quoteInto($inactivity . ' <= ?', $cutoff)),
            ])
            ->where('is_active = ?', 1)
            ->order(self::LAST_ACTIVITY . ' ASC')
            ->order('user_id ASC');
        if (!$reportOnly) {
            $select->forUpdate(true);
        }

        $usernames = [];
        $inactiveUserIds = [];
        foreach ($connection->fetchAll($select) as $row) {
            $userId = (int)$row['user_id'];
            $usernames[$userId] = (string)$row['username'];
            if ((int)$row['is_inactive'] === 1) {
                $inactiveUserIds[] = $userId;
            }
        }

        $candidateIds = array_values(array_diff($inactiveUserIds, $this->config->getInactiveUsersWhitelist()));
        if ($candidateIds === []) {
            return [];
        }

        $protectedIds = $this->getProtectedUserIds($connection, array_keys($usernames));
        if (array_diff($protectedIds, $candidateIds) === []) {
            // Candidates are ordered least recently active first, so the last protected one is the most recent.
            // Without the never-logged-in setting every candidate has a logdate, so this is the latest login.
            $protectedCandidateIds = array_values(array_intersect($candidateIds, $protectedIds));
            $keptId = $protectedCandidateIds[count($protectedCandidateIds) - 1];
            $candidateIds = array_values(array_diff($candidateIds, [$keptId]));
            $this->logger->warning(sprintf(
                'Admin password policy%s: %s admin user "%s" active although it has been inactive for more than '
                . '%d days, because it is the last member of the protected group.',
                $reportOnly ? ' (report only)' : '',
                $reportOnly ? 'would keep' : 'kept',
                $usernames[$keptId],
                $days
            ));
        }

        $users = [];
        foreach ($candidateIds as $userId) {
            $users[$userId] = $usernames[$userId];
        }

        return $users;
    }

    /**
     * The active users with full access, or with any role when none of them has full access. All active users
     * when none of them has a role.
     *
     * @param AdapterInterface $connection
     * @param int[] $activeUserIds
     * @return int[]
     */
    private function getProtectedUserIds(AdapterInterface $connection, array $activeUserIds): array
    {
        $roleSelect = $connection->select()
            ->distinct()
            ->from(['user_role' => $this->getTable(self::ROLE_TABLE)], ['user_id'])
            ->where('user_role.parent_id > ?', 0)
            ->where('user_role.user_type = ?', (string)UserContextInterface::USER_TYPE_ADMIN)
            ->where('user_role.user_id IN (?)', $activeUserIds);
        $roleUserIds = array_map('intval', $connection->fetchCol($roleSelect));

        $fullAccessSelect = (clone $roleSelect)
            ->join(
                ['rule' => $this->getTable(self::RULE_TABLE)],
                'rule.role_id = user_role.parent_id',
                []
            )
            ->where('rule.resource_id = ?', self::FULL_ACCESS_RESOURCE)
            ->where('rule.permission = ?', 'allow');
        $fullAccessUserIds = array_map('intval', $connection->fetchCol($fullAccessSelect));

        if ($fullAccessUserIds !== []) {
            return $fullAccessUserIds;
        }

        return $roleUserIds !== [] ? $roleUserIds : $activeUserIds;
    }

    /**
     * Saving the user model revokes its admin tokens; the direct update has to do it itself. Best effort: the users
     * are already disabled, and a failure is logged.
     */
    private function revokeTokens(int $userId, string $username): void
    {
        try {
            $this->adminTokenService->revokeAdminAccessToken($userId);
        } catch (Throwable $exception) {
            $this->logger->warning(sprintf(
                'Admin password policy: could not revoke the admin tokens of disabled admin user "%s": %s',
                $username,
                $exception->getMessage()
            ));
        }
    }

    private function getTable(string $name): string
    {
        return $this->resourceConnection->getTableName($name);
    }
}
