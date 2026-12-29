<?php declare(strict_types=1);
/**
 * @copyright   Copyright (c) Vendic B.V https://vendic.nl/
 */

namespace Vendic\AdminPasswordPolicy\Test\Integration;

use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Framework\Config\FileResolverInterface;
use Magento\Framework\Encryption\Encryptor;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Message\MessageInterface;
use Magento\Framework\Module\Dir;
use Magento\Framework\Module\Dir\Reader as ModuleDirReader;
use Magento\Framework\ObjectManager\Config\Config as DiConfig;
use Magento\Framework\ObjectManager\Config\Reader\Dom as DiReader;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Validator\DataObject as DataObjectValidator;
use Magento\Framework\Validator\Exception as ValidatorException;
use Magento\TestFramework\Bootstrap;
use Magento\TestFramework\Helper\Bootstrap as BootstrapHelper;
use Magento\User\Model\ResourceModel\User as UserResource;
use Magento\User\Model\User;
use Magento\User\Model\UserFactory;
use Magento\User\Model\UserValidationRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Vendic\AdminPasswordPolicy\Model\Config;
use Vendic\AdminPasswordPolicy\Plugin\ValidatePassword;
use Vendic\AdminPasswordPolicy\Test\Integration\Fixture\AreaExtensionRule;
use Vendic\AdminPasswordPolicy\Test\Integration\Fixture\GlobalExtensionRule;

/**
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class ValidatePasswordTest extends TestCase
{
    private const VALID_PASSWORD = 'Letmein1234!';
    private const UPPERCASE_MESSAGE = 'Password should contain at least one uppercase letter.';
    private const LOWERCASE_MESSAGE = 'Password should contain at least one lowercase letter.';

    private ObjectManagerInterface $objectManager;
    private UserFactory $userFactory;
    private UserResource $userResource;
    private MutableScopeConfigInterface $config;
    private mixed $originalForbiddenWords;

    protected function setUp(): void
    {
        $this->objectManager = BootstrapHelper::getObjectManager();
        $this->userFactory = $this->objectManager->get(UserFactory::class);
        $this->userResource = $this->objectManager->get(UserResource::class);
        $this->config = $this->objectManager->get(MutableScopeConfigInterface::class);
        $this->originalForbiddenWords = $this->config->getValue(Config::XML_PATH_FORBIDDEN_WORDS);
    }

    protected function tearDown(): void
    {
        $this->config->setValue(Config::XML_PATH_FORBIDDEN_WORDS, $this->originalForbiddenWords);
    }

    /**
     * The annotation is for PHPUnit 9, the attribute for PHPUnit 10 and later (12 ignores annotations).
     *
     * @dataProvider dataProvider
     */
    #[DataProvider('dataProvider')]
    public function testValidate(
        array $user,
        bool $exception
    ): void {
        // Data set through the constructor does not count as a change, and the resource model skips the save.
        $user = $this->userFactory->create()->setData($user);

        if ($exception) {
            $this->expectException(ValidatorException::class);
        }

        $this->userResource->save($user);
        $this->assertNotEmpty($user->getId());
    }

    public static function dataProvider(): array
    {
        $username = 'someUser';
        $firstName = 'John';
        $lastName = 'Doe';
        $email = 'email@example.com';

        $dataProvider = [
            ['user' => ['password' => 'letmein'], 'exception' => true],
            ['user' => ['password' => 'LETMEIN'], 'exception' => true],
            ['user' => ['password' => 'Letmein'], 'exception' => true],
            ['user' => ['password' => 'Letmein1234a'], 'exception' => true],
            ['user' => ['password' => 'Letmein123!john'], 'exception' => true],
            ['user' => ['password' => 'Letmein123!doe'], 'exception' => true],
            ['user' => ['password' => 'Letmein123!someuser'], 'exception' => true],
            ['user' => ['password' => 'Letmein123!email@example.com'], 'exception' => true],
            ['user' => ['password' => 'Letmein123!admin'], 'exception' => true],
            ['user' => ['password' => 'Letmein123!qwerty'], 'exception' => true],
            ['user' => ['password' => 'Letmein123!123456'], 'exception' => true],
            ['user' => ['password' => 'Letmein123!password'], 'exception' => true],
            ['user' => ['password' => self::VALID_PASSWORD], 'exception' => false],
        ];

        foreach ($dataProvider as &$data) {
            $data['user']['username'] = $username;
            $data['user']['firstname'] = $firstName;
            $data['user']['lastname'] = $lastName;
            $data['user']['email'] = $email;
        }

        return $dataProvider;
    }

    /**
     * The password meets Magento's own rules (length, letters and digits), so only the policy rejects it.
     *
     * @dataProvider singleRuleProvider
     */
    #[DataProvider('singleRuleProvider')]
    public function testSingleBrokenRuleIsReported(string $password, string $expectedMessage): void
    {
        $user = $this->userFactory->create()->setData([
            'username' => 'someUser',
            'firstname' => 'John',
            'lastname' => 'Doe',
            'email' => 'email@example.com',
            'password' => $password,
        ]);

        $this->assertSame([$expectedMessage], $this->getSaveErrors($user));
    }

    public static function singleRuleProvider(): array
    {
        return [
            'no uppercase letter' => ['letmein1234!', self::UPPERCASE_MESSAGE],
            'no lowercase letter' => ['LETMEIN1234!', self::LOWERCASE_MESSAGE],
        ];
    }

    /**
     * The forgot password flow saves a new reset token on the loaded user. Its password is the stored
     * hash then, which must not be validated against the policy.
     */
    public function testResetTokenSaveIsNotValidated(): void
    {
        $userId = $this->createUser();
        $this->forbidPartOfStoredHash($userId);

        $user = $this->loadUser($userId);
        $user->changeResetPasswordLinkToken('reset-token-for-test');
        $this->userResource->save($user);

        $this->assertSame('reset-token-for-test', $this->loadUser($userId)->getRpToken());
    }

    /**
     * Saving a role saves every member like this; a member that fails validation drops out of the role.
     */
    public function testRoleAssignmentIsNotValidated(): void
    {
        $userId = $this->createUser();
        $this->forbidPartOfStoredHash($userId);

        $user = $this->loadUser($userId);
        $user->setRoleId(Bootstrap::ADMIN_ROLE_ID);
        $user->setSkipRoleResourceValidation(true);
        $this->userResource->save($user);

        $this->assertSame(Bootstrap::ADMIN_ROLE_ID, (int)$this->loadUser($userId)->getRole()->getId());
    }

    public function testPasswordChangeIsValidated(): void
    {
        $userId = $this->createUser();

        $user = $this->loadUser($userId);
        $user->setPassword('Another4567?');
        $this->userResource->save($user);
        $this->assertTrue($this->passwordMatches($userId, 'Another4567?'));

        // Last: a failed save leaves the test's database transaction unusable.
        $user = $this->loadUser($userId);
        $user->setPassword('LETMEIN1234A');
        try {
            $this->userResource->save($user);
            $this->fail('A password change that breaks the policy should be rejected.');
        } catch (ValidatorException $exception) {
            $messages = array_map(
                static fn (MessageInterface $message): string => (string)$message->getText(),
                $exception->getMessages()
            );
            $this->assertContains('Password should contain at least one lowercase letter.', $messages);
            $this->assertContains('Password should contain at least one special character.', $messages);
        }
    }

    /**
     * At login Magento re-saves the current password to upgrade an outdated hash. A user whose current
     * password predates the policy must still be able to log in.
     */
    public function testLoginRehashOfTheCurrentPasswordIsNotValidated(): void
    {
        $userId = $this->createUser();
        $this->setLegacyPassword($userId, 'letmein1234a');

        $user = $this->loadUser($userId);
        $user->setPassword('letmein1234a')
            ->setData('force_new_password', true);
        $this->userResource->save($user);

        $this->assertTrue($this->passwordMatches($userId, 'letmein1234a'));
    }

    /**
     * The re-hash flag alone does not make a different password acceptable.
     */
    public function testNewPasswordWithTheRehashFlagIsValidated(): void
    {
        $userId = $this->createUser();
        $this->setLegacyPassword($userId, 'letmein1234a');

        $user = $this->loadUser($userId);
        $user->setPassword('letmein4567a')
            ->setData('force_new_password', true);

        $errors = $this->getSaveErrors($user);
        $this->assertContains(self::UPPERCASE_MESSAGE, $errors);
        $this->assertContains('Password should contain at least one special character.', $errors);
    }

    /**
     * Magento keeps the validation rules it built for the first save of a user instance. After a password
     * change and a reload into the same instance, a profile save must not validate the stored hash.
     */
    public function testProfileSaveOfAReloadedInstanceIsNotValidated(): void
    {
        $userId = $this->createUser();
        $user = $this->loadUser($userId);
        $user->setPassword('Another4567?');
        $this->userResource->save($user);

        $this->userResource->load($user, $userId);
        $this->forbidPartOfStoredHash($userId);
        $user->setFirstname('Jane');
        $this->userResource->save($user);

        $this->assertSame('Jane', $this->loadUser($userId)->getFirstname());
        $this->assertTrue($this->passwordMatches($userId, 'Another4567?'));
    }

    /**
     * Rules a store adds to the rules argument come on top of the built-in rules. Like any di.xml argument,
     * an area's rules replace the global ones in that area.
     *
     * @dataProvider areaProvider
     */
    #[DataProvider('areaProvider')]
    public function testExtensionRulesComeOnTopOfTheBuiltInRules(string $area, string $extensionMessage): void
    {
        $plugin = $this->createPluginFromDiXml(
            $area,
            $this->getRulesDiXml('fixture_global', GlobalExtensionRule::class),
            $this->getRulesDiXml('fixture_area', AreaExtensionRule::class)
        );

        $this->assertSame(
            [self::UPPERCASE_MESSAGE, $extensionMessage],
            $this->getPluginMessages($plugin, 'letmein1234!')
        );
    }

    public static function areaProvider(): array
    {
        return [
            'global' => ['global', GlobalExtensionRule::MESSAGE],
            'adminhtml' => ['adminhtml', AreaExtensionRule::MESSAGE],
        ];
    }

    public function testExtensionRuleWithTheKeyOfABuiltInRuleReplacesIt(): void
    {
        $plugin = $this->createPluginFromDiXml(
            'global',
            $this->getRulesDiXml('has_uppercase', GlobalExtensionRule::class),
            null
        );

        $this->assertSame([GlobalExtensionRule::MESSAGE], $this->getPluginMessages($plugin, 'letmein1234!'));
        // The other built-in rules still apply.
        $this->assertSame(
            [self::LOWERCASE_MESSAGE, GlobalExtensionRule::MESSAGE],
            $this->getPluginMessages($plugin, 'LETMEIN1234!')
        );
    }

    public function testEmptyAndShortNamesDoNotRejectEveryPassword(): void
    {
        foreach (['', '  ', null, 'Al'] as $name) {
            $user = $this->userFactory->create(['data' => [
                'username' => $name,
                'firstname' => $name,
                'lastname' => $name,
                'email' => $name === 'Al' ? 'someone@example.com' : $name,
                'password' => 'Always1234!?',
            ]]);

            $this->assertSame([], $this->getPolicyMessages($user), sprintf('Name "%s"', (string)$name));
        }
    }

    public function testEmptyForbiddenWordIsIgnored(): void
    {
        // Rows as the admin saves them; the Word column used to accept an empty value.
        $this->config->setValue(
            Config::XML_PATH_FORBIDDEN_WORDS,
            '{"r1":{"word":""},"r2":{"word":"  "},"r3":{"word":"secret"}}'
        );

        $user = $this->userFactory->create(['data' => ['password' => self::VALID_PASSWORD]]);
        $this->assertSame([], $this->getPolicyMessages($user));

        $user = $this->userFactory->create(['data' => ['password' => 'MySecret123!']]);
        $this->assertSame(
            ["Password is not allowed to contain the following word: 'secret'"],
            $this->getPolicyMessages($user)
        );
    }

    /**
     * Saves the user and returns the messages of the validation error.
     *
     * A failed save leaves the test's database transaction unusable, so call this last.
     *
     * @return string[]
     */
    private function getSaveErrors(User $user): array
    {
        try {
            $this->userResource->save($user);
        } catch (ValidatorException $exception) {
            return array_map(
                static fn (MessageInterface $message): string => (string)$message->getText(),
                $exception->getMessages()
            );
        }
        $this->fail('The save should have been rejected.');
    }

    /**
     * Stores a password that breaks the policy with an outdated hash version, as for a user created
     * before the policy was installed.
     */
    private function setLegacyPassword(int $userId, string $password): void
    {
        $hash = $this->objectManager->get(EncryptorInterface::class)
            ->getHash($password, true, Encryptor::HASH_VERSION_SHA256);
        $this->userResource->getConnection()->update(
            $this->userResource->getMainTable(),
            ['password' => $hash],
            ['user_id = ?' => $userId]
        );
    }

    /**
     * Builds the plugin the way Magento would from the module's di.xml plus a store's di.xml files: read with
     * Magento's own di.xml reader and merged per area like the object manager does (global first, then the area).
     */
    private function createPluginFromDiXml(string $area, string $globalDiXml, ?string $areaDiXml): ValidatePassword
    {
        $moduleDiXml = (string)file_get_contents(
            $this->objectManager->get(ModuleDirReader::class)
                ->getModuleDir(Dir::MODULE_ETC_DIR, 'Vendic_AdminPasswordPolicy') . '/di.xml'
        );
        $files = [
            'global' => ['Vendic_AdminPasswordPolicy/etc/di.xml' => $moduleDiXml, 'Store/etc/di.xml' => $globalDiXml],
            'adminhtml' => $areaDiXml === null ? [] : ['Store/etc/adminhtml/di.xml' => $areaDiXml],
        ];
        $fileResolver = $this->createStub(FileResolverInterface::class);
        $fileResolver->method('get')->willReturnCallback(
            static fn (string $filename, string $scope): array => $files[$scope] ?? []
        );
        $reader = $this->objectManager->create(DiReader::class, ['fileResolver' => $fileResolver]);

        $diConfig = new DiConfig();
        $diConfig->extend($reader->read('global'));
        if ($area !== 'global') {
            $diConfig->extend($reader->read($area));
        }
        $arguments = $diConfig->getArguments(ValidatePassword::class);

        return $this->objectManager->create(ValidatePassword::class, [
            'defaultRules' => $this->createRules($arguments['defaultRules'] ?? []),
            'rules' => $this->createRules($arguments['rules'] ?? []),
        ]);
    }

    /**
     * @param array<string, array{instance: string}> $items Object items as Magento's di.xml reader returns them.
     * @return array<string, object>
     */
    private function createRules(array $items): array
    {
        return array_map(fn (array $item): object => $this->objectManager->create($item['instance']), $items);
    }

    private function getRulesDiXml(string $key, string $ruleClass): string
    {
        return sprintf(
            '<?xml version="1.0"?>
<config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
        xsi:noNamespaceSchemaLocation="urn:magento:framework:ObjectManager/etc/config.xsd">
    <type name="%s">
        <arguments>
            <argument name="rules" xsi:type="array">
                <item name="%s" xsi:type="object">%s</item>
            </argument>
        </arguments>
    </type>
</config>',
            ValidatePassword::class,
            $key,
            $ruleClass
        );
    }

    /**
     * @return string[]
     */
    private function getPluginMessages(ValidatePassword $plugin, string $password): array
    {
        $validator = $this->objectManager->create(DataObjectValidator::class);
        $plugin->afterAddPasswordRules($this->objectManager->get(UserValidationRules::class), $validator);
        $validator->isValid($this->userFactory->create()->setData([
            'username' => 'someUser',
            'firstname' => 'John',
            'lastname' => 'Doe',
            'email' => 'email@example.com',
            'password' => $password,
        ]));

        return array_values(array_map('strval', $validator->getMessages()));
    }

    /**
     * Makes the stored password hash break the policy, so a save that validates the hash fails.
     */
    private function forbidPartOfStoredHash(int $userId): void
    {
        $hash = (string)$this->loadUser($userId)->getPassword();
        $this->config->setValue(
            Config::XML_PATH_FORBIDDEN_WORDS,
            json_encode(['r1' => ['word' => substr($hash, 0, 12)]])
        );
    }

    /**
     * @return string[]
     */
    private function getPolicyMessages(User $user): array
    {
        $validator = $this->objectManager->create(DataObjectValidator::class);
        $this->objectManager->get(UserValidationRules::class)->addPasswordRules($validator);
        $validator->isValid($user);

        // Leave out Magento's own rules (length, letters and digits).
        return array_values(array_filter(
            array_map('strval', $validator->getMessages()),
            static fn (string $message): bool => str_starts_with($message, 'Password ')
                && $message !== 'Password is required field.'
        ));
    }

    private function createUser(): int
    {
        $suffix = uniqid();
        $user = $this->userFactory->create()->setData([
            'username' => 'policy_test_' . $suffix,
            'firstname' => 'John',
            'lastname' => 'Doe',
            'email' => 'policy_test_' . $suffix . '@example.com',
            'password' => self::VALID_PASSWORD,
            'is_active' => 1,
        ]);
        $this->userResource->save($user);

        return (int)$user->getId();
    }

    private function passwordMatches(int $userId, string $password): bool
    {
        return $this->objectManager->get(EncryptorInterface::class)
            ->validateHash($password, (string)$this->loadUser($userId)->getPassword());
    }

    private function loadUser(int $userId): User
    {
        $user = $this->userFactory->create();
        $this->userResource->load($user, $userId);

        return $user;
    }
}
