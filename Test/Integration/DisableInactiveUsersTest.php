<?php declare(strict_types=1);
/**
 * @copyright   Copyright (c) Vendic B.V https://vendic.nl/
 */

namespace Vendic\AdminPasswordPolicy\Test\Integration;

use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Integration\Api\AdminTokenServiceInterface;
use Magento\Integration\Api\UserTokenReaderInterface;
use Magento\Integration\Api\UserTokenValidatorInterface;
use Magento\TestFramework\Bootstrap as BootstrapConfig;
use Magento\TestFramework\Helper\Bootstrap;
use Magento\User\Model\ResourceModel\User as UserResource;
use Magento\User\Model\UserFactory;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Vendic\AdminPasswordPolicy\Cron\DisableInactiveUsers;
use Vendic\AdminPasswordPolicy\Model\Config;

/**
 * @magentoDbIsolation enabled
 */
class DisableInactiveUsersTest extends TestCase
{
    private const LONG_AGO = '2023-01-01 00:00:00';

    private ObjectManagerInterface $objectManager;
    private MutableScopeConfigInterface $config;
    private AdminTokenServiceInterface&Stub $tokenService;
    private LoggerInterface&Stub $logger;

    /**
     * @var string[]
     */
    private array $logMessages = [];

    /**
     * @var int[]
     */
    private array $revokedUserIds = [];

    protected function setUp(): void
    {
        $this->objectManager = Bootstrap::getObjectManager();
        $this->config = $this->objectManager->get(MutableScopeConfigInterface::class);
        $this->tokenService = $this->createStub(AdminTokenServiceInterface::class);
        $this->tokenService->method('revokeAdminAccessToken')->willReturnCallback(function ($userId): bool {
            $this->revokedUserIds[] = (int)$userId;
            return true;
        });
        $this->logger = $this->createStub(LoggerInterface::class);
        foreach (['info', 'warning', 'error'] as $level) {
            $this->logger->method($level)->willReturnCallback(function (string $message): void {
                $this->logMessages[] = $message;
            });
        }

        // Users already in the test database are recent, so only the users a test creates are inactive.
        $this->getConnection()->update($this->getUserTable(), ['logdate' => date('Y-m-d H:i:s')]);
    }

    protected function tearDown(): void
    {
        $this->setConfig(['enabled' => '0', 'report_only' => '0', 'days' => '90', 'whitelist' => '']);
    }

    public function testDisabledByDefault(): void
    {
        $userId = $this->createUser(self::LONG_AGO);

        $this->runCron();

        $this->assertTrue($this->isActive($userId));
        $this->assertSame([], $this->logMessages);
    }

    public function testReportOnlyDisablesNobody(): void
    {
        $userId = $this->createUser(self::LONG_AGO, 'report_only_user');
        $this->setConfig(['enabled' => '1', 'report_only' => '1']);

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
        $neverLoggedInCreatedLongAgo = $this->createUser(null, 'created_long_ago', self::LONG_AGO);
        $neverLoggedInCreatedRecently = $this->createUser(null);
        $whitelisted = $this->createUser(self::LONG_AGO);
        $alreadyInactive = $this->createUser(self::LONG_AGO, null, null, false);
        $this->setConfig(['enabled' => '1', 'whitelist' => $whitelisted . ',']);

        $this->runCron();

        $this->assertTrue($this->isActive($recentlyLoggedIn));
        $this->assertFalse($this->isActive($loggedInLongAgo));
        $this->assertFalse($this->isActive($neverLoggedInCreatedLongAgo));
        $this->assertTrue($this->isActive($neverLoggedInCreatedRecently));
        $this->assertTrue($this->isActive($whitelisted));
        $this->assertFalse($this->isActive($alreadyInactive));

        $this->assertEqualsCanonicalizing([$loggedInLongAgo, $neverLoggedInCreatedLongAgo], $this->revokedUserIds);
        $this->assertCount(1, $this->logMessages);
        $this->assertStringContainsString('"logged_in_long_ago"', $this->logMessages[0]);
        $this->assertStringContainsString('"created_long_ago"', $this->logMessages[0]);
    }

    public function testRevokesTheAdminTokensOfDisabledUsers(): void
    {
        $userId = $this->createUser(self::LONG_AGO, 'token_user');
        $userResource = $this->objectManager->get(UserResource::class);
        $user = $this->objectManager->get(UserFactory::class)->create();
        $userResource->load($user, $userId);
        $user->setRoleId(BootstrapConfig::ADMIN_ROLE_ID);
        $userResource->save($user);
        $token = $this->objectManager->get(AdminTokenServiceInterface::class)
            ->createAdminAccessToken('token_user', 'Letmein123!');
        // The login sets a recent logdate.
        $this->getConnection()->update(
            $this->getUserTable(),
            ['logdate' => self::LONG_AGO],
            ['user_id = ?' => $userId]
        );
        $this->setConfig(['enabled' => '1']);

        $this->objectManager->create(DisableInactiveUsers::class, ['logger' => $this->logger])->execute();

        $this->assertFalse($this->isActive($userId));
        $this->expectException(AuthorizationException::class);
        $this->objectManager->get(UserTokenValidatorInterface::class)->validate(
            $this->objectManager->get(UserTokenReaderInterface::class)->read($token)
        );
    }

    public function testConfiguredNumberOfDays(): void
    {
        $tenDaysAgo = $this->createUser(date('Y-m-d H:i:s', strtotime('-10 days')));
        $this->setConfig(['enabled' => '1', 'days' => '7']);

        $this->runCron();

        $this->assertFalse($this->isActive($tenDaysAgo));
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
        $this->setConfig(['enabled' => '1']);

        $this->runCron();

        $this->assertTrue($this->isActive($mostRecent));
        $this->assertFalse($this->isActive($older));
        $activeCount = (int)$this->getConnection()->fetchOne(
            $this->getConnection()->select()->from($this->getUserTable(), ['COUNT(*)'])->where('is_active = ?', 1)
        );
        $this->assertSame(1, $activeCount);
        $this->assertStringContainsString('most_recent_admin', implode("\n", $this->logMessages));
    }

    private function runCron(): void
    {
        $this->objectManager->create(DisableInactiveUsers::class, [
            'adminTokenService' => $this->tokenService,
            'logger' => $this->logger,
        ])->execute();
    }

    /**
     * @param array{enabled?: string, report_only?: string, days?: string, whitelist?: string} $values
     */
    private function setConfig(array $values): void
    {
        $paths = [
            'enabled' => Config::XML_PATH_INACTIVE_USERS_ENABLED,
            'report_only' => Config::XML_PATH_INACTIVE_USERS_REPORT_ONLY,
            'days' => Config::XML_PATH_INACTIVE_USERS_DAYS,
            'whitelist' => Config::XML_PATH_INACTIVE_USERS_WHITELIST,
        ];
        foreach ($values as $key => $value) {
            $this->config->setValue($paths[$key], $value, ScopeConfigInterface::SCOPE_TYPE_DEFAULT);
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
            'password' => 'Letmein123!',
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
        return $this->objectManager->get(ResourceConnection::class)->getTableName('admin_user');
    }
}
