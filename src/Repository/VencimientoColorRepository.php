<?php

namespace App\Repository;

use App\Entity\VencimientoColor;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @method VencimientoColor|null find($id, $lockMode = null, $lockVersion = null)
 * @method VencimientoColor[]    findAll()
 */
class VencimientoColorRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, VencimientoColor::class);
    }
}
