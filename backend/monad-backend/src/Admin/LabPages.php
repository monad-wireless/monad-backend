<?php

namespace App\Admin;

use App\Entity\GroundTruthConflict;
use App\Entity\GroundTruthScan;
use App\Entity\LabPlacement;
use App\Entity\LabSession;
use App\Fleet\FleetMetricsReader;
use App\Quest\ArmingMatrixBuilder;
use App\Repository\LabPlacementRepository;
use App\Repository\LabSessionRepository;
use App\Service\GroundTruthService;
use App\Service\LabConfigService;
use App\Service\MarkerService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The Lab section's reads (moved from DashboardController and PlacementBoardController on
 * 2026-12-11, when the classic admin was retired): fleet vitals, the arming matrix, the lab
 * bundle with its warnings, the ground-truth sessions and the placement board. NOTHING HERE
 * WRITES: the bundle is Ansible's (read-only bind mount), placements are written only by the
 * MCP tool lab_placements_write, and ground truth is device-reported measurement.
 */
final class LabPages
{
    /** The floor the sync hint names when the mirror is empty: the one lab this fleet stands in. */
    public const DEFAULT_FLOOR = 'fiit-ground-0';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly FleetMetricsReader $fleet,
        private readonly ArmingMatrixBuilder $matrix,
        private readonly LabConfigService $labConfig,
        private readonly GroundTruthService $groundTruth,
        private readonly LabSessionRepository $sessions,
        private readonly LabPlacementRepository $placements,
        private readonly MarkerService $markers,
    ) {
    }

    /** @return array<string, mixed> */
    public function fleet(): array
    {
        return $this->fleet->snapshot();
    }

    /** @return array{devices: list<string>, rows: list<array<string, mixed>>} */
    public function arming(): array
    {
        return $this->matrix->build();
    }

    /** @return array{bundle: array<string, mixed>, json: string, warnings: list<string>} */
    public function bundle(): array
    {
        $bundle = $this->labConfig->bundle();
        $collectorHost = (string) ($bundle['collector']['host'] ?? '');
        // `beacons` is an object — {uuid, majors, zones} — and it is the zones that become
        // CoreLocation regions. Counting the object's own keys would have reported 3 forever.
        $beaconCount = is_array($bundle['beacons']['zones'] ?? null) ? count($bundle['beacons']['zones']) : 0;

        return [
            'bundle' => $bundle,
            'json' => (string) json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'warnings' => self::bundleWarnings($bundle, $collectorHost, $beaconCount),
        ];
    }

    /**
     * Ground-truth sessions that produced scans, newest first. There is no entity behind these: a
     * session is whatever `lab_session_id` the phones were told to stamp, so this is a GROUP BY.
     * NOT the recording sessions (LabSession), which are one phone's uploaded artefacts.
     *
     * @return list<array{lab_session_id: string, scans: int, participants: int, last_seen: string|null}>
     */
    public function groundTruthSessions(TimeRange $range, int $limit = 200): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('s.labSessionId AS lab_session_id, COUNT(s.id) AS scans, COUNT(DISTINCT s.participantToken) AS participants, MAX(s.receivedAt) AS last_seen')
            ->from(GroundTruthScan::class, 's')
            ->groupBy('s.labSessionId')
            ->orderBy('last_seen', 'DESC')
            ->setMaxResults($limit);
        if ($range->from !== null) {
            $qb->andWhere('s.receivedAt >= :from')->setParameter('from', $range->from);
        }
        if ($range->to !== null) {
            $qb->andWhere('s.receivedAt < :to')->setParameter('to', $range->to);
        }

        return array_map(static fn (array $r) => [
            'lab_session_id' => (string) $r['lab_session_id'],
            'scans' => (int) $r['scans'],
            'participants' => (int) $r['participants'],
            'last_seen' => $r['last_seen'] !== null ? (new \DateTimeImmutable((string) $r['last_seen'], new \DateTimeZone('UTC')))->format(DATE_ATOM) : null,
        ], $qb->getQuery()->getArrayResult());
    }

    /**
     * One ground-truth session's live tally, through the same GroundTruthService the phones and
     * /api/lab/ground-truth/{id} use, so the wall and a handset cannot show two numbers.
     *
     * @return array<string, mixed>
     */
    public function groundTruthSession(string $labSessionId): array
    {
        $recordingIds = array_values(array_unique(array_filter($this->em->createQuery(
            'SELECT DISTINCT s.recordingSessionId FROM App\Entity\GroundTruthScan s WHERE s.labSessionId = :id'
        )->setParameter('id', $labSessionId)->getSingleColumnResult())));

        return [
            'lab_session_id' => $labSessionId,
            'aggregate' => $this->groundTruth->aggregate($labSessionId),
            'conflicts' => array_map(static fn (GroundTruthConflict $c) => [
                'observed_at' => $c->getObservedAt()->format(DATE_ATOM),
                'scan_nonce' => $c->getScanNonce(),
                'zone' => $c->getZoneId(),
                'accepted' => $c->getAcceptedTriple(),
                'rejected' => $c->getRejectedTriple(),
            ], $this->em->getRepository(GroundTruthConflict::class)->findBy(['labSessionId' => $labSessionId], ['observedAt' => 'DESC'], 50)),
            'scans' => array_map(static fn (GroundTruthScan $s) => [
                'received_at' => $s->getReceivedAt()->format(DATE_ATOM),
                'zone' => $s->getZoneId(),
                'direction' => $s->getDirection()->value,
                'token' => $s->getParticipantToken(),
                'recording' => $s->getRecordingSessionId(),
                'mono_ns' => (string) $s->getMonoNs(),
            ], $this->em->getRepository(GroundTruthScan::class)->findBy(['labSessionId' => $labSessionId], ['receivedAt' => 'DESC'], 200)),
            'recordings' => $recordingIds === [] ? [] : array_map(static fn (LabSession $s) => ['id' => $s->getId(), 'short' => $s->shortId()], $this->sessions->findBy(['id' => $recordingIds])),
        ];
    }

    /**
     * The placement board: the floor's mirrored cards and nodes with their verdict against the
     * live quests (matched, spare), plus mismatches and historical names.
     *
     * @return array<string, mixed>
     */
    public function placements(string $floor = ''): array
    {
        $floors = $this->placements->floors();
        $floor = trim($floor) !== '' ? trim($floor) : ($floors[0] ?? self::DEFAULT_FLOOR);
        $drift = $this->markers->driftReport($floor);

        $verdicts = [];
        foreach ($drift['matched'] as $m) {
            $verdicts[MarkerService::codeKey($m['key'])] = ['verdict' => MarkerService::VERDICT_MATCHED, 'values' => $m['values'], 'quests' => $m['quests']];
        }
        foreach ($drift['spare'] as $s) {
            $verdicts[MarkerService::codeKey($s['key'])] = ['verdict' => MarkerService::VERDICT_SPARE, 'values' => [], 'quests' => []];
        }

        $rows = [];
        $counts = ['cards' => 0, 'nodes' => 0, 'without_room' => 0];
        foreach ($this->placements->findByFloor($floor) as $p) {
            $p->getKind() === LabPlacement::KIND_CARD ? $counts['cards']++ : $counts['nodes']++;
            if ($p->getRoom() === null) {
                $counts['without_room']++;
            }
            $v = $verdicts[MarkerService::codeKey($p->getKey())] ?? ['verdict' => MarkerService::VERDICT_SPARE, 'values' => [], 'quests' => []];
            $rows[] = [
                'key' => $p->getKey(),
                'kind' => $p->getKind(),
                'room' => $p->getRoom(),
                'verdict' => $v['verdict'],
                'values' => $v['values'],
                'quests' => $v['quests'],
                'print_value' => $v['values'][0] ?? MarkerService::cardPayload($p->getKey()),
            ];
        }

        return [
            'floor' => $floor,
            'floors' => $floors,
            'rows' => $rows,
            'counts' => $counts + [
                'matched' => count($drift['matched']),
                'spare' => count($drift['spare']),
                'mismatch' => count($drift['mismatch']),
                'historical' => count($drift['historical']),
            ],
            'mismatch' => $drift['mismatch'],
            'historical' => $drift['historical'],
            'synced_at' => $drift['synced_at'],
            'export_command' => sprintf('uv run monad-knowledge lab placements-export --floor %s', $floor),
        ];
    }

    /**
     * Twelve equal-width bins over a sorted list of durations, for a histogram.
     *
     * @param list<int> $seconds sorted ascending
     * @return list<array{label: string, value: int}>
     */
    public static function histogram(array $seconds, int $bins = 12): array
    {
        if ($seconds === []) {
            return [];
        }
        $min = $seconds[0];
        $max = $seconds[count($seconds) - 1];
        if ($max === $min) {
            return [['label' => sprintf('%d s', $min), 'value' => count($seconds)]];
        }
        $width = ($max - $min) / $bins;
        $counts = array_fill(0, $bins, 0);
        foreach ($seconds as $s) {
            $i = min($bins - 1, (int) floor(($s - $min) / $width));
            ++$counts[$i];
        }
        $out = [];
        foreach ($counts as $i => $n) {
            $lo = (int) round($min + $i * $width);
            $out[] = ['label' => $lo >= 60 ? sprintf('%d min', intdiv($lo, 60)) : sprintf('%d s', $lo), 'value' => $n];
        }

        return $out;
    }

    /** @param array<string, mixed> $bundle @return list<string> */
    private static function bundleWarnings(array $bundle, string $collectorHost, int $beaconCount): array
    {
        $warnings = [];
        if ($collectorHost === '') {
            $warnings[] = 'No collector host. Phones have nowhere to send traffic, and /api/lab/config is serving an empty bundle.';
        } elseif (filter_var($collectorHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            $warnings[] = sprintf('collector.host is "%s". It must be a literal IPv4 address: the phone pins its socket to an interface, and a name resolved over the wrong one silently sends the stream out of the building.', $collectorHost);
        }
        // Zero is the failure this page exists to catch: with no zones there is nothing for
        // CoreLocation to monitor, so the app runs, reports itself healthy, and produces no
        // witness events at all.
        if ($beaconCount === 0) {
            $warnings[] = 'No beacon zones declared. The witness channel has nothing to monitor: the app will run and report healthy while producing no zone transitions.';
        } elseif (($bundle['beacons']['majors'] ?? []) === []) {
            $warnings[] = 'Beacon zones are declared but `majors` is empty. A CoreLocation region is identified by UUID and major together, so nothing would be monitored.';
        }
        // iOS monitors at most 20 CoreLocation beacon regions per app and drops the rest silently.
        if ($beaconCount > 20) {
            $warnings[] = sprintf('%d beacons declared. iOS monitors at most 20 regions and drops the rest silently, so the last %d would never be witnessed.', $beaconCount, $beaconCount - 20);
        }
        if (($bundle['access_points'] ?? []) === []) {
            $warnings[] = 'No access points declared. Emit sessions will log "no AP commanded" and use whatever network the handset is already on.';
        }
        if ((string) ($bundle['floor'] ?? '') === '') {
            $warnings[] = 'No `floor` declared. The run pages omit the registered-trajectory figure (`site`) until the bundle names the committed floor bundle, e.g. fiit-ground-0.';
        }

        return $warnings;
    }
}
