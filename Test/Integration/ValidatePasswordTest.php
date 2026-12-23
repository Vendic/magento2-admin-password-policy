<?php declare(strict_types=1);
/**
 * @copyright   Copyright (c) Vendic B.V https://vendic.nl/
 */

namespace Vendic\AdminPasswordPolicy\Test\Integration;

use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Message\MessageInterface;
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

/**
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class ValidatePasswordTest extends TestCase
{
    private const VALID_PASSWORD = 'Letmein123!';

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
            ['user' => ['password' => 'Letmein123'], 'exception' => true],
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
        $user->setPassword('Another456?');
        $this->userResource->save($user);
        $this->assertTrue($this->passwordMatches($userId, 'Another456?'));

        // Last: a failed save leaves the test's database transaction unusable.
        $user = $this->loadUser($userId);
        $user->setPassword('LETMEIN123');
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
    public function testLoginRehashIsNotValidated(): void
    {
        $userId = $this->createUser();

        $user = $this->loadUser($userId);
        $user->setPassword('letmein123')
            ->setData('force_new_password', true);
        $this->userResource->save($user);

        $this->assertTrue($this->passwordMatches($userId, 'letmein123'));
    }

    public function testEmptyAndShortNamesDoNotRejectEveryPassword(): void
    {
        foreach (['', '  ', null, 'Al'] as $name) {
            $user = $this->userFactory->create(['data' => [
                'username' => $name,
                'firstname' => $name,
                'lastname' => $name,
                'email' => $name === 'Al' ? 'someone@example.com' : $name,
                'password' => 'Always123!',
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
