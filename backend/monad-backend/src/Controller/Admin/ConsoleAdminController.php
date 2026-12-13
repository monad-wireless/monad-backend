<?php

namespace App\Controller\Admin;

use App\Admin\ActivityStats;
use App\Admin\LabPages;
use App\Admin\TimeRange;
use App\Entity\BetaSignup;
use App\Entity\Device;
use App\Entity\Handset;
use App\Entity\Notification;
use App\Entity\Quest;
use App\Entity\User;
use App\Enum\BetaSignupStatus;
use App\Enum\NotificationAudience;
use App\Enum\NotificationType;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Admin\NotificationDraft;
use App\Mcp\AccessPassTools;
use App\Mcp\LabTools;
use App\Notification\NotificationAudienceResolver;
use App\Notification\NotificationDispatcher;
use App\Notification\PushSender;
use App\Quest\Schema\FieldSpec;
use App\Quest\Schema\StepSchemaRegistry;
use App\Repository\BetaSignupRepository;
use App\Repository\NotificationDeliveryRepository;
use App\Repository\NotificationRepository;
use App\Repository\QuestEnrollmentRepository;
use App\Repository\UserRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The rest of the console's JSON API (2026-12-11), the part that replaced the classic EasyAdmin
 * pages: stats, devices, access passes, notifications, signups, account edits, Lab and quests.
 * Same firewall, role gate and CSRF header (X-Console-Csrf, token `console`) as
 * ConsoleApiController.
 *
 * NO NEW RULES LIVE HERE. Every write calls what the classic page called: AccessPassTools and
 * LabTools (the MCP surface, so MCP and console refuse the same input), NotificationDraft
 * (submitted as JSON, so the composer's constraints apply unchanged), the entities' own
 * transitions for signups, and the validator for devices and accounts. The write contract in
 * CLAUDE.md holds: measurement is read-only, the lab bundle is Ansible's, placements are MCP-only,
 * nothing is hard-deleted except an unsent scheduled notification.
 */
#[IsGranted('ROLE_SUPERADMIN')]
#[Route('/admin/api', name: 'console_admin_')]
final class ConsoleAdminController extends AbstractController
{
    private const UUID = '[0-9a-fA-F-]{36}';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Connection $db,
        private readonly ValidatorInterface $validator,
        private readonly string $adminTimezone,
    ) {
    }

    // ── Stats ────────────────────────────────────────────────────────────────────────────────

    #[Route('/stats', name: 'stats', methods: ['GET'])]
    public function stats(Request $request, ActivityStats $stats): JsonResponse
    {
        $range = $this->range($request);
        $now = new \DateTimeImmutable();

        return $this->json([
            'range' => $range->toArray(),
            'timeline' => $stats->timeline($range, $now),
            'by_quest' => $stats->byQuest($range),
            'phones_by_model' => $stats->phonesByModel($range),
        ]);
    }

    // ── Devices ──────────────────────────────────────────────────────────────────────────────

    /** Every app installation; runs counted in the range, last seen over all time. */
    #[Route('/devices/phones', name: 'phones', methods: ['GET'])]
    public function phones(Request $request): JsonResponse
    {
        $range = $this->range($request);
        [$from, $to] = $range->sql();
        $cond = '';
        $params = [];
        if ($from !== null) {
            $cond .= ' AND e.created_at >= :from';
            $params['from'] = $from;
        }
        if ($to !== null) {
            $cond .= ' AND e.created_at < :to';
            $params['to'] = $to;
        }
        $rows = $this->db->fetchAllAssociative(
            "SELECT h.id::text AS id, h.platform, h.machine, h.manufacturer, h.model, h.label,
                    h.last_descriptor->>'os_version' AS os, h.last_descriptor->>'app_version' AS app, h.last_descriptor->>'build' AS build,
                    to_char(h.first_seen_at, 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS first_seen,
                    to_char(h.last_seen_at, 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS last_seen,
                    h.enrollment_count AS runs_total,
                    COUNT(e.id) AS runs_in_range,
                    COUNT(e.id) FILTER (WHERE e.status = 'completed') AS completed_in_range,
                    COUNT(DISTINCT e.user_id) AS people_in_range
               FROM handsets h LEFT JOIN quest_enrollments e ON e.handset_id = h.id $cond
              GROUP BY h.id ORDER BY h.last_seen_at DESC",
            $params,
        );

        return $this->json(['range' => $range->toArray(), 'rows' => array_map(static fn (array $r) => [
            'id' => $r['id'],
            'name' => $r['label'] ?: (trim(($r['manufacturer'] ?? '') . ' ' . ($r['model'] ?? '')) ?: ($r['machine'] ?? $r['platform'])),
            'label' => $r['label'], 'platform' => $r['platform'], 'machine' => $r['machine'],
            'manufacturer' => $r['manufacturer'], 'model' => $r['model'], 'os' => $r['os'], 'app' => $r['app'], 'build' => $r['build'],
            'first_seen' => $r['first_seen'], 'last_seen' => $r['last_seen'],
            'runs_total' => (int) $r['runs_total'], 'runs_in_range' => (int) $r['runs_in_range'],
            'completed_in_range' => (int) $r['completed_in_range'], 'people_in_range' => (int) $r['people_in_range'],
        ], $rows)]);
    }

    /**
     * The fleet nodes (`devices`): the register, the runs each one heard in the range, and the
     * node's reading from the metrics store. An unreachable store is `fleet.reachable: false`,
     * never zeros.
     */
    #[Route('/devices/nodes', name: 'nodes', methods: ['GET'])]
    public function nodes(Request $request, LabPages $lab): JsonResponse
    {
        $range = $this->range($request);
        [$from, $to] = $range->sql();
        $cond = '';
        $params = [];
        if ($from !== null) {
            $cond .= ' AND e.created_at >= :from';
            $params['from'] = $from;
        }
        if ($to !== null) {
            $cond .= ' AND e.created_at < :to';
            $params['to'] = $to;
        }
        $runs = [];
        foreach ($this->db->fetchAllAssociative(
            "SELECT d.id::text AS id, COUNT(e.id) AS runs, COUNT(e.id) FILTER (WHERE e.status = 'completed') AS completed,
                    to_char(MAX(e.created_at), 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS last_run
               FROM devices d LEFT JOIN quest_enrollments e ON e.device_id = d.id $cond GROUP BY d.id",
            $params,
        ) as $r) {
            $runs[$r['id']] = $r;
        }
        $fleet = $lab->fleet();

        return $this->json([
            'range' => $range->toArray(),
            'fleet' => ['reachable' => (bool) ($fleet['reachable'] ?? false), 'read_at' => $fleet['read_at'] ?? null, 'scalars' => $fleet['scalars'] ?? []],
            'rows' => array_map(function (Device $d) use ($runs, $fleet) {
                $id = $d->getId()?->toRfc4122() ?? '';

                return $this->nodeRow($d) + [
                    'runs_in_range' => (int) ($runs[$id]['runs'] ?? 0),
                    'completed_in_range' => (int) ($runs[$id]['completed'] ?? 0),
                    'last_run' => $runs[$id]['last_run'] ?? null,
                    'metrics' => $fleet['nodes'][$d->getSlug()] ?? null,
                ];
            }, $this->em->getRepository(Device::class)->findBy([], ['slug' => 'ASC'])),
        ]);
    }

    #[Route('/devices/nodes', name: 'node_create', methods: ['POST'])]
    public function nodeCreate(Request $request): JsonResponse
    {
        $this->guardCsrf($request);

        return $this->saveNode(new Device(), $this->body($request), true);
    }

    #[Route('/devices/nodes/{id}', name: 'node_update', methods: ['POST'], requirements: ['id' => self::UUID])]
    public function nodeUpdate(string $id, Request $request): JsonResponse
    {
        $this->guardCsrf($request);
        $node = $this->em->getRepository(Device::class)->find(Uuid::fromString($id));
        if (!$node instanceof Device) {
            return $this->json(['level' => 'warning', 'message' => 'No node with that id.'], 404);
        }

        return $this->saveNode($node, $this->body($request), false);
    }

    // ── Access passes (through AccessPassTools, the MCP surface) ─────────────────────────────

    #[Route('/passes', name: 'passes', methods: ['GET'])]
    public function passes(AccessPassTools $tools): JsonResponse
    {
        $publicQuests = array_map(static fn (Quest $q) => $q->getName(), $this->em->getRepository(Quest::class)->findBy(['audience' => 'public'], ['name' => 'ASC']));

        return $this->json($tools->passList() + ['public_quests' => $publicQuests, 'timezone' => $this->adminTimezone]);
    }

    #[Route('/passes', name: 'pass_create', methods: ['POST'])]
    public function passCreate(Request $request, AccessPassTools $tools): JsonResponse
    {
        $this->guardCsrf($request);
        $b = $this->body($request);
        $r = $tools->passCreate(
            (string) ($b['label'] ?? ''), (string) ($b['cohort'] ?? ''), (string) ($b['valid_from'] ?? ''), (string) ($b['valid_to'] ?? ''),
            isset($b['max_accounts']) && $b['max_accounts'] !== '' ? (int) $b['max_accounts'] : null,
            (string) (($b['prefix'] ?? '') ?: 'event'),
            isset($b['note']) ? (string) $b['note'] : null,
            isset($b['quests']) && is_array($b['quests']) ? array_values(array_map('strval', $b['quests'])) : null,
        );

        return $this->tool($r, 'Pass created.');
    }

    #[Route('/passes/{code}', name: 'pass_update', methods: ['POST'], requirements: ['code' => '[a-z0-9-]{8,64}'])]
    public function passUpdate(string $code, Request $request, AccessPassTools $tools): JsonResponse
    {
        $this->guardCsrf($request);
        $b = $this->body($request);
        $r = $tools->passUpdate(
            $code,
            isset($b['label']) ? (string) $b['label'] : null,
            isset($b['cohort']) ? (string) $b['cohort'] : null,
            isset($b['valid_from']) ? (string) $b['valid_from'] : null,
            isset($b['valid_to']) ? (string) $b['valid_to'] : null,
            array_key_exists('max_accounts', $b) ? (int) ($b['max_accounts'] ?? 0) : null,
            isset($b['note']) ? (string) $b['note'] : null,
            isset($b['revoke']) ? (bool) $b['revoke'] : null,
            isset($b['quests']) && is_array($b['quests']) ? array_values(array_map('strval', $b['quests'])) : null,
        );

        return $this->tool($r, 'Pass saved.');
    }

    // ── Notifications ────────────────────────────────────────────────────────────────────────

    #[Route('/notifications', name: 'notifications', methods: ['GET'])]
    public function notifications(Request $request, NotificationRepository $notifications, NotificationDeliveryRepository $deliveries, PushSender $push): JsonResponse
    {
        $range = $this->range($request);
        $log = array_values(array_filter($notifications->findLog(500), static function (Notification $n) use ($range): bool {
            $at = $n->getSentAt() ?? $n->getScheduledFor() ?? $n->getCreatedAt();

            return ($range->from === null || $at >= $range->from) && ($range->to === null || $at < $range->to);
        }));
        $counts = $deliveries->countsForMany($log);
        $quests = array_map(static fn (Quest $q) => ['id' => $q->getId()->toRfc4122(), 'name' => $q->getName()], $this->em->getRepository(Quest::class)->findBy([], ['name' => 'ASC']));

        return $this->json([
            'range' => $range->toArray(),
            'push' => ['configured' => $push->isConfigured(), 'sentence' => $push->describe()],
            'quests' => $quests,
            'rows' => array_map(fn (Notification $n) => $this->notificationRow($n) + ['counts' => self::plain($counts[$n->getId()->toRfc4122()] ?? [])], $log),
        ]);
    }

    #[Route('/notifications/estimate', name: 'notification_estimate', methods: ['GET'])]
    public function estimate(Request $request, NotificationAudienceResolver $audience, PushSender $push): JsonResponse
    {
        $type = NotificationType::tryFrom($request->query->getString('type'));
        $aud = NotificationAudience::tryFrom($request->query->getString('audience'));
        if ($type === null || !$type->isComposable() || $aud === null) {
            return $this->json(['error' => 'type must be general|quest_callout and audience all|beta|operators'], 400);
        }

        return $this->json($audience->estimate($type, $aud) + ['push_configured' => $push->isConfigured()]);
    }

    /** Compose: the JSON body is checked by NotificationDraft, the old form's rules. */
    #[Route('/notifications', name: 'notification_compose', methods: ['POST'])]
    public function compose(Request $request, NotificationDraft $draft, NotificationDispatcher $dispatcher): JsonResponse
    {
        $this->guardCsrf($request);
        $d = $draft->parse($this->body($request));
        if ($d['errors'] !== [] || !isset($d['type'], $d['audience'], $d['title'], $d['body'])) {
            return $this->json(['level' => 'warning', 'message' => implode(' ', $d['errors']) ?: 'The notification is not valid.', 'errors' => $d['errors']], 422);
        }
        $n = new Notification($d['type'], $d['title'], $d['body'], $d['audience'], $this->operator());
        $n->setQuest($d['quest'] ?? null);
        $n->setDeepLink($d['deep_link'] ?? null);
        $n->setPush($d['push'] ?? false);
        $n->setScheduledFor($d['scheduled_for'] ?? null);
        $n->setExpiresAt($d['expires_at'] ?? null);
        $this->em->persist($n);
        $this->em->flush();

        if ($n->getScheduledFor() === null) {
            $r = $dispatcher->send($n);
            $message = sprintf('Sent to %d inbox%s; push queued for %d, skipped for %d.', $r->inbox, $r->inbox === 1 ? '' : 'es', $r->queued, $r->skipped);
        } else {
            $message = 'Scheduled. The worker sends it within a minute of that instant; cancel it until then.';
        }

        return $this->json(['level' => 'success', 'message' => $message, 'id' => $n->getId()->toRfc4122()]);
    }

    #[Route('/notifications/{id}', name: 'notification', methods: ['GET'], requirements: ['id' => self::UUID])]
    public function notification(string $id, NotificationRepository $notifications, NotificationDeliveryRepository $deliveries, PushSender $push): JsonResponse
    {
        $n = $notifications->find(Uuid::fromString($id));
        if (!$n instanceof Notification) {
            throw $this->createNotFoundException('No notification with that id.');
        }

        return $this->json($this->notificationRow($n) + [
            'body' => $n->getBody(),
            'deep_link' => $n->getDeepLink(),
            'counts' => self::plain($deliveries->countsFor($n)),
            'deliveries' => self::plain(array_map(static fn (\App\Entity\NotificationDelivery $d) => [
                'user_id' => (string) $d->getUser()->getId(),
                'user' => $d->getUser()->getName() ?? $d->getUser()->getEmail(),
                'push_status' => $d->getPushStatus(),
                'delivered_at' => $d->getDeliveredAt(),
                'read_at' => $d->getReadAt(),
                'error' => $d->getPushError(),
            ], $deliveries->findForNotification($n))),
            'push' => ['configured' => $push->isConfigured(), 'sentence' => $push->describe()],
        ]);
    }

    /** Delete a scheduled notification that has not been sent. A sent one is history. */
    #[Route('/notifications/{id}/cancel', name: 'notification_cancel', methods: ['POST'], requirements: ['id' => self::UUID])]
    public function cancel(string $id, Request $request, NotificationRepository $notifications): JsonResponse
    {
        $this->guardCsrf($request);
        $n = $notifications->find(Uuid::fromString($id));
        if (!$n instanceof Notification) {
            return $this->json(['level' => 'warning', 'message' => 'No notification with that id.'], 404);
        }
        if ($n->getSentAt() !== null) {
            return $this->json(['level' => 'warning', 'message' => 'Already sent; nothing is edited after send. Compose a correction instead.'], 409);
        }
        $title = $n->getTitle();
        $this->em->remove($n);
        $this->em->flush();

        return $this->json(['level' => 'success', 'message' => sprintf('Cancelled "%s". It was never sent.', $title)]);
    }

    // ── Signups and accounts ─────────────────────────────────────────────────────────────────

    #[Route('/signups/{id}/{action}', name: 'signup', methods: ['POST'], requirements: ['id' => self::UUID, 'action' => 'decline|withdraw|notes'])]
    public function signup(string $id, string $action, Request $request, BetaSignupRepository $signups): JsonResponse
    {
        $this->guardCsrf($request);
        $s = $signups->find(Uuid::fromString($id));
        if (!$s instanceof BetaSignup) {
            return $this->json(['level' => 'warning', 'message' => 'No beta signup with that id.'], 404);
        }
        try {
            $message = match ($action) {
                'decline' => (static function () use ($s): string { $s->markDeclined(); return sprintf('%s declined. The applicant is told nothing.', $s->getEmail()); })(),
                'withdraw' => (static function () use ($s): string { $s->withdraw(); return 'Signup withdrawn: email, name and notes scrubbed; the dates stay.'; })(),
                default => (function () use ($s, $request): string {
                    if ($s->getStatus() === BetaSignupStatus::WITHDRAWN) {
                        throw new \LogicException('A withdrawn row keeps no notes.');
                    }
                    $notes = trim((string) ($this->body($request)['notes'] ?? ''));
                    $s->setNotes($notes === '' ? null : $notes);

                    return sprintf('Notes saved for %s.', $s->getEmail());
                })(),
            };
        } catch (\LogicException $e) {
            return $this->json(['level' => 'warning', 'message' => $e->getMessage()], 409);
        }
        $this->em->flush();

        return $this->json(['level' => 'success', 'message' => $message]);
    }

    /**
     * Edit an account: e-mail, name, status, roles. ROLE_USER is implicit. An operator cannot edit
     * their own roles or status here (it could lock the session out mid-edit).
     */
    #[Route('/people/{id}/edit', name: 'person_edit', methods: ['POST'], requirements: ['id' => self::UUID])]
    public function personEdit(string $id, Request $request, UserRepository $users): JsonResponse
    {
        $this->guardCsrf($request);
        $u = $users->find(Uuid::fromString($id));
        if (!$u instanceof User || $u->isDeleted()) {
            return $this->json(['level' => 'warning', 'message' => 'No editable account with that id.'], 404);
        }
        $b = $this->body($request);
        $self = $u === $this->getUser();
        if (isset($b['email'])) {
            $u->setEmail(mb_strtolower(trim((string) $b['email'])));
        }
        if (array_key_exists('name', $b)) {
            $name = trim((string) $b['name']);
            $u->setName($name === '' ? null : $name);
        }
        if (isset($b['status']) || isset($b['roles'])) {
            if ($self) {
                return $this->json(['level' => 'danger', 'message' => 'You cannot change the roles or status of the account you are signed in as.'], 409);
            }
            if (isset($b['status'])) {
                $status = UserStatus::tryFrom((string) $b['status']);
                if ($status === null || $status === UserStatus::DELETED) {
                    return $this->json(['level' => 'warning', 'message' => 'Unknown status. Use Anonymise to delete an account.'], 409);
                }
                $u->setStatus($status);
            }
            if (isset($b['roles']) && is_array($b['roles'])) {
                $allowed = array_map(static fn (UserRole $r) => $r->value, UserRole::cases());
                $roles = array_values(array_intersect($allowed, array_map('strval', $b['roles'])));
                $u->setAssignedRoles($roles);
            }
        }
        $violations = $this->validator->validate($u);
        if (count($violations) > 0) {
            $this->em->refresh($u);

            return $this->json(['level' => 'warning', 'message' => (string) $violations->get(0)->getMessage()], 409);
        }
        $this->em->flush();

        return $this->json(['level' => 'success', 'message' => 'Account saved.']);
    }

    /** Scrub identity in place; the pseudonymous scans stay countable. Never a hard delete. */
    #[Route('/people/{id}/anonymise', name: 'person_anonymise', methods: ['POST'], requirements: ['id' => self::UUID])]
    public function anonymise(string $id, Request $request, UserRepository $users): JsonResponse
    {
        $this->guardCsrf($request);
        $u = $users->find(Uuid::fromString($id));
        if (!$u instanceof User) {
            return $this->json(['level' => 'warning', 'message' => 'No account with that id.'], 404);
        }
        if ($u === $this->getUser()) {
            return $this->json(['level' => 'danger', 'message' => 'You cannot anonymise the account you are signed in as.'], 409);
        }
        $u->softDelete();
        $this->em->flush();

        return $this->json(['level' => 'success', 'message' => 'Account anonymised. Its scans remain, keyed by participant token.']);
    }

    #[Route('/settings', name: 'settings', methods: ['GET'])]
    public function settings(UserRepository $users, PushSender $push): JsonResponse
    {
        $operators = [];
        foreach ($users->findBy([], ['createdAt' => 'ASC']) as $u) {
            if ($u instanceof User && in_array(UserRole::SUPERADMIN->value, $u->getRoles(), true)) {
                $operators[] = ['id' => (string) $u->getId(), 'name' => $u->getName(), 'email' => $u->getEmail(), 'status' => $u->getStatus()->value, 'created_at' => $u->getCreatedAt()?->format(DATE_ATOM)];
            }
        }

        return $this->json([
            'timezone' => $this->adminTimezone,
            'operators' => $operators,
            'roles' => array_map(static fn (UserRole $r) => $r->value, UserRole::cases()),
            'push' => ['configured' => $push->isConfigured(), 'sentence' => $push->describe()],
        ]);
    }

    // ── Lab ──────────────────────────────────────────────────────────────────────────────────

    #[Route('/lab/{page}', name: 'lab', methods: ['GET'], requirements: ['page' => 'fleet|arming|bundle|placements|ground-truth'])]
    public function lab(string $page, Request $request, LabPages $lab): JsonResponse
    {
        return $this->json(self::plain(match ($page) {
            'fleet' => $lab->fleet(),
            'arming' => $lab->arming(),
            'bundle' => $lab->bundle(),
            'placements' => $lab->placements($request->query->getString('floor')),
            default => ['range' => $this->range($request)->toArray(), 'rows' => $lab->groundTruthSessions($this->range($request))],
        }));
    }

    #[Route('/lab/ground-truth/{id}', name: 'ground_truth', methods: ['GET'], requirements: ['id' => '[A-Za-z0-9._:-]{1,128}'])]
    public function groundTruth(string $id, LabPages $lab): JsonResponse
    {
        return $this->json(self::plain($lab->groundTruthSession($id)));
    }

    // ── Quests (through LabTools, the MCP surface) ───────────────────────────────────────────

    #[Route('/quests', name: 'quests', methods: ['GET'])]
    public function quests(Request $request, LabTools $tools, ActivityStats $stats): JsonResponse
    {
        $range = $this->range($request);
        $byQuest = [];
        foreach ($stats->byQuest($range) as $r) {
            $byQuest[$r['quest']] = $r;
        }
        $list = $tools->questList();
        foreach ($list['quests'] ?? [] as $i => $q) {
            $list['quests'][$i]['activity'] = $byQuest[$q['name']] ?? null;
        }

        return $this->json($list + ['range' => $range->toArray()]);
    }

    #[Route('/quests/schemas', name: 'quest_schemas', methods: ['GET'])]
    public function schemas(StepSchemaRegistry $registry): JsonResponse
    {
        $out = [];
        foreach ($registry->all() as $schema) {
            $out[] = [
                'type' => $schema->type()->value,
                'palette' => $schema->palette(),
                'fields' => array_map(static fn (FieldSpec $f): array => [
                    'name' => $f->name, 'kind' => $f->kind, 'required' => $f->required, 'min' => $f->min, 'max' => $f->max, 'choices' => $f->choices, 'help' => $f->help,
                ], $schema->fields()),
            ];
        }

        return $this->json(['schemas' => $out]);
    }

    #[Route('/quests/read', name: 'quest_read', methods: ['GET'])]
    public function questRead(Request $request, LabTools $tools, QuestEnrollmentRepository $enrollments): JsonResponse
    {
        $name = $request->query->getString('name');
        $read = $tools->questRead($name);
        if (isset($read['error'])) {
            return $this->json($read, 404);
        }
        $quest = $this->em->getRepository(Quest::class)->findOneBy(['name' => $name]);
        $analytics = $quest instanceof Quest ? $enrollments->analyticsForQuest($quest) : null;

        return $this->json($read + [
            'revisions' => $tools->questRevisions($name, false),
            'analytics' => $analytics,
            'histogram' => $analytics !== null ? LabPages::histogram($analytics['durations']) : [],
        ]);
    }

    /** Create or replace a quest in place (next revision), exactly as lab_quest_write does. */
    #[Route('/quests', name: 'quest_write', methods: ['POST'])]
    public function questWrite(Request $request, LabTools $tools): JsonResponse
    {
        $this->guardCsrf($request);
        $b = $this->body($request);
        if (!isset($b['steps']) || !is_array($b['steps']) || !array_is_list($b['steps'])) {
            return $this->json(['level' => 'warning', 'message' => '`steps` must be a JSON list of {name, type, config}.'], 422);
        }
        // The editor's "New quest" sends create: true. lab_quest_write replaces a quest of the same
        // name, so without this a new quest typed over a taken name would silently become the
        // next revision of another quest. Import omits the flag: replacing by name is its job.
        if (($b['create'] ?? false) === true && $this->em->getRepository(Quest::class)->findOneBy(['name' => trim((string) ($b['name'] ?? ''))]) !== null) {
            return $this->json(['level' => 'warning', 'message' => 'A quest with this name exists. Open it to edit it, or choose another name.'], 409);
        }
        $r = $tools->questWrite(
            (string) ($b['name'] ?? ''), (string) ($b['description'] ?? ''), $b['steps'],
            isset($b['available_from']) && $b['available_from'] !== '' ? (string) $b['available_from'] : null,
            isset($b['available_to']) && $b['available_to'] !== '' ? (string) $b['available_to'] : null,
            isset($b['estimated_duration']) && $b['estimated_duration'] !== '' ? (int) $b['estimated_duration'] : null,
            (float) ($b['points'] ?? 0),
            isset($b['audience']) ? (string) $b['audience'] : null,
            isset($b['route_pool']) && is_array($b['route_pool']) ? $b['route_pool'] : null,
        );

        return $this->tool($r, 'Quest saved.', 422);
    }

    /** The quest ROW only (window, points, name…); never the steps. `available_to: "now"` hides it. */
    #[Route('/quests/update', name: 'quest_update', methods: ['POST'])]
    public function questUpdate(Request $request, LabTools $tools): JsonResponse
    {
        $this->guardCsrf($request);
        $b = $this->body($request);
        $opt = static fn (string $k): ?string => isset($b[$k]) && $b[$k] !== '' ? (string) $b[$k] : null;
        $r = $tools->questUpdate(
            (string) ($b['name'] ?? ''), $opt('new_name'), $opt('available_from'), $opt('available_to'),
            isset($b['points']) && $b['points'] !== '' ? (float) $b['points'] : null,
            $opt('description'),
            isset($b['estimated_duration']) && $b['estimated_duration'] !== '' ? (int) $b['estimated_duration'] : null,
            $opt('audience'),
        );

        return $this->tool($r, 'Quest updated.');
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $b */
    private function saveNode(Device $node, array $b, bool $new): JsonResponse
    {
        if ($new || isset($b['slug'])) {
            $node->setSlug(trim((string) ($b['slug'] ?? '')));
        }
        if (isset($b['label'])) {
            $node->setLabel(trim((string) $b['label']));
        }
        foreach (['location' => 'setLocation', 'site_ref' => 'setSiteRef', 'public_blurb' => 'setPublicBlurb', 'radio_mac' => 'setRadioMac'] as $key => $setter) {
            if (array_key_exists($key, $b)) {
                $v = trim((string) $b[$key]);
                $node->$setter($v === '' ? null : $v);
            }
        }
        if (isset($b['active'])) {
            $node->setIsActive((bool) $b['active']);
        }
        if (array_key_exists('commissioned_at', $b)) {
            $v = trim((string) $b['commissioned_at']);
            $node->setCommissionedAt($v === '' ? null : (new \DateTimeImmutable($v, new \DateTimeZone($this->adminTimezone)))->setTimezone(new \DateTimeZone('UTC')));
        }
        $violations = $this->validator->validate($node);
        if (count($violations) > 0) {
            if (!$new) {
                $this->em->refresh($node);
            }

            return $this->json(['level' => 'warning', 'message' => $violations->get(0)->getPropertyPath() . ': ' . $violations->get(0)->getMessage()], 409);
        }
        if ($new) {
            $this->em->persist($node);
        }
        try {
            $this->em->flush();
        } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException) {
            return $this->json(['level' => 'warning', 'message' => 'A node with that slug already exists.'], 409);
        }

        return $this->json(['level' => 'success', 'message' => $new ? 'Node added.' : 'Node saved.', 'node' => $this->nodeRow($node)]);
    }

    /** @return array<string, mixed> */
    private function nodeRow(Device $d): array
    {
        return [
            'id' => $d->getId()?->toRfc4122(), 'slug' => $d->getSlug(), 'label' => $d->getLabel(), 'location' => $d->getLocation(),
            'site_ref' => $d->getSiteRef(), 'public_blurb' => $d->getPublicBlurb(), 'radio_mac' => $d->getRadioMac(),
            'active' => $d->isActive(), 'commissioned_at' => $d->getCommissionedAt()?->format(DATE_ATOM),
        ];
    }

    /** @return array<string, mixed> */
    private function notificationRow(Notification $n): array
    {
        return [
            'id' => $n->getId()->toRfc4122(),
            'type' => $n->getType()->value,
            'title' => $n->getTitle(),
            'audience' => $n->getAudience()->value,
            'quest' => $n->getQuest()?->getName(),
            'push' => $n->isPush(),
            'created_at' => $n->getCreatedAt()->format(DATE_ATOM),
            'scheduled_for' => $n->getScheduledFor()?->format(DATE_ATOM),
            'sent_at' => $n->getSentAt()?->format(DATE_ATOM),
            'expires_at' => $n->getExpiresAt()?->format(DATE_ATOM),
            'author' => $n->getCreatedBy()?->getEmail(),
        ];
    }

    /** An MCP tool's answer as the console's {level, message}: `error` is a refusal. @param array<string, mixed> $r */
    private function tool(array $r, string $done, int $refused = 409): JsonResponse
    {
        if (isset($r['error'])) {
            return $this->json(['level' => 'warning', 'message' => is_string($r['error']) ? $r['error'] : 'Refused.'] + $r, $refused);
        }

        return $this->json(['level' => 'success', 'message' => $done] + $r);
    }

    private function range(Request $request): TimeRange
    {
        return TimeRange::fromRequest($request, $this->adminTimezone);
    }

    /** Dates to ISO 8601 and enums to their values, recursively. */
    private static function plain(mixed $v): mixed
    {
        return match (true) {
            $v instanceof \DateTimeInterface => $v->format(DATE_ATOM),
            $v instanceof \BackedEnum => $v->value,
            $v instanceof Uuid => $v->toRfc4122(),
            is_array($v) => array_map(self::plain(...), $v),
            default => $v,
        };
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        $data = json_decode($request->getContent() ?: '{}', true);

        return is_array($data) ? $data : [];
    }

    private function operator(): User
    {
        $u = $this->getUser();
        if (!$u instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $u;
    }

    private function guardCsrf(Request $request): void
    {
        if (!$this->isCsrfTokenValid(ConsoleApiController::CSRF, (string) $request->headers->get('X-Console-Csrf'))) {
            throw $this->createAccessDeniedException('Stale session token: reload the console and try again.');
        }
    }
}
