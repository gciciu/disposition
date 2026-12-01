<?php

namespace App\Service;

use App\Entity\Courier;
use App\Entity\DeliveryRoute;
use App\Repository\DeliveryRouteRepository;
use Doctrine\ORM\EntityManagerInterface;

class RouteWeekListBuilder
{
    private const WEEKDAY_LABELS = ['Mo', 'Tu', 'We', 'Th', 'Fr'];

    public function __construct(
        private readonly DeliveryRouteRepository $routes,
        private readonly RouteCodeNameBuilder $routeCodeNameBuilder,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * @return array{weeks: list<array<string, mixed>>, unscheduled: list<array<string, mixed>>}
     */
    public function build(): array
    {
        $all = $this->routes->findAllNewestFirst();
        $weeksMap = [];
        $unscheduled = [];
        $namesChanged = false;

        foreach ($all as $route) {
            $courier = $route->getCourier();
            $scheduledDate = $route->getScheduledDate();

            if (null === $courier || null === $courier->getId() || null === $scheduledDate) {
                $unscheduled[] = $route->toListArray();
                continue;
            }

            $weekStart = $this->mondayOfWeek($scheduledDate);
            $weekEnd = $weekStart->modify('+4 days');
            $key = $courier->getId().'|'.$weekStart->format('Y-m-d');
            $dateKey = $scheduledDate->format('Y-m-d');

            if (!isset($weeksMap[$key])) {
                $weeksMap[$key] = [
                    'weekStart' => $weekStart->format('Y-m-d'),
                    'weekEnd' => $weekEnd->format('Y-m-d'),
                    'weekNumber' => (int) $weekStart->format('W'),
                    'weekYear' => (int) $weekStart->format('o'),
                    'title' => '',
                    'routeCode' => null,
                    'courier' => [
                        'id' => $courier->getId(),
                        'name' => $courier->getUser()?->getName() ?? '',
                        'login' => $courier->getUser()?->getEmail() ?? '',
                        'phone' => $courier->getPhone(),
                    ],
                    'subcontractor' => $courier->getSubcontractor(),
                    'orderCount' => 0,
                    'completedCount' => 0,
                    'totalWeightKg' => 0.0,
                    'hasWeight' => false,
                    'totalDurationSeconds' => 0,
                    'hasDuration' => false,
                    'totalDistanceMeters' => 0,
                    'hasDistance' => false,
                    'daysByDate' => [],
                    '_entities' => [],
                    '_sortName' => mb_strtolower($courier->getUser()?->getName() ?? ''),
                ];

                for ($i = 0; $i < 5; ++$i) {
                    $dayDate = $weekStart->modify(sprintf('+%d days', $i));
                    $dayKey = $dayDate->format('Y-m-d');
                    $weeksMap[$key]['daysByDate'][$dayKey] = [
                        'date' => $dayKey,
                        'weekday' => $i + 1,
                        'label' => self::WEEKDAY_LABELS[$i],
                        'route' => null,
                    ];
                }
            }

            if (!isset($weeksMap[$key]['daysByDate'][$dateKey])) {
                $unscheduled[] = $route->toListArray();
                continue;
            }

            $weeksMap[$key]['_entities'][] = $route;
        }

        foreach ($weeksMap as &$week) {
            /** @var list<DeliveryRoute> $entities */
            $entities = $week['_entities'];
            usort($entities, static function (DeliveryRoute $a, DeliveryRoute $b): int {
                $byCreated = $a->getCreatedAt() <=> $b->getCreatedAt();
                if (0 !== $byCreated) {
                    return $byCreated;
                }

                return ($a->getId() ?? 0) <=> ($b->getId() ?? 0);
            });

            foreach ($entities as $index => $route) {
                $courier = $route->getCourier();
                $scheduledDate = $route->getScheduledDate();
                if (!$courier instanceof Courier || null === $scheduledDate) {
                    continue;
                }

                if ($this->syncRouteNameWithDriver($route, $courier, $scheduledDate, $index + 1)) {
                    $namesChanged = true;
                }

                $dateKey = $scheduledDate->format('Y-m-d');
                $list = $route->toListArray();
                $week['daysByDate'][$dateKey]['route'] = $list;
                $week['orderCount'] += (int) ($list['orderCount'] ?? 0);
                $week['completedCount'] += (int) ($list['completedCount'] ?? 0);

                if (null === $week['routeCode']) {
                    $week['routeCode'] = $this->extractRouteCode((string) ($list['name'] ?? ''));
                }

                if (null !== $list['totalWeightKg']) {
                    $week['totalWeightKg'] += (float) $list['totalWeightKg'];
                    $week['hasWeight'] = true;
                }
                if (null !== $list['totalDurationSeconds']) {
                    $week['totalDurationSeconds'] += (int) $list['totalDurationSeconds'];
                    $week['hasDuration'] = true;
                }
                if (null !== $list['totalDistanceMeters']) {
                    $week['totalDistanceMeters'] += (int) $list['totalDistanceMeters'];
                    $week['hasDistance'] = true;
                }
            }

            unset($week['_entities']);
        }
        unset($week);

        $weeks = array_values($weeksMap);
        usort($weeks, static function (array $a, array $b): int {
            $byWeek = strcmp($b['weekStart'], $a['weekStart']);
            if (0 !== $byWeek) {
                return $byWeek;
            }

            return strcmp($a['_sortName'], $b['_sortName']);
        });

        foreach ($weeks as &$week) {
            $week['days'] = array_values($week['daysByDate']);
            $week['title'] = $this->buildWeekTitle($week);
            $week['totalWeightKg'] = $week['hasWeight'] ? round((float) $week['totalWeightKg'], 1) : null;
            $week['totalWeightText'] = $week['hasWeight']
                ? DeliveryRoute::formatWeight((float) $week['totalWeightKg'])
                : null;
            $week['totalDurationSeconds'] = $week['hasDuration'] ? (int) $week['totalDurationSeconds'] : null;
            $week['totalDurationText'] = $week['hasDuration']
                ? DeliveryRoute::formatDuration((int) $week['totalDurationSeconds'])
                : null;
            $week['totalDistanceMeters'] = $week['hasDistance'] ? (int) $week['totalDistanceMeters'] : null;
            $week['totalDistanceText'] = $week['hasDistance']
                ? DeliveryRoute::formatDistance((int) $week['totalDistanceMeters'])
                : null;
            unset(
                $week['daysByDate'],
                $week['_sortName'],
                $week['hasWeight'],
                $week['hasDuration'],
                $week['hasDistance'],
            );
        }
        unset($week);

        if ($namesChanged) {
            $this->em->flush();
        }

        return [
            'weeks' => $weeks,
            'unscheduled' => $unscheduled,
        ];
    }

    /**
     * Ensures day route names include the driver short form (F. Surname) + per-week Roman sequence.
     */
    private function syncRouteNameWithDriver(
        DeliveryRoute $route,
        Courier $courier,
        \DateTimeImmutable $scheduledDate,
        int $importSequence,
    ): bool {
        $next = $this->routeCodeNameBuilder->build(
            (string) ($route->getSourceFilename() ?? ''),
            $scheduledDate,
            $route->getName(),
            $importSequence,
            $courier->getUser()?->getName(),
        );

        if ($next === $route->getName()) {
            return false;
        }

        $route->setName($next);

        return true;
    }

    /**
     * @param array<string, mixed> $week
     */
    private function buildWeekTitle(array $week): string
    {
        $parts = [];
        $code = $week['routeCode'] ?? null;
        if (\is_string($code) && '' !== $code) {
            $parts[] = $code;
        }

        $driverName = trim((string) ($week['courier']['name'] ?? ''));
        if ('' !== $driverName) {
            $parts[] = $this->routeCodeNameBuilder->formatDriverShortName($driverName) ?? $driverName;
        }

        if ([] !== $parts) {
            return implode(' ', $parts);
        }

        return sprintf(
            '%s – %s',
            $week['weekStart'] ?? '',
            $week['weekEnd'] ?? '',
        );
    }

    private function extractRouteCode(string $routeName): ?string
    {
        if (preg_match('/^([A-Za-zÄÖÜäöü]+)\s+(\d+\/\d+)/u', trim($routeName), $m)) {
            return mb_strtoupper($m[1]).' '.$m[2];
        }

        return null;
    }

    private function mondayOfWeek(\DateTimeImmutable $date): \DateTimeImmutable
    {
        $dayOfWeek = (int) $date->format('N'); // 1=Mon … 7=Sun
        if (1 === $dayOfWeek) {
            return $date->setTime(0, 0);
        }

        return $date->modify(sprintf('-%d days', $dayOfWeek - 1))->setTime(0, 0);
    }
}
