<?php

namespace App\Repository;

use App\Entity\BetaSignup;
use App\Enum\BetaSignupStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<BetaSignup>
 */
class BetaSignupRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BetaSignup::class);
    }

    /**
     * Case-insensitive, matching the unique index on lower(email). The register-time link and
     * the /join duplicate check both come through here so they cannot disagree.
     */
    public function findByEmail(string $email): ?BetaSignup
    {
        return $this->createQueryBuilder('s')
            ->andWhere('LOWER(s.email) = :email')->setParameter('email', mb_strtolower(trim($email)))
            ->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();
    }

    /** The desk's list, one status or all, newest first. @return list<BetaSignup> */
    public function findDesk(?BetaSignupStatus $status = null, int $limit = 500): array
    {
        $qb = $this->createQueryBuilder('s')
            ->orderBy('s.createdAt', 'DESC')
            ->setMaxResults($limit);
        if ($status !== null) {
            $qb->andWhere('s.status = :status')->setParameter('status', $status);
        }

        return $qb->getQuery()->getResult();
    }

    /** Rows per status, for the funnel strip. @return array<string, int> */
    public function countByStatus(): array
    {
        $rows = $this->createQueryBuilder('s')
            ->select('s.status AS status, COUNT(s.id) AS n')
            ->groupBy('s.status')
            ->getQuery()->getArrayResult();

        $out = [];
        foreach (BetaSignupStatus::cases() as $case) {
            $out[$case->value] = 0;
        }
        foreach ($rows as $row) {
            $status = $row['status'] instanceof BetaSignupStatus ? $row['status']->value : (string) $row['status'];
            $out[$status] = (int) $row['n'];
        }

        return $out;
    }

    /**
     * THE definition of "a signup waiting for an account", in one place (2026-12-11).
     *
     * A `new` or `invited` signup that no account claims: no `user_id` link, and no account with
     * the same lower(email). Today's "Needs attention" count and the People desk's "Needs an
     * account" tab both read this, so the number on Today always equals the rows on the tab it
     * links to. Until 2026-12-11 Today counted every `new` + `invited` row, and a signup whose
     * account was made outside `register` (the console, accounts that predate the linker) raised
     * a warning that opened an empty tab — production showed "3 waiting" over "Nobody in this
     * stage".
     *
     * SQL rather than PHP over the merged lists: the admin polls this.
     *
     * @return list<string> signup ids, RFC 4122
     */
    public function findAwaitingAccountIds(): array
    {
        $sql = <<<'SQL'
            SELECT s.id::text
              FROM beta_signups s
             WHERE s.status IN (:new, :invited)
               AND s.user_id IS NULL
               AND NOT EXISTS (SELECT 1 FROM users u WHERE lower(u.email) = lower(s.email))
             ORDER BY s.created_at DESC
            SQL;

        return array_map('strval', $this->getEntityManager()->getConnection()->fetchFirstColumn($sql, [
            'new' => BetaSignupStatus::NEW->value,
            'invited' => BetaSignupStatus::INVITED->value,
        ]));
    }

    public function countAwaitingAccount(): int
    {
        return count($this->findAwaitingAccountIds());
    }

    /**
     * The desk's list over several statuses at once, newest first. An empty list means every
     * status.
     *
     * @param list<BetaSignupStatus> $statuses
     * @return list<BetaSignup>
     */
    public function findByStatuses(array $statuses, int $limit = 500): array
    {
        $qb = $this->createQueryBuilder('s')
            ->orderBy('s.createdAt', 'DESC')
            ->setMaxResults($limit);
        if ($statuses !== []) {
            $qb->andWhere('s.status IN (:statuses)')->setParameter('statuses', $statuses);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Rows past the retention window: what app:beta:purge lists and, with --apply, scrubs.
     *
     * The window is measured from the invitation when one was sent and from the signup
     * otherwise, which is the sentence the /join consent text makes (JoinConsent::TEXT). So an
     * `invited` row goes by invited_at, a `new` or `declined` row by created_at. `registered`
     * rows are never candidates, and `withdrawn` rows are already scrubbed.
     *
     * @return list<BetaSignup>
     */
    public function findPurgeCandidates(\DateTimeImmutable $cutoff): array
    {
        return $this->createQueryBuilder('s')
            ->andWhere('(s.status = :invited AND s.invitedAt < :cutoff) OR (s.status IN (:fresh) AND s.createdAt < :cutoff)')
            ->setParameter('invited', BetaSignupStatus::INVITED)
            ->setParameter('fresh', [BetaSignupStatus::NEW, BetaSignupStatus::DECLINED])
            ->setParameter('cutoff', $cutoff)
            ->orderBy('s.createdAt', 'ASC')
            ->getQuery()->getResult();
    }
}
