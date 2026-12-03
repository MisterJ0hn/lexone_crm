<?php

namespace App\Repository;

use App\Entity\VencimientoIcono;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @method VencimientoIcono|null find($id, $lockMode = null, $lockVersion = null)
 * @method VencimientoIcono[]    findAll()
 */
class VencimientoIconoRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, VencimientoIcono::class);
    }
}
