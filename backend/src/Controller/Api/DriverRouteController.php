<?php

namespace App\Controller\Api;

use App\Entity\Courier;
use App\Entity\DeliveryOrder;
use App\Entity\DeliveryRoute;
use App\Entity\User;
use App\Enum\DeliveryMethod;
use App\Enum\DeliveryProofType;
use App\Enum\RouteOriginType;
use App\Repository\DeliveryRouteRepository;
use App\Service\DeliveryAnnouncementMailer;
use App\Service\DeliveryNotificationMailer;
use App\Service\DeliveryProofService;
use App\Service\DeliveryRouteMetricsService;
use App\Service\DriverRealtimePublisher;
use App\Service\GoogleMapsService;
use App\Service\RouteFinishService;
use App\Util\AddressFormatter;
use App\Util\BusinessTime;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/driver/routes')]
#[IsGranted('ROLE_COURIER')]
class DriverRouteController extends AbstractController
{
    public function __construct(
        private readonly DeliveryRouteRepository $routes,
        private readonly DeliveryProofService $proofService,
        private readonly DeliveryAnnouncementMailer $announcementMailer,
        private readonly DeliveryNotificationMailer $notificationMailer,
        private readonly DeliveryRouteMetricsService $metrics,
        private readonly GoogleMapsService $googleMaps,
        private readonly DriverRealtimePublisher $realtime,
        private readonly RouteFinishService $routeFinish,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('', name: 'api_driver_routes_list', methods: ['GET'])]
    public function list(#[CurrentUser] User $user): JsonResponse
    {
        $courier = $this->requireCourier($user);
        if ($courier instanceof JsonResponse) {
            return $courier;
        }

        $items = array_map(
            static fn (DeliveryRoute $route): array => $route->toListArray(),
            $this->routes->findAssignedToCourierFromCurrentWeek($courier),
        );

        return $this->json(['routes' => $items]);
    }

    #[Route('/{id}', name: 'api_driver_routes_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id, #[CurrentUser] User $user): JsonResponse
    {
        $courier = $this->requireCourier($user);
        if ($courier instanceof JsonResponse) {
            return $courier;
        }

        $route = $this->routes->findOneAssignedToCourier($id, $courier);
        if (!$route instanceof DeliveryRoute) {
            return $this->json(['error' => 'Route not found'], Response::HTTP_NOT_FOUND);
        }

        if ($route->captureMissingAnnouncementContexts()) {
            $this->em->flush();
        }

        return $this->json(['route' => $route->toArray()]);
    }

    #[Route('/{id}/start', name: 'api_driver_routes_start', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function start(int $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        try {
            $courier = $this->requireCourier($user);
            if ($courier instanceof JsonResponse) {
                return $courier;
            }

            $route = $this->routes->findOneAssignedToCourier($id, $courier);
            if (!$route instanceof DeliveryRoute) {
                return $this->json(['error' => 'Route not found'], Response::HTTP_NOT_FOUND);
            }

            if ($route->isCompleted()) {
                return $this->json(['error' => 'Route is already completed'], Response::HTTP_CONFLICT);
            }

            if ($route->isStarted()) {
                return $this->json(['error' => 'Route is already started'], Response::HTTP_CONFLICT);
            }

            $this->assertRouteDueOrOverdue($route);
            $route->captureMissingAnnouncementContexts();

            $payload = $this->readJsonPayload($request);

            if (RouteOriginType::CourierLocation === $route->getOriginType()) {
                $lat = $this->parseCoordinate($payload['lat'] ?? null, 'lat');
                if ($lat instanceof JsonResponse) {
                    return $lat;
                }
                $lng = $this->parseCoordinate($payload['lng'] ?? null, 'lng');
                if ($lng instanceof JsonResponse) {
                    return $lng;
                }

                $route->setStartCoordinates($lat, $lng);
                if ($this->googleMaps->isConfigured()) {
                    $this->metrics->rebuild($route);
                }
            }

            $route->setStartedAt(new \DateTimeImmutable());
            $this->em->flush();
            $this->realtime->publishRouteStarted($route);

            return $this->json(['route' => $route->toArray()]);
        } catch (HttpExceptionInterface $e) {
            return $this->json(['error' => $e->getMessage()], $e->getStatusCode());
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }
    }

    #[Route('/{id}/finish', name: 'api_driver_routes_finish', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function finish(int $id, #[CurrentUser] User $user): JsonResponse
    {
        try {
            $courier = $this->requireCourier($user);
            if ($courier instanceof JsonResponse) {
                return $courier;
            }

            $route = $this->routes->findOneAssignedToCourier($id, $courier);
            if (!$route instanceof DeliveryRoute) {
                return $this->json(['error' => 'Route not found'], Response::HTTP_NOT_FOUND);
            }

            $this->assertRouteDueOrOverdue($route);
            $this->routeFinish->finish($route);

            return $this->json(['route' => $route->toArray()]);
        } catch (HttpExceptionInterface $e) {
            return $this->json(['error' => $e->getMessage()], $e->getStatusCode());
        } catch (\Throwable $e) {
            return $this->json(
                ['error' => 'Could not finish route: '.$e->getMessage()],
                Response::HTTP_INTERNAL_SERVER_ERROR,
            );
        }
    }

    #[Route('/{id}/continue', name: 'api_driver_routes_continue', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function continueRoute(int $id, #[CurrentUser] User $user): JsonResponse
    {
        try {
            $courier = $this->requireCourier($user);
            if ($courier instanceof JsonResponse) {
                return $courier;
            }

            $route = $this->routes->findOneAssignedToCourier($id, $courier);
            if (!$route instanceof DeliveryRoute) {
                return $this->json(['error' => 'Route not found'], Response::HTTP_NOT_FOUND);
            }

            // Reopen is for the current working day; unfinished past routes stay open as-is.
            $this->assertRouteScheduledForToday($route);
            $this->routeFinish->continueRoute($route);

            return $this->json(['route' => $route->toArray()]);
        } catch (HttpExceptionInterface $e) {
            return $this->json(['error' => $e->getMessage()], $e->getStatusCode());
        }
    }

    #[Route(
        '/{routeId}/orders/{orderId}/arrival',
        name: 'api_driver_order_adjust_arrival',
        methods: ['POST'],
        requirements: ['routeId' => '\d+', 'orderId' => '\d+'],
    )]
    public function adjustArrival(
        int $routeId,
        int $orderId,
        Request $request,
        #[CurrentUser] User $user,
    ): JsonResponse {
        try {
            $courier = $this->requireCourier($user);
            if ($courier instanceof JsonResponse) {
                return $courier;
            }

            $order = $this->findAssignedOrder($routeId, $orderId, $courier);
            if ($order instanceof JsonResponse) {
                return $order;
            }

            $route = $order->getRoute();
            if (!$route instanceof DeliveryRoute) {
                return $this->json(['error' => 'Route not found'], Response::HTTP_NOT_FOUND);
            }

            $this->assertRouteStarted($route);

            $nextPending = $this->findNextPendingOrder($route);
            if (!$nextPending instanceof DeliveryOrder || $nextPending->getId() !== $order->getId()) {
                return $this->json(
                    ['error' => 'Only the next pending stop arrival can be adjusted'],
                    Response::HTTP_CONFLICT,
                );
            }

            $payload = $this->readJsonPayload($request);
            $arrivalRaw = $payload['arrivalTime'] ?? null;
            if (!\is_string($arrivalRaw) || 1 !== preg_match('/^\d{1,2}:\d{2}$/', trim($arrivalRaw))) {
                return $this->json(
                    ['error' => 'arrivalTime is required in HH:mm format'],
                    Response::HTTP_BAD_REQUEST,
                );
            }

            $targetSeconds = $this->clockTimeToSeconds(trim($arrivalRaw));
            if (null === $targetSeconds) {
                return $this->json(['error' => 'arrivalTime is invalid'], Response::HTTP_BAD_REQUEST);
            }

            $currentArrival = $route->computeArrivalTimes()[$order->getId()] ?? null;
            if (!\is_string($currentArrival) || '' === $currentArrival) {
                return $this->json(
                    ['error' => 'Current arrival time is not available'],
                    Response::HTTP_CONFLICT,
                );
            }

            $currentSeconds = $this->clockTimeToSeconds($currentArrival);
            if (null === $currentSeconds) {
                return $this->json(
                    ['error' => 'Current arrival time is not available'],
                    Response::HTTP_CONFLICT,
                );
            }

            // Allow schedules that cross midnight: if target looks earlier, treat as next day.
            if ($targetSeconds < $currentSeconds) {
                $targetSeconds += 86400;
            }

            $deltaMinutes = intdiv($targetSeconds - $currentSeconds, 60);
            if ($deltaMinutes < 1) {
                return $this->json(
                    ['error' => 'arrivalTime must be later than the current planned arrival'],
                    Response::HTTP_BAD_REQUEST,
                );
            }

            if ($deltaMinutes > 180) {
                return $this->json(
                    ['error' => 'arrivalTime increase must be at most 180 minutes'],
                    Response::HTTP_BAD_REQUEST,
                );
            }

            $previousArrivals = $route->computeArrivalTimes();
            $route->captureMissingAnnouncementContexts();
            $order->addArrivalDelayMinutes($deltaMinutes);
            $route->addDelayMinutes($deltaMinutes);
            $this->em->flush();
            $this->realtime->publishRouteDelayed($route);

            return $this->json([
                'route' => $route->toArray(),
                'delayNotify' => $this->buildDelayNotifyPayload($route, $previousArrivals, $deltaMinutes),
            ]);
        } catch (HttpExceptionInterface $e) {
            return $this->json(['error' => $e->getMessage()], $e->getStatusCode());
        }
    }

    #[Route(
        '/{routeId}/orders/{orderId}/complete',
        name: 'api_driver_order_complete',
        methods: ['POST'],
        requirements: ['routeId' => '\d+', 'orderId' => '\d+'],
    )]
    public function complete(
        int $routeId,
        int $orderId,
        Request $request,
        #[CurrentUser] User $user,
    ): JsonResponse {
        try {
            $courier = $this->requireCourier($user);
            if ($courier instanceof JsonResponse) {
                return $courier;
            }

            $order = $this->findAssignedOrder($routeId, $orderId, $courier);
            if ($order instanceof JsonResponse) {
                return $order;
            }

            $this->assertRouteStarted($order->getRoute());

            $methodRaw = $request->request->get('deliveryMethod');
            if (!\is_string($methodRaw) || '' === $methodRaw) {
                return $this->json([
                    'error' => 'deliveryMethod is required (personal, left_on_site, neighbor, or partial)',
                ], Response::HTTP_BAD_REQUEST);
            }

            $deliveryMethod = DeliveryMethod::tryFrom($methodRaw);
            if (!$deliveryMethod instanceof DeliveryMethod || !$deliveryMethod->isDeliveredOutcome()) {
                return $this->json([
                    'error' => 'deliveryMethod must be personal, left_on_site, neighbor, or partial',
                ], Response::HTTP_BAD_REQUEST);
            }

            $proofTypeRaw = $request->request->get('proofType');
            if (!\is_string($proofTypeRaw) || '' === $proofTypeRaw) {
                return $this->json(['error' => 'proofType is required (photo or signature)'], Response::HTTP_BAD_REQUEST);
            }

            $proofType = DeliveryProofType::tryFrom($proofTypeRaw);
            if (!$proofType instanceof DeliveryProofType) {
                return $this->json(['error' => 'proofType must be photo or signature'], Response::HTTP_BAD_REQUEST);
            }

            $file = $request->files->get('file');
            if (!$file) {
                return $this->json(['error' => 'Proof file is required (field name: file)'], Response::HTTP_BAD_REQUEST);
            }

            if (!$file->isValid()) {
                return $this->json([
                    'error' => sprintf('Proof upload failed: %s', $file->getErrorMessage()),
                ], Response::HTTP_BAD_REQUEST);
            }

            $deliveredIndexes = $this->parseDeliveredProductIndexes($request);
            if ($deliveredIndexes instanceof JsonResponse) {
                return $deliveredIndexes;
            }

            $courierComment = $this->parseCourierComment($request->request->get('courierComment'));
            $neighborName = $this->parseNeighborName($request->request->get('neighborName'));
            $neighborHouseNumber = $this->parseNeighborName(
                $request->request->get('neighborHouseNumber'),
            );

            $updated = $this->proofService->completeWithProof(
                $order,
                $deliveryMethod,
                $proofType,
                $file,
                $deliveredIndexes,
                $courierComment,
                $neighborName,
                $neighborHouseNumber,
            );

            $this->maybeSendOutcomeNotification($updated);
            $this->finishRouteIfAllStopsDone($updated->getRoute());

            return $this->json($this->orderMutationResponse($updated));
        } catch (HttpExceptionInterface $e) {
            return $this->json(['error' => $e->getMessage()], $e->getStatusCode());
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }
    }

    #[Route(
        '/{routeId}/orders/{orderId}/refuse',
        name: 'api_driver_order_refuse',
        methods: ['POST'],
        requirements: ['routeId' => '\d+', 'orderId' => '\d+'],
    )]
    public function refuse(
        int $routeId,
        int $orderId,
        Request $request,
        #[CurrentUser] User $user,
    ): JsonResponse {
        try {
            $courier = $this->requireCourier($user);
            if ($courier instanceof JsonResponse) {
                return $courier;
            }

            $order = $this->findAssignedOrder($routeId, $orderId, $courier);
            if ($order instanceof JsonResponse) {
                return $order;
            }

            $this->assertRouteStarted($order->getRoute());

            $payload = $this->readJsonPayload($request);
            $courierComment = $this->parseCourierComment($payload['courierComment'] ?? null);

            $updated = $this->proofService->refuse($order, $courierComment);
            $this->finishRouteIfAllStopsDone($updated->getRoute());

            return $this->json($this->orderMutationResponse($updated));
        } catch (HttpExceptionInterface $e) {
            return $this->json(['error' => $e->getMessage()], $e->getStatusCode());
        }
    }

    /**
     * Save courier comment without completing or refusing the stop.
     */
    #[Route(
        '/{routeId}/orders/{orderId}/courier-comment',
        name: 'api_driver_order_courier_comment',
        methods: ['POST'],
        requirements: ['routeId' => '\d+', 'orderId' => '\d+'],
    )]
    public function saveCourierComment(
        int $routeId,
        int $orderId,
        Request $request,
        #[CurrentUser] User $user,
    ): JsonResponse {
        try {
            $courier = $this->requireCourier($user);
            if ($courier instanceof JsonResponse) {
                return $courier;
            }

            $order = $this->findAssignedOrder($routeId, $orderId, $courier);
            if ($order instanceof JsonResponse) {
                return $order;
            }

            $this->assertRouteStarted($order->getRoute());

            if ($order->getStatus()->isFinal()) {
                throw new ConflictHttpException('Order is already completed');
            }

            $payload = $this->readJsonPayload($request);
            if (\array_key_exists('courierComments', $payload)) {
                $comments = $payload['courierComments'];
                if (!\is_array($comments)) {
                    throw new BadRequestHttpException('courierComments must be an array');
                }
                $order->setCourierComments($comments);
            } else {
                // Backward-compatible single-string replace.
                $courierComment = $this->parseCourierComment($payload['courierComment'] ?? null);
                $order->setCourierComments(
                    null === $courierComment
                        ? []
                        : [['id' => DeliveryOrder::newCommentId(), 'text' => $courierComment]],
                );
            }
            $this->em->flush();
            $this->realtime->publishOrderUpdated($order);

            return $this->json($this->orderMutationResponse($order));
        } catch (HttpExceptionInterface $e) {
            return $this->json(['error' => $e->getMessage()], $e->getStatusCode());
        }
    }

    /**
     * Send Lieferankündigung for one stop (manual, from driver app).
     */
    #[Route(
        '/{routeId}/orders/{orderId}/send-announcement',
        name: 'api_driver_order_send_announcement',
        methods: ['POST'],
        requirements: ['routeId' => '\d+', 'orderId' => '\d+'],
    )]
    public function sendAnnouncement(
        int $routeId,
        int $orderId,
        #[CurrentUser] User $user,
    ): JsonResponse {
        try {
            $courier = $this->requireCourier($user);
            if ($courier instanceof JsonResponse) {
                return $courier;
            }

            $order = $this->findAssignedOrder($routeId, $orderId, $courier);
            if ($order instanceof JsonResponse) {
                return $order;
            }

            try {
                $this->announcementMailer->sendForOrder($order, true);
            } catch (HttpExceptionInterface $e) {
                return $this->json(
                    ['error' => $e->getMessage()] + $this->orderMutationResponse($order),
                    $e->getStatusCode(),
                );
            }

            return $this->json($this->orderMutationResponse($order));
        } catch (HttpExceptionInterface $e) {
            return $this->json(['error' => $e->getMessage()], $e->getStatusCode());
        }
    }

    /**
     * Send Verspätung notices to clients who already received Lieferankündigung.
     */
    #[Route(
        '/{id}/delay-notifications',
        name: 'api_driver_routes_delay_notifications',
        methods: ['POST'],
        requirements: ['id' => '\d+'],
    )]
    public function sendDelayNotifications(int $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        try {
            $courier = $this->requireCourier($user);
            if ($courier instanceof JsonResponse) {
                return $courier;
            }

            $route = $this->routes->findOneAssignedToCourier($id, $courier);
            if (!$route instanceof DeliveryRoute) {
                return $this->json(['error' => 'Route not found'], Response::HTTP_NOT_FOUND);
            }

            $payload = $this->readJsonPayload($request);
            $delayMinutes = $payload['delayMinutes'] ?? null;
            if (!\is_int($delayMinutes) && !(\is_string($delayMinutes) && ctype_digit($delayMinutes))) {
                return $this->json(['error' => 'delayMinutes is required'], Response::HTTP_BAD_REQUEST);
            }
            $delayMinutes = (int) $delayMinutes;
            if ($delayMinutes < 1 || $delayMinutes > 180) {
                return $this->json(
                    ['error' => 'delayMinutes must be between 1 and 180'],
                    Response::HTTP_BAD_REQUEST,
                );
            }

            $orderIdsRaw = $payload['orderIds'] ?? null;
            if (!\is_array($orderIdsRaw) || [] === $orderIdsRaw) {
                return $this->json(['error' => 'orderIds must be a non-empty array'], Response::HTTP_BAD_REQUEST);
            }

            $ordersById = [];
            foreach ($route->getOrders() as $order) {
                if (null !== $order->getId()) {
                    $ordersById[$order->getId()] = $order;
                }
            }

            $results = [];
            foreach ($orderIdsRaw as $index => $orderIdRaw) {
                $orderId = filter_var($orderIdRaw, \FILTER_VALIDATE_INT);
                if (false === $orderId) {
                    return $this->json(
                        ['error' => sprintf('orderIds[%s] must be an integer', $index)],
                        Response::HTTP_BAD_REQUEST,
                    );
                }
                $order = $ordersById[$orderId] ?? null;
                if (!$order instanceof DeliveryOrder) {
                    return $this->json(
                        ['error' => sprintf('Order %d not found on this route', $orderId)],
                        Response::HTTP_NOT_FOUND,
                    );
                }

                $sendResult = $this->notificationMailer->sendDelayForOrder($order, $delayMinutes, true);
                $results[] = [
                    'orderId' => $orderId,
                    'status' => $sendResult['status'],
                    'to' => $sendResult['to'] ?? null,
                ];
            }

            return $this->json([
                'route' => $route->toArray(),
                'results' => $results,
            ]);
        } catch (HttpExceptionInterface $e) {
            return $this->json(['error' => $e->getMessage()], $e->getStatusCode());
        }
    }

    /**
     * Send Lieferankündigung emails to selected pending stops that have not
     * received a current announcement yet (manual fallback when cron did not run).
     */
    #[Route(
        '/{id}/announcements',
        name: 'api_driver_routes_announcements',
        methods: ['POST'],
        requirements: ['id' => '\d+'],
    )]
    public function sendAnnouncements(int $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        try {
            $courier = $this->requireCourier($user);
            if ($courier instanceof JsonResponse) {
                return $courier;
            }

            $route = $this->routes->findOneAssignedToCourier($id, $courier);
            if (!$route instanceof DeliveryRoute) {
                return $this->json(['error' => 'Route not found'], Response::HTTP_NOT_FOUND);
            }

            if ($route->isCompleted()) {
                return $this->json(['error' => 'Route is already completed'], Response::HTTP_CONFLICT);
            }

            $payload = $this->readJsonPayload($request);
            $orderIdsRaw = $payload['orderIds'] ?? null;
            if (!\is_array($orderIdsRaw) || [] === $orderIdsRaw) {
                return $this->json(['error' => 'orderIds must be a non-empty array'], Response::HTTP_BAD_REQUEST);
            }

            $ordersById = [];
            foreach ($route->getOrders() as $order) {
                if (null !== $order->getId()) {
                    $ordersById[$order->getId()] = $order;
                }
            }

            $route->captureMissingAnnouncementContexts();

            $results = [];
            foreach ($orderIdsRaw as $index => $orderIdRaw) {
                $orderId = filter_var($orderIdRaw, \FILTER_VALIDATE_INT);
                if (false === $orderId) {
                    return $this->json(
                        ['error' => sprintf('orderIds[%s] must be an integer', $index)],
                        Response::HTTP_BAD_REQUEST,
                    );
                }
                $order = $ordersById[$orderId] ?? null;
                if (!$order instanceof DeliveryOrder) {
                    return $this->json(
                        ['error' => sprintf('Order %d not found on this route', $orderId)],
                        Response::HTTP_NOT_FOUND,
                    );
                }

                if ($order->getStatus()->isFinal()) {
                    $results[] = [
                        'orderId' => $orderId,
                        'status' => 'skipped',
                        'to' => null,
                        'reason' => 'Order is already finished',
                    ];
                    continue;
                }

                $sendResult = $this->announcementMailer->sendForOrder($order, false);
                $results[] = [
                    'orderId' => $orderId,
                    'status' => $sendResult['status'],
                    'to' => $sendResult['to'] ?? null,
                    'reason' => $sendResult['reason'] ?? null,
                ];
            }

            $sentCount = 0;
            $failedCount = 0;
            foreach ($results as $result) {
                if ('sent' === $result['status']) {
                    ++$sentCount;
                } elseif ('failed' === $result['status']) {
                    ++$failedCount;
                }
            }

            if (0 === $sentCount) {
                $reason = $results[0]['reason'] ?? 'Could not send delivery announcements';

                return $this->json(
                    [
                        'error' => \is_string($reason) && '' !== $reason
                            ? $reason
                            : 'Could not send delivery announcements',
                        'route' => $route->toArray(),
                        'results' => $results,
                    ],
                    $failedCount > 0 ? Response::HTTP_BAD_REQUEST : Response::HTTP_CONFLICT,
                );
            }

            return $this->json([
                'route' => $route->toArray(),
                'results' => $results,
            ]);
        } catch (HttpExceptionInterface $e) {
            return $this->json(['error' => $e->getMessage()], $e->getStatusCode());
        }
    }

    #[Route(
        '/{routeId}/orders/{orderId}/proof',
        name: 'api_driver_order_proof',
        methods: ['GET'],
        requirements: ['routeId' => '\d+', 'orderId' => '\d+'],
    )]
    public function proof(
        int $routeId,
        int $orderId,
        #[CurrentUser] User $user,
    ): Response {
        $courier = $this->requireCourier($user);
        if ($courier instanceof JsonResponse) {
            return $courier;
        }

        $order = $this->findAssignedOrder($routeId, $orderId, $courier);
        if ($order instanceof JsonResponse) {
            return $order;
        }

        $path = $this->proofService->absoluteProofPath($order);
        if (null === $path) {
            return $this->json(['error' => 'Proof not found'], Response::HTTP_NOT_FOUND);
        }

        $response = new BinaryFileResponse($path);
        $response->headers->set('Content-Type', $order->getProofMime() ?: 'application/octet-stream');
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, basename($path));

        return $response;
    }

    private function parseCourierComment(mixed $raw): ?string
    {
        if (null === $raw) {
            return null;
        }

        if (!\is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        return '' === $trimmed ? null : $trimmed;
    }

    private function parseNeighborName(mixed $raw): ?string
    {
        if (null === $raw || !\is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        return '' === $trimmed ? null : $trimmed;
    }

    /**
     * Auto-notify customer after neighbor / left_on_site completion.
     * Recipient comes from settings (test address by default, or client email).
     * Failures are swallowed so the driver completion is not blocked.
     */
    private function maybeSendOutcomeNotification(DeliveryOrder $order): void
    {
        $method = $order->getDeliveryMethod();
        if (DeliveryMethod::LeftOnSite !== $method && DeliveryMethod::Neighbor !== $method) {
            return;
        }

        try {
            $this->notificationMailer->sendAfterDelivery($order);
        } catch (\Throwable) {
            // Best-effort: keep delivery completed even if mail fails.
        }
    }

    /**
     * @return list<int>|null|JsonResponse null means "all products" (legacy clients)
     */
    private function parseDeliveredProductIndexes(Request $request): array|JsonResponse|null
    {
        if (!$request->request->has('deliveredProductIndexes')) {
            return null;
        }

        $raw = $request->request->get('deliveredProductIndexes');

        if (\is_string($raw)) {
            $trimmed = trim($raw);
            if ('' === $trimmed) {
                return [];
            }
            try {
                $decoded = json_decode($trimmed, true, 512, \JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return $this->json(
                    ['error' => 'deliveredProductIndexes must be a JSON array of integers'],
                    Response::HTTP_BAD_REQUEST,
                );
            }
            $raw = $decoded;
        }

        if (!\is_array($raw)) {
            return $this->json(
                ['error' => 'deliveredProductIndexes must be a JSON array of integers'],
                Response::HTTP_BAD_REQUEST,
            );
        }

        $indexes = [];
        foreach ($raw as $item) {
            if (!\is_int($item) && !(\is_string($item) && ctype_digit($item))) {
                return $this->json(
                    ['error' => 'deliveredProductIndexes must be a JSON array of integers'],
                    Response::HTTP_BAD_REQUEST,
                );
            }
            $indexes[] = (int) $item;
        }

        return $indexes;
    }

    private function findAssignedOrder(int $routeId, int $orderId, Courier $courier): DeliveryOrder|JsonResponse
    {
        $route = $this->routes->findOneAssignedToCourier($routeId, $courier);
        if (!$route instanceof DeliveryRoute) {
            return $this->json(['error' => 'Route not found'], Response::HTTP_NOT_FOUND);
        }

        foreach ($route->getOrders() as $order) {
            if ($order->getId() === $orderId) {
                return $order;
            }
        }

        return $this->json(['error' => 'Order not found'], Response::HTTP_NOT_FOUND);
    }

    private function findNextPendingOrder(DeliveryRoute $route): ?DeliveryOrder
    {
        foreach ($route->getOrders() as $order) {
            if (!$order->getStatus()->isFinal()) {
                return $order;
            }
        }

        return null;
    }

    private function clockTimeToSeconds(string $clock): ?int
    {
        if (1 !== preg_match('/^(\d{1,2}):(\d{2})$/', $clock, $matches)) {
            return null;
        }

        $hours = (int) $matches[1];
        $minutes = (int) $matches[2];
        if ($hours > 23 || $minutes > 59) {
            return null;
        }

        return ($hours * 3600) + ($minutes * 60);
    }

    private function assertRouteStarted(?DeliveryRoute $route): void
    {
        if (!$route instanceof DeliveryRoute || !$route->isStarted()) {
            throw new ConflictHttpException('Route must be started before this action');
        }

        if ($route->isCompleted()) {
            throw new ConflictHttpException('Route is already completed');
        }

        $this->assertRouteDueOrOverdue($route);
    }

    /**
     * Driver work is allowed on today's route and on unfinished routes from earlier days.
     */
    private function assertRouteDueOrOverdue(DeliveryRoute $route): void
    {
        $scheduled = $route->getScheduledDate();
        $today = BusinessTime::todayKey();

        if (null === $scheduled || $scheduled->format('Y-m-d') > $today) {
            throw new ConflictHttpException('Actions are only allowed on due or overdue routes');
        }
    }

    private function assertRouteScheduledForToday(DeliveryRoute $route): void
    {
        $scheduled = $route->getScheduledDate();
        $today = BusinessTime::todayKey();

        if (null === $scheduled || $scheduled->format('Y-m-d') !== $today) {
            throw new ConflictHttpException('Actions are only allowed on today\'s route');
        }
    }

    private function finishRouteIfAllStopsDone(?DeliveryRoute $route): void
    {
        if (!$route instanceof DeliveryRoute) {
            return;
        }

        if (!$route->isStarted() || $route->isCompleted() || !$route->areAllOrdersFinal()) {
            return;
        }

        $this->routeFinish->finish($route);
    }

    /**
     * @return array{order: array<string, mixed>, route: array<string, mixed>}
     */
    private function orderMutationResponse(DeliveryOrder $order): array
    {
        $route = $order->getRoute();
        $arrivalTime = null;
        if ($route instanceof DeliveryRoute) {
            $arrivalTime = $route->computeArrivalTimes()[$order->getId()] ?? null;
        }

        return [
            'order' => $order->toArray($arrivalTime),
            'route' => $route instanceof DeliveryRoute ? $route->toArray() : [],
        ];
    }

    /**
     * Pending stops that already got Lieferankündigung and whose ETA moved later.
     *
     * @param array<int, string|null> $previousArrivals
     *
     * @return array{
     *     delayMinutes: int,
     *     orders: list<array{
     *         id: int,
     *         position: int,
     *         clientName: string,
     *         email: string,
     *         address: string,
     *         arrivalTime: string|null
     *     }>
     * }|null
     */
    private function buildDelayNotifyPayload(
        DeliveryRoute $route,
        array $previousArrivals,
        int $delayMinutes,
    ): ?array {
        if ($delayMinutes < 1) {
            return null;
        }

        $nextArrivals = $route->computeArrivalTimes();
        $orders = [];
        foreach ($route->getOrders() as $order) {
            $orderId = $order->getId();
            if (null === $orderId || $order->getStatus()->isFinal()) {
                continue;
            }
            if (null === $order->getAnnouncementEmailSentAt()) {
                continue;
            }
            $email = trim((string) $order->getEmail());
            if ('' === $email || !filter_var($email, \FILTER_VALIDATE_EMAIL)) {
                continue;
            }

            $before = $previousArrivals[$orderId] ?? null;
            $after = $nextArrivals[$orderId] ?? null;
            if (!\is_string($before) || !\is_string($after) || $before === $after) {
                continue;
            }

            $address = AddressFormatter::withoutCountry(
                $order->getFormattedAddress() ?? $order->getAddress(),
            ) ?? $order->getAddress();

            $orders[] = [
                'id' => $orderId,
                'position' => $order->getPosition(),
                'clientName' => (string) $order->getClientName(),
                'email' => $email,
                'address' => $address,
                'arrivalTime' => $after,
            ];
        }

        if ([] === $orders) {
            return null;
        }

        return [
            'delayMinutes' => $delayMinutes,
            'orders' => $orders,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function readJsonPayload(Request $request): array
    {
        $content = $request->getContent();
        if ('' === $content) {
            return [];
        }

        try {
            $decoded = $request->toArray();
        } catch (\Throwable) {
            return [];
        }

        return \is_array($decoded) ? $decoded : [];
    }

    private function parseCoordinate(mixed $value, string $field): float|JsonResponse
    {
        if (\is_int($value) || \is_float($value)) {
            $number = (float) $value;
        } elseif (\is_string($value) && is_numeric($value)) {
            $number = (float) $value;
        } else {
            return $this->json(
                ['error' => sprintf('%s is required and must be a number', $field)],
                Response::HTTP_BAD_REQUEST,
            );
        }

        if ('lat' === $field && ($number < -90.0 || $number > 90.0)) {
            return $this->json(['error' => 'lat must be between -90 and 90'], Response::HTTP_BAD_REQUEST);
        }

        if ('lng' === $field && ($number < -180.0 || $number > 180.0)) {
            return $this->json(['error' => 'lng must be between -180 and 180'], Response::HTTP_BAD_REQUEST);
        }

        return $number;
    }

    private function requireCourier(User $user): Courier|JsonResponse
    {
        $courier = $user->getCourier();
        if (!$courier instanceof Courier) {
            return $this->json(['error' => 'Courier profile not found'], Response::HTTP_FORBIDDEN);
        }

        return $courier;
    }
}
