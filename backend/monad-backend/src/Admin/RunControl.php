<?php

namespace App\Admin;

use App\Entity\LabSession;
use App\Entity\QuestEnrollment;
use App\Entity\RunNote;
use App\Entity\User;
use App\Enum\QuestEnrollmentStatus;
use App\Repository\LabSessionRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The operator's writes on a run (2026-12-11): run state, quarantine or release of a run or a
 * recording, and free notes. ONE implementation behind the console, the MCP tools (App\Mcp\
 * RunTools) and anything else that changes a run. Nothing recorded changes: the entity owns which
 * state moves are allowed (QuestEnrollment::changeStatusByOperator), a quarantine is an
 * annotation, and every change appends a RunNote in the same transaction, so the history of why
 * a run left or rejoined the study survives a release.
 *
 * A refusal (blank reason, already quarantined, a move the entity forbids) is an answer, not an
 * exception: level `warning`, nothing changed, no note written.
 */
final class RunControl
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly LabSessionRepository $sessions,
    ) {
    }

    /** @return array{level: 'success'|'warning', message: string} */
    public function changeStatus(QuestEnrollment $run, ?QuestEnrollmentStatus $to, ?User $author, string $source, ?string $note = null): array
    {
        if ($to === null) {
            return ['level' => 'warning', 'message' => 'Unknown run state.'];
        }
        $from = $run->getStatus();
        $pointsBefore = $run->getPointsAwarded();
        $result = $this->apply(function () use ($run, $to, $from, $author, $source, $note): void {
            $run->changeStatusByOperator($to);
            $text = sprintf('State %s → %s.', self::word($from), self::word($to));
            $this->em->persist(RunNote::onRun($run, RunNote::KIND_STATE, self::withNote($text, $note), $this->managed($author), $source));
            $this->em->flush();
        }, sprintf('Run is now %s. Recorded steps and timestamps did not change.', self::word($to)));
        if ($result['level'] !== 'success') {
            return $result;
        }
        // A run completed by hand with no award gets the quest's points (changeStatusByOperator);
        // say so rather than claim the points stayed as they were.
        $pointsAfter = $run->getPointsAwarded();
        $result['message'] .= $pointsBefore === null && $pointsAfter !== null
            ? sprintf(' It was awarded the quest\'s points (%s).', rtrim(rtrim(number_format($pointsAfter, 1, '.', ''), '0'), '.'))
            : ' Points did not change.';

        return $result;
    }

    /** @return array{level: 'success'|'warning', message: string} */
    public function quarantineRun(QuestEnrollment $run, string $reason, ?User $author, string $source): array
    {
        return $this->apply(function () use ($run, $reason, $author, $source): void {
            $run->quarantine($reason);
            $this->em->persist(RunNote::onRun($run, RunNote::KIND_QUARANTINE, (string) $run->getQuarantineReason(), $this->managed($author), $source));
            $this->em->flush();
        }, 'Run quarantined. Nothing it recorded was changed.');
    }

    /** @return array{level: 'success'|'warning', message: string} */
    public function releaseRun(QuestEnrollment $run, ?User $author, string $source, ?string $note = null): array
    {
        return $this->apply(function () use ($run, $author, $source, $note): void {
            $was = (string) $run->getQuarantineReason();
            $run->release();
            $this->em->persist(RunNote::onRun($run, RunNote::KIND_RELEASE, self::withNote(sprintf('Released (was quarantined: %s).', $was), $note), $this->managed($author), $source));
            $this->em->flush();
        }, 'Run released back into the study.');
    }

    /** @return array{level: 'success'|'warning', message: string} */
    public function quarantineRecording(string $sessionId, string $reason, ?User $author, string $source): array
    {
        return $this->apply(function () use ($sessionId, $reason, $author, $source): void {
            // SQL on a read-only entity, guarded in its WHERE clause; the note joins the same transaction.
            $this->sessions->quarantine($sessionId, $reason);
            $this->em->persist(RunNote::onRecording($this->recording($sessionId), RunNote::KIND_QUARANTINE, LabSession::normaliseQuarantineReason($reason), $this->managed($author), $source));
            $this->em->flush();
        }, 'Recording quarantined. Nothing it recorded was changed.');
    }

    /** @return array{level: 'success'|'warning', message: string} */
    public function releaseRecording(string $sessionId, ?User $author, string $source, ?string $note = null): array
    {
        return $this->apply(function () use ($sessionId, $author, $source, $note): void {
            $was = (string) $this->em->getConnection()->fetchOne('SELECT quarantine_reason FROM lab_sessions WHERE id = :id', ['id' => $sessionId]);
            $this->sessions->release($sessionId);
            $this->em->persist(RunNote::onRecording($this->recording($sessionId), RunNote::KIND_RELEASE, self::withNote(sprintf('Released (was quarantined: %s).', $was), $note), $this->managed($author), $source));
            $this->em->flush();
        }, 'Recording released back into the study.');
    }

    /** @return array{level: 'success'|'warning', message: string} */
    public function noteRun(QuestEnrollment $run, string $text, ?User $author, string $source): array
    {
        return $this->apply(function () use ($run, $text, $author, $source): void {
            $this->em->persist(RunNote::onRun($run, RunNote::KIND_NOTE, $text, $this->managed($author), $source));
            $this->em->flush();
        }, 'Note added.');
    }

    /** @return array{level: 'success'|'warning', message: string} */
    public function noteRecording(string $sessionId, string $text, ?User $author, string $source): array
    {
        return $this->apply(function () use ($sessionId, $text, $author, $source): void {
            $this->em->persist(RunNote::onRecording($this->recording($sessionId), RunNote::KIND_NOTE, $text, $this->managed($author), $source));
            $this->em->flush();
        }, 'Note added.');
    }

    /** The signed-in user as a managed reference: the security user may be a detached copy. */
    private function managed(?User $author): ?User
    {
        $id = $author?->getId();

        return $id === null ? null : $this->em->getReference(User::class, $id);
    }

    private function recording(string $sessionId): LabSession
    {
        $recording = $this->em->find(LabSession::class, $sessionId);
        if (!$recording instanceof LabSession) {
            throw new \LogicException('This recording is unknown.');
        }

        return $recording;
    }

    /**
     * Run the change in one transaction. A refusal (\InvalidArgumentException, \LogicException)
     * rolls back, so a refused quarantine leaves no note and a failed note leaves no quarantine.
     *
     * @return array{level: 'success'|'warning', message: string}
     */
    private function apply(callable $change, string $done): array
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $change();
            $connection->commit();
        } catch (\InvalidArgumentException|\LogicException $e) {
            // The entity methods refuse before they change anything, so only the database
            // transaction needs undoing; clearing the manager would detach the caller's entities.
            $connection->rollBack();

            return ['level' => 'warning', 'message' => $e->getMessage()];
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        return ['level' => 'success', 'message' => $done];
    }

    private static function withNote(string $text, ?string $note): string
    {
        $note = trim((string) $note);

        return $note === '' ? $text : $text . ' ' . $note;
    }

    private static function word(QuestEnrollmentStatus $s): string
    {
        return str_replace('_', ' ', $s->value);
    }
}
