<?php

namespace App\Admin;

use App\Entity\GroundTruthScan;
use App\Entity\Handset;
use App\Entity\LabEvidenceManifest;
use App\Entity\LabReferenceReceipt;
use App\Entity\LabSession;
use App\Entity\QuestEnrollment;
use App\Entity\QuestStepCompletion;
use App\Enum\QuestEnrollmentStatus;
use App\Quest\RealisedRoute;
use App\Repository\HandsetRepository;
use App\Repository\LabSessionRepository;
use App\Repository\QuestEnrollmentRepository;
use App\Service\LabConfigService;
use App\Service\S3Service;
use App\Service\WalkFigureUrlSigner;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The three reading pages of a run (IP-149): enrollment, recording session, handset. Shared by
 * the Twig pages (DashboardController) and the console API (2026-12-11), so both read the same
 * timeline, the same sidecar blocks and the same figure URLs.
 *
 * NOTHING HERE WRITES. Writes are RunControl's.
 */
final class RunPages
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly QuestEnrollmentRepository $enrollments,
        private readonly LabSessionRepository $sessions,
        private readonly HandsetRepository $handsets,
        private readonly WalkFigureUrlSigner $figures,
        private readonly LabConfigService $labConfig,
        private readonly S3Service $s3,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    // ── Shared helpers (moved from DashboardController) ──────────────────────────────────────

    /**
     * The figure URLs for one session, or the reason there are none. `site` is added only when
     * the lab bundle names a floor — never guessed from `site`.
     *
     * @return array{urls: array<string, string>, info_url: string|null, reason: string|null, floor: string|null}
     */
    public function figuresFor(LabSession $session): array
    {
        if (!$this->figures->isConfigured()) {
            return ['urls' => [], 'info_url' => null, 'reason' => $this->figures->unconfiguredReason(), 'floor' => null];
        }
        if (!$session->hasArtefact('pose.tsv')) {
            return ['urls' => [], 'info_url' => null, 'reason' => 'This session recorded no trajectory: no pose.tsv among its artefacts.', 'floor' => null];
        }

        $floor = (string) ($this->labConfig->bundle()['floor'] ?? '');
        $floor = $floor === '' ? null : $floor;
        $participant = $session->getParticipantId();
        $id = $session->getId();

        $urls = [];
        foreach (['overview', 'trajectory', 'quality', 'speed'] as $view) {
            $url = $this->figures->figureUrl($participant, $id, $view);
            if ($url !== null) {
                $urls[$view] = $url;
            }
        }
        if ($floor !== null && $session->hasArtefact('mesh.ply')) {
            $url = $this->figures->figureUrl($participant, $id, 'site', $floor);
            if ($url !== null) {
                $urls['site'] = $url;
            }
        }

        return ['urls' => $urls, 'info_url' => $this->figures->infoUrl($participant, $id), 'reason' => null, 'floor' => $floor];
    }

    /**
     * The sidecar as ordered named blocks, each a flat map for a two-column table. Blocks the
     * sidecar does not have are absent, not empty.
     *
     * @param array<string, mixed>|null $sidecar
     * @return list<array{name: string, rows: array<string, string>}>
     */
    public function sidecarBlocks(?array $sidecar): array
    {
        if ($sidecar === null) {
            return [];
        }
        $order = ['identity', 'environment', 'radio', 'summary', 'lifecycle', 'clock', 'health'];
        $blocks = [];
        foreach ($order as $name) {
            if (is_array($sidecar[$name] ?? null)) {
                $block = $sidecar[$name];
                // The whole descriptor sits inside `environment`; it gets its own tables below.
                if ($name === 'environment') {
                    unset($block['handset']);
                }
                $blocks[] = ['name' => $name, 'rows' => self::flatten($block)];
            }
        }
        foreach ($sidecar as $name => $value) {
            if (!in_array($name, $order, true) && is_array($value)) {
                $blocks[] = ['name' => (string) $name, 'rows' => self::flatten($value)];
            }
        }
        if (is_array($sidecar['environment']['handset'] ?? null)) {
            foreach ($this->descriptorBlocks($sidecar['environment']['handset']) as $block) {
                $blocks[] = ['name' => 'handset · ' . $block['name'], 'rows' => $block['rows']];
            }
        }

        return $blocks;
    }

    /**
     * A handset descriptor as tables: the flat facts, then `capabilities`, `sensors`, `radio`, `state`.
     *
     * @param array<string, mixed>|null $descriptor
     * @return list<array{name: string, rows: array<string, string>}>
     */
    public function descriptorBlocks(?array $descriptor): array
    {
        if ($descriptor === null) {
            return [];
        }
        $flat = array_filter($descriptor, static fn ($v) => !is_array($v));
        $blocks = [['name' => 'facts', 'rows' => self::flatten($flat)]];

        if (is_array($descriptor['capabilities'] ?? null)) {
            $tokens = array_values(array_filter($descriptor['capabilities'], 'is_string'));
            sort($tokens);
            $blocks[] = ['name' => 'capabilities', 'rows' => $tokens === [] ? ['(none)' => ''] : array_fill_keys($tokens, 'claimed')];
        }
        if (is_array($descriptor['sensors'] ?? null)) {
            $rows = [];
            foreach ($descriptor['sensors'] as $i => $sensor) {
                if (!is_array($sensor)) {
                    continue;
                }
                $key = (string) ($sensor['kind'] ?? $sensor['name'] ?? $sensor['type'] ?? "sensor $i");
                $rest = array_diff_key($sensor, ['kind' => 1, 'name' => 1]);
                $rows[$key] = self::scalarOrJson($rest === [] ? ($sensor['available'] ?? '') : $rest);
            }
            $blocks[] = ['name' => 'sensors', 'rows' => $rows === [] ? ['(none reported)' => ''] : $rows];
        }
        foreach (['radio', 'state'] as $name) {
            if (is_array($descriptor[$name] ?? null)) {
                $rows = self::flatten($descriptor[$name]);
                $blocks[] = ['name' => $name, 'rows' => $rows === [] ? ['(platform publishes nothing)' => ''] : $rows];
            }
        }

        return $blocks;
    }

    /**
     * The steps THIS walker was asked for, in the order they were served (IP-145), each with what
     * the phone reported. A completion with no step row (a step deleted since) is kept at the end.
     *
     * @return list<array{index: int|null, step: \App\Entity\QuestStep|null, completion: QuestStepCompletion|null}>
     */
    public function timeline(QuestEnrollment $enrollment): array
    {
        $quest = $enrollment->getQuest();
        $ordered = $quest !== null ? RealisedRoute::apply($quest->getSteps()->toArray(), $enrollment->getRealisedSteps()) : [];
        $byStep = [];
        foreach ($enrollment->getStepCompletions() as $completion) {
            $byStep[(string) $completion->getStep()?->getId()] = $completion;
        }
        $timeline = [];
        foreach ($ordered as $index => $step) {
            $completion = $byStep[(string) $step->getId()] ?? null;
            unset($byStep[(string) $step->getId()]);
            $timeline[] = ['index' => $index + 1, 'step' => $step, 'completion' => $completion];
        }
        foreach ($byStep as $completion) {
            $timeline[] = ['index' => null, 'step' => $completion->getStep(), 'completion' => $completion];
        }

        return $timeline;
    }

    /** @return list<GroundTruthScan> */
    public function scansFor(array $sessionIds, int $limit = 200): array
    {
        if ($sessionIds === []) {
            return [];
        }

        return $this->em->createQuery(
            'SELECT s FROM App\Entity\GroundTruthScan s WHERE s.recordingSessionId IN (:ids) ORDER BY s.receivedAt ASC'
        )->setParameter('ids', $sessionIds)->setMaxResults($limit)->getResult();
    }

    /** Presigned links are best-effort: an unreachable object store must not take the page down. @return array<string, string|null> */
    public function downloads(LabSession $session): array
    {
        $out = [];
        foreach (array_keys($session->getArtefacts()) as $filename) {
            try {
                $out[$filename] = $this->s3->presignedSessionGetUrl($session->getParticipantId(), $session->getId(), $filename);
            } catch (\Throwable) {
                $out[$filename] = null;
            }
        }

        return $out;
    }

    // ── Console JSON ─────────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public function enrollmentJson(QuestEnrollment $e): array
    {
        $sessions = $this->sessions->findForEnrollment($e);
        $user = $e->getUser();
        $id = (string) $e->getId()?->toRfc4122();

        return [
            'id' => $id,
            'status' => $e->getStatus()->value,
            'quest' => $e->getQuest() !== null ? ['id' => $e->getQuest()->getId()->toRfc4122(), 'name' => $e->getQuest()->getName(), 'revision' => $e->getQuestRevision()] : null,
            'user' => $user !== null ? ['id' => (string) $user->getId(), 'name' => $user->getName(), 'email' => $user->getEmail(), 'guest' => $user->isGuest()] : null,
            'node' => $e->getDevice()?->getSlug(),
            'handset' => $e->getHandset() !== null ? ['id' => $e->getHandset()->getId()->toRfc4122(), 'name' => $e->getHandset()->displayName()] : null,
            'started_at' => self::iso($e->getCreatedAt()),
            'completed_client_at' => self::iso($e->getCompletedAt()),
            'completion_received_at' => self::iso($e->getCompletionReceivedAt()),
            'points' => $e->getPointsAwarded(),
            'awarded_at' => self::iso($e->getAwardedAt()),
            'data_path' => $e->getDataPath(),
            'realised_route' => $e->getRealisedSteps(),
            'quarantine' => self::quarantine($e),
            'statuses' => array_map(static fn (QuestEnrollmentStatus $s) => $s->value, QuestEnrollmentStatus::cases()),
            'can_complete' => $e->getCompletionReceivedAt() !== null || $e->getStatus() === QuestEnrollmentStatus::COMPLETED,
            'timeline' => array_map(static function (array $row): array {
                $c = $row['completion'];
                $step = $row['step'];

                return [
                    'index' => $row['index'],
                    'name' => $step?->getName() ?? '(step deleted)',
                    'type' => $step?->getType()?->value,
                    'status' => $c?->getStatus()->value,
                    'started_at' => self::iso($c?->getStartedAt()),
                    'completed_at' => self::iso($c?->getCompletedAt()),
                    'seconds' => $c?->getStartedAt() !== null && $c->getCompletedAt() !== null ? $c->getCompletedAt()->getTimestamp() - $c->getStartedAt()->getTimestamp() : null,
                    'mono_ns' => $c?->getMonoNs(),
                    'data' => $c !== null && $c->getStepData() !== [] ? $c->getStepData() : null,
                    'skips' => $c !== null ? array_map(static fn ($s) => ['code' => $s->getErrorCode(), 'message' => $s->getMessage()], $c->getSkipRecords()->toArray()) : [],
                ];
            }, $this->timeline($e)),
            'handset_snapshot' => $this->descriptorBlocks($e->getHandsetSnapshot()),
            'sessions' => array_map(fn (LabSession $s) => $this->sessionRow($s) + ['figures' => $this->figuresFor($s)], $sessions),
            'scans' => array_map(self::scanRow(...), $this->scansFor(array_map(static fn (LabSession $s) => $s->getId(), $sessions))),
            'classic' => $this->urls->generate('admin_enrollment', ['id' => $id]),
        ];
    }

    /** @return array<string, mixed> */
    public function recordingJson(LabSession $s): array
    {
        $seals = $this->em->getRepository(LabEvidenceManifest::class)->findBy(['recordingSessionId' => $s->getId()], ['receivedAt' => 'DESC']);
        $refs = $this->em->getRepository(LabReferenceReceipt::class)->findBy(['recordingSessionId' => $s->getId()], ['receivedAt' => 'ASC']);
        $downloads = $this->downloads($s);
        $enrollment = $s->getEnrollment();

        $artefacts = [];
        foreach ($s->getArtefacts() as $filename => $a) {
            $artefacts[] = [
                'file' => (string) $filename,
                'bytes' => (int) ($a['bytes'] ?? 0),
                'content_type' => $a['content_type'] ?? null,
                'transport' => $a['transport'] ?? null,
                'stored_at' => $a['stored_at'] ?? null,
                'download' => $downloads[$filename] ?? null,
            ];
        }

        return $this->sessionRow($s) + [
            'participant_id' => $s->getParticipantId(),
            'user' => $s->getUser() !== null ? ['id' => (string) $s->getUser()->getId(), 'name' => $s->getUser()->getName(), 'email' => $s->getUser()->getEmail()] : null,
            'enrollment' => $enrollment !== null ? ['id' => $enrollment->getId()->toRfc4122(), 'status' => $enrollment->getStatus()->value, 'quarantine' => self::quarantine($enrollment)] : null,
            'handset' => $s->getHandset() !== null ? ['id' => $s->getHandset()->getId()->toRfc4122(), 'name' => $s->getHandset()->displayName()] : null,
            'platform' => $s->getPlatform(),
            'machine' => $s->getMachine(),
            'build' => $s->getBuildId(),
            'site' => $s->getSite(),
            'roles' => $s->getRoles(),
            'started_at' => self::iso($s->getStartedAt()),
            'ended_at' => self::iso($s->getEndedAt()),
            'duration_seconds' => $s->getDurationSeconds(),
            'interrupted' => $s->getInterruptedReason(),
            'completed_at' => self::iso($s->getCompletedAt()),
            'artefacts' => $artefacts,
            'seals' => array_map(static fn (LabEvidenceManifest $m) => [
                'sha' => substr($m->getManifestSha256(), 0, 12),
                'state' => $m->getState(),
                'sweeps' => count($m->getSweepIds()),
                'received_at' => self::iso($m->getReceivedAt()),
                'verified_at' => self::iso($m->getVerifiedAt()),
                'reasons' => $m->getReasons(),
            ], $seals),
            'references' => array_map(static fn (LabReferenceReceipt $r) => [
                'sweep' => substr($r->getSweepId()->toRfc4122(), 0, 8),
                'status' => $r->getStatus(),
                'phase' => $r->getSummary()['phase'] ?? null,
                'count' => $r->getSummary()['count'] ?? null,
                'coverage' => $r->getSummary()['coverage'] ?? null,
                'protocol' => substr($r->getProtocolSha256(), 0, 12),
                'reasons' => $r->getReasons(),
            ], $refs),
            'figures' => $this->figuresFor($s),
            'sidecar' => $this->sidecarBlocks($s->getSidecar()),
            'scans' => array_map(self::scanRow(...), $this->scansFor([$s->getId()])),
            'classic' => $this->urls->generate('admin_recording_session', ['id' => $s->getId()]),
        ];
    }

    /** @return array<string, mixed> */
    public function handsetJson(Handset $h): array
    {
        $runs = $this->enrollments->findRecent(200, null, $h);

        return [
            'id' => $h->getId()->toRfc4122(),
            'name' => $h->displayName(),
            'label' => $h->getLabel(),
            'installation_id' => $h->getInstallationId(),
            'platform' => $h->getPlatform(),
            'machine' => $h->getMachine(),
            'manufacturer' => $h->getManufacturer(),
            'model' => $h->getModel(),
            'os' => $h->getOsVersion(),
            'build' => $h->getBuild(),
            'runs_count' => $h->getEnrollmentCount(),
            'first_seen' => self::iso($h->getFirstSeenAt()),
            'last_seen' => self::iso($h->getLastSeenAt()),
            'descriptor' => $this->descriptorBlocks($h->getLastDescriptor()),
            'runs' => array_map(fn (QuestEnrollment $e) => [
                'id' => $e->getId()->toRfc4122(),
                'started_at' => self::iso($e->getCreatedAt()),
                'completed_at' => self::iso($e->getCompletionReceivedAt()),
                'status' => $e->getStatus()->value,
                'quest' => $e->getQuest()?->getName(),
                'node' => $e->getDevice()?->getSlug(),
                'quarantined' => $e->getQuarantinedAt() !== null,
                'user' => $e->getUser() !== null ? ['id' => (string) $e->getUser()->getId(), 'name' => $e->getUser()->getName(), 'email' => $e->getUser()->getEmail()] : null,
            ], $runs),
            'sessions' => array_map($this->sessionRow(...), $this->sessions->findBy(['handset' => $h], ['firstArtefactAt' => 'DESC'], 200)),
            'by_machine' => $this->handsets->countByMachine(),
            'classic' => $this->urls->generate('admin_handset', ['id' => $h->getId()->toRfc4122()]),
        ];
    }

    /** One recording-session row, as every list shows it. @return array<string, mixed> */
    public function sessionRow(LabSession $s): array
    {
        return [
            'id' => $s->getId(),
            'short' => $s->shortId(),
            'first_at' => self::iso($s->getFirstArtefactAt()),
            'complete' => $s->isComplete(),
            'artefacts_count' => $s->getArtefactCount(),
            'bytes' => $s->getArtefactBytes(),
            'quest' => $s->getQuest()?->getName(),
            'platform' => $s->getPlatform(),
            'machine' => $s->getMachine(),
            'participant' => $s->getUser()?->getName() ?? $s->getUser()?->getEmail() ?? $s->getParticipantId(),
            'user_id' => $s->getUser() !== null ? (string) $s->getUser()->getId() : null,
            'enrollment_id' => $s->getEnrollment()?->getId()?->toRfc4122(),
            'quarantine' => self::quarantine($s),
            'out_of_study' => $s->isQuarantined() || ($s->getEnrollment()?->isQuarantined() ?? false),
        ];
    }

    // ── Pure helpers ─────────────────────────────────────────────────────────────────────────

    /** @return array{at: string|null, reason: string|null}|null */
    private static function quarantine(LabSession|QuestEnrollment $subject): ?array
    {
        return $subject->isQuarantined() ? ['at' => self::iso($subject->getQuarantinedAt()), 'reason' => $subject->getQuarantineReason()] : null;
    }

    /** @return array<string, mixed> */
    private static function scanRow(GroundTruthScan $scan): array
    {
        return [
            'received_at' => self::iso($scan->getReceivedAt()),
            'recording' => $scan->getRecordingSessionId(),
            'lab_session' => $scan->getLabSessionId(),
            'zone' => $scan->getZoneId(),
            'direction' => $scan->getDirection()->value,
            'token' => $scan->getParticipantToken(),
            'mono_ns' => (string) $scan->getMonoNs(),
        ];
    }

    private static function iso(?\DateTimeInterface $at): ?string
    {
        return $at?->format(DATE_ATOM);
    }

    /** @param array<string, mixed> $map @return array<string, string> */
    private static function flatten(array $map): array
    {
        $out = [];
        foreach ($map as $key => $value) {
            $out[(string) $key] = self::scalarOrJson($value);
        }

        return $out;
    }

    private static function scalarOrJson(mixed $value): string
    {
        if ($value === null) {
            return '—';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_scalar($value)) {
            return (string) $value;
        }

        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
