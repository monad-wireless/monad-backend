<?php

namespace App\Admin;

use App\Entity\Device;
use App\Entity\GroundTruthConflict;
use App\Entity\GroundTruthScan;
use App\Entity\Handset;
use App\Entity\Quest;
use App\Entity\User;
use App\Repository\BetaSignupRepository;
use App\Repository\GroundTruthConflictRepository;
use App\Repository\LabSessionRepository;
use App\Repository\NotificationDeliveryRepository;
use App\Repository\QuestRepository;
use App\Service\MarkerService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * What Today reads, in one place, for the Twig page and the console API (2026-12-11).
 *
 * Moved out of DashboardController so the two surfaces cannot drift the way Today and the People
 * tab drifted: one list of attention items, one set of totals.
 */
final class TodayReport
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly LabSessionRepository $sessions,
        private readonly QuestRepository $quests,
        private readonly MarkerService $markers,
        private readonly BetaSignupRepository $signups,
        private readonly GroundTruthConflictRepository $conflicts,
        private readonly NotificationDeliveryRepository $deliveries,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    /**
     * WHAT NEEDS A HUMAN.
     *
     * An item with a count of zero is ABSENT: a wall of green zeros trains a reader to skim. Each
     * item names the legacy page that fixes it (`href`) and a stable `key` the console routes on.
     * Nothing here writes. An unreachable metrics store contributes NO fleet row rather than a row
     * of zeros: "not reporting" and "could not ask" are two facts.
     *
     * @param array<string, mixed> $fleet the FleetMetricsReader snapshot
     * @return list<array{key: string, state: string, count: int, text: string, href: string}>
     */
    public function attention(\DateTimeImmutable $now, array $fleet): array
    {
        $items = [];
        $add = static function (array &$items, string $key, int $count, string $state, string $text, string $href): void {
            if ($count > 0) {
                $items[] = ['key' => $key, 'state' => $state, 'count' => $count, 'text' => $text, 'href' => $href];
            }
        };

        // Values a live quest names that fold to no mirrored card or node: a participant would
        // scan a code nothing recognises.
        $add($items, 'markers', count($this->markers->driftReport()['mismatch']), 'bad',
            'marker values a live quest names that the placement mirror does not have',
            $this->urls->generate('admin_lab_placements'));

        // The People tab's own rule, not a raw status count (see findAwaitingAccountIds).
        $add($items, 'signups', $this->signups->countAwaitingAccount(), 'warn',
            'signups waiting for an account',
            $this->urls->generate('admin_people', ['stage' => 'awaiting']));

        // Streams landed, metadata.json never did: an upload that stopped half way.
        $add($items, 'sidecars', $this->sessions->activitySince(null)['incomplete'], 'warn',
            'uploaded sessions with no sidecar',
            $this->urls->generate('admin_runs'));

        $add($items, 'conflicts', $this->conflicts->countSince($now->modify('-7 days')), 'bad',
            'ground-truth conflicts (E3) in the last seven days',
            $this->urls->generate('admin_runs'));

        $add($items, 'closing', count($this->quests->findClosingBetween($now, $now->modify('+7 days'))), 'warn',
            'quests whose window closes within seven days',
            $this->urls->generate('admin_lab_quests'));

        if (($fleet['reachable'] ?? false) === true) {
            $expected = (int) round((float) ($fleet['scalars']['nodes_expected'] ?? 0));
            $reporting = (int) round((float) ($fleet['scalars']['nodes_reporting'] ?? 0));
            $add($items, 'fleet', max(0, $expected - $reporting), 'bad', 'fleet nodes not reporting',
                $this->urls->generate('admin_lab'));
        }

        $add($items, 'pushes', $this->deliveries->countFailed(), 'bad',
            'notification pushes the worker could not deliver',
            $this->urls->generate('admin_people_notifications'));

        return $items;
    }

    /** @return array<string, int> */
    public function counts(): array
    {
        $count = fn (string $class): int => (int) $this->em->createQueryBuilder()
            ->select('COUNT(e.id)')->from($class, 'e')
            ->getQuery()->getSingleScalarResult();

        return [
            'users' => $count(User::class),
            // Roles live in a json column; PostgreSQL has no LIKE for json, so cast to text. A
            // headline count, not an authorisation decision.
            'admins' => (int) $this->em->getConnection()->fetchOne(
                "SELECT COUNT(id) FROM users WHERE roles::text LIKE '%ROLE_SUPERADMIN%'"
            ),
            'quests' => $count(Quest::class),
            'devices' => $count(Device::class),
            'handsets' => $count(Handset::class),
            'scans' => $count(GroundTruthScan::class),
            'conflicts' => $count(GroundTruthConflict::class),
        ];
    }
}
