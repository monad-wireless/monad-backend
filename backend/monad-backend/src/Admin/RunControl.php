<?php

namespace App\Admin;

use App\Entity\QuestEnrollment;
use App\Enum\QuestEnrollmentStatus;
use App\Repository\LabSessionRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The operator's writes on a run (2026-12-11): run state, and quarantine or release of a run or
 * a recording. One implementation behind the classic forms (RunQuarantineController) and the
 * console API. Nothing recorded changes: the entity owns which state moves are allowed
 * (QuestEnrollment::changeStatusByOperator), and a quarantine is an annotation.
 *
 * A refusal (blank reason, already quarantined, a move the entity forbids) is an answer, not an
 * exception: level `warning`, nothing changed.
 */
final class RunControl
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly LabSessionRepository $sessions,
    ) {
    }

    /** @return array{level: 'success'|'warning', message: string} */
    public function changeStatus(QuestEnrollment $enrollment, ?QuestEnrollmentStatus $to): array
    {
        if ($to === null) {
            return ['level' => 'warning', 'message' => 'Unknown run state.'];
        }
        $pointsBefore = $enrollment->getPointsAwarded();
        $result = $this->apply(fn () => $enrollment->changeStatusByOperator($to),
            sprintf('Run is now %s. Recorded steps and timestamps did not change.', str_replace('_', ' ', $to->value)));
        if ($result['level'] !== 'success') {
            return $result;
        }
        // A run completed by hand with no award gets the quest's points (changeStatusByOperator);
        // say so rather than claim the points stayed as they were.
        $pointsAfter = $enrollment->getPointsAwarded();
        $result['message'] .= $pointsBefore === null && $pointsAfter !== null
            ? sprintf(' It was awarded the quest\'s points (%s).', rtrim(rtrim(number_format($pointsAfter, 1, '.', ''), '0'), '.'))
            : ' Points did not change.';

        return $result;
    }

    /** @return array{level: 'success'|'warning', message: string} */
    public function quarantineRun(QuestEnrollment $enrollment, string $reason): array
    {
        return $this->apply(fn () => $enrollment->quarantine($reason), 'Run quarantined. Nothing it recorded was changed.');
    }

    /** @return array{level: 'success'|'warning', message: string} */
    public function releaseRun(QuestEnrollment $enrollment): array
    {
        return $this->apply(fn () => $enrollment->release(), 'Run released back into the study.');
    }

    /** @return array{level: 'success'|'warning', message: string} */
    public function quarantineRecording(string $sessionId, string $reason): array
    {
        return $this->apply(fn () => $this->sessions->quarantine($sessionId, $reason), 'Recording quarantined. Nothing it recorded was changed.', flush: false);
    }

    /** @return array{level: 'success'|'warning', message: string} */
    public function releaseRecording(string $sessionId): array
    {
        return $this->apply(fn () => $this->sessions->release($sessionId), 'Recording released back into the study.', flush: false);
    }

    /** @return array{level: 'success'|'warning', message: string} */
    private function apply(callable $change, string $done, bool $flush = true): array
    {
        try {
            $change();
        } catch (\InvalidArgumentException|\LogicException $e) {
            return ['level' => 'warning', 'message' => $e->getMessage()];
        }
        if ($flush) {
            $this->em->flush();
        }

        return ['level' => 'success', 'message' => $done];
    }
}
