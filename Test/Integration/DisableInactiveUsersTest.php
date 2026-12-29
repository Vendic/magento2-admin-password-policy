<?php declare(strict_types=1);
/**
 * @copyright   Copyright (c) Vendic B.V https://vendic.nl/
 */

namespace Vendic\AdminPasswordPolicy\Test\Integration;

use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Module\Dir;
use Magento\Framework\Module\Dir\Reader as ModuleDirReader;
use Magento\Framework\ObjectManagerInterface;
use Magento\Integration\Api\AdminTokenServiceInterface;
use Magento\Integration\Api\Exception\UserTokenException;
use Magento\Integration\Api\UserTokenReaderInterface;
use Magento\Integration\Api\UserTokenValidatorInterface;
use Magento\TestFramework\Bootstrap as BootstrapConfig;
use Magento\TestFramework\Helper\Bootstrap;
use Magento\User\Model\ResourceModel\User as UserResource;
use Magento\User\Model\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Vendic\AdminPasswordPolicy\Cron\DisableInactiveUsers;
use Vendic\AdminPasswordPolicy\Model\Config;

/**
 * @magentoDbIsolation enabled
 */
class DisableInactiveUsersTest extends TestCase
{
    private const LONG_AGO = '2023-01-01 00:00:00';
    private const VALID_PASSWORD = 'Letmein1234!';

    private const CONFIG_PATHS = [
        'enabled' => Config::XML_PATH_INACTIVE_USERS_ENABLED,
        'report_only' => Config::XML_PATH_INACTIVE_USERS_REPORT_ONLY,
        'days' => Config::XML_PATH_INACTIVE_USERS_DAYS,
        'never_logged_in' => Config::XML_PATH_INACTIVE_USERS_NEVER_LOGGED_IN,
        'whitelist' => Config::XML_PATH_INACTIVE_USERS_WHITELIST,
    ];

    private ObjectManagerInterface $objectManager;
    private MutableScopeConfigInterface $config;
    private AdminTokenServiceInterface&Stub $tokenService;
    private LoggerInterface&Stub $logger;

    /**
     * @var array<string, mixed>
     */
    private array $originalConfig = [];

    /**
     * @var string[]
     */
    private array $logMessages = [];

    /**
     * @var array<int, array{level: string, message: string}>
     */
    private array $logEntries = [];

    /**
     * @var int[]
     */
    private array $revokedUserIds = [];

    protected function setUp(): void
    {
        $this->objectManager = Bootstrap::getObjectManager();
        $this->config = $this->objectManager->get(MutableScopeConfigInterface::class);
        foreach (self::CONFIG_PATHS as $key => $path) {
            $this->originalConfig[$key] = $this->config->getValue($path);
        }

        $this->tokenService = $this->createStub(AdminTokenServiceInterface::class);
        $this->tokenService->method('revokeAdminAccessToken')->willReturnCallback(function ($userId): bool {
            $this->revokedUserIds[] = (int)$userId;
            return true;
        });
        $this->logger = $this->createStub(LoggerInterface::class);
        foreach (['info', 'warning', 'error'] as $level) {
            $this->logger->method($level)->willReturnCallback(function (string $message) use ($level): void {
                $this->logMessages[] = $message;
                $this->logEntries[] = ['level' => $level, 'message' => $message];
            });
        }

        // Users already in the test database are recent, so only the users a test creates are inactive.
        $this->getConnection()->update($this->getUserTable(), ['logdate' => date('Y-m-d H:i:s')]);
    }

    protected function tearDown(): void
    {
        // The database rollback does not undo config set on the shared mutable config.
        foreach (self::CONFIG_PATHS as $key => $path) {
            $this->config->setValue($path, $this->originalConfig[$key], ScopeConfigInterface::SCOPE_TYPE_DEFAULT);
        }
    }

    /**
     * The shipped defaults keep the behaviour of 1.0.x: the job runs, after 90 days, and leaves users that never
     * logged in alone. Read from the module's own config.xml, so config set by another test cannot hide a changed
     * default.
     */
    public function testShippedDefaultsMatchTheEarlierBehaviour(): void
    {
        $configFile = $this->objectManager->get(ModuleDirReader::class)
            ->getModuleDir(Dir::MODULE_ETC_DIR, 'Vendic_AdminPasswordPolicy') . '/config.xml';
        $xml = simplexml_load_string((string)file_get_contents($configFile));
        $this->assertNotFalse($xml);
        $defaults = $xml->default->admin->password_policy;

        $this->assertSame('1', (string)$defaults->disable_inactive_users);
        $this->assertSame('0', (string)$defaults->inactive_users_report_only);
        $this->assertSame('90', (string)$defaults->inactive_days);
        $this->assertSame('0', (string)$defaults->disable_never_logged_in_users);
    }

    public function testDoesNothingWhenDisabled(): void
    {
        $userId = $this->createUser(self::LONG_AGO);
        $this->configure(['enabled' => '0']);

        $this->runCron();

        $this->assertTrue($this->isActive($userId));
        $this->assertSame([], $this->revokedUserIds);
        $this->assertSame([], $this->logMessages);
    }

    public function testReportOnlyDisablesNobody(): void
    {
        $userId = $this->createUser(self::LONG_AGO, 'report_only_user');
        $this->configure(['report_only' => '1']);

        $this->runCron();

        $this->assertTrue($this->isActive($userId));
        $this->assertSame([], $this->revokedUserIds);
        $this->assertCount(1, $this->logMessages);
        $this->assertStringContainsString('report only', $this->logMessages[0]);
        $this->assertStringContainsString('report_only_user', $this->logMessages[0]);
    }

    public function testDisablesInactiveUsers(): void
    {
        $recentlyLoggedIn = $this->createUser(date('Y-m-d H:i:s'));
        $loggedInLongAgo = $this->createUser(self::LONG_AGO, 'logged_in_long_ago');
        $secondLoggedInLongAgo = $this->createUser('2023-02-01 00:00:00', 'second_logged_in_long_ago');
        $whitelisted = $this->createUser(self::LONG_AGO);
        $alreadyInactive = $this->createUser(self::LONG_AGO, null, null, false);
        $this->configure(['whitelist' => $whitelisted . ',']);

        $this->runCron();

        $this->assertTrue($this->isActive($recentlyLoggedIn));
        $this->assertFalse($this->isActive($loggedInLongAgo));
        $this->assertFalse($this->isActive($secondLoggedInLongAgo));
        $this->assertTrue($this->isActive($whitelisted));
        $this->assertFalse($this->isActive($alreadyInactive));

        $this->assertEqualsCanonicalizing([$loggedInLongAgo, $secondLoggedInLongAgo], $this->revokedUserIds);
        $this->assertCount(1, $this->logMessages);
        $this->assertStringContainsString('"logged_in_long_ago"', $this->logMessages[0]);
        $this->assertStringContainsString('"second_logged_in_long_ago"', $this->logMessages[0]);
    }

    /**
     * As in 1.0.x, a user without a logdate is never disabled unless the never-logged-in setting is on.
     */
    public function testKeepsUsersWhoNeverLoggedInWhenTheSettingIsOff(): void
    {
        $loggedInLongAgo = $this->createUser(self::LONG_AGO, 'logged_in_long_ago');
        $neverLoggedInCreatedLongAgo = $this->createUser(null, 'created_long_ago', self::LONG_AGO);
        $this->configure(['never_logged_in' => '0']);

        $this->runCron();

        $this->assertFalse($this->isActive($loggedInLongAgo));
        $this->assertTrue($this->isActive($neverLoggedInCreatedLongAgo));
        $this->assertSame([$loggedInLongAgo], $this->revokedUserIds);
        $this->assertCount(1, $this->logMessages);
        $this->assertStringNotContainsString('created_long_ago', $this->logMessages[0]);
    }

    public function testDisablesUsersWhoNeverLoggedInByCreationDateWhenTheSettingIsOn(): void
    {
        $neverLoggedInCreatedLongAgo = $this->createUser(null, 'created_long_ago', self::LONG_AGO);
        $neverLoggedInCreatedRecently = $this->createUser(null, 'created_recently');
        $this->configure(['never_logged_in' => '1']);

        $this->runCron();

        $this->assertFalse($this->isActive($neverLoggedInCreatedLongAgo));
        $this->assertTrue($this->isActive($neverLoggedInCreatedRecently));
        $this->assertSame([$neverLoggedInCreatedLongAgo], $this->revokedUserIds);
        $this->assertCount(1, $this->logMessages);
        $this->assertStringContainsString('"created_long_ago"', $this->logMessages[0]);
        $this->assertStringNotContainsString('created_recently', $this->logMessages[0]);
    }

    /**
     * Report-only lists the same users a real run would disable.
     *
     * @dataProvider neverLoggedInSettingProvider
     */
    #[DataProvider('neverLoggedInSettingProvider')]
    public function testReportOnlyFollowsTheNeverLoggedInSetting(string $setting, bool $listed): void
    {
        $neverLoggedInCreatedLongAgo = $this->createUser(null, 'created_long_ago', self::LONG_AGO);
        $this->createUser(self::LONG_AGO, 'logged_in_long_ago');
        $this->configure(['report_only' => '1', 'never_logged_in' => $setting]);

        $this->runCron();

        $this->assertTrue($this->isActive($neverLoggedInCreatedLongAgo));
        $this->assertCount(1, $this->logMessages);
        $this->assertStringContainsString('"logged_in_long_ago"', $this->logMessages[0]);
        $this->assertSame($listed, str_contains($this->logMessages[0], '"created_long_ago"'));
    }

    public static function neverLoggedInSettingProvider(): array
    {
        return [
            'off' => ['0', false],
            'on' => ['1', true],
        ];
    }

    public function testRevokesTheAdminTokensOfDisabledUsers(): void
    {
        $userId = $this->createUser(self::LONG_AGO, 'token_user');
        $this->assignRole($userId, BootstrapConfig::ADMIN_ROLE_ID);
        $token = $this->objectManager->get(AdminTokenServiceInterface::class)
            ->createAdminAccessToken('token_user', self::VALID_PASSWORD);
        // The login sets a recent logdate.
        $this->getConnection()->update(
            $this->getUserTable(),
            ['logdate' => self::LONG_AGO],
            ['user_id = ?' => $userId]
        );
        $tokenReader = $this->objectManager->get(UserTokenReaderInterface::class);
        $tokenValidator = $this->objectManager->get(UserTokenValidatorInterface::class);
        // Throws if the token is not usable before the run.
        $tokenValidator->validate($tokenReader->read($token));
        $this->configure([]);

        $this->objectManager->create(DisableInactiveUsers::class, ['logger' => $this->logger])->execute();

        $this->assertFalse($this->isActive($userId));
        // JWT tokens are marked as revoked and fail validation; opaque tokens are deleted and can no longer be read.
        try {
            $userToken = $tokenReader->read($token);
        } catch (UserTokenException) {
            $this->addToAssertionCount(1);
            return;
        }
        try {
            $tokenValidator->validate($userToken);
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
            return;
        }
        $this->fail('The admin token of the disabled user can still be read and validated.');
    }

    public function testFailedTokenRevocationIsLoggedAndTheNextUserIsStillProcessed(): void
    {
        $first = $this->createUser(self::LONG_AGO, 'revocation_fails');
        $second = $this->createUser('2023-02-01 00:00:00', 'revocation_works');
        $this->tokenService = $this->createStub(AdminTokenServiceInterface::class);
        $this->tokenService->method('revokeAdminAccessToken')->willReturnCallback(function ($userId) use ($first) {
            if ((int)$userId === $first) {
                throw new RuntimeException('Token storage unavailable');
            }
            $this->revokedUserIds[] = (int)$userId;
            return true;
        });
        $this->configure([]);

        $this->runCron();

        $this->assertFalse($this->isActive($first));
        $this->assertFalse($this->isActive($second));
        $this->assertSame([$second], $this->revokedUserIds);
        $failures = $this->getLogEntriesContaining('could not revoke');
        $this->assertCount(1, $failures);
        $this->assertSame('warning', $failures[0]['level']);
        $this->assertStringContainsString('"revocation_fails"', $failures[0]['message']);
        $this->assertStringContainsString('Token storage unavailable', $failures[0]['message']);
    }

    public function testConfiguredNumberOfDays(): void
    {
        $tenDaysAgo = $this->createUser(date('Y-m-d H:i:s', strtotime('-10 days')));
        $fiveDaysAgo = $this->createUser(date('Y-m-d H:i:s', strtotime('-5 days')));
        $this->configure(['days' => '7']);

        $this->runCron();

        $this->assertFalse($this->isActive($tenDaysAgo));
        $this->assertTrue($this->isActive($fiveDaysAgo));
    }

    public function testKeepsTheLastActiveAdmin(): void
    {
        $this->getConnection()->update(
            $this->getUserTable(),
            ['logdate' => self::LONG_AGO],
            ['is_active = ?' => 1]
        );
        $mostRecent = $this->createUser('2023-06-01 00:00:00', 'most_recent_admin');
        $older = $this->createUser('2023-03-01 00:00:00');
        $this->assignRole($mostRecent, BootstrapConfig::ADMIN_ROLE_ID);
        $this->assignRole($older, BootstrapConfig::ADMIN_ROLE_ID);
        $this->configure([]);

        $this->runCron();

        $this->assertTrue($this->isActive($mostRecent));
        $this->assertFalse($this->isActive($older));
        $this->assertSame(1, $this->countActiveUsers());
        $this->assertStringContainsString('"most_recent_admin"', implode("\n", $this->logMessages));
    }

    /**
     * With the setting off, an administrator that never logged in is not a candidate, so it is the administrator
     * that stays and the guard keeps nobody else. With the setting on, both are candidates and the guard keeps the
     * most recently active one by COALESCE(logdate, created).
     *
     * @dataProvider neverLoggedInAdministratorProvider
     */
    #[DataProvider('neverLoggedInAdministratorProvider')]
    public function testTheGuardFollowsTheNeverLoggedInSetting(
        string $setting,
        bool $loggedInStays,
        bool $neverLoggedInStays
    ): void {
        $this->deactivateExistingUsers();
        $loggedIn = $this->createUser('2023-06-01 00:00:00', 'logged_in_admin');
        $this->assignRole($loggedIn, BootstrapConfig::ADMIN_ROLE_ID);
        $neverLoggedIn = $this->createUser(null, 'never_logged_in_admin', self::LONG_AGO);
        $this->assignRole($neverLoggedIn, BootstrapConfig::ADMIN_ROLE_ID);
        $this->configure(['never_logged_in' => $setting]);

        $this->runCron();

        $this->assertSame($loggedInStays, $this->isActive($loggedIn));
        $this->assertSame($neverLoggedInStays, $this->isActive($neverLoggedIn));
        $this->assertSame(1, $this->countActiveUsers());
        $this->assertSame(
            $setting === '1',
            $this->getLogEntriesContaining('the last member of the protected group') !== []
        );
    }

    public static function neverLoggedInAdministratorProvider(): array
    {
        return [
            'off' => ['0', false, true],
            'on' => ['1', true, false],
        ];
    }

    /**
     * A user without a role cannot sign in, so it does not count as the admin that stays.
     *
     * @dataProvider rolelessUserLogdateProvider
     */
    #[DataProvider('rolelessUserLogdateProvider')]
    public function testKeepsTheSoleAdministratorNextToANewerUserWithoutARole(string $rolelessLogdate): void
    {
        $this->deactivateExistingUsers();
        $administrator = $this->createUser(self::LONG_AGO, 'sole_administrator');
        $this->assignRole($administrator, BootstrapConfig::ADMIN_ROLE_ID);
        $this->createUser($rolelessLogdate, 'roleless_user');
        $this->configure([]);

        $this->runCron();

        $this->assertTrue($this->isActive($administrator));
        $this->assertStringContainsString('"sole_administrator"', implode("\n", $this->logMessages));
    }

    public static function rolelessUserLogdateProvider(): array
    {
        return [
            'inactive' => ['2023-06-01 00:00:00'],
            'recent' => [date('Y-m-d H:i:s')],
        ];
    }

    /**
     * Without any role among the active users, all of them are protected, so one account stays active.
     */
    public function testKeepsTheMostRecentUserWhenNoActiveUserHasARole(): void
    {
        $this->deactivateExistingUsers();
        $older = $this->createUser(self::LONG_AGO, 'older_roleless_user');
        $newer = $this->createUser('2023-06-01 00:00:00', 'newer_roleless_user');
        $this->configure([]);

        $this->runCron();

        $this->assertTrue($this->isActive($newer));
        $this->assertFalse($this->isActive($older));
        $this->assertSame(1, $this->countActiveUsers());
        $this->assertSame([$older], $this->revokedUserIds);
        $kept = $this->getLogEntriesContaining('kept admin user "newer_roleless_user"');
        $this->assertCount(1, $kept);
        $this->assertSame('warning', $kept[0]['level']);
        $this->assertStringContainsString('the last member of the protected group', $kept[0]['message']);
    }

    public function testKeepsAFullAccessAdministratorNextToARestrictedUser(): void
    {
        $this->deactivateExistingUsers();
        $administrator = $this->createUser(self::LONG_AGO, 'full_access_admin');
        $this->assignRole($administrator, BootstrapConfig::ADMIN_ROLE_ID);
        $restricted = $this->createUser('2023-06-01 00:00:00', 'restricted_admin');
        $this->assignRole($restricted, $this->createRestrictedRole());
        $this->configure([]);

        $this->runCron();

        $this->assertTrue($this->isActive($administrator));
        $this->assertFalse($this->isActive($restricted));
        $this->assertSame(1, $this->countActiveUsers());
    }

    public function testKeepsAnInactiveAdministratorNextToAWhitelistedRestrictedUser(): void
    {
        $this->deactivateExistingUsers();
        $administrator = $this->createUser(self::LONG_AGO, 'full_access_admin');
        $this->assignRole($administrator, BootstrapConfig::ADMIN_ROLE_ID);
        $restricted = $this->createUser(self::LONG_AGO, 'whitelisted_restricted_admin');
        $this->assignRole($restricted, $this->createRestrictedRole());
        $this->configure(['whitelist' => (string)$restricted]);

        $this->runCron();

        $this->assertTrue($this->isActive($administrator));
        $this->assertTrue($this->isActive($restricted));
        $this->assertSame([], $this->revokedUserIds);
    }

    public function testReportOnlyKeepsTheSameAdministrator(): void
    {
        $this->deactivateExistingUsers();
        $administrator = $this->createUser(self::LONG_AGO, 'full_access_admin');
        $this->assignRole($administrator, BootstrapConfig::ADMIN_ROLE_ID);
        $restricted = $this->createUser('2023-06-01 00:00:00', 'restricted_admin');
        $this->assignRole($restricted, $this->createRestrictedRole());
        $this->configure(['report_only' => '1']);

        $this->runCron();

        $this->assertTrue($this->isActive($administrator));
        $this->assertTrue($this->isActive($restricted));
        $log = implode("\n", $this->logMessages);
        $this->assertStringContainsString('would keep admin user "full_access_admin"', $log);
        $this->assertStringContainsString('would disable admin users inactive for more than 90 days: "restricted_admin"', $log);
    }

    /**
     * @return array<int, array{level: string, message: string}>
     */
    private function getLogEntriesContaining(string $text): array
    {
        return array_values(array_filter(
            $this->logEntries,
            static fn (array $entry): bool => str_contains($entry['message'], $text)
        ));
    }

    private function runCron(): void
    {
        $this->objectManager->create(DisableInactiveUsers::class, [
            'adminTokenService' => $this->tokenService,
            'logger' => $this->logger,
        ])->execute();
    }

    /**
     * Sets all five settings, so a test never depends on what an earlier test left behind.
     *
     * @param array{
     *     enabled?: string,
     *     report_only?: string,
     *     days?: string,
     *     never_logged_in?: string,
     *     whitelist?: string
     * } $values
     */
    private function configure(array $values): void
    {
        $values += [
            'enabled' => '1',
            'report_only' => '0',
            'days' => '90',
            'never_logged_in' => '0',
            'whitelist' => '',
        ];
        foreach (self::CONFIG_PATHS as $key => $path) {
            $this->config->setValue($path, $values[$key], ScopeConfigInterface::SCOPE_TYPE_DEFAULT);
        }
    }

    private function createUser(
        ?string $logdate,
        ?string $username = null,
        ?string $created = null,
        bool $isActive = true
    ): int {
        $username = $username ?? 'inactive_test_' . uniqid();
        $user = $this->objectManager->get(UserFactory::class)->create()->setData([
            'username' => $username,
            'firstname' => 'John',
            'lastname' => 'Doe',
            'email' => $username . '@example.com',
            'password' => self::VALID_PASSWORD,
            'is_active' => (int)$isActive,
        ]);
        $this->objectManager->get(UserResource::class)->save($user);

        $data = ['logdate' => $logdate];
        if ($created !== null) {
            $data['created'] = $created;
        }
        $this->getConnection()->update($this->getUserTable(), $data, ['user_id = ?' => $user->getId()]);

        return (int)$user->getId();
    }

    /**
     * Assigns a role like the user resource model does when a user is saved with a role.
     */
    private function assignRole(int $userId, int $roleId): void
    {
        $this->getConnection()->insert($this->getTable('authorization_role'), [
            'parent_id' => $roleId,
            'tree_level' => 2,
            'sort_order' => 0,
            'role_type' => 'U',
            'user_id' => $userId,
            'user_type' => '2',
            'role_name' => 'user_' . $userId,
        ]);
    }

    /**
     * @return int A role that may manage orders but has no full access.
     */
    private function createRestrictedRole(): int
    {
        $connection = $this->getConnection();
        $connection->insert($this->getTable('authorization_role'), [
            'parent_id' => 0,
            'tree_level' => 1,
            'sort_order' => 0,
            'role_type' => 'G',
            'user_id' => 0,
            'user_type' => '2',
            'role_name' => 'restricted_test_role',
        ]);
        $roleId = (int)$connection->lastInsertId($this->getTable('authorization_role'));
        foreach (['Magento_Backend::all' => 'deny', 'Magento_Sales::sales' => 'allow'] as $resource => $permission) {
            $connection->insert($this->getTable('authorization_rule'), [
                'role_id' => $roleId,
                'resource_id' => $resource,
                'permission' => $permission,
            ]);
        }

        return $roleId;
    }

    private function deactivateExistingUsers(): void
    {
        $this->getConnection()->update($this->getUserTable(), ['is_active' => 0]);
    }

    private function countActiveUsers(): int
    {
        return (int)$this->getConnection()->fetchOne(
            $this->getConnection()->select()->from($this->getUserTable(), ['COUNT(*)'])->where('is_active = ?', 1)
        );
    }

    private function isActive(int $userId): bool
    {
        return (bool)$this->getConnection()->fetchOne(
            $this->getConnection()->select()
                ->from($this->getUserTable(), ['is_active'])
                ->where('user_id = ?', $userId)
        );
    }

    private function getConnection(): AdapterInterface
    {
        return $this->objectManager->get(ResourceConnection::class)->getConnection();
    }

    private function getUserTable(): string
    {
        return $this->getTable('admin_user');
    }

    private function getTable(string $name): string
    {
        return $this->objectManager->get(ResourceConnection::class)->getTableName($name);
    }
}
