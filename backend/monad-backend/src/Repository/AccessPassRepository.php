<?php

namespace App\Repository;

use App\Entity\AccessPass;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AccessPass>
 */
class AccessPassRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AccessPass::class);
    }

    public function findByCode(string $code): ?AccessPass
    {
        return $this->findOneBy(['code' => $code]);
    }

    /**
     * The pass row under `SELECT … FOR UPDATE`, inside the caller's transaction.
     *
     * Minting counts the guests a pass already has and then adds one. Without the row lock, two
     * phones scanning at the same moment both read "199 of 200" and both get in.
     */
    public function lockByCode(string $code): ?AccessPass
    {
        $pass = $this->findByCode($code);
        if ($pass !== null) {
            $this->getEntityManager()->lock($pass, LockMode::PESSIMISTIC_WRITE);
        }

        return $pass;
    }

    public function countAccounts(AccessPass $pass): int
    {
        return (int) $this->getEntityManager()->createQuery(
            'SELECT COUNT(u.id) FROM App\Entity\User u WHERE u.accessPass = :pass'
        )->setParameter('pass', $pass)->getSingleScalarResult();
    }
}
