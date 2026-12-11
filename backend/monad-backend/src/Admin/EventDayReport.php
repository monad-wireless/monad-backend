<?php

namespace App\Admin;

use App\Entity\AccessPass;
use App\Repository\AccessPassRepository;
use Doctrine\DBAL\Connection;

/**
 * The event-day panel (open day, 2026-12-11): one read over the tables an event already fills.
 *
 * Nothing new is recorded for it. An event is an access pass: its guests are the accounts the
 * pass minted (`users.access_pass_id`), their runs are ordinary enrollments, and a run in a live
 * step is a `quest_live_runs` row that is not done. So the panel answers, per pass: how many
 * guests joined, what they ran and how it ended, who is mid-step right now, and what went wrong.
 *
 * Stored `timestamp` columns are UTC (the PHP default zone of this container); they leave here
 * as ISO 8601 with an explicit offset and the console formats them in MONAD_ADMIN_TIMEZONE.
 */
final class EventDayReport
{
    /** A live run not synced for this long is listed as stale, not live. */
    public const LIVE_WINDOW_SECONDS = 600;

    public function __construct(
        private readonly Connection $db,
        private readonly AccessPassRepository $passes,
    ) {
    }

    /** @return array<string, mixed> */
    public function build(\DateTimeImmutable $now, ?string $passId = null): array
    {
        /** @var list<AccessPass> $all */
        $all = $this->passes->findBy([], ['validFrom' => 'DESC']);
        $passes = array_map(fn (AccessPass $p) => $this->passRow($p, $now), $all);

        // The pass an operator most likely means: the one asked for, else the first open one,
        // else the most recent.
        $selected = null;
        foreach ($passes as $p) {
            if ($passId !== null ? $p['id'] === $passId : $p['state'] === 'open') {
                $selected = $p;
                break;
            }
        }
        $selected ??= $passes[0] ?? null;

        return [
            'passes' => $passes,
            'selected' => $selected,
            'detail' => $selected !== null ? $this->detail($selected['id'], $now) : null,
            'live_window_seconds' => self::LIVE_WINDOW_SECONDS,
            'read_at' => $now->format(DATE_ATOM),
        ];
    }

    /** @return array<string, mixed> */
    private function passRow(AccessPass $p, \DateTimeImmutable $now): array
    {
        $id = $p->getId()->toRfc4122();
        $stats = $this->db->fetchAssociative(<<<'SQL'
            SELECT COUNT(DISTINCT u.id) AS guests,
                   COUNT(e.id) AS runs,
                   COUNT(e.id) FILTER (WHERE e.status = 'completed') AS completed
              FROM users u
              LEFT JOIN quest_enrollments e ON e.user_id = u.id
             WHERE u.access_pass_id = :id
            SQL, ['id' => $id]) ?: ['guests' => 0, 'runs' => 0, 'completed' => 0];

        return [
            'id' => $id,
            'label' => $p->getLabel(),
            'code' => $p->getCode(),
            'cohort' => $p->getCohort(),
            'state' => $p->stateAt($now),
            'valid_from' => self::utc($p->getValidFrom()),
            'valid_to' => self::utc($p->getValidTo()),
            'max_accounts' => $p->getMaxAccounts(),
            'quests' => array_values(array_map(static fn ($q) => $q->getName(), $p->getQuests()->toArray())),
            'guests' => (int) $stats['guests'],
            'runs' => (int) $stats['runs'],
            'completed' => (int) $stats['completed'],
        ];
    }

    /** @return array<string, mixed> */
    private function detail(string $passId, \DateTimeImmutable $now): array
    {
        $byQuest = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT q.id::text AS quest_id, q.name AS quest,
                   COUNT(*) AS started,
                   COUNT(*) FILTER (WHERE e.status = 'completed') AS completed,
                   COUNT(*) FILTER (WHERE e.status = 'in_progress') AS in_progress,
                   COUNT(*) FILTER (WHERE e.status = 'failed') AS failed,
                   COUNT(*) FILTER (WHERE e.status = 'abandoned') AS abandoned,
                   percentile_cont(0.5) WITHIN GROUP (ORDER BY EXTRACT(EPOCH FROM (e.completion_received_at - e.created_at)))
                       FILTER (WHERE e.status = 'completed' AND e.completion_received_at IS NOT NULL) AS median_seconds
              FROM quest_enrollments e
              JOIN users u ON u.id = e.user_id
              JOIN quests q ON q.id = e.quest_id
             WHERE u.access_pass_id = :id
             GROUP BY q.id, q.name
             ORDER BY started DESC
            SQL, ['id' => $passId]);

        $timeline = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT to_char(date_trunc('hour', e.created_at), 'YYYY-MM-DD"T"HH24:00:00"Z"') AS hour,
                   COUNT(*) AS started,
                   COUNT(*) FILTER (WHERE e.status = 'completed') AS completed
              FROM quest_enrollments e
              JOIN users u ON u.id = e.user_id
             WHERE u.access_pass_id = :id
             GROUP BY 1 ORDER BY 1
            SQL, ['id' => $passId]);

        $recent = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT e.id::text AS id, u.id::text AS user_id, COALESCE(u.name, u.email) AS guest,
                   q.name AS quest, e.status,
                   to_char(e.created_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS started_at,
                   to_char(e.completion_received_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS completed_at,
                   COALESCE(h.label, NULLIF(concat_ws(' ', h.manufacturer, h.model), '')) AS handset,
                   e.quarantined_at IS NOT NULL AS quarantined
              FROM quest_enrollments e
              JOIN users u ON u.id = e.user_id
              JOIN quests q ON q.id = e.quest_id
              LEFT JOIN handsets h ON h.id = e.handset_id
             WHERE u.access_pass_id = :id
             ORDER BY e.created_at DESC
             LIMIT 200
            SQL, ['id' => $passId]);

        // Runs in a live step for this pass's guests. `updated_at` moves on every sync, so a run
        // that stopped syncing is "stale": the phone went away, slept, or lost the network.
        $live = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT r.id::text AS run_id, r.engine, e.id::text AS enrollment_id,
                   COALESCE(u.name, u.email) AS guest, q.name AS quest,
                   to_char(r.created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS opened_at,
                   to_char(r.updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS synced_at,
                   EXTRACT(EPOCH FROM (now() - r.updated_at))::int AS idle_seconds,
                   (SELECT COUNT(*) FROM quest_live_events ev WHERE ev.run_id = r.id) AS events
              FROM quest_live_runs r
              JOIN quest_step_completions c ON c.id = r.step_completion_id
              JOIN quest_enrollments e ON e.id = c.enrollment_id
              JOIN users u ON u.id = e.user_id
              JOIN quests q ON q.id = e.quest_id
             WHERE u.access_pass_id = :id AND r.done = false
             ORDER BY r.updated_at DESC
             LIMIT 100
            SQL, ['id' => $passId]);

        $problems = [];
        foreach ($byQuest as $q) {
            if ((int) $q['failed'] > 0) {
                $problems[] = ['state' => 'bad', 'text' => sprintf('%d failed run(s) of %s', $q['failed'], $q['quest'])];
            }
        }
        $stale = array_filter($live, static fn (array $r) => (int) $r['idle_seconds'] > self::LIVE_WINDOW_SECONDS);
        if ($stale !== []) {
            $problems[] = ['state' => 'warn', 'text' => sprintf('%d live run(s) have not synced for over %d minutes', count($stale), self::LIVE_WINDOW_SECONDS / 60)];
        }

        return [
            'by_quest' => array_map(static fn (array $r) => [
                'quest_id' => $r['quest_id'],
                'quest' => $r['quest'],
                'started' => (int) $r['started'],
                'completed' => (int) $r['completed'],
                'in_progress' => (int) $r['in_progress'],
                'failed' => (int) $r['failed'],
                'abandoned' => (int) $r['abandoned'],
                'median_seconds' => $r['median_seconds'] !== null ? (float) $r['median_seconds'] : null,
            ], $byQuest),
            'timeline' => array_map(static fn (array $r) => ['hour' => $r['hour'], 'started' => (int) $r['started'], 'completed' => (int) $r['completed']], $timeline),
            'recent' => array_map(static fn (array $r) => $r + ['quarantined' => (bool) $r['quarantined']], $recent),
            'live' => array_map(static fn (array $r) => [
                'run_id' => $r['run_id'],
                'engine' => $r['engine'],
                'enrollment_id' => $r['enrollment_id'],
                'guest' => $r['guest'],
                'quest' => $r['quest'],
                'opened_at' => $r['opened_at'],
                'synced_at' => $r['synced_at'],
                'idle_seconds' => (int) $r['idle_seconds'],
                'events' => (int) $r['events'],
                'stale' => (int) $r['idle_seconds'] > self::LIVE_WINDOW_SECONDS,
            ], $live),
            'problems' => $problems,
        ];
    }

    private static function utc(\DateTimeInterface $at): string
    {
        return \DateTimeImmutable::createFromInterface($at)->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM);
    }
}
