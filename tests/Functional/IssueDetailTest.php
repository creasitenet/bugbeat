<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Project;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Uid\Uuid;

final class IssueDetailTest extends WebTestCase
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

    public function testIssueDetailResolvesUuidV7FromSqlite(): void
    {
        $client = static::createClient();
        $project = $this->createProject('issue-detail-'.bin2hex(random_bytes(4)));

        $this->postEnvelope($client, $project, [
            'level' => 'error',
            'message' => 'detail smoke',
            'exception' => ['values' => [['type' => 'DetailError', 'value' => 'detail smoke']]],
        ]);

        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $issues = $em->getRepository(\App\Entity\Issue::class)->findBy(['project' => $project]);
        self::assertCount(1, $issues);

        $issueId = Uuid::fromString($issues[0]->getId());
        $issueRepo = $em->getRepository(\App\Entity\Issue::class);
        \assert($issueRepo instanceof \App\Repository\IssueRepository);
        $reloaded = $issueRepo->findOneById($issueId);
        self::assertNotNull($reloaded);
        self::assertSame($issues[0]->getFingerprint(), $reloaded->getFingerprint());
    }

    public function testMalformedIssueIdReturns404(): void
    {
        $client = static::createClient();
        $this->login($client);

        $client->request('GET', '/issues/------------------------------------');

        self::assertResponseStatusCodeSame(404);
    }

    public function testIssueDetailShowsProjectStackAndOccurrences(): void
    {
        $client = static::createClient();
        $this->login($client);

        $project = $this->createProject('occurrence-meta-'.bin2hex(random_bytes(4)));
        $this->postEnvelope($client, $project, [
            'level' => 'warning',
            'message' => 'checkout failed',
            'environment' => 'production',
            'release' => '1.4.2',
            'request' => [
                'url' => 'https://shop.example/checkout',
                'method' => 'POST',
                'query_string' => 'step=pay',
                'headers' => ['User-Agent' => 'IssueDetailTestBrowser/1.0', 'X-Request-Id' => 'req-42'],
                'data' => ['order_id' => 42],
            ],
            'user' => ['id' => 'usr_42', 'email' => 'buyer@example.com', 'ip_address' => '192.0.2.44'],
            'breadcrumbs' => ['values' => [[
                'timestamp' => 1_794_397_163.129,
                'category' => 'http',
                'level' => 'info',
                'message' => 'POST /checkout/pay',
            ]]],
            'contexts' => ['browser' => ['name' => 'Firefox']],
            'exception' => [
                'values' => [[
                    'type' => 'CheckoutError',
                    'value' => 'checkout failed',
                    'stacktrace' => ['frames' => [
                        [
                            'filename' => 'src/Checkout.php',
                            'function' => 'pay',
                            'lineno' => 12,
                            'in_app' => true,
                            'pre_context' => ['$amount = 10;'],
                            'context_line' => 'throw new CheckoutError();',
                            'post_context' => ['return;'],
                            'vars' => ['amount' => 10],
                        ],
                    ]],
                ]],
            ],
        ]);

        $em = $client->getContainer()->get(EntityManagerInterface::class);
        $issue = $em->getRepository(\App\Entity\Issue::class)->findOneBy(['project' => $project]);
        self::assertNotNull($issue);

        $crawler = $client->request('GET', '/issues/'.$issue->getId());
        self::assertResponseIsSuccessful();

        self::assertStringContainsString($project->getName(), $crawler->filter('.issue-header-meta')->text());
        self::assertGreaterThan(0, $crawler->filter('.issue-detail-main .stacktrace li')->count());
        self::assertGreaterThan(0, $crawler->filter('.occurrence-history li')->count());
        self::assertStringContainsString('production', $crawler->filter('.occurrence-history')->text());
        self::assertStringContainsString('192.0.2.44', $crawler->filter('.occurrence-history')->text());
        self::assertStringContainsString('IssueDetailTestBrowser', $crawler->filter('.issue-context-dl')->text());
        self::assertCount(0, $crawler->filter('.occurrence-row'));

        self::assertGreaterThan(0, $crawler->filter('.stack-context')->count());
        self::assertStringContainsString('throw new CheckoutError();', $crawler->filter('.stack-context')->text());
        self::assertGreaterThan(0, $crawler->filter('.stack-vars')->count());
        self::assertStringContainsString('amount', $crawler->filter('.stack-vars')->text());
        self::assertGreaterThan(0, $crawler->filter('.issue-sparkline')->count());

        self::assertGreaterThan(0, $crawler->filter('.event-breadcrumb')->count());
        self::assertStringContainsString('POST /checkout/pay', $crawler->filter('.event-breadcrumbs')->text());

        $sideText = $crawler->filter('.issue-detail-side')->text();
        self::assertStringContainsString('usr_42', $sideText);
        self::assertStringContainsString('buyer@example.com', $sideText);
        self::assertStringContainsString('req-42', $sideText);
        self::assertStringContainsString('step=pay', $sideText);

        $copy = $crawler->filter('button[data-copy-label="Copy stacktrace"]');
        self::assertCount(1, $copy);
        self::assertStringContainsString('src/Checkout.php:12', (string) $copy->attr('data-copy'));
        self::assertGreaterThan(0, $crawler->filter('a[href*="/json"]')->count());

        $event = $em->getRepository(\App\Entity\Event::class)->findOneBy(['issue' => $issue]);
        self::assertNotNull($event);
        $client->request('GET', '/issues/'.$issue->getId().'/events/'.$event->getId().'/json');
        self::assertResponseIsSuccessful();
        self::assertJson((string) $client->getResponse()->getContent());
    }

    public function testIssueDetailShowsNewestOccurrenceWhenReceivedAtTies(): void
    {
        $client = static::createClient();
        $this->login($client);

        $project = $this->createProject('occurrence-tie-'.bin2hex(random_bytes(4)));
        $frame = ['filename' => 'src/Cart.php', 'function' => 'total', 'lineno' => 42, 'in_app' => true];

        foreach (['staging', 'production'] as $environment) {
            $this->postEnvelope($client, $project, [
                'level' => 'error',
                'message' => 'tie',
                'environment' => $environment,
                'request' => ['url' => 'https://shop.example/'.$environment],
                'exception' => [
                    'values' => [[
                        'type' => 'TieError',
                        'value' => 'tie',
                        'stacktrace' => ['frames' => [$frame]],
                    ]],
                ],
            ]);
        }

        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $issue = $em->getRepository(\App\Entity\Issue::class)->findOneBy(['project' => $project]);
        self::assertNotNull($issue);

        // Ingest stores received_at with second precision: two occurrences can tie.
        $em->getConnection()->executeStatement(
            'UPDATE events SET received_at = ? WHERE issue_id = ?',
            ['2026-11-13 12:00:00', $issue->getId()],
        );
        $em->clear();

        $crawler = $client->request('GET', '/issues/'.$issue->getId());
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('.issue-panel .stacktrace li')->count());
        self::assertStringNotContainsString('No stacktrace', $crawler->filter('.issue-panel')->first()->text());
        self::assertStringContainsString('production', $crawler->filter('.issue-context-dl')->text());
    }

    public function testMuteAndUnmuteFromIssueDetail(): void
    {
        $client = static::createClient();
        $this->login($client);

        $project = $this->createProject('mute-'.bin2hex(random_bytes(4)));
        $this->postEnvelope($client, $project, [
            'level' => 'error',
            'message' => 'mute smoke',
            'exception' => ['values' => [['type' => 'MuteError', 'value' => 'mute smoke']]],
        ]);

        $em = $client->getContainer()->get(EntityManagerInterface::class);
        $issue = $em->getRepository(\App\Entity\Issue::class)->findOneBy(['project' => $project]);
        self::assertNotNull($issue);

        $crawler = $client->request('GET', '/issues/'.$issue->getId());
        $token = (string) $crawler->filter('form.issue-mute-form input[name="_csrf_token"]')->attr('value');
        $client->request('POST', '/issues/'.$issue->getId().'/mute', [
            '_csrf_token' => $token,
            'duration' => '1h',
        ]);
        self::assertResponseRedirects('/issues/'.$issue->getId());

        $em->clear();
        $muted = $em->find(\App\Entity\Issue::class, $issue->getId());
        self::assertNotNull($muted);
        self::assertTrue($muted->isMuted());
        self::assertNotNull($muted->getMutedUntil());

        $client->request('GET', '/issues?status=muted');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('MuteError: mute smoke', (string) $client->getResponse()->getContent());

        $crawler = $client->request('GET', '/issues/'.$issue->getId());
        $client->submit($crawler->selectButton('Unmute')->form());
        self::assertResponseRedirects('/issues/'.$issue->getId());

        $em->clear();
        $unmuted = $em->find(\App\Entity\Issue::class, $issue->getId());
        self::assertNotNull($unmuted);
        self::assertFalse($unmuted->isMuted());
        self::assertNull($unmuted->getMutedUntil());
    }

    public function testResolveInNextReleaseFromIssueDetail(): void
    {
        $client = static::createClient();
        $this->login($client);

        $project = $this->createProject('release-next-'.bin2hex(random_bytes(4)));
        $this->postEnvelope($client, $project, [
            'level' => 'error',
            'message' => 'release smoke',
            'release' => '1.2.3',
            'exception' => ['values' => [['type' => 'ReleaseError', 'value' => 'release smoke']]],
        ]);

        $em = $client->getContainer()->get(EntityManagerInterface::class);
        $issue = $em->getRepository(\App\Entity\Issue::class)->findOneBy(['project' => $project]);
        self::assertNotNull($issue);

        $crawler = $client->request('GET', '/issues/'.$issue->getId());
        $client->submit($crawler->selectButton('Resolve in next release')->form());
        self::assertResponseRedirects('/issues/'.$issue->getId());

        $em->clear();
        $reloaded = $em->find(\App\Entity\Issue::class, $issue->getId());
        self::assertNotNull($reloaded);
        self::assertSame(\App\Entity\Issue::STATUS_RESOLVED_NEXT, $reloaded->getStatus());
        self::assertSame('1.2.3', $reloaded->getResolutionRelease());
    }

    public function testMergeAndUnmergeIssues(): void
    {
        $client = static::createClient();
        $this->login($client);

        $project = $this->createProject('merge-'.bin2hex(random_bytes(4)));
        $this->postEnvelope($client, $project, [
            'level' => 'error',
            'message' => 'merge source',
            'exception' => ['values' => [['type' => 'MergeSourceError', 'value' => 'source']]],
        ]);
        $this->postEnvelope($client, $project, [
            'level' => 'error',
            'message' => 'merge target',
            'exception' => ['values' => [['type' => 'MergeTargetError', 'value' => 'target']]],
        ]);

        $em = $client->getContainer()->get(EntityManagerInterface::class);
        /** @var list<\App\Entity\Issue> $issues */
        $issues = $em->getRepository(\App\Entity\Issue::class)->findBy(['project' => $project]);
        self::assertCount(2, $issues);

        $source = $issues[0];
        $target = $issues[1];

        $crawler = $client->request('GET', '/issues/'.$source->getId());
        $token = (string) $crawler->filter('form[action$="/merge"] input[name="_csrf_token"]')->attr('value');
        $client->request('POST', '/issues/'.$source->getId().'/merge', [
            '_csrf_token' => $token,
            'target_id' => $target->getId(),
        ]);
        self::assertResponseRedirects('/issues/'.$target->getId());

        $sourceId = $source->getId();
        $targetId = $target->getId();
        $em->clear();
        $merged = $em->find(\App\Entity\Issue::class, $sourceId);
        $kept = $em->find(\App\Entity\Issue::class, $targetId);
        self::assertNotNull($merged);
        self::assertNotNull($kept);
        self::assertSame(\App\Entity\Issue::STATUS_MERGED, $merged->getStatus());
        self::assertSame($kept->getId(), $merged->getMergedInto()?->getId());
        self::assertSame(2, $kept->getCount());
        self::assertSame(2, $em->getRepository(\App\Entity\Event::class)->count(['issue' => $kept]));

        $client->request('GET', '/issues');
        self::assertStringNotContainsString('MergeSourceError: source', (string) $client->getResponse()->getContent());
        $client->request('GET', '/issues?status=merged');
        self::assertStringContainsString('MergeSourceError: source', (string) $client->getResponse()->getContent());

        $crawler = $client->request('GET', '/issues/'.$sourceId);
        self::assertStringContainsString('Unmerge', (string) $client->getResponse()->getContent());
        $token = (string) $crawler->filter('form[action$="/unmerge"] input[name="_csrf_token"]')->attr('value');
        $client->request('POST', '/issues/'.$sourceId.'/unmerge', ['_csrf_token' => $token]);
        self::assertResponseRedirects('/issues/'.$sourceId);

        $em->clear();
        $unmerged = $em->find(\App\Entity\Issue::class, $sourceId);
        $kept = $em->find(\App\Entity\Issue::class, $targetId);
        self::assertNotNull($unmerged);
        self::assertNotNull($kept);
        self::assertSame(\App\Entity\Issue::STATUS_UNRESOLVED, $unmerged->getStatus());
        self::assertNull($unmerged->getMergedInto());
        self::assertSame(1, $unmerged->getCount());
        self::assertSame(1, $kept->getCount());
        self::assertSame(1, $em->getRepository(\App\Entity\Event::class)->count(['issue' => $unmerged]));
        self::assertSame(1, $em->getRepository(\App\Entity\Event::class)->count(['issue' => $kept]));
    }

    public function testResolveWithoutCsrfTokenIsRejected(): void
    {
        $client = static::createClient();
        $this->login($client);

        $project = $this->createProject('csrf-'.bin2hex(random_bytes(4)));
        $this->postEnvelope($client, $project, [
            'level' => 'error',
            'message' => 'csrf smoke',
            'exception' => ['values' => [['type' => 'CsrfError', 'value' => 'csrf smoke']]],
        ]);

        $em = $client->getContainer()->get(EntityManagerInterface::class);
        $issue = $em->getRepository(\App\Entity\Issue::class)->findOneBy(['project' => $project]);
        self::assertNotNull($issue);

        $client->request('POST', '/issues/'.$issue->getId().'/resolve');

        self::assertResponseStatusCodeSame(400);
    }

    private function login(\Symfony\Bundle\FrameworkBundle\KernelBrowser $client): void
    {
        $em = $client->getContainer()->get(EntityManagerInterface::class);
        $hasher = $client->getContainer()->get(UserPasswordHasherInterface::class);
        if ($em->getRepository(User::class)->findOneBy(['username' => 'issue-detail-user']) === null) {
            $user = (new User())
                ->setUsername('issue-detail-user')
                ->setRoles(['ROLE_USER'])
                ->setPassword($hasher->hashPassword(new User(), 'IssueDetail1'));
            $em->persist($user);
            $em->flush();
        }

        $client->request('GET', '/');
        $client->submitForm('Sign in', [
            '_username' => 'issue-detail-user',
            '_password' => 'IssueDetail1',
        ]);
        $client->followRedirect();
    }

    /** @param array<string, mixed> $event */
    private function postEnvelope(\Symfony\Bundle\FrameworkBundle\KernelBrowser $client, Project $project, array $event): void
    {
        $body = json_encode($event, JSON_THROW_ON_ERROR);
        $itemHeader = json_encode(['type' => 'event', 'length' => \strlen($body)], JSON_THROW_ON_ERROR);

        $client->request(
            'POST',
            sprintf('/api/%s/envelope/', $project->getSlug()),
            server: [
                'HTTP_X_Sentry_Auth' => 'Sentry sentry_version=7, sentry_key='.$project->getPublicKey(),
                'CONTENT_TYPE' => 'application/x-sentry-envelope',
            ],
            content: "{}\n{$itemHeader}\n{$body}",
        );
        self::assertResponseStatusCodeSame(202);
    }

    private function createProject(string $name): Project
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $project = new Project();
        $project->setName($name);
        $project->setSlug(str_replace(' ', '-', strtolower($name)));
        $em->persist($project);
        $em->flush();

        return $project;
    }
}
