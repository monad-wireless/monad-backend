<?php

namespace App\Repository;

use App\Entity\LabSession;
use App\Entity\QuestEnrollment;
use App\Entity\RunNote;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<RunNote> */
class RunNoteRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RunNote::class);
    }

    /** Newest first. @return list<RunNote> */
    public function forRun(QuestEnrollment $run): array
    {
        return $this->findBy(['enrollment' => $run], ['createdAt' => 'DESC']);
    }

    /** Newest first. @return list<RunNote> */
    public function forRecording(LabSession $recording): array
    {
        return $this->findBy(['recordingSession' => $recording], ['createdAt' => 'DESC']);
    }

    /**
     * Notes on the given runs and recordings, grouped by subject id, newest first. One query, for
     * the MCP lab_runs list.
     *
     * @param list<string> $runIds
     * @param list<string> $recordingIds
     * @return array<string, list<array<string, string>>>
     */
    public function grouped(array $runIds, array $recordingIds): array
    {
        if ($runIds === [] && $recordingIds === []) {
            return [];
        }
        $qb = $this->createQueryBuilder('n')->orderBy('n.createdAt', 'DESC');
        $or = [];
        if ($runIds !== []) {
            $or[] = 'IDENTITY(n.enrollment) IN (:runs)';
            $qb->setParameter('runs', $runIds);
        }
        if ($recordingIds !== []) {
            $or[] = 'IDENTITY(n.recordingSession) IN (:recs)';
            $qb->setParameter('recs', $recordingIds);
        }
        $out = [];
        foreach ($qb->andWhere(implode(' OR ', $or))->getQuery()->getResult() as $note) {
            $row = $note->toArray();
            $out[$row['subject_id']][] = $row;
        }

        return $out;
    }
}
