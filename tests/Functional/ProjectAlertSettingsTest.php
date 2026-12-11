<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Project;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class ProjectAlertSettingsTest extends WebTestCase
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

    public function testEditPersistsWebhookSettings(): void
    {
        $client = static::createClient();
        $this->login($client);

        $em = $client->getContainer()->get(EntityManagerInterface::class);
        $project = (new Project())->setName('Webhook Project')->setSlug('webhook-project');
        $em->persist($project);
        $em->flush();

        $crawler = $client->request('GET', '/dashboard/projects/'.$project->getId().'/edit');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Webhook alerts for this project', (string) $client->getResponse()->getContent());

        $form = $crawler->selectButton('Save')->form([
            'name' => 'Webhook Project',
            'telegram_chat_id' => '12345',
            'webhook_url' => 'https://logswire.example/hooks/bugbeat',
            'webhook_secret' => 'whsec_project',
        ]);
        $form['webhook_enabled']->tick();
        $client->submit($form);
        self::assertResponseRedirects();

        $em->clear();
        $reloaded = $em->find(Project::class, $project->getId());
        self::assertNotNull($reloaded);
        self::assertTrue($reloaded->isWebhookEnabled());
        self::assertSame('https://logswire.example/hooks/bugbeat', $reloaded->getWebhookUrl());
        self::assertSame('whsec_project', $reloaded->getWebhookSecret());
        self::assertSame('12345', $reloaded->getTelegramChatId());

        $client->followRedirect();
        $body = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Webhook URL', $body);
        self::assertStringContainsString('https://logswire.example/hooks/bugbeat', $body);
    }

    public function testRejectsNonHttpWebhookUrl(): void
    {
        $client = static::createClient();
        $this->login($client);

        $em = $client->getContainer()->get(EntityManagerInterface::class);
        $project = (new Project())->setName('Bad Webhook')->setSlug('bad-webhook');
        $em->persist($project);
        $em->flush();

        $crawler = $client->request('GET', '/dashboard/projects/'.$project->getId().'/edit');
        $form = $crawler->selectButton('Save')->form([
            'name' => 'Bad Webhook',
            'webhook_url' => 'ftp://example.com/hook',
        ]);
        $form['webhook_enabled']->tick();
        $client->submit($form);

        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('Webhook URL must use http:// or https://.', (string) $client->getResponse()->getContent());
    }

    private function login(KernelBrowser $client): void
    {
        $em = $client->getContainer()->get(EntityManagerInterface::class);
        $hasher = $client->getContainer()->get(UserPasswordHasherInterface::class);
        $user = $em->getRepository(User::class)->findOneBy(['username' => 'project-alert-user']);
        if (!$user instanceof User) {
            $user = (new User())
                ->setUsername('project-alert-user')
                ->setRoles(['ROLE_USER'])
                ->setPassword($hasher->hashPassword(new User(), 'ProjectAlert1'));
            $em->persist($user);
            $em->flush();
        }

        $client->request('GET', '/');
        $client->submitForm('Sign in', [
            '_username' => 'project-alert-user',
            '_password' => 'ProjectAlert1',
        ]);
        $client->followRedirect();
    }
}
