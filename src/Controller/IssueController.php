<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Issue;
use App\Service\Issue\IssueFilters;
use App\Service\Issue\IssueService;
use App\Service\Project\ProjectService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/issues')]
final class IssueController extends AbstractController
{
    use CsrfGuardTrait;
    use UuidParamTrait;

    private const int PER_PAGE = 25;
    private const string CSRF_TOKEN = 'issue_action';

    public function __construct(
        private readonly IssueService $issues,
        private readonly ProjectService $projects,
    ) {
    }

    #[Route('', name: 'issues_list', methods: ['GET'])]
    public function list(Request $request): Response
    {
        $filters = IssueFilters::fromRequest($request);
        $page = max(1, $request->query->getInt('page', 1));
        $offset = ($page - 1) * self::PER_PAGE;

        $total = $this->issues->count(
            status: $filters->status,
            projectId: $filters->projectId,
            q: $filters->q,
            levelExact: $filters->levelExact,
            since: $filters->since,
            until: $filters->until,
            environment: $filters->environment,
            release: $filters->release,
            tag: $filters->tag,
        );
        $pageCount = max(1, (int) ceil($total / self::PER_PAGE));
        if ($page > $pageCount) {
            $page = $pageCount;
            $offset = ($page - 1) * self::PER_PAGE;
        }

        $items = $this->issues->list(
            status: $filters->status,
            projectId: $filters->projectId,
            q: $filters->q,
            levelExact: $filters->levelExact,
            since: $filters->since,
            until: $filters->until,
            limit: self::PER_PAGE,
            offset: $offset,
            environment: $filters->environment,
            release: $filters->release,
            tag: $filters->tag,
            sort: $filters->sort,
            sortDir: $filters->sortDir,
        );

        $view = [
            'title' => 'Issues — Bugbeat',
            'items' => array_map($this->issues->serializeListItem(...), $items),
            'filters' => $filters->query(),
            'filters_active' => $filters->isActive(),
            'issues_list_url' => $this->generateUrl('issues_list'),
            'pagination' => [
                'page' => $page,
                'per_page' => self::PER_PAGE,
                'total' => $total,
                'page_count' => $pageCount,
            ],
            'projects' => array_map(
                static fn ($p) => ['id' => $p->getId(), 'name' => $p->getName()],
                $this->projects->list(),
            ),
        ];

        if ($request->headers->get('HX-Request')) {
            $view['hx_oob'] = true;

            return $this->render('issues/_results.html.twig', $view);
        }

        return $this->render('issues/list.html.twig', $view);
    }

    #[Route('/{id}', name: 'issues_get', requirements: ['id' => '[0-9a-f\-]{36}'], methods: ['GET'])]
    public function get(string $id): Response
    {
        $issue = $this->issues->get($this->uuidOr404($id));

        return $this->render('issues/detail.html.twig', [
            'title' => ($issue->getTitle() ?: 'Issue').' — Bugbeat',
            'issue' => $this->issues->serializeDetail($issue),
            'merge_candidates' => $issue->getStatus() === Issue::STATUS_MERGED
                ? []
                : $this->issues->mergeCandidates($issue),
        ]);
    }

    #[Route(
        '/{id}/events/{eventId}/json',
        name: 'issues_event_json',
        requirements: ['id' => '[0-9a-f\-]{36}', 'eventId' => '\d+'],
        methods: ['GET'],
    )]
    public function eventJson(string $id, string $eventId): JsonResponse
    {
        $issue = $this->issues->get($this->uuidOr404($id));
        $payload = $this->issues->eventPayload($issue, (int) $eventId);
        if ($payload === null) {
            throw $this->createNotFoundException('No stored payload for this event.');
        }

        return JsonResponse::fromJsonString($payload);
    }

    #[Route('/{id}/mute', name: 'issues_mute', methods: ['POST'])]
    public function mute(string $id, Request $request): Response
    {
        $this->guardCsrf($request, self::CSRF_TOKEN);

        $issue = $this->issues->get($this->uuidOr404($id));
        $duration = $request->request->getString('duration', '24h');
        $seconds = match ($duration) {
            '1h' => 3600,
            '24h' => 86400,
            '7d' => 604800,
            '30d' => 2592000,
            default => throw new BadRequestHttpException('Invalid mute duration.'),
        };

        $this->issues->muteUntil(
            $issue,
            (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify(sprintf('+%d seconds', $seconds)),
        );
        $this->addFlash('success', sprintf('Issue muted for %s.', $duration));

        return $this->redirectToRoute('issues_get', ['id' => $id]);
    }

    #[Route('/{id}/unmute', name: 'issues_unmute', methods: ['POST'])]
    public function unmute(string $id, Request $request): Response
    {
        $this->guardCsrf($request, self::CSRF_TOKEN);

        $issue = $this->issues->get($this->uuidOr404($id));
        $this->issues->unmute($issue);
        $this->addFlash('success', 'Issue unmuted.');

        return $this->redirectToRoute('issues_get', ['id' => $id]);
    }

    #[Route('/{id}/merge', name: 'issues_merge', methods: ['POST'])]
    public function merge(string $id, Request $request): Response
    {
        $this->guardCsrf($request, self::CSRF_TOKEN);

        $source = $this->issues->get($this->uuidOr404($id));
        $targetId = $request->request->getString('target_id');
        $target = $this->issues->get($this->uuidOr404($targetId));
        $this->issues->merge($source, $target);
        $this->addFlash('success', 'Issue merged.');

        return $this->redirectToRoute('issues_get', ['id' => $target->getId()]);
    }

    #[Route('/{id}/unmerge', name: 'issues_unmerge', methods: ['POST'])]
    public function unmerge(string $id, Request $request): Response
    {
        $this->guardCsrf($request, self::CSRF_TOKEN);

        $issue = $this->issues->get($this->uuidOr404($id));
        $this->issues->unmerge($issue);
        $this->addFlash('success', 'Issue unmerged.');

        return $this->redirectToRoute('issues_get', ['id' => $id]);
    }

    #[Route('/{id}/resolve', name: 'issues_resolve', methods: ['POST'])]
    public function resolve(string $id, Request $request): Response
    {
        $this->guardCsrf($request, self::CSRF_TOKEN);

        $issue = $this->issues->get($this->uuidOr404($id));
        $nextRelease = $request->request->getBoolean('next_release');
        $this->issues->resolve($issue, $nextRelease);
        $message = $nextRelease ? 'Issue will resolve in the next release.' : 'Issue marked as resolved.';

        if ($request->headers->get('HX-Request')) {
            return $this->render('issues/_actions.html.twig', [
                'issue' => $this->issues->serializeDetail($issue),
                'flash' => ['success', $message],
            ]);
        }

        $this->addFlash('success', $message);

        return $this->redirect($this->listRedirect($request) ?? $this->generateUrl('issues_get', ['id' => $id]));
    }

    #[Route('/{id}/unresolve', name: 'issues_unresolve', methods: ['POST'])]
    public function unresolve(string $id, Request $request): Response
    {
        $this->guardCsrf($request, self::CSRF_TOKEN);

        $issue = $this->issues->get($this->uuidOr404($id));
        $this->issues->unresolve($issue);

        if ($request->headers->get('HX-Request')) {
            return $this->render('issues/_actions.html.twig', [
                'issue' => $this->issues->serializeDetail($issue),
                'flash' => ['success', 'Issue reopened.'],
            ]);
        }

        $this->addFlash('success', 'Issue reopened.');

        return $this->redirect($this->listRedirect($request) ?? $this->generateUrl('issues_get', ['id' => $id]));
    }

    /**
     * Row-level actions on the list send the filtered list URL back so the
     * user keeps their filters and page after resolving/reopening.
     */
    private function listRedirect(Request $request): ?string
    {
        $target = (string) $request->request->get('redirect', '');
        if (!str_starts_with($target, '/') || str_starts_with($target, '//')) {
            return null;
        }

        return $target;
    }
}
