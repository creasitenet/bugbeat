<?php

declare(strict_types=1);

namespace App\Service\Ingest;

use App\Entity\Event;
use App\Entity\Issue;
use App\Entity\Project;
use App\Repository\EventRepository;
use App\Repository\IssueRepository;
use App\Service\Issue\StacktraceReader;
use App\Service\Notification\NotificationQueue;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Sentry-compatible ingest: parse envelope / JSON, persist events, notify on new issues.
 */
final class IngestService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly IssueRepository $issues,
        private readonly EventRepository $events,
        private readonly StacktraceReader $stacktraces,
        private readonly NotificationQueue $notifications,
        private readonly PayloadScrubber $scrubber,
        private readonly LoggerInterface $logger,
        private readonly int $minLevel = 6,
    ) {
    }

    public function ingestEnvelope(Project $project, ParsedEnvelope $parsed, ?string $fingerprintOverride = null): IngestResult
    {
        $this->assertProjectActive($project);

        if ($parsed->events === []) {
            return new IngestResult([], $parsed->dropped);
        }

        return $this->persistPayloads($project, $parsed->events, $parsed->dropped, $fingerprintOverride);
    }

    /**
     * @param list<array<string, mixed>> $payloads
     */
    public function ingestPayloads(Project $project, array $payloads, ?string $fingerprintOverride = null): IngestResult
    {
        $this->assertProjectActive($project);

        if ($payloads === []) {
            throw new BadRequestHttpException('No events to ingest.');
        }

        return $this->persistPayloads($project, $payloads, 0, $fingerprintOverride);
    }

    /**
     * @param list<array<string, mixed>> $payloads
     */
    private function persistPayloads(
        Project $project,
        array $payloads,
        int $dropped,
        ?string $fingerprintOverride,
    ): IngestResult {
        // Level gate: info/debug are not error-tracking material. Keeping the
        // gate here (not in the SDK) makes it true for every project/DSN.
        $kept = [];
        foreach ($payloads as $payload) {
            if (SentryPayloadMapper::level($payload) < $this->minLevel) {
                ++$dropped;
                continue;
            }
            $kept[] = $payload;
        }
        $payloads = $kept;

        if ($payloads === []) {
            return new IngestResult([], $dropped);
        }

        /** @var list<array{event: Event, issue: Issue, isNewIssue: bool, reopened: bool, previousCount: int}> $stored */
        $stored = [];

        $this->em->wrapInTransaction(function () use ($project, $payloads, $fingerprintOverride, &$stored): void {
            /** @var array<string, Issue> $issuesByFingerprint */
            $issuesByFingerprint = [];
            foreach ($payloads as $index => $payload) {
                $override = $index === 0 ? $fingerprintOverride : null;
                $stored[] = $this->persistOne($project, $payload, $override, $issuesByFingerprint);
            }
            $this->em->flush();

            // Only the latest occurrence per issue keeps its full payload.
            foreach ($stored as $row) {
                $this->events->clearPayloadBefore($row['event']);
            }
        });

        $threshold = $project->getAlertThresholdCount();
        foreach ($stored as $row) {
            if ($row['isNewIssue']) {
                $this->notifications->queueNewIssue($project, $row['issue'], $row['event']);
            } elseif ($row['reopened']) {
                $this->notifications->queueReopenedIssue($project, $row['issue'], $row['event']);
            }

            if (
                $threshold !== null
                && !$row['isNewIssue']
                && $row['previousCount'] < $threshold
                && $row['issue']->getCount() >= $threshold
            ) {
                $this->notifications->queueIssueThreshold($project, $row['issue'], $row['event']);
            }
        }

        $events = array_map(static fn (array $row): Event => $row['event'], $stored);

        $newIssues = 0;
        $reopened = 0;
        foreach ($stored as $row) {
            if ($row['isNewIssue']) {
                ++$newIssues;
            } elseif ($row['reopened']) {
                ++$reopened;
            }
        }

        $this->logger->info('Ingested batch', [
            'project_id' => $project->getId(),
            'events' => \count($events),
            'dropped' => $dropped,
            'new_issues' => $newIssues,
            'reopened_issues' => $reopened,
        ]);

        return new IngestResult($events, $dropped);
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, Issue> $issuesByFingerprint issues inserted earlier in the same batch
     *
     * @return array{event: Event, issue: Issue, isNewIssue: bool, reopened: bool, previousCount: int}
     */
    private function persistOne(
        Project $project,
        array $payload,
        ?string $fingerprintOverride,
        array &$issuesByFingerprint,
    ): array {
        $mapped = SentryPayloadMapper::map($payload, $fingerprintOverride);
        $context = SentryPayloadMapper::mapContext($payload);
        $release = isset($payload['release']) ? (string) $payload['release'] : null;

        [$issue, $isNew, $reopened] = $this->findOrCreateIssue(
            $project,
            $issuesByFingerprint,
            $mapped['fingerprint'],
            $mapped['title'],
            $mapped['level'],
            $mapped['culprit'],
            $release,
        );

        $sdkName = $payload['sdk']['name'] ?? null;
        $sdkVersion = $payload['sdk']['version'] ?? null;
        $payloadJson = json_encode(
            $this->scrubber->scrub($payload),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        ) ?: null;

        $event = (new Event())
            ->setProject($project)
            ->setIssue($issue)
            ->setReceivedAt(new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->setMessage($mapped['message'])
            ->setLevel($mapped['level'])
            ->setFingerprint($mapped['fingerprint'])
            ->setExceptionType($mapped['exceptionType'])
            ->setExceptionValue($mapped['exceptionValue'])
            ->setPlatform(isset($payload['platform']) ? (string) $payload['platform'] : null)
            ->setEnvironment(isset($payload['environment']) ? (string) $payload['environment'] : null)
            ->setReleaseTag(isset($payload['release']) ? (string) $payload['release'] : null)
            ->setTagsJson(isset($payload['tags']) ? json_encode($payload['tags'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null)
            ->setSdkName(\is_string($sdkName) ? $sdkName : null)
            ->setSdkVersion(\is_string($sdkVersion) ? $sdkVersion : null)
            ->setRequestMethod($context['requestMethod'])
            ->setRequestUrl($context['requestUrl'])
            ->setOsName($context['osName'])
            ->setBrowserName($context['browserName'])
            ->setServerName($context['serverName'])
            ->setClientIp($context['clientIp'])
            ->setUserAgent($context['userAgent'])
            ->setEventTimestamp($mapped['eventTimestamp'])
            ->setPayload($payloadJson)
            ->setStackHash($this->stacktraces->hash($payloadJson));

        $this->em->persist($event);

        $issue->setLastSeenAt(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $issue->setLastEnvironment($event->getEnvironment());
        $issue->setLastRelease($event->getReleaseTag());
        $issue->setTagsSearch(self::tagsSearch($payload['tags'] ?? null));
        if ($mapped['level'] > $issue->getLevel()) {
            $issue->setLevel($mapped['level']);
        }
        $previousCount = $issue->getCount();
        if (!$isNew) {
            $issue->setCount($previousCount + 1);
        }

        return [
            'event' => $event,
            'issue' => $issue,
            'isNewIssue' => $isNew,
            'reopened' => $reopened,
            'previousCount' => $isNew ? 0 : $previousCount,
        ];
    }

    /**
     * @param array<string, Issue> $issuesByFingerprint issues inserted earlier in the same batch
     *
     * @return array{0: Issue, 1: bool, 2: bool}
     */
    private function findOrCreateIssue(
        Project $project,
        array &$issuesByFingerprint,
        string $fingerprint,
        string $title,
        int $level,
        ?string $culprit,
        ?string $release,
    ): array {
        $existing = $issuesByFingerprint[$fingerprint] ?? $this->issues->findOneBy([
            'project' => $project,
            'fingerprint' => $fingerprint,
        ]);
        if ($existing instanceof Issue) {
            if ($existing->getStatus() === Issue::STATUS_MERGED && $existing->getMergedInto() instanceof Issue) {
                $existing = $existing->getMergedInto();
            }
            $issuesByFingerprint[$fingerprint] = $existing;
            $reopened = false;
            $status = $existing->getStatus();

            if ($status === Issue::STATUS_RESOLVED_NEXT) {
                // Still in the rollout window: do not reopen or alert. Seeing a
                // newer release lets us move from "next release" to resolved.
                if (self::isReleaseAfter($release, $existing->getResolutionRelease())) {
                    $existing->setStatus(Issue::STATUS_RESOLVED);
                    $existing->setResolutionRelease($release ?? $existing->getResolutionRelease());
                }
            } elseif ($status === Issue::STATUS_RESOLVED) {
                // Ignore events from the release that was fixed or older ones.
                if (self::isReleaseAfter($release, $existing->getResolutionRelease())) {
                    $existing->setStatus(Issue::STATUS_UNRESOLVED);
                    $existing->setResolutionRelease(null);
                    $reopened = true;
                }
            }

            return [$existing, false, $reopened];
        }

        $issue = (new Issue())
            ->setProject($project)
            ->setFingerprint($fingerprint)
            ->setTitle($title)
            ->setLevel($level)
            ->setStatus(Issue::STATUS_UNRESOLVED);

        if ($culprit !== null) {
            $issue->setCulprit($culprit);
        }

        $this->em->persist($issue);
        $issuesByFingerprint[$fingerprint] = $issue;

        return [$issue, true, false];
    }

    /**
     * Canonical, lowercase `key=value` lines wrapped in newlines so tag search
     * can use an exact LIKE without matching substrings inside a value.
     */
    private static function tagsSearch(mixed $tags): ?string
    {
        if (!\is_array($tags)) {
            return null;
        }

        $lines = [];
        foreach ($tags as $key => $value) {
            if (!\is_string($key) || trim($key) === '') {
                continue;
            }
            if (!\is_scalar($value)) {
                continue;
            }
            $key = mb_strtolower(trim($key));
            $value = mb_strtolower(trim((string) $value));
            if ($key === '' || $value === '') {
                continue;
            }
            $lines[] = $key.'='.$value;
        }

        return $lines === [] ? null : "\n".implode("\n", $lines)."\n";
    }

    /**
     * True when we cannot prove the event came from the fixed release or an
     * older one. Semver tags use version_compare; other tags fall back to
     * exact-string matching.
     */
    private static function isReleaseAfter(?string $eventRelease, ?string $resolvedRelease): bool
    {
        if ($eventRelease === null || $eventRelease === '') {
            return true;
        }
        if ($resolvedRelease === null || $resolvedRelease === '') {
            return true;
        }
        if ($eventRelease === $resolvedRelease) {
            return false;
        }

        $semver = '/^v?\d+(?:\.\d+){0,3}(?:[-+][0-9A-Za-z.-]+)?$/';
        if (preg_match($semver, $eventRelease) === 1 && preg_match($semver, $resolvedRelease) === 1) {
            return version_compare(ltrim($eventRelease, 'vV'), ltrim($resolvedRelease, 'vV'), '>');
        }

        return true;
    }

    private function assertProjectActive(Project $project): void
    {
        if (!$project->isActive()) {
            throw new HttpException(403, 'project_inactive');
        }
    }
}
