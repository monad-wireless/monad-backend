<?php

namespace App\Controller\Admin;

use App\Admin\EventDayReport;
use App\Admin\PeopleDirectory;
use App\Admin\PersonAccess;
use App\Admin\RunControl;
use App\Admin\RunPages;
use App\Entity\Handset;
use Doctrine\ORM\EntityManagerInterface;
use App\Admin\TodayReport;
use App\Entity\BetaSignup;
use App\Entity\LabSession;
use App\Entity\QuestEnrollment;
use App\Entity\User;
use App\Enum\QuestEnrollmentStatus;
use App\Enum\UserStatus;
use App\Fleet\FleetMetricsReader;
use App\Join\AccountProvisioner;
use App\Join\InvitationDraft;
use App\Repository\BetaSignupRepository;
use App\Repository\LabSessionRepository;
use App\Repository\QuestEnrollmentRepository;
use App\Repository\QuestRepository;
use App\Repository\UserRepository;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * The console's JSON API (2026-12-11). Session-authenticated on the `admin` firewall and
 * ROLE_SUPERADMIN through the `^/admin` access rule — NOT under /api, whose firewall is the
 * stateless JWT one a browser holds no token for. An anonymous call answers 401 JSON
 * (App\Security\AdminEntryPoint).
 *
 * It reads through the same services the Twig pages read (TodayReport, PeopleDirectory,
 * EventDayReport) and writes only through the services the forms call (PersonAccess,
 * AccountProvisioner). The editable-sections contract in CLAUDE.md applies unchanged: nothing
 * here edits a measurement.
 *
 * Writes carry the session CSRF token `console` in the X-Console-Csrf header. A generated
 * password exists only in the response body of the call that set it, sent no-store.
 */
#[IsGranted('ROLE_SUPERADMIN')]
#[Route('/admin/api', name: 'console_api_')]
final class ConsoleApiController extends AbstractController
{
    public const CSRF = 'console';
    private const UUID = '[0-9a-fA-F-]{36}';

    public function __construct(
        private readonly TodayReport $today,
        private readonly PeopleDirectory $directory,
        private readonly EventDayReport $event,
        private readonly FleetMetricsReader $fleet,
        private readonly QuestRepository $quests,
        private readonly QuestEnrollmentRepository $enrollments,
        private readonly LabSessionRepository $sessions,
        private readonly UserRepository $users,
        private readonly BetaSignupRepository $signups,
        private readonly Connection $db,
        private readonly string $adminTimezone,
        private readonly string $apiBaseUrl,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('/session', name: 'session', methods: ['GET'])]
    public function session(CsrfTokenManagerInterface $csrf): JsonResponse
    {
        $me = $this->operator();

        return $this->json([
            'user' => ['id' => (string) $me->getId(), 'name' => $me->getName(), 'email' => $me->getEmail()],
            'timezone' => $this->adminTimezone,
            'csrf' => $csrf->getToken(self::CSRF)->getValue(),
            'logout' => $this->generateUrl('admin_logout'),
        ]);
    }

    // ── Today ────────────────────────────────────────────────────────────────────────────────

    #[Route('/today', name: 'today', methods: ['GET'])]
    public function today(Request $request): JsonResponse
    {
        $now = new \DateTimeImmutable();
        $range = \App\Admin\TimeRange::fromRequest($request, $this->adminTimezone);
        $live = $this->quests->findCurrentlyAvailable(true);
        $runs = $this->enrollments->countsForQuests($live, $now->setTime(0, 0));
        // `week` keeps its name for the client; it is the activity in the selected range.
        $week = $this->enrollments->activitySince($range->from, $range->to) + $this->sessions->activitySince($range->from, $range->to);

        return $this->json([
            'read_at' => $now->format(DATE_ATOM),
            'range' => $range->toArray(),
            'attention' => $this->today->attention($now, $this->fleet->snapshot()),
            'live_quests' => array_map(fn ($q) => [
                'id' => $q->getId()->toRfc4122(),
                'name' => $q->getName(),
                'audience' => $q->getAudience(),
                'closes' => self::iso($q->getAvailableTo()),
                'runs_today' => (int) ($runs[$q->getId()->toRfc4122()]['today'] ?? 0),
                'runs_total' => (int) ($runs[$q->getId()->toRfc4122()]['total'] ?? 0),
                'to' => '/quests/' . rawurlencode((string) $q->getName()),
            ], $live),
            'recent' => array_map(fn (QuestEnrollment $e) => $this->enrollmentRow($e), $this->enrollments->findRecent(10)),
            'week' => self::plain($week),
            'counts' => $this->today->counts(),
        ]);
    }

    /** The fleet strip, polled on its own slower clock: it is the one read that leaves Postgres. */
    #[Route('/fleet', name: 'fleet', methods: ['GET'])]
    public function fleet(): JsonResponse
    {
        $s = $this->fleet->snapshot();

        return $this->json([
            'reachable' => (bool) ($s['reachable'] ?? false),
            'read_at' => isset($s['read_at']) ? (new \DateTimeImmutable('@' . (int) $s['read_at']))->format(DATE_ATOM) : null,
            'expected' => isset($s['scalars']['nodes_expected']) ? (int) round((float) $s['scalars']['nodes_expected']) : null,
            'reporting' => isset($s['scalars']['nodes_reporting']) ? (int) round((float) $s['scalars']['nodes_reporting']) : null,
            'nodes' => array_keys($s['nodes'] ?? []),
        ]);
    }

    // ── People ───────────────────────────────────────────────────────────────────────────────

    #[Route('/people', name: 'people', methods: ['GET'])]
    public function people(): JsonResponse
    {
        $rows = $this->directory->rows();

        return $this->json([
            'stages' => PeopleDirectory::STAGES,
            'counts' => PeopleDirectory::countStages($rows),
            'rows' => array_map(fn (array $r) => [
                'key' => $r['user'] !== null ? 'u:' . $r['user']->getId() : 's:' . $r['signup']?->getId(),
                'stage' => $r['stage'],
                'user' => $r['user'] !== null ? $this->userRef($r['user']) : null,
                'signup' => $r['signup'] !== null ? $this->signupRef($r['signup']) : null,
                'runs' => $r['runs'] !== null ? self::plain($r['runs']) : null,
                'since' => self::iso($r['since']),
                'last_at' => self::iso($r['last_at']),
            ], $rows),
        ]);
    }

    #[Route('/people/{id}', name: 'person', methods: ['GET'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function person(string $id): JsonResponse
    {
        $user = $this->user($id);
        $enrollments = $this->enrollments->findRecent(500, $user);
        $sessions = $this->sessions->findForUser($user, 500);
        $signup = $this->directory->signupFor($user);

        $handsets = [];
        foreach ($enrollments as $e) {
            $h = $e->getHandset();
            if ($h !== null) {
                $handsets[$h->getId()->toRfc4122()] = [
                    'id' => $h->getId()->toRfc4122(),
                    'name' => $h->displayName(),
                    'platform' => $h->getPlatform(),
                    'last_seen' => self::iso($h->getLastSeenAt()),
                ];
            }
        }

        return $this->json([
            'user' => $this->userRef($user) + [
                'status' => $user->getStatus()->value,
                'cohort' => $user->getCohort(),
                'created_at' => self::iso($user->getCreatedAt()),
                'pass' => $user->getAccessPass()?->getLabel(),
                'self' => $user === $this->getUser(),
            ],
            'signup' => $signup !== null ? $this->signupRef($signup) : null,
            'stats' => self::plain($this->enrollments->statsForUser($user)),
            'quests' => self::plain(PeopleDirectory::questSummary($enrollments)),
            'runs' => array_map(fn (QuestEnrollment $e) => $this->enrollmentRow($e), $enrollments),
            'activity' => array_map(fn (array $a) => [
                'at' => self::iso($a['at']),
                'what' => $a['what'],
                'detail' => $a['detail'],
                // The console page for the record. PeopleDirectory names it by the old route
                // name ('admin_enrollment', 'admin_recording_session'), kept as a plain tag.
                'to' => match ($a['href']['route'] ?? null) {
                    'admin_enrollment' => '/runs/' . $a['href']['id'],
                    'admin_recording_session' => '/recordings/' . rawurlencode($a['href']['id']),
                    default => null,
                },
            ], PeopleDirectory::activity($user, $signup, $enrollments, $sessions)),
            'sessions' => array_map(fn (LabSession $s) => [
                'id' => $s->getId(),
                'short' => $s->shortId(),
                'first_at' => self::iso($s->getFirstArtefactAt()),
                'complete' => $s->isComplete(),
            ], $sessions),
            'handsets' => array_values($handsets),
            'access_statuses' => array_map(static fn (UserStatus $s) => $s->value, PersonAccess::ALLOWED),
        ]);
    }

    #[Route('/people/{id}/access', name: 'person_access', methods: ['POST'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function access(string $id, Request $request, PersonAccess $access): JsonResponse
    {
        $this->guardCsrf($request);
        $result = $access->change($this->user($id), UserStatus::tryFrom((string) ($this->body($request)['status'] ?? '')), $this->operator());

        return $this->json($result, $result['level'] === 'success' ? 200 : 409);
    }

    #[Route('/people/signups/{id}/account', name: 'create_account', methods: ['POST'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function createAccount(string $id, Request $request, AccountProvisioner $provisioner, InvitationDraft $drafts): JsonResponse
    {
        $this->guardCsrf($request);
        $signup = $this->signups->find(Uuid::fromString($id));
        if (!$signup instanceof BetaSignup) {
            return $this->json(['level' => 'danger', 'message' => 'No beta signup with that id.'], 404);
        }
        try {
            $result = $provisioner->provisionFromSignup($signup, $this->operator());
        } catch (\LogicException $e) {
            return $this->json(['level' => 'warning', 'message' => $e->getMessage()], 409);
        }

        return $this->credentials($drafts, $result['user'], $result['password'], $signup, $result['created']
            ? 'Account created and active. The signup is now registered.'
            : 'This address already had an account. It is now active and has a new password.');
    }

    #[Route('/people/{id}/password', name: 'reset_password', methods: ['POST'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function resetPassword(string $id, Request $request, AccountProvisioner $provisioner, InvitationDraft $drafts): JsonResponse
    {
        $this->guardCsrf($request);
        $user = $this->user($id);
        if ($user === $this->getUser()) {
            return $this->json(['level' => 'danger', 'message' => 'Reset your own password on the account form, not here.'], 409);
        }
        try {
            $password = $provisioner->resetPassword($user);
        } catch (\LogicException $e) {
            return $this->json(['level' => 'warning', 'message' => $e->getMessage()], 409);
        }

        return $this->credentials($drafts, $user, $password, $this->directory->signupFor($user), 'New password set. The old one no longer works.');
    }

    // ── Runs ─────────────────────────────────────────────────────────────────────────────────

    #[Route('/runs', name: 'runs', methods: ['GET'])]
    public function runs(Request $request): JsonResponse
    {
        $limit = max(10, min(2000, $request->query->getInt('limit', 500)));
        $now = new \DateTimeImmutable();
        $range = \App\Admin\TimeRange::fromRequest($request, $this->adminTimezone);

        return $this->json([
            'read_at' => $now->format(DATE_ATOM),
            'range' => $range->toArray(),
            'rows' => array_map(fn (QuestEnrollment $e) => $this->enrollmentRow($e), $this->enrollments->findRecent($limit, null, null, $range->from, $range->to)),
            'activity' => self::plain($this->enrollments->activitySince($range->from, $range->to) + $this->sessions->activitySince($range->from, $range->to)),
            'statuses' => array_map(static fn (QuestEnrollmentStatus $s) => $s->value, QuestEnrollmentStatus::cases()),
            'limit' => $limit,
        ]);
    }

    // ── One run, one recording, one handset (phase 2, 2026-12-11) ────────────────────────────

    #[Route('/runs/{id}', name: 'run', methods: ['GET'], requirements: ['id' => self::UUID])]
    public function run(string $id, RunPages $pages): JsonResponse
    {
        return $this->json($pages->enrollmentJson($this->enrollment($id)));
    }

    #[Route('/runs/{id}/status', name: 'run_status', methods: ['POST'], requirements: ['id' => self::UUID])]
    public function runStatus(string $id, Request $request, RunControl $control): JsonResponse
    {
        $this->guardCsrf($request);

        $body = $this->body($request);

        return $this->result($control->changeStatus($this->enrollment($id), QuestEnrollmentStatus::tryFrom((string) ($body['status'] ?? '')), $this->operator(), 'console', isset($body['note']) ? (string) $body['note'] : null));
    }

    #[Route('/runs/{id}/quarantine', name: 'run_quarantine', methods: ['POST'], requirements: ['id' => self::UUID])]
    public function runQuarantine(string $id, Request $request, RunControl $control): JsonResponse
    {
        $this->guardCsrf($request);

        return $this->result($control->quarantineRun($this->enrollment($id), (string) ($this->body($request)['reason'] ?? ''), $this->operator(), 'console'));
    }

    #[Route('/runs/{id}/release', name: 'run_release', methods: ['POST'], requirements: ['id' => self::UUID])]
    public function runRelease(string $id, Request $request, RunControl $control): JsonResponse
    {
        $this->guardCsrf($request);

        $note = $this->body($request)['note'] ?? null;

        return $this->result($control->releaseRun($this->enrollment($id), $this->operator(), 'console', $note !== null ? (string) $note : null));
    }

    /** The recording-session register, newest first. Filters are client-side, as every console list. */
    #[Route('/recordings', name: 'recordings', methods: ['GET'])]
    public function recordings(Request $request, RunPages $pages): JsonResponse
    {
        $limit = max(10, min(2000, $request->query->getInt('limit', 500)));
        $range = \App\Admin\TimeRange::fromRequest($request, $this->adminTimezone);

        return $this->json([
            'range' => $range->toArray(),
            'rows' => array_map($pages->sessionRow(...), $this->sessions->findRegister(['from' => $range->from, 'to' => $range->to], $limit)),
            'limit' => $limit,
        ]);
    }

    #[Route('/recordings/{id}', name: 'recording', methods: ['GET'], requirements: ['id' => '[A-Za-z0-9._-]{1,128}'])]
    public function recording(string $id, RunPages $pages): JsonResponse
    {
        return $this->json($pages->recordingJson($this->recordingSession($id)));
    }

    #[Route('/recordings/{id}/quarantine', name: 'recording_quarantine', methods: ['POST'], requirements: ['id' => '[A-Za-z0-9._-]{1,128}'])]
    public function recordingQuarantine(string $id, Request $request, RunControl $control): JsonResponse
    {
        $this->guardCsrf($request);

        return $this->result($control->quarantineRecording($this->recordingSession($id)->getId(), (string) ($this->body($request)['reason'] ?? ''), $this->operator(), 'console'));
    }

    #[Route('/recordings/{id}/release', name: 'recording_release', methods: ['POST'], requirements: ['id' => '[A-Za-z0-9._-]{1,128}'])]
    public function recordingRelease(string $id, Request $request, RunControl $control): JsonResponse
    {
        $this->guardCsrf($request);

        $note = $this->body($request)['note'] ?? null;

        return $this->result($control->releaseRecording($this->recordingSession($id)->getId(), $this->operator(), 'console', $note !== null ? (string) $note : null));
    }

    #[Route('/runs/{id}/notes', name: 'run_note', methods: ['POST'], requirements: ['id' => self::UUID])]
    public function runNote(string $id, Request $request, RunControl $control): JsonResponse
    {
        $this->guardCsrf($request);

        return $this->result($control->noteRun($this->enrollment($id), (string) ($this->body($request)['text'] ?? ''), $this->operator(), 'console'));
    }

    #[Route('/recordings/{id}/notes', name: 'recording_note', methods: ['POST'], requirements: ['id' => '[A-Za-z0-9._-]{1,128}'])]
    public function recordingNote(string $id, Request $request, RunControl $control): JsonResponse
    {
        $this->guardCsrf($request);

        return $this->result($control->noteRecording($this->recordingSession($id)->getId(), (string) ($this->body($request)['text'] ?? ''), $this->operator(), 'console'));
    }

    #[Route('/handsets/{id}', name: 'handset', methods: ['GET'], requirements: ['id' => self::UUID])]
    public function handset(string $id, RunPages $pages): JsonResponse
    {
        return $this->json($pages->handsetJson($this->handsetById($id)));
    }

    /** The one editable handset field: an operator note beside a machine string (CLAUDE.md). */
    #[Route('/handsets/{id}/label', name: 'handset_label', methods: ['POST'], requirements: ['id' => self::UUID])]
    public function handsetLabel(string $id, Request $request): JsonResponse
    {
        $this->guardCsrf($request);
        $handset = $this->handsetById($id);
        $label = trim((string) ($this->body($request)['label'] ?? ''));
        if (mb_strlen($label) > 255) {
            return $this->json(['level' => 'warning', 'message' => 'A label is at most 255 characters.'], 409);
        }
        $handset->setLabel($label === '' ? null : $label);
        $this->entityManager->flush();

        return $this->json(['level' => 'success', 'message' => $label === '' ? 'Label removed.' : 'Label saved.']);
    }

    // ── Event day ────────────────────────────────────────────────────────────────────────────

    #[Route('/event', name: 'event', methods: ['GET'])]
    public function event(Request $request): JsonResponse
    {
        $pass = $request->query->getString('pass');

        return $this->json($this->event->build(new \DateTimeImmutable(), Uuid::isValid($pass) ? $pass : null));
    }

    // ── Search (the command palette) ─────────────────────────────────────────────────────────

    /**
     * People, quests, passes, runs and recordings matching `q`, eight of each at most. Plain
     * ILIKE: the registers hold thousands of rows, not millions, and a palette that needs an
     * index to answer is a palette over the wrong data.
     */
    #[Route('/search', name: 'search', methods: ['GET'])]
    public function search(Request $request): JsonResponse
    {
        $q = trim($request->query->getString('q'));
        if (mb_strlen($q) < 2) {
            return $this->json(['q' => $q, 'results' => []]);
        }
        $like = '%' . addcslashes(mb_strtolower($q), '%_\\') . '%';
        $prefix = addcslashes(mb_strtolower($q), '%_\\') . '%';
        $results = [];

        foreach ($this->db->fetchAllAssociative(
            "SELECT id::text AS id, name, email FROM users WHERE deleted_at IS NULL AND (lower(email) LIKE :l OR lower(coalesce(name, '')) LIKE :l) ORDER BY created_at DESC LIMIT 8",
            ['l' => $like],
        ) as $r) {
            $results[] = ['kind' => 'person', 'id' => $r['id'], 'title' => $r['name'] ?: $r['email'], 'subtitle' => $r['name'] ? $r['email'] : null, 'to' => '/people/' . $r['id']];
        }
        foreach ($this->db->fetchAllAssociative(
            "SELECT id::text AS id, email, status FROM beta_signups WHERE user_id IS NULL AND lower(email) LIKE :l ORDER BY created_at DESC LIMIT 8",
            ['l' => $like],
        ) as $r) {
            $results[] = ['kind' => 'signup', 'id' => $r['id'], 'title' => $r['email'], 'subtitle' => 'signup, ' . $r['status'], 'to' => '/people?stage=all&q=' . rawurlencode($r['email'])];
        }
        foreach ($this->db->fetchAllAssociative(
            'SELECT id::text AS id, name, audience FROM quests WHERE lower(name) LIKE :l ORDER BY name LIMIT 8',
            ['l' => $like],
        ) as $r) {
            $results[] = ['kind' => 'quest', 'id' => $r['id'], 'title' => $r['name'], 'subtitle' => $r['audience'], 'to' => '/quests/' . rawurlencode((string) $r['name'])];
        }
        foreach ($this->db->fetchAllAssociative(
            'SELECT id::text AS id, label, code FROM access_passes WHERE lower(label) LIKE :l OR lower(code) LIKE :l ORDER BY valid_from DESC LIMIT 8',
            ['l' => $like],
        ) as $r) {
            $results[] = ['kind' => 'pass', 'id' => $r['id'], 'title' => $r['label'], 'subtitle' => 'pass ' . $r['code'], 'to' => '/event?pass=' . $r['id']];
        }
        foreach ($this->db->fetchAllAssociative(
            'SELECT e.id::text AS id, q.name AS quest, e.status FROM quest_enrollments e JOIN quests q ON q.id = e.quest_id WHERE e.id::text LIKE :p ORDER BY e.created_at DESC LIMIT 8',
            ['p' => $prefix],
        ) as $r) {
            $results[] = ['kind' => 'run', 'id' => $r['id'], 'title' => 'Run ' . substr($r['id'], 0, 8), 'subtitle' => $r['quest'] . ', ' . $r['status'], 'to' => '/runs/' . $r['id']];
        }
        foreach ($this->db->fetchAllAssociative(
            'SELECT id FROM lab_sessions WHERE lower(id) LIKE :l ORDER BY first_artefact_at DESC LIMIT 8',
            ['l' => $like],
        ) as $r) {
            $results[] = ['kind' => 'recording', 'id' => $r['id'], 'title' => $r['id'], 'subtitle' => 'recording session', 'to' => '/recordings/' . rawurlencode($r['id'])];
        }

        foreach ($this->db->fetchAllAssociative(
            "SELECT id::text AS id, COALESCE(label, NULLIF(concat_ws(' ', manufacturer, model), ''), machine, platform) AS title, platform, machine
               FROM handsets
              WHERE lower(coalesce(label, '')) LIKE :l OR lower(coalesce(model, '')) LIKE :l OR lower(coalesce(machine, '')) LIKE :l OR lower(coalesce(manufacturer, '')) LIKE :l
              ORDER BY last_seen_at DESC LIMIT 8",
            ['l' => $like],
        ) as $r) {
            $results[] = ['kind' => 'handset', 'id' => $r['id'], 'title' => $r['title'], 'subtitle' => trim($r['platform'] . ' ' . ($r['machine'] ?? '')), 'to' => '/handsets/' . $r['id']];
        }

        return $this->json(['q' => $q, 'results' => $results]);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────────────

    private function credentials(InvitationDraft $drafts, User $user, string $password, ?BetaSignup $signup, string $done): JsonResponse
    {
        $message = $drafts->create($user, $password, $this->operator(), rtrim($this->apiBaseUrl, '/') . $this->generateUrl('privacy_policy'), $signup?->getPlatform());
        $response = $this->json([
            'level' => 'success',
            'message' => $done,
            'person' => $this->userRef($user),
            'password' => $password,
            'subject' => $message->getSubject(),
            'body' => $message->getTextBody(),
            'eml' => base64_encode($message->toString()),
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /** @return array<string, mixed> */
    private function enrollmentRow(QuestEnrollment $e): array
    {
        $u = $e->getUser();
        $id = (string) $e->getId()?->toRfc4122();

        return [
            'id' => $id,
            'started_at' => self::iso($e->getCreatedAt()),
            'completed_at' => self::iso($e->getCompletionReceivedAt()),
            'status' => $e->getStatus()->value,
            'quest' => $e->getQuest()?->getName(),
            'node' => $e->getDevice()?->getSlug(),
            'handset' => $e->getHandset()?->displayName(),
            'points' => $e->getPointsAwarded(),
            'quarantined' => $e->getQuarantinedAt() !== null,
            'user' => $u !== null ? $this->userRef($u) : null,
        ];
    }

    /** @return array<string, mixed> */
    private function userRef(User $u): array
    {
        return [
            'id' => (string) $u->getId(),
            'name' => $u->getName(),
            'email' => $u->getEmail(),
            'guest' => $u->isGuest(),
            'operator' => $u->isSuperAdmin(),
            'stage' => PeopleDirectory::stageOf($u),
        ];
    }

    /** @return array<string, mixed> */
    private function signupRef(BetaSignup $s): array
    {
        return [
            'id' => (string) $s->getId(),
            'email' => $s->getEmail(),
            'name' => $s->getName(),
            'platform' => $s->getPlatform()->value,
            'availability' => $s->getAvailability()->value,
            'status' => $s->getStatus()->value,
            'notes' => $s->getNotes(),
            'created_at' => self::iso($s->getCreatedAt()),
            'invited_at' => self::iso($s->getInvitedAt()),
        ];
    }

    /** Dates to ISO 8601 and enums to their values, recursively, for repository arrays. */
    private static function plain(mixed $v): mixed
    {
        return match (true) {
            $v instanceof \DateTimeInterface => self::iso($v),
            $v instanceof \BackedEnum => $v->value,
            $v instanceof Uuid => $v->toRfc4122(),
            is_array($v) => array_map(self::plain(...), $v),
            default => $v,
        };
    }

    private static function iso(?\DateTimeInterface $at): ?string
    {
        return $at?->format(DATE_ATOM);
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        $data = json_decode($request->getContent() ?: '{}', true);

        return is_array($data) ? $data : [];
    }

    private function user(string $id): User
    {
        $user = Uuid::isValid($id) ? $this->users->find(Uuid::fromString($id)) : null;
        if (!$user instanceof User) {
            throw $this->createNotFoundException('No user with that id.');
        }

        return $user;
    }

    /** @param array{level: string, message: string} $r */
    private function result(array $r): JsonResponse
    {
        return $this->json($r, $r['level'] === 'success' ? 200 : 409);
    }

    private function enrollment(string $id): QuestEnrollment
    {
        $e = Uuid::isValid($id) ? $this->enrollments->find(Uuid::fromString($id)) : null;
        if (!$e instanceof QuestEnrollment) {
            throw $this->createNotFoundException('No run with that id.');
        }

        return $e;
    }

    private function recordingSession(string $id): LabSession
    {
        $s = $this->sessions->find($id);
        if (!$s instanceof LabSession) {
            throw $this->createNotFoundException('No recording session with that id.');
        }

        return $s;
    }

    private function handsetById(string $id): Handset
    {
        $h = Uuid::isValid($id) ? $this->entityManager->getRepository(Handset::class)->find(Uuid::fromString($id)) : null;
        if (!$h instanceof Handset) {
            throw $this->createNotFoundException('No handset with that id.');
        }

        return $h;
    }

    private function operator(): User
    {
        $operator = $this->getUser();
        if (!$operator instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $operator;
    }

    private function guardCsrf(Request $request): void
    {
        if (!$this->isCsrfTokenValid(self::CSRF, (string) $request->headers->get('X-Console-Csrf'))) {
            throw $this->createAccessDeniedException('Stale session token: reload the console and try again.');
        }
    }
}
