<?php

namespace App\Repository;

use App\Entity\Courier;
use App\Entity\DeliveryRoute;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<DeliveryRoute>
 */
class DeliveryRouteRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DeliveryRoute::class);
    }

    /**
     * @return list<DeliveryRoute>
     */
    public function findAllNewestFirst(): array
    {
        return $this->createQueryBuilder('r')
            ->leftJoin('r.courier', 'c')
            ->addSelect('c')
            ->leftJoin('c.user', 'u')
            ->addSelect('u')
            ->leftJoin('r.warehouse', 'w')
            ->addSelect('w')
            ->leftJoin('r.orders', 'o')
            ->addSelect('o')
            ->orderBy('r.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Courier-facing list: routes for the current work week (Mon–Fri).
     * On Sat/Sun returns the upcoming week.
     * Completed routes from previous days are omitted; today's completed stay
     * so the driver can reopen ("continue") them.
     *
     * @return list<DeliveryRoute>
     */
    public function findAssignedToCourierForCurrentWeek(Courier $courier): array
    {
        $today = new \DateTimeImmutable('today');
        $dayOfWeek = (int) $today->format('N'); // 1=Mon … 7=Sun

        if ($dayOfWeek >= 6) {
            $daysUntilMonday = 8 - $dayOfWeek;
            $weekStart = $today->modify(sprintf('+%d days', $daysUntilMonday))->setTime(0, 0);
        } elseif (1 === $dayOfWeek) {
            $weekStart = $today->setTime(0, 0);
        } else {
            $weekStart = $today->modify(sprintf('-%d days', $dayOfWeek - 1))->setTime(0, 0);
        }

        $weekEnd = $weekStart->modify('+4 days');

        return $this->createQueryBuilder('r')
            ->andWhere('r.courier = :courier')
            ->andWhere('r.scheduledDate IS NOT NULL')
            ->andWhere('r.scheduledDate >= :from')
            ->andWhere('r.scheduledDate <= :to')
            ->andWhere('r.completedAt IS NULL OR r.scheduledDate >= :today')
            ->setParameter('courier', $courier)
            ->setParameter('from', $weekStart)
            ->setParameter('to', $weekEnd)
            ->setParameter('today', $today)
            ->orderBy('r.scheduledDate', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function findOneAssignedToCourier(int $id, Courier $courier): ?DeliveryRoute
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.id = :id')
            ->andWhere('r.courier = :courier')
            ->setParameter('id', $id)
            ->setParameter('courier', $courier)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Routes for a courier in the Mon–Fri work week of $scheduledDate.
     * Used for per-week Roman import sequence (I, II, …).
     */
    public function countByCourierInWeek(
        Courier $courier,
        \DateTimeImmutable $scheduledDate,
        ?int $excludeRouteId = null,
    ): int {
        $dayOfWeek = (int) $scheduledDate->format('N'); // 1=Mon … 7=Sun
        $weekStart = 1 === $dayOfWeek
            ? $scheduledDate->setTime(0, 0)
            : $scheduledDate->modify(sprintf('-%d days', $dayOfWeek - 1))->setTime(0, 0);
        $weekEnd = $weekStart->modify('+4 days');

        $qb = $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->andWhere('r.courier = :courier')
            ->andWhere('r.scheduledDate IS NOT NULL')
            ->andWhere('r.scheduledDate >= :from')
            ->andWhere('r.scheduledDate <= :to')
            ->setParameter('courier', $courier)
            ->setParameter('from', $weekStart)
            ->setParameter('to', $weekEnd);

        if (null !== $excludeRouteId) {
            $qb->andWhere('r.id != :excludeId')
                ->setParameter('excludeId', $excludeRouteId);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    public function findOneByCourierAndScheduledDate(
        Courier $courier,
        \DateTimeImmutable $scheduledDate,
        ?int $excludeRouteId = null,
    ): ?DeliveryRoute {
        $qb = $this->createQueryBuilder('r')
            ->andWhere('r.courier = :courier')
            ->andWhere('r.scheduledDate = :scheduledDate')
            ->setParameter('courier', $courier)
            ->setParameter('scheduledDate', $scheduledDate)
            ->setMaxResults(1);

        if (null !== $excludeRouteId) {
            $qb->andWhere('r.id != :excludeId')
                ->setParameter('excludeId', $excludeRouteId);
        }

        return $qb->getQuery()->getOneOrNullResult();
    }

    /**
     * Routes scheduled for a calendar day (with courier, user, and orders eagerly loaded).
     *
     * @return list<DeliveryRoute>
     */
    public function findByScheduledDate(\DateTimeImmutable $scheduledDate): array
    {
        return $this->createQueryBuilder('r')
            ->leftJoin('r.courier', 'c')
            ->addSelect('c')
            ->leftJoin('c.user', 'u')
            ->addSelect('u')
            ->leftJoin('r.orders', 'o')
            ->addSelect('o')
            ->andWhere('r.scheduledDate = :scheduledDate')
            ->setParameter('scheduledDate', $scheduledDate)
            ->orderBy('r.id', 'ASC')
            ->addOrderBy('o.position', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return list<DeliveryRoute>
     */
    public function findByCourierAndDateRange(
        Courier $courier,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
        ?int $excludeRouteId = null,
    ): array {
        $qb = $this->createQueryBuilder('r')
            ->andWhere('r.courier = :courier')
            ->andWhere('r.scheduledDate IS NOT NULL')
            ->andWhere('r.scheduledDate >= :from')
            ->andWhere('r.scheduledDate <= :to')
            ->setParameter('courier', $courier)
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->orderBy('r.scheduledDate', 'ASC');

        if (null !== $excludeRouteId) {
            $qb->andWhere('r.id != :excludeId')
                ->setParameter('excludeId', $excludeRouteId);
        }

        return $qb->getQuery()->getResult();
    }
}
