<?php

namespace App\Repository;

use App\Entity\SoporteLog;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\ORM\ORMException;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SoporteLog>
 *
 * @method SoporteLog|null find($id, $lockMode = null, $lockVersion = null)
 * @method SoporteLog|null findOneBy(array $criteria, array $orderBy = null)
 * @method SoporteLog[]    findAll()
 * @method SoporteLog[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class SoporteLogRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SoporteLog::class);
    }

    /**
     * @throws ORMException
     * @throws OptimisticLockException
     */
    public function add(SoporteLog $entity, bool $flush = true): void
    {
        $this->getEntityManager()->persist($entity);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * @throws ORMException
     * @throws OptimisticLockException
     */
    public function remove(SoporteLog $entity, bool $flush = true): void
    {
        $this->getEntityManager()->remove($entity);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }
}
