<?php

declare(strict_types=1);

namespace App\Service\Issue;

use App\Entity\Event;
use App\Entity\Issue;
use App\Repository\EventRepository;
use App\Repository\IssueRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityNotFoundException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Uuid;

final class IssueService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly IssueRepository $issues,
        private readonly EventRepository $events,
        private readonly StacktraceReader $stacktraces,
        private readonly PayloadDetailsReader $payloadDetails,
    ) {
    }

    /** @return list<Issue> */
    public function list(
        ?string $status = null,
        ?string $projectId = null,
        ?string $q = null,
        ?int $levelExact = null,
        ?\DateTimeImmutable $since = null,
        ?\DateTimeImmutable $until = null,
        int $limit = 50,
        int $offset = 0,
        ?string $environment = null,
        ?string $release = null,
        ?string $sort = null,
        string $sortDir = 'desc',
        ?string $tag = null,
    ): array {
        $projectUuid = self::projectUuid($projectId);

        return $this->issues->findFiltered(
            $status,
            $projectUuid,
            $q,
            $levelExact,
            $since,
            $until,
            $environment,
            $release,
            $limit,
            $offset,
            $sort,
            $sortDir,
            $tag,
        );
    }

    public function count(
        ?string $status = null,
        ?string $projectId = null,
        ?string $q = null,
        ?int $levelExact = null,
        ?\DateTimeImmutable $since = null,
        ?\DateTimeImmutable $until = null,
        ?string $environment = null,
        ?string $release = null,
        ?string $tag = null,
    ): int {
        $projectUuid = self::projectUuid($projectId);

        return $this->issues->countFiltered(
            $status,
            $projectUuid,
            $q,
            $levelExact,
            $since,
            $until,
            $environment,
            $release,
            $tag,
        );
    }

    public function get(Uuid $id): Issue
    {
        $issue = $this->issues->findOneById($id);
        if (!$issue instanceof Issue) {
            throw new NotFoundHttpException('Issue not found.');
        }

        return $issue;
    }

    private static function projectUuid(?string $projectId): ?Uuid
    {
        if ($projectId === null || $projectId === '') {
            return null;
        }

        try {
            return Uuid::fromString($projectId);
        } catch (\InvalidArgumentException) {
            throw new BadRequestHttpException('Invalid project filter.');
        }
    }

    public function setStatus(Issue $issue, string $status): Issue
    {
        if (!\in_array($status, [Issue::STATUS_UNRESOLVED, Issue::STATUS_RESOLVED, Issue::STATUS_RESOLVED_NEXT], true)) {
            throw new BadRequestHttpException('Status must be unresolved, resolved or resolved_next.');
        }
        $issue->setStatus($status);
        $this->em->flush();

        return $issue;
    }

    public function resolve(Issue $issue, bool $nextRelease = false): Issue
    {
        $issue->setResolutionRelease($issue->getLastRelease());
        $issue->setStatus($nextRelease ? Issue::STATUS_RESOLVED_NEXT : Issue::STATUS_RESOLVED);
        $this->em->flush();

        return $issue;
    }

    public function unresolve(Issue $issue): Issue
    {
        $issue->setStatus(Issue::STATUS_UNRESOLVED);
        $issue->setResolutionRelease(null);
        $this->em->flush();

        return $issue;
    }

    public function muteUntil(Issue $issue, \DateTimeImmutable $until): Issue
    {
        $issue->muteUntil($until);
        $this->em->flush();

        return $issue;
    }

    public function unmute(Issue $issue): Issue
    {
        $issue->unmute();
        $this->em->flush();

        return $issue;
    }

    /**
     * @return list<array{id: string, title: string, status: string, status_label: string, count: int}>
     */
    public function mergeCandidates(Issue $issue): array
    {
        $out = [];
        foreach ($this->issues->findMergeCandidates($issue) as $candidate) {
            $out[] = [
                'id' => $candidate->getId(),
                'title' => $candidate->getTitle() !== '' ? $candidate->getTitle() : $candidate->getFingerprint(),
                'status' => $candidate->getStatus(),
                'status_label' => self::statusLabel($candidate->getStatus()),
                'count' => $candidate->getCount(),
            ];
        }

        return $out;
    }

    public function merge(Issue $source, Issue $target): Issue
    {
        if ($source->getId() === $target->getId()) {
            throw new BadRequestHttpException('Cannot merge an issue into itself.');
        }
        if ($source->getProject()?->getId() !== $target->getProject()?->getId()) {
            throw new BadRequestHttpException('Issues must belong to the same project.');
        }
        if ($source->getStatus() === Issue::STATUS_MERGED || $target->getStatus() === Issue::STATUS_MERGED) {
            throw new BadRequestHttpException('Merged issues cannot be used as a merge source or target.');
        }

        $this->em->createQueryBuilder()
            ->update(Event::class, 'e')
            ->set('e.issue', ':target')
            ->set('e.mergedFrom', ':source')
            ->andWhere('e.issue = :source')
            ->setParameter('target', $target)
            ->setParameter('source', $source)
            ->getQuery()
            ->execute();

        $target
            ->setCount($target->getCount() + $source->getCount())
            ->setLevel(max($target->getLevel(), $source->getLevel()));
        if ($source->getFirstSeenAt() < $target->getFirstSeenAt()) {
            $target->setFirstSeenAt($source->getFirstSeenAt());
        }
        if ($source->getLastSeenAt() > $target->getLastSeenAt()) {
            $target->setLastSeenAt($source->getLastSeenAt());
        }

        $source
            ->setStatus(Issue::STATUS_MERGED)
            ->setMergedInto($target)
            ->setCount(0)
            ->setResolutionRelease(null);

        $this->em->flush();

        return $target;
    }

    public function unmerge(Issue $issue): Issue
    {
        $target = $issue->getMergedInto();
        if ($issue->getStatus() !== Issue::STATUS_MERGED || $target === null) {
            throw new BadRequestHttpException('This issue is not merged.');
        }

        $this->em->createQueryBuilder()
            ->update(Event::class, 'e')
            ->set('e.issue', ':source')
            ->set('e.mergedFrom', 'NULL')
            ->andWhere('e.issue = :target')
            ->andWhere('e.mergedFrom = :source')
            ->setParameter('source', $issue)
            ->setParameter('target', $target)
            ->getQuery()
            ->execute();

        $issue
            ->setStatus(Issue::STATUS_UNRESOLVED)
            ->setMergedInto(null)
            ->setResolutionRelease(null);

        $this->recomputeAggregates($issue);
        $this->recomputeAggregates($target);
        $this->em->flush();

        return $issue;
    }

    private function recomputeAggregates(Issue $issue): void
    {
        $row = $this->em->createQueryBuilder()
            ->select('COUNT(e.id) AS total', 'MIN(e.receivedAt) AS firstSeen', 'MAX(e.receivedAt) AS lastSeen', 'MAX(e.level) AS maxLevel')
            ->from(Event::class, 'e')
            ->andWhere('e.issue = :issue')
            ->setParameter('issue', $issue)
            ->getQuery()
            ->getArrayResult()[0] ?? [];

        $issue->setCount((int) ($row['total'] ?? 0));
        $first = $row['firstSeen'] ?? null;
        if ($first instanceof \DateTimeInterface) {
            $issue->setFirstSeenAt(\DateTimeImmutable::createFromInterface($first));
        }
        $last = $row['lastSeen'] ?? null;
        if ($last instanceof \DateTimeInterface) {
            $issue->setLastSeenAt(\DateTimeImmutable::createFromInterface($last));
        }
        if (isset($row['maxLevel'])) {
            $issue->setLevel((int) $row['maxLevel']);
        }
    }

    private static function statusLabel(string $status): string
    {
        return match ($status) {
            Issue::STATUS_RESOLVED_NEXT => 'Resolved in next release',
            Issue::STATUS_RESOLVED => 'Resolved',
            Issue::STATUS_MERGED => 'Merged',
            default => 'Unresolved',
        };
    }

    /** @return list<\App\Entity\Event> */
    public function recentEvents(Issue $issue, int $limit = 20): array
    {
        return $this->events->findRecentForIssue($issue, $limit);
    }

    /** @return array<string, mixed> */
    public function serializeListItem(Issue $issue): array
    {
        $project = $this->resolveProject($issue);

        return [
            'id' => $issue->getId(),
            'title' => $issue->getTitle(),
            'status' => $issue->getStatus(),
            'status_label' => self::statusLabel($issue->getStatus()),
            'resolution_release' => $issue->getResolutionRelease(),
            'muted_until' => $issue->getMutedUntil()?->format(\DateTimeInterface::ATOM),
            'is_muted' => $issue->isMuted(),
            'level' => $issue->getLevel(),
            'level_label' => IssueLevel::label($issue->getLevel()),
            'count' => $issue->getCount(),
            'culprit' => $issue->getCulprit(),
            'fingerprint' => $issue->getFingerprint(),
            'first_seen_at' => $issue->getFirstSeenAt()->format(\DateTimeInterface::ATOM),
            'last_seen_at' => $issue->getLastSeenAt()->format(\DateTimeInterface::ATOM),
            'project' => $project ? [
                'id' => $project->getId(),
                'name' => $project->getName(),
                'slug' => $project->getSlug(),
            ] : null,
        ];
    }

    /** @return array<string, mixed> */
    public function serializeDetail(Issue $issue): array
    {
        $events = $this->recentEvents($issue);
        $latest = $events[0] ?? null;
        $payload = $latest?->getPayload();
        $firstHash = $this->events->findFirstWithStackHash($issue)?->getStackHash();
        $latestHash = $latest?->getStackHash();
        $stacktrace = $this->stacktraces->latestFrames($payload);
        $details = $this->payloadDetails->read($payload);

        return [
            ...$this->serializeListItem($issue),
            'exception_type' => $latest?->getExceptionType(),
            'exception_value' => $latest?->getExceptionValue(),
            'message' => $latest?->getMessage(),
            'exceptions' => $this->stacktraces->exceptions($payload),
            'merged_into' => $issue->getMergedInto() !== null ? [
                'id' => $issue->getMergedInto()->getId(),
                'title' => $issue->getMergedInto()->getTitle(),
                'status_label' => self::statusLabel($issue->getMergedInto()->getStatus()),
            ] : null,
            'platform' => $latest?->getPlatform(),
            'environment' => $latest?->getEnvironment(),
            'release' => $latest?->getReleaseTag(),
            'tags' => $this->decodeTags($latest?->getTagsJson()),
            'request_method' => $latest?->getRequestMethod(),
            'request_url' => $latest?->getRequestUrl(),
            'os_name' => $latest?->getOsName(),
            'browser_name' => $latest?->getBrowserName(),
            'server_name' => $latest?->getServerName(),
            'client_ip' => $latest?->getClientIp(),
            'user_agent' => $latest?->getUserAgent(),
            'stack_hash' => $latestHash,
            'stack_diverged' => $firstHash !== null && $latestHash !== null && $firstHash !== $latestHash,
            'stacktrace' => $stacktrace,
            'stacktrace_text' => self::stacktraceText($stacktrace),
            'sparkline' => $this->sparkline($issue),
            'breadcrumbs' => $details['breadcrumbs'],
            'request_details' => $details['request'],
            'user' => $details['user'],
            'latest_event_id' => $latest?->getId(),
            'has_payload' => $payload !== null && $payload !== '',
            'occurrences' => array_map($this->serializeOccurrenceSummary(...), $events),
        ];
    }

    /**
     * Raw Sentry event payload, scoped to its issue so an event id cannot be
     * used to read another issue's payload.
     */
    public function eventPayload(Issue $issue, int $eventId): ?string
    {
        $event = $this->events->findOneForIssue($issue, $eventId);
        if (!$event instanceof Event) {
            return null;
        }

        $payload = $event->getPayload();

        return $payload !== null && $payload !== '' ? $payload : null;
    }

    /**
     * @return list<array{date: string, count: int, height: int}>
     */
    private function sparkline(Issue $issue, int $days = 28): array
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $start = $now->modify(sprintf('-%d days', max(1, $days) - 1))->setTime(0, 0, 0);

        $counts = [];
        for ($i = 0; $i < $days; ++$i) {
            $counts[$start->modify(sprintf('+%d days', $i))->format('Y-m-d')] = 0;
        }

        foreach ($this->events->receivedAtForIssueSince($issue, $start) as $receivedAt) {
            $date = $receivedAt->format('Y-m-d');
            if (isset($counts[$date])) {
                ++$counts[$date];
            }
        }

        $max = max(1, ...array_values($counts));
        $out = [];
        foreach ($counts as $date => $count) {
            $out[] = [
                'date' => $date,
                'count' => $count,
                'height' => $count === 0 ? 0 : (int) max(4, round($count / $max * 100)),
            ];
        }

        return $out;
    }

    /** @param list<array<string, mixed>> $frames */
    private static function stacktraceText(array $frames): string
    {        $lines = [];
        foreach ($frames as $frame) {
            $lines[] = sprintf(
                '%s %s:%s',
                \is_string($frame['function'] ?? null) && $frame['function'] !== '' ? $frame['function'] : '(anonymous)',
                \is_string($frame['filename'] ?? null) && $frame['filename'] !== ''
                    ? $frame['filename']
                    : (\is_string($frame['abs_path'] ?? null) && $frame['abs_path'] !== '' ? $frame['abs_path'] : '<internal>'),
                $frame['lineno'] ?? '?',
            );
        }

        return implode("\n", $lines);
    }

    /** @return array<string, mixed> */
    private function serializeOccurrenceSummary(Event $event): array
    {
        return [
            'id' => $event->getId(),
            'received_at' => $event->getReceivedAt()->format(\DateTimeInterface::ATOM),
            'environment' => $event->getEnvironment(),
            'release' => $event->getReleaseTag(),
            'client_ip' => $event->getClientIp(),
            'user_agent' => $event->getUserAgent(),
            'browser_name' => $event->getBrowserName(),
            'request_url' => $event->getRequestUrl(),
            'has_payload' => $event->getPayload() !== null && $event->getPayload() !== '',
        ];
    }

    private function resolveProject(Issue $issue): ?\App\Entity\Project
    {
        $project = $issue->getProject();
        if ($project === null) {
            return null;
        }

        try {
            $project->getName();
        } catch (EntityNotFoundException) {
            return null;
        }

        return $project;
    }

    /** @return array<string, string> */
    private function decodeTags(?string $json): array
    {
        if ($json === null || $json === '') {
            return [];
        }
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        if (!\is_array($data)) {
            return [];
        }
        $out = [];
        foreach ($data as $k => $v) {
            if (\is_string($k) && (\is_string($v) || is_numeric($v))) {
                $out[$k] = (string) $v;
            }
        }

        return $out;
    }
}
