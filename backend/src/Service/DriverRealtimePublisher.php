<?php

namespace App\Service;

use App\Entity\DeliveryOrder;
use App\Entity\DeliveryRoute;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Mercure\Exception\RuntimeException as MercureRuntimeException;

class DriverRealtimePublisher
{
    public function __construct(
        private readonly HubInterface $hub,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function publishRouteStarted(DeliveryRoute $route): void
    {
        if (null === $route->getId()) {
            return;
        }

        $this->publish(
            $this->topicsForRoute($route),
            'route.started',
            ['route' => $route->toArray()],
        );
    }

    public function publishRouteCompleted(DeliveryRoute $route): void
    {
        if (null === $route->getId()) {
            return;
        }

        $this->publish(
            $this->topicsForRoute($route),
            'route.completed',
            ['route' => $route->toArray()],
        );
    }

    public function publishRouteContinued(DeliveryRoute $route): void
    {
        if (null === $route->getId()) {
            return;
        }

        $this->publish(
            $this->topicsForRoute($route),
            'route.continued',
            ['route' => $route->toArray()],
        );
    }

    public function publishRouteDelayed(DeliveryRoute $route): void
    {
        if (null === $route->getId()) {
            return;
        }

        $this->publish(
            $this->topicsForRoute($route),
            'route.delayed',
            ['route' => $route->toArray()],
        );
    }

    public function publishOrderCompleted(DeliveryOrder $order): void
    {
        $this->publishOrderEvent('order.completed', $order);
    }

    public function publishOrderRefused(DeliveryOrder $order): void
    {
        $this->publishOrderEvent('order.refused', $order);
    }

    public function publishOrderUpdated(DeliveryOrder $order): void
    {
        $this->publishOrderEvent('order.updated', $order);
    }

    private function publishOrderEvent(string $event, DeliveryOrder $order): void
    {
        $route = $order->getRoute();
        if (!$route instanceof DeliveryRoute || null === $route->getId()) {
            return;
        }

        $arrivalTimes = $route->computeArrivalTimes();

        // List-level route fields only: clients patch data.order into the open
        // route. Shipping the full orders[] array on every update is too heavy
        // for cron announcement batches (dozens of ~100KB payloads).
        $this->publish(
            $this->topicsForRoute($route),
            $event,
            [
                'order' => $order->toArray($arrivalTimes[$order->getId()] ?? null),
                'route' => $route->toListArray(),
            ],
        );
    }

    /**
     * @return list<string>
     */
    private function topicsForRoute(DeliveryRoute $route): array
    {
        $routeId = $route->getId();
        if (null === $routeId) {
            return [];
        }

        $topics = [
            'admin.routes',
            sprintf('admin.routes.%d', $routeId),
            sprintf('driver.routes.%d', $routeId),
        ];

        $courierId = $route->getCourier()?->getId();
        if (null !== $courierId) {
            $topics[] = sprintf('driver.courier.%d', $courierId);
        }

        return $topics;
    }

    /**
     * @param list<string>         $topics
     * @param array<string, mixed> $data
     */
    private function publish(array $topics, string $event, array $data): void
    {
        try {
            $payload = json_encode(
                [
                    'event' => $event,
                    'data' => $data,
                ],
                \JSON_THROW_ON_ERROR,
            );

            $this->hub->publish(new Update($topics, $payload, true));
        } catch (MercureRuntimeException|\JsonException|\Throwable $e) {
            $this->logger->warning('Realtime publish failed: {message}', [
                'message' => $e->getMessage(),
                'event' => $event,
            ]);
        }
    }
}
