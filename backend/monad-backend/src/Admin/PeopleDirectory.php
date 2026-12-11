<?php

namespace App\Admin;

use App\Entity\BetaSignup;
use App\Entity\LabSession;
use App\Entity\QuestEnrollment;
use App\Entity\User;
use App\Enum\QuestEnrollmentStatus;
use App\Enum\UserStatus;
use App\Repository\BetaSignupRepository;
use App\Repository\QuestEnrollmentRepository;
use App\Repository\UserRepository;

/**
 * The People desk's read model, shared by the Twig desk and the console API (2026-12-11).
 *
 * Accounts and signups merged by person. A signup joins its account through the link register
 * writes, or else through the same lower(email) comparison. A signup with no account is a row of
 * its own, and it is in "Needs an account" exactly when BetaSignupRepository says so.
 */
final class PeopleDirectory
{
    /** Stage => tab label, in tab order. `all` is added by the page. */
    public const STAGES = [
        'awaiting' => 'Needs an account',
        'pending' => 'Waiting for approval',
        'active' => 'Participants',
        'guest' => 'Guests',
        'operator' => 'Operators',
        'closed' => 'Closed',
    ];

    public function __construct(
        private readonly UserRepository $users,
        private readonly BetaSignupRepository $signups,
        private readonly QuestEnrollmentRepository $enrollments,
    ) {
    }

    /**
     * @return list<array{stage: string, user: User|null, signup: BetaSignup|null, runs: array|null, since: \DateTimeImmutable, last_at: \DateTimeImmutable|null}>
     */
    public function rows(): array
    {
        $signupsByUser = [];
        $signupsByEmail = [];
        $loose = [];
        foreach ($this->signups->findByStatuses([], 10_000) as $s) {
            $loose[(string) $s->getId()] = $s;
            if ($s->getUser() !== null) {
                $signupsByUser[(string) $s->getUser()->getId()] = $s;
            }
            $signupsByEmail[mb_strtolower($s->getEmail())] = $s;
        }
        $summary = $this->enrollments->summaryByUser();

        $rows = [];
        foreach ($this->users->findBy([], ['createdAt' => 'DESC'], 5_000) as $u) {
            $key = (string) $u->getId();
            $s = $signupsByUser[$key] ?? ($u->getEmail() !== null ? ($signupsByEmail[mb_strtolower($u->getEmail())] ?? null) : null);
            if ($s !== null) {
                unset($loose[(string) $s->getId()]);
            }
            $runs = $summary[$key] ?? null;
            $rows[] = [
                'stage' => self::stageOf($u),
                'user' => $u,
                'signup' => $s,
                'runs' => $runs,
                'since' => $u->getCreatedAt() ?? new \DateTimeImmutable(),
                'last_at' => $runs['last_at'] ?? null,
            ];
        }
        // "Needs an account" is the repository's predicate, the same one Today counts. A loose
        // `new`/`invited` signup outside it matched an account this merge did not attach it to.
        $awaiting = array_flip($this->signups->findAwaitingAccountIds());
        foreach ($loose as $s) {
            $rows[] = [
                'stage' => isset($awaiting[(string) $s->getId()]) ? 'awaiting' : 'closed',
                'user' => null,
                'signup' => $s,
                'runs' => null,
                'since' => $s->getCreatedAt(),
                'last_at' => null,
            ];
        }
        usort($rows, static fn (array $a, array $b) => $b['since'] <=> $a['since']);

        return $rows;
    }

    /**
     * @param list<array{stage: string}> $rows
     * @return array<string, int>
     */
    public static function countStages(array $rows): array
    {
        $counts = array_fill_keys(array_keys(self::STAGES), 0);
        foreach ($rows as $row) {
            ++$counts[$row['stage']];
        }

        return $counts;
    }

    public static function stageOf(User $u): string
    {
        return match (true) {
            $u->isDeleted() || in_array($u->getStatus(), [UserStatus::INACTIVE, UserStatus::BANNED, UserStatus::DELETED], true) => 'closed',
            $u->getStatus() === UserStatus::PENDING => 'pending',
            $u->isSuperAdmin() => 'operator',
            // Event-pass guests (2026-12-09) get their own tab: an open day mints dozens of
            // anonymous rows that would bury the invited participants.
            $u->isGuest() => 'guest',
            default => 'active',
        };
    }

    public function signupFor(User $user): ?BetaSignup
    {
        $linked = $this->signups->findOneBy(['user' => $user]);
        if ($linked instanceof BetaSignup) {
            return $linked;
        }

        return $user->getEmail() !== null ? $this->signups->findByEmail($user->getEmail()) : null;
    }

    /**
     * Runs grouped by quest, newest run first.
     *
     * @param list<QuestEnrollment> $enrollments
     * @return list<array{name: string, quest_id: string|null, runs: int, completed: int, open: int, ended: int, points: float, last: \DateTimeImmutable|null}>
     */
    public static function questSummary(array $enrollments): array
    {
        $out = [];
        foreach ($enrollments as $e) {
            $q = $e->getQuest();
            $key = $q?->getId()?->toRfc4122() ?? '-';
            $out[$key] ??= ['name' => $q?->getName() ?? 'Unknown quest', 'quest_id' => $q?->getId()?->toRfc4122(), 'runs' => 0, 'completed' => 0, 'open' => 0, 'ended' => 0, 'points' => 0.0, 'last' => $e->getCreatedAt()];
            ++$out[$key]['runs'];
            match ($e->getStatus()) {
                QuestEnrollmentStatus::COMPLETED => ++$out[$key]['completed'],
                QuestEnrollmentStatus::IN_PROGRESS => ++$out[$key]['open'],
                default => ++$out[$key]['ended'],
            };
            if ($e->getStatus() === QuestEnrollmentStatus::COMPLETED) {
                $out[$key]['points'] += $e->getPointsAwarded() ?? 0.0;
            }
        }

        return array_values($out);
    }

    /**
     * What this database recorded about the person, newest first. Sign-ins are not recorded.
     *
     * @param list<QuestEnrollment> $enrollments
     * @param list<LabSession>      $sessions
     * @return list<array{at: \DateTimeInterface, what: string, detail: string, href: array{route: string, id: string}|null}>
     */
    public static function activity(User $user, ?BetaSignup $signup, array $enrollments, array $sessions): array
    {
        $events = [];
        $add = static function (?\DateTimeInterface $at, string $what, string $detail = '', ?array $href = null) use (&$events): void {
            if ($at !== null) {
                $events[] = ['at' => $at, 'what' => $what, 'detail' => $detail, 'href' => $href];
            }
        };
        if ($signup !== null) {
            $add($signup->getCreatedAt(), 'Signed up', 'beta form, ' . $signup->getPlatform()->value);
            $add($signup->getInvitedAt(), 'Invited', $signup->getInvitedBy()?->getEmail() ?? '');
            $add($signup->getRegisteredAt(), 'Signup linked to the account');
        }
        $add($user->getCreatedAt(), 'Account created');
        foreach ($enrollments as $e) {
            $run = ['route' => 'admin_enrollment', 'id' => (string) $e->getId()?->toRfc4122()];
            $quest = $e->getQuest()?->getName() ?? 'Unknown quest';
            $add($e->getCreatedAt(), 'Started a run', $quest . ($e->getDevice() !== null ? ' at ' . $e->getDevice()->getSlug() : ''), $run);
            $add($e->getCompletionReceivedAt(), 'Completion received', $quest, $run);
            $add($e->getQuarantinedAt(), 'Run quarantined', $quest, $run);
        }
        foreach ($sessions as $s) {
            $add($s->getFirstArtefactAt(), 'Recording uploaded', $s->shortId() . ($s->isComplete() ? '' : ', no sidecar yet'), ['route' => 'admin_recording_session', 'id' => $s->getId()]);
        }
        usort($events, static fn (array $a, array $b) => $b['at'] <=> $a['at']);

        return array_slice($events, 0, 300);
    }
}
