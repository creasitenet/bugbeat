<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Project;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class CommandTest extends WebTestCase
{
    private static bool $schemaReady = false;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (self::$schemaReady) {
            return;
        }

        self::ensureKernelShutdown();
        static::createClient();
        $em = static::getContainer()->get('doctrine')->getManager();
        \assert($em instanceof EntityManagerInterface);
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        $tool = new SchemaTool($em);
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
        self::$schemaReady = true;
        self::ensureKernelShutdown();
    }

    public function testOwnerCreationAndPasswordReset(): void
    {
        $client = static::createClient();
        $tester = $this->tester($client);

        $tester->run([
            'command' => 'app:owner:create',
            'username' => 'cli-owner',
            '--password' => 'InitialPass123',
            '--no-ansi' => true,
        ]);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

        $em = $client->getContainer()->get(EntityManagerInterface::class);
        $user = $em->getRepository(User::class)->findOneBy(['username' => 'cli-owner']);
        self::assertInstanceOf(User::class, $user);
        self::assertContains('ROLE_ADMIN', $user->getRoles());

        $tester->run([
            'command' => 'app:user:password',
            'username' => 'cli-owner',
            '--password' => 'ChangedPass123',
            '--no-ansi' => true,
        ]);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

        $em->clear();
        $user = $em->getRepository(User::class)->findOneBy(['username' => 'cli-owner']);
        self::assertInstanceOf(User::class, $user);
        $hasher = $client->getContainer()->get(UserPasswordHasherInterface::class);
        self::assertTrue($hasher->isPasswordValid($user, 'ChangedPass123'));
    }

    public function testProjectCreationPrintsDsn(): void
    {
        $client = static::createClient();
        $tester = $this->tester($client);

        $tester->run([
            'command' => 'app:project:create',
            'name' => 'CLI Project',
            '--no-ansi' => true,
        ]);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('dsn:', $tester->getDisplay());

        $em = $client->getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(Project::class, $em->getRepository(Project::class)->findOneBy(['slug' => 'cli-project']));
    }

    private function tester(KernelBrowser $client): ApplicationTester
    {
        $application = new Application($client->getKernel());
        $application->setAutoExit(false);

        return new ApplicationTester($application);
    }
}
