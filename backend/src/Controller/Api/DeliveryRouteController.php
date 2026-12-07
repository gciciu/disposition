<?php

namespace App\Controller\Api;

use App\Entity\Courier;
use App\Entity\DeliveryOrder;
use App\Entity\DeliveryRoute;
use App\Enum\ReturnDestination;
use App\Enum\RouteOriginType;
use App\Repository\CourierRepository;
use App\Repository\DeliveryRouteRepository;
use App\Repository\WarehouseRepository;
use App\Service\DeliveryAnnouncementMailer;
use App\Service\DeliveryConfirmationPdfService;
use App\Service\DeliveryProofService;
use App\Service\DeliveryRouteMetricsService;
use App\Service\DriverRealtimePublisher;
use App\Service\GoogleMapsService;
use App\Service\RouteCodeNameBuilder;
use App\Service\RouteCompletionPdfService;
use App\Service\RouteFinishService;
use App\Service\RoutePdfImportService;
use App\Service\RouteWeekListBuilder;
use App\Util\BusinessTime;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/admin/routes')]
#[IsGranted('ROLE_ADMIN')]
class DeliveryRouteController extends AbstractController
{
    public function __construct(
        private readonly DeliveryRouteRepository $routes,
        private readonly CourierRepository $couriers,
        private readonly WarehouseRepository $warehouses,
        private readonly RoutePdfImportService $importer,
        private readonly RouteCodeNameBuilder $routeCodeNameBuilder,
        private readonly RouteCompletionPdfService $completionPdf,
        private readonly DeliveryConfirmationPdfService $confirmationPdf,
        private readonly DeliveryAnnouncementMailer $announcementMailer,
        private readonly RouteFinishService $routeFinish,
        private readonly GoogleMapsService $googleMaps,
        private readonly DeliveryRouteMetricsService $metrics,
        private readonly DeliveryProofService $proofService,
        private readonly RouteWeekListBuilder $weekListBuilder,
        private readonly DriverRealtimePublisher $realtime,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('', name: 'api_admin_routes_list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return $this->json($this->weekListBuilder->build());
    }

    #[Route('/import', name: 'api_admin_routes_import', methods: ['POST'])]
    public function import(Request $request): JsonResponse
    {
        // Geocoding every stop + Directions can exceed the default 30s web limit.
        if (\function_exists('set_time_limit')) {
            @set_time_limit(300);
        }

        if (!$this->googleMaps->isConfigured()) {
            return $this->json([
                'error' => 'GOOGLE_MAPS_API_KEY is not configured',
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $file = $request->files->get('file');
        if (!$file) {
            return $this->json(['error' => 'PDF file is required (field name: file)'], Response::HTTP_BAD_REQUEST);
        }

        $mime = (string) $file->getMimeType();
        $original = strtolower((string) $file->getClientOriginalName());
        $isPdf = str_ends_with($original, '.pdf')
            || \in_array($mime, ['application/pdf', 'application/x-pdf'], true);

        if (!$isPdf) {
            return $this->json(['error' => 'Only PDF files are supported'], Response::HTTP_BAD_REQUEST);
        }

        $courierResult = $this->resolveCourier($request->request->get('courierId'));
        if ($courierResult instanceof JsonResponse) {
            return $courierResult;
        }
        if (!$courierResult instanceof Courier) {
            return $this->json(['error' => 'courierId is required'], Response::HTTP_BAD_REQUEST);
        }

        $scheduledDate = $this->parseScheduledDate($request->request->get('scheduledDate'));
        if ($scheduledDate instanceof JsonResponse) {
            return $scheduledDate;
        }

        $pastOrWeekend = $this->assertImportableDate($scheduledDate);
        if (null !== $pastOrWeekend) {
            return $pastOrWeekend;
        }

        $scheduledStartTime = $this->parseScheduledStartTime($request->request->get('scheduledStartTime'));
        if ($scheduledStartTime instanceof JsonResponse) {
            return $scheduledStartTime;
        }

        $originPayload = [
            'originType' => $request->request->get('originType'),
            'warehouseId' => $request->request->get('warehouseId'),
        ];
        if (!\is_string($originPayload['originType']) || '' === $originPayload['originType']) {
            return $this->json(['error' => 'originType is required'], Response::HTTP_BAD_REQUEST);
        }
        if (!\in_array($originPayload['originType'], [
            RouteOriginType::Warehouse->value,
            RouteOriginType::CourierLocation->value,
        ], true)) {
            return $this->json(['error' => 'originType must be warehouse or courier_location'], Response::HTTP_BAD_REQUEST);
        }

        $replaceExisting = \in_array(
            (string) $request->request->get('replaceExisting', '0'),
            ['1', 'true', 'yes'],
            true,
        );

        $existing = $this->routes->findOneByCourierAndScheduledDate($courierResult, $scheduledDate);
        if ($existing instanceof DeliveryRoute) {
            if ($existing->isStarted()) {
                return $this->json([
                    'error' => 'A started route already exists for this courier on the selected date',
                    'code' => 'ROUTE_STARTED',
                    'route' => $existing->toListArray(),
                ], Response::HTTP_CONFLICT);
            }
            if (!$replaceExisting) {
                return $this->json([
                    'error' => 'A route already exists for this courier on the selected date',
                    'code' => 'ROUTE_EXISTS',
                    'route' => $existing->toListArray(),
                ], Response::HTTP_CONFLICT);
            }
        }

        try {
            $imported = $this->importer->import($file);
        } catch (\RuntimeException $e) {
            if (str_contains($e->getMessage(), 'GOOGLE_MAPS_API_KEY')) {
                return $this->json(['error' => $e->getMessage()], Response::HTTP_SERVICE_UNAVAILABLE);
            }

            return $this->json(['error' => 'Import failed: '.$e->getMessage()], Response::HTTP_BAD_GATEWAY);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\Throwable $e) {
            return $this->json(['error' => 'Import failed: '.$e->getMessage()], Response::HTTP_BAD_GATEWAY);
        }

        $route = $imported['route'];
        $invalidAddresses = $imported['invalidAddresses'];

        $originResult = $this->applyOrigin($route, $originPayload);
        if ($originResult instanceof JsonResponse) {
            return $originResult;
        }

        $route->setCourier($courierResult);
        $route->setScheduledDate($scheduledDate);
        $route->setScheduledStartTime($scheduledStartTime);

        $importSequence = null;
        if ($existing instanceof DeliveryRoute && $replaceExisting) {
            $importSequence = $this->routeCodeNameBuilder->extractSequence($existing->getName());
            // Keep original import time so week Roman order (by createdAt) stays the same.
            $route->setCreatedAt($existing->getCreatedAt());
        }
        if (null === $importSequence) {
            $excludeId = ($existing instanceof DeliveryRoute && $replaceExisting) ? $existing->getId() : null;
            $importSequence = $this->routes->countByCourierInWeek($courierResult, $scheduledDate, $excludeId) + 1;
        }

        $route->setName($this->routeCodeNameBuilder->build(
            (string) $file->getClientOriginalName(),
            $scheduledDate,
            $route->getName(),
            $importSequence,
            $courierResult->getUser()?->getName(),
        ));

        $metricsWarning = null;
        if ($this->googleMaps->isConfigured()) {
            $metricsResult = $this->metrics->rebuild($route);
            if (!$metricsResult['ok'] && 'incomplete_coordinates' !== $metricsResult['code']) {
                return $this->json([
                    'error' => 'Could not calculate travel times between stops: '
                        .($metricsResult['error'] ?? 'Google Directions API is unavailable'),
                    'code' => $metricsResult['code'],
                    'invalidAddresses' => $invalidAddresses,
                ], Response::HTTP_BAD_GATEWAY);
            }
            if (!$metricsResult['ok']) {
                $metricsWarning = $metricsResult['error'];
            }
        }

        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            // Delete the old unstarted route first so the unique (courier, date) slot is free.
            if ($existing instanceof DeliveryRoute && $replaceExisting) {
                $this->em->remove($existing);
                $this->em->flush();
            }

            $this->em->persist($route);
            $this->em->flush();
            $connection->commit();
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            return $this->json([
                'error' => 'Import failed: '.$e->getMessage(),
            ], Response::HTTP_BAD_GATEWAY);
        }

        return $this->json([
            'route' => $route->toArray(),
            'invalidAddresses' => $invalidAddresses,
            'metricsWarning' => $metricsWarning,
        ], Response::HTTP_CREATED);
    }

    #[Route('/{id}', name: 'api_admin_routes_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id): JsonResponse
    {
        $route = $this->routes->find($id);
        if (!$route instanceof DeliveryRoute) {
            return $this->json(['error' => 'Route not found'], Response::HTTP_NOT_FOUND);
        }

        // Read-only: metrics are rebuilt on import / origin update / driver start, not on every GET.
        if ($route->captureMissingAnnouncementContexts()) {
            $this->em->flush();
        }

        return $this->json(['route' => $route->toArray()]);
    }

    /**
     * Manually insert a stop at the given ordinal; existing stops at/after that position shift +1.
     */
    #[Route(
        '/{id}/orders',
        name: 'api_admin_routes_add_order',
        methods: ['POST'],
        requirements: ['id' => '\d+'],
    )]
    public function addOrder(int $id, Request $request): JsonResponse
    {
        $route = $this->routes->find($id);
        if (!$route instanceof DeliveryRoute) {
            return $this->json(['error' => 'Route not found'], Response::HTTP_NOT_FOUND);
        }

        if ($route->isCompleted()) {
            return $this->json([
                'error' => 'Orders cannot be added after the route has completed',
            ], Response::HTTP_CONFLICT);
        }

        if (!$this->googleMaps->isConfigured()) {
            return $this->json([
                'error' => 'GOOGLE_MAPS_API_KEY is not configured',
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $payload = $request->toArray();

        $positionRaw = $payload['position'] ?? null;
        if (!\is_int($positionRaw) && !(\is_string($positionRaw) && ctype_digit($positionRaw))) {
            return $this->json(['error' => 'position is required and must be an integer >= 1'], Response::HTTP_BAD_REQUEST);
        }
        $position = (int) $positionRaw;
        if ($position < 1) {
            return $this->json(['error' => 'position must be an integer >= 1'], Response::HTTP_BAD_REQUEST);
        }

        // Started routes: insert only after the driver's next undelivered stop.
        if ($route->isStarted()) {
            $nextPending = null;
            foreach ($route->getOrders() as $existing) {
                if (!$existing->getStatus()->isFinal()) {
                    $nextPending = $existing;
                    break;
                }
            }
            if (!$nextPending instanceof DeliveryOrder) {
                return $this->json([
                    'error' => 'Orders cannot be added: no undelivered stops remain on this route',
                ], Response::HTTP_CONFLICT);
            }
            $minPosition = $nextPending->getPosition() + 1;
            if ($position < $minPosition) {
                return $this->json([
                    'error' => sprintf(
                        'For a started route, position must be after the next undelivered stop (minimum %d)',
                        $minPosition,
                    ),
                ], Response::HTTP_BAD_REQUEST);
            }
        }

        $clientNameRaw = $payload['clientName'] ?? null;
        if (!\is_string($clientNameRaw) || '' === trim($clientNameRaw)) {
            return $this->json(['error' => 'clientName is required'], Response::HTTP_BAD_REQUEST);
        }
        $clientName = trim($clientNameRaw);

        $phone = null;
        if (\array_key_exists('phone', $payload) && null !== $payload['phone'] && '' !== $payload['phone']) {
            if (!\is_string($payload['phone'])) {
                return $this->json(['error' => 'phone must be a string or null'], Response::HTTP_BAD_REQUEST);
            }
            $phone = trim($payload['phone']);
            if ('' === $phone) {
                $phone = null;
            }
        }

        $email = null;
        if (\array_key_exists('email', $payload) && null !== $payload['email'] && '' !== $payload['email']) {
            if (!\is_string($payload['email'])) {
                return $this->json(['error' => 'email must be a string or null'], Response::HTTP_BAD_REQUEST);
            }
            $email = trim($payload['email']);
            if ('' === $email) {
                $email = null;
            }
        }

        $unloadMinutes = DeliveryOrder::UNLOADING_DURATION_DEFAULT;
        if (\array_key_exists('unloadingDurationMinutes', $payload) && null !== $payload['unloadingDurationMinutes'] && '' !== $payload['unloadingDurationMinutes']) {
            $minutesRaw = $payload['unloadingDurationMinutes'];
            if (!\is_int($minutesRaw) && !(\is_string($minutesRaw) && is_numeric($minutesRaw))) {
                return $this->json([
                    'error' => sprintf(
                        'unloadingDurationMinutes must be an integer between %d and %d',
                        DeliveryOrder::UNLOADING_DURATION_MIN,
                        DeliveryOrder::UNLOADING_DURATION_MAX,
                    ),
                ], Response::HTTP_BAD_REQUEST);
            }
            $unloadMinutes = (int) $minutesRaw;
            if (
                $unloadMinutes < DeliveryOrder::UNLOADING_DURATION_MIN
                || $unloadMinutes > DeliveryOrder::UNLOADING_DURATION_MAX
            ) {
                return $this->json([
                    'error' => sprintf(
                        'unloadingDurationMinutes must be between %d and %d',
                        DeliveryOrder::UNLOADING_DURATION_MIN,
                        DeliveryOrder::UNLOADING_DURATION_MAX,
                    ),
                ], Response::HTTP_BAD_REQUEST);
            }
        }

        $weightKg = null;
        if (\array_key_exists('weightKg', $payload) && null !== $payload['weightKg'] && '' !== $payload['weightKg']) {
            if (!is_numeric($payload['weightKg'])) {
                return $this->json(['error' => 'weightKg must be a number or null'], Response::HTTP_BAD_REQUEST);
            }
            $weightKg = (float) $payload['weightKg'];
            if ($weightKg < 0) {
                return $this->json(['error' => 'weightKg must be >= 0'], Response::HTTP_BAD_REQUEST);
            }
        }

        $products = [];
        if (\array_key_exists('products', $payload) && null !== $payload['products']) {
            if (!\is_array($payload['products'])) {
                return $this->json(['error' => 'products must be an array of strings'], Response::HTTP_BAD_REQUEST);
            }
            foreach ($payload['products'] as $productIndex => $product) {
                if (!\is_string($product)) {
                    return $this->json([
                        'error' => sprintf('products[%s] must be a string', (string) $productIndex),
                    ], Response::HTTP_BAD_REQUEST);
                }
                $trimmed = trim($product);
                if ('' !== $trimmed) {
                    $products[] = $trimmed;
                }
            }
        }

        /** @var list<DeliveryOrder> $shiftedOrders */
        $shiftedOrders = [];
        foreach ($route->getOrders() as $existing) {
            if ($existing->getPosition() >= $position) {
                $existing->setPosition($existing->getPosition() + 1);
                $shiftedOrders[] = $existing;
            }
        }

        $order = (new DeliveryOrder())
            ->setPosition($position)
            ->setClientName($clientName)
            ->setPhone($phone)
            ->setEmail($email)
            ->setUnloadingDurationMinutes($unloadMinutes)
            ->setWeightKg($weightKg)
            ->setProducts($products);

        $addressResult = $this->applyOrderAddress($order, $payload, '0');
        if ($addressResult instanceof JsonResponse) {
            return $addressResult;
        }

        $route->addOrder($order);
        $this->metrics->rebuild($route);
        $this->em->flush();

        foreach ($shiftedOrders as $shifted) {
            $this->realtime->publishOrderUpdated($shifted);
        }
        $this->realtime->publishOrderUpdated($order);

        return $this->json(['route' => $route->toArray()], Response::HTTP_CREATED);
    }

    /**
     * Download the route completion PDF (same layout as the imported route report).
     * Optional query: format=html to preview the Twig markup in a browser.
     */
    #[Route(
        '/{id}/completion-pdf',
        name: 'api_admin_routes_completion_pdf',
        methods: ['GET'],
        requirements: ['id' => '\d+'],
    )]
    public function completionPdf(int $id, Request $request): Response
    {
        $route = $this->routes->find($id);
        if (!$route instanceof DeliveryRoute) {
            return $this->json(['error' => 'Route not found'], Response::HTTP_NOT_FOUND);
        }

        if ('html' === $request->query->get('format')) {
            return new Response(
                $this->completionPdf->generateHtml($route),
                Response::HTTP_OK,
                ['Content-Type' => 'text/html; charset=UTF-8'],
            );
        }

        $filename = $this->completionPdf->suggestedFilename($route);
        $storedPath = $this->routeFinish->absolutePdfPath($route);

        if (null === $storedPath && $route->isCompleted()) {
            $this->routeFinish->ensurePdf($route);
            $storedPath = $this->routeFinish->absolutePdfPath($route);
        }

        if (null !== $storedPath) {
            $response = new BinaryFileResponse($storedPath);
            $response->headers->set('Content-Type', 'application/pdf');
            $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename);

            return $response;
        }

        $pdf = $this->completionPdf->generatePdf($route);
        $response = new Response($pdf, Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
        ]);
        $response->headers->set(
            'Content-Disposition',
            HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename),
        );

        return $response;
    }

    #[Route(
        '/{routeId}/orders/{orderId}/proof',
        name: 'api_admin_order_proof',
        methods: ['GET'],
        requirements: ['routeId' => '\d+', 'orderId' => '\d+'],
    )]
    public function proof(int $routeId, int $orderId): Response
    {
        $route = $this->routes->find($routeId);
        if (!$route instanceof DeliveryRoute) {
            return $this->json(['error' => 'Route not found'], Response::HTTP_NOT_FOUND);
        }

        $order = null;
        foreach ($route->getOrders() as $candidate) {
            if ($candidate->getId() === $orderId) {
                $order = $candidate;
                break;
            }
        }

        if (!$order instanceof DeliveryOrder) {
            return $this->json(['error' => 'Order not found'], Response::HTTP_NOT_FOUND);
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

    /**
     * Download Lieferbestätigung PDF for one stop (photo / left-on-site confirmation).
     * Optional query: format=html to preview Twig markup.
     */
    #[Route(
        '/{routeId}/orders/{orderId}/confirmation-pdf',
        name: 'api_admin_order_confirmation_pdf',
        methods: ['GET'],
        requirements: ['routeId' => '\d+', 'orderId' => '\d+'],
    )]
    public function confirmationPdf(int $routeId, int $orderId, Request $request): Response
    {
        $route = $this->routes->find($routeId);
        if (!$route instanceof DeliveryRoute) {
            return $this->json(['error' => 'Route not found'], Response::HTTP_NOT_FOUND);
        }

        $order = null;
        foreach ($route->getOrders() as $candidate) {
            if ($candidate->getId() === $orderId) {
                $order = $candidate;
                break;
            }
        }

        if (!$order instanceof DeliveryOrder) {
            return $this->json(['error' => 'Order not found'], Response::HTTP_NOT_FOUND);
        }

        if ('html' === $request->query->get('format')) {
            return new Response(
                $this->confirmationPdf->generateHtml($order),
                Response::HTTP_OK,
                ['Content-Type' => 'text/html; charset=UTF-8'],
            );
        }

        $pdf = $this->confirmationPdf->generatePdf($order);
        $filename = $this->confirmationPdf->suggestedFilename($order);

        $response = new Response($pdf, Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
        ]);
        $response->headers->set(
            'Content-Disposition',
            HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename),
        );

        return $response;
    }

    /**
     * Send Lieferankündigung (day-before delivery announcement) for one stop.
     */
    #[Route(
        '/{routeId}/orders/{orderId}/send-announcement',
        name: 'api_admin_order_send_announcement',
        methods: ['POST'],
        requirements: ['routeId' => '\d+', 'orderId' => '\d+'],
    )]
    public function sendAnnouncement(int $routeId, int $orderId): JsonResponse
    {
        $route = $this->routes->find($routeId);
        if (!$route instanceof DeliveryRoute) {
            return $this->json(['error' => 'Route not found'], Response::HTTP_NOT_FOUND);
        }

        $order = null;
        foreach ($route->getOrders() as $candidate) {
            if ($candidate->getId() === $orderId) {
                $order = $candidate;
                break;
            }
        }

        if (!$order instanceof DeliveryOrder) {
            return $this->json(['error' => 'Order not found'], Response::HTTP_NOT_FOUND);
        }

        $arrivalTime = $route->computeArrivalTimes()[$order->getId()] ?? null;

        try {
            $result = $this->announcementMailer->sendForOrder($order, true);
        } catch (HttpExceptionInterface $e) {
            return $this->json([
                'error' => $e->getMessage(),
                'order' => $order->toArray($arrivalTime),
                'route' => $route->toListArray(),
            ], $e->getStatusCode());
        }

        return $this->json([
            'order' => $order->toArray($arrivalTime),
            'route' => $route->toArray(),
            'to' => $result['to'] ?? null,
            'discarded' => $result['discarded'] ?? false,
        ]);
    }

    #[Route('/{id}', name: 'api_admin_routes_update', methods: ['PUT'], requirements: ['id' => '\d+'])]
    public function update(int $id, Request $request): JsonResponse
    {
        $route = $this->routes->find($id);
        if (!$route instanceof DeliveryRoute) {
            return $this->json(['error' => 'Route not found'], Response::HTTP_NOT_FOUND);
        }

        $route->captureMissingAnnouncementContexts();

        $payload = $request->toArray();
        $previousOriginType = $route->getOriginType();
        $previousWarehouseId = $route->getWarehouse()?->getId();
        $previousCourierId = $route->getCourier()?->getId();
        $previousScheduledDate = $route->getScheduledDate()?->format('Y-m-d');
        $previousScheduledStartTime = $route->getScheduledStartTime()?->format('H:i');
        $originChanged = false;

        $nextCourierId = \array_key_exists('courierId', $payload)
            ? $this->normalizeNullableId($payload['courierId'])
            : $previousCourierId;

        $nextScheduledDateRaw = \array_key_exists('scheduledDate', $payload)
            ? $payload['scheduledDate']
            : $previousScheduledDate;
        $nextScheduledStartTimeRaw = \array_key_exists('scheduledStartTime', $payload)
            ? $payload['scheduledStartTime']
            : $previousScheduledStartTime;

        if ($route->isStarted()) {
            $changingCourier = \array_key_exists('courierId', $payload) && $nextCourierId !== $previousCourierId;
            $changingOrigin = (\array_key_exists('originType', $payload) || \array_key_exists('warehouseId', $payload))
                && $this->wouldChangeOrigin($route, $payload);
            $changingDate = \array_key_exists('scheduledDate', $payload)
                && (string) $nextScheduledDateRaw !== (string) $previousScheduledDate;
            $changingTime = \array_key_exists('scheduledStartTime', $payload)
                && $this->normalizeTimeString($nextScheduledStartTimeRaw) !== $previousScheduledStartTime;

            if ($changingCourier || $changingOrigin || $changingDate || $changingTime) {
                return $this->json([
                    'error' => 'Courier, schedule and warehouse cannot be changed after the route has started',
                ], Response::HTTP_CONFLICT);
            }
        }

        $scheduledDate = null;
        if (\array_key_exists('scheduledDate', $payload) || \array_key_exists('courierId', $payload)) {
            if (null === $nextScheduledDateRaw || '' === $nextScheduledDateRaw) {
                return $this->json(['error' => 'scheduledDate is required'], Response::HTTP_BAD_REQUEST);
            }
            $parsedDate = $this->parseScheduledDate($nextScheduledDateRaw);
            if ($parsedDate instanceof JsonResponse) {
                return $parsedDate;
            }
            $scheduledDate = $parsedDate;

            // Allow keeping past date if unchanged; otherwise enforce weekday/not-past
            if ($scheduledDate->format('Y-m-d') !== $previousScheduledDate) {
                $pastOrWeekend = $this->assertImportableDate($scheduledDate);
                if (null !== $pastOrWeekend) {
                    return $pastOrWeekend;
                }
            }
        }

        $scheduledStartTime = null;
        $clearScheduledStartTime = false;
        if (\array_key_exists('scheduledStartTime', $payload)) {
            if (null === $payload['scheduledStartTime'] || '' === $payload['scheduledStartTime']) {
                $clearScheduledStartTime = true;
            } else {
                $parsedTime = $this->parseScheduledStartTime($payload['scheduledStartTime']);
                if ($parsedTime instanceof JsonResponse) {
                    return $parsedTime;
                }
                $scheduledStartTime = $parsedTime;
            }
        }

        if (\array_key_exists('courierId', $payload)) {
            $courierResult = $this->resolveCourier($payload['courierId']);
            if ($courierResult instanceof JsonResponse) {
                return $courierResult;
            }
            if (!$courierResult instanceof Courier) {
                return $this->json(['error' => 'courierId is required'], Response::HTTP_BAD_REQUEST);
            }
            $route->setCourier($courierResult);
        }

        $rebuildName = false;
        if (null !== $scheduledDate) {
            $route->setScheduledDate($scheduledDate);
            if ($scheduledDate->format('Y-m-d') !== $previousScheduledDate) {
                $rebuildName = true;
            }
        }
        if (\array_key_exists('courierId', $payload) && $nextCourierId !== $previousCourierId) {
            $rebuildName = true;
        }
        if ($rebuildName && null !== $route->getScheduledDate() && $route->getCourier() instanceof Courier) {
            $weekChanged = $scheduledDate instanceof \DateTimeImmutable
                && (
                    null === $previousScheduledDate
                    || $this->workWeekStart($scheduledDate)->format('Y-m-d')
                        !== $this->workWeekStart(new \DateTimeImmutable($previousScheduledDate))->format('Y-m-d')
                );
            $courierChanged = \array_key_exists('courierId', $payload) && $nextCourierId !== $previousCourierId;

            // New week/courier → next import slot in that week; same week → keep Roman.
            $importSequence = (!$weekChanged && !$courierChanged)
                ? $this->routeCodeNameBuilder->extractSequence($route->getName())
                : null;
            if (null === $importSequence) {
                $importSequence = $this->routes->countByCourierInWeek(
                    $route->getCourier(),
                    $route->getScheduledDate(),
                    $route->getId(),
                ) + 1;
            }

            $route->setName($this->routeCodeNameBuilder->build(
                (string) ($route->getSourceFilename() ?? ''),
                $route->getScheduledDate(),
                $route->getName(),
                $importSequence,
                $route->getCourier()->getUser()?->getName(),
            ));
        }

        if ($clearScheduledStartTime) {
            $route->setScheduledStartTime(null);
        } elseif (null !== $scheduledStartTime) {
            $route->setScheduledStartTime($scheduledStartTime);
        }

        $effectiveCourier = $route->getCourier();
        $effectiveDate = $route->getScheduledDate();
        if ($effectiveCourier instanceof Courier && null !== $effectiveDate) {
            $conflict = $this->routes->findOneByCourierAndScheduledDate(
                $effectiveCourier,
                $effectiveDate,
                $route->getId(),
            );
            if ($conflict instanceof DeliveryRoute) {
                return $this->json([
                    'error' => 'A route already exists for this courier on the selected date',
                    'code' => 'ROUTE_EXISTS',
                    'route' => $conflict->toListArray(),
                ], Response::HTTP_CONFLICT);
            }
        }

        if (\array_key_exists('originType', $payload) || \array_key_exists('warehouseId', $payload)) {
            $originResult = $this->applyOrigin($route, $payload);
            if ($originResult instanceof JsonResponse) {
                return $originResult;
            }
            $originChanged = $previousOriginType !== $route->getOriginType()
                || $previousWarehouseId !== $route->getWarehouse()?->getId();
        }

        $addressChanged = false;
        /** @var list<DeliveryOrder> $ordersWithRealtimeUpdates */
        $ordersWithRealtimeUpdates = [];
        if (\array_key_exists('orders', $payload)) {
            $ordersResult = $this->applyOrderUpdates($route, $payload['orders']);
            if ($ordersResult instanceof JsonResponse) {
                return $ordersResult;
            }
            $addressChanged = (bool) ($ordersResult['addressChanged'] ?? false);
            $ordersWithRealtimeUpdates = $ordersResult['realtimeUpdatedOrders'] ?? [];
        }

        if (($originChanged || $addressChanged) && $this->googleMaps->isConfigured()) {
            $this->metrics->rebuild($route);
        }

        $this->em->flush();

        foreach ($ordersWithRealtimeUpdates as $updatedOrder) {
            $this->realtime->publishOrderUpdated($updatedOrder);
        }

        return $this->json(['route' => $route->toArray()]);
    }

    /**
     * @param mixed $ordersPayload
     *
     * @return array{addressChanged: bool, realtimeUpdatedOrders: list<DeliveryOrder>}|JsonResponse
     */
    private function applyOrderUpdates(DeliveryRoute $route, mixed $ordersPayload): array|JsonResponse
    {
        if (!\is_array($ordersPayload)) {
            return $this->json(['error' => 'orders must be an array'], Response::HTTP_BAD_REQUEST);
        }

        $ordersById = [];
        foreach ($route->getOrders() as $order) {
            if (null !== $order->getId()) {
                $ordersById[$order->getId()] = $order;
            }
        }

        $addressChanged = false;
        /** @var array<int, DeliveryOrder> $realtimeUpdatedById */
        $realtimeUpdatedById = [];

        foreach ($ordersPayload as $index => $item) {
            if (!\is_array($item)) {
                return $this->json([
                    'error' => sprintf('orders[%s] must be an object', (string) $index),
                ], Response::HTTP_BAD_REQUEST);
            }

            $orderId = $item['id'] ?? null;
            if (!\is_int($orderId) && !(\is_string($orderId) && ctype_digit($orderId))) {
                return $this->json([
                    'error' => sprintf('orders[%s].id is required', (string) $index),
                ], Response::HTTP_BAD_REQUEST);
            }
            $orderId = (int) $orderId;

            $order = $ordersById[$orderId] ?? null;
            if (!$order instanceof DeliveryOrder) {
                return $this->json([
                    'error' => sprintf('Order %d does not belong to this route', $orderId),
                ], Response::HTTP_BAD_REQUEST);
            }

            if (\array_key_exists('unloadingDurationMinutes', $item)) {
                if ($order->getStatus()->isFinal()) {
                    return $this->json([
                        'error' => sprintf(
                            'Cannot change unloading duration for completed order %d',
                            $orderId,
                        ),
                    ], Response::HTTP_CONFLICT);
                }

                $minutes = $item['unloadingDurationMinutes'];
                if (!\is_int($minutes) && !(\is_string($minutes) && is_numeric($minutes))) {
                    return $this->json([
                        'error' => sprintf(
                            'orders[%s].unloadingDurationMinutes must be an integer between %d and %d',
                            (string) $index,
                            DeliveryOrder::UNLOADING_DURATION_MIN,
                            DeliveryOrder::UNLOADING_DURATION_MAX,
                        ),
                    ], Response::HTTP_BAD_REQUEST);
                }
                $minutes = (int) $minutes;
                if (
                    $minutes < DeliveryOrder::UNLOADING_DURATION_MIN
                    || $minutes > DeliveryOrder::UNLOADING_DURATION_MAX
                ) {
                    return $this->json([
                        'error' => sprintf(
                            'unloadingDurationMinutes must be between %d and %d',
                            DeliveryOrder::UNLOADING_DURATION_MIN,
                            DeliveryOrder::UNLOADING_DURATION_MAX,
                        ),
                    ], Response::HTTP_BAD_REQUEST);
                }

                $order->setUnloadingDurationMinutes($minutes);
            }

            if (\array_key_exists('comments', $item)) {
                $commentsResult = $this->normalizeOrderComments($item['comments'], (string) $index);
                if ($commentsResult instanceof JsonResponse) {
                    return $commentsResult;
                }
                $previousComments = $order->getComments();
                $order->setComments($commentsResult);
                if ($previousComments !== $order->getComments()) {
                    $realtimeUpdatedById[$orderId] = $order;
                }
            }

            if (\array_key_exists('address', $item) || \array_key_exists('placeId', $item)) {
                $addressResult = $this->applyOrderAddress($order, $item, (string) $index);
                if ($addressResult instanceof JsonResponse) {
                    return $addressResult;
                }
                $addressChanged = true;
            }

            if (\array_key_exists('returnDestination', $item)) {
                $previousDestination = $order->getReturnDestination();
                $destinationResult = $this->applyReturnDestination($order, $item['returnDestination'], (string) $index);
                if ($destinationResult instanceof JsonResponse) {
                    return $destinationResult;
                }
                if ($previousDestination !== $order->getReturnDestination()) {
                    $realtimeUpdatedById[$orderId] = $order;
                }
            }
        }

        return [
            'addressChanged' => $addressChanged,
            'realtimeUpdatedOrders' => array_values($realtimeUpdatedById),
        ];
    }

    private function applyReturnDestination(
        DeliveryOrder $order,
        mixed $value,
        string $index,
    ): ?JsonResponse {
        if (null === $value || '' === $value) {
            $order->setReturnDestination(null);

            return null;
        }

        if (!\is_string($value)) {
            return $this->json([
                'error' => sprintf('orders[%s].returnDestination must be a string or null', $index),
            ], Response::HTTP_BAD_REQUEST);
        }

        $destination = ReturnDestination::tryFrom($value);
        if (null === $destination) {
            $allowed = array_map(
                static fn (ReturnDestination $case): string => $case->value,
                ReturnDestination::cases(),
            );

            return $this->json([
                'error' => sprintf(
                    'orders[%s].returnDestination must be one of: %s',
                    $index,
                    implode(', ', $allowed),
                ),
            ], Response::HTTP_BAD_REQUEST);
        }

        $order->setReturnDestination($destination);

        return null;
    }

    /**
     * @param array<string, mixed> $item
     */
    private function applyOrderAddress(DeliveryOrder $order, array $item, string $index): ?JsonResponse
    {
        if ($order->getStatus()->isFinal()) {
            return $this->json([
                'error' => sprintf('Cannot change address for completed order %d', $order->getId()),
            ], Response::HTTP_CONFLICT);
        }

        if (!$this->googleMaps->isConfigured()) {
            return $this->json([
                'error' => 'GOOGLE_MAPS_API_KEY is not configured',
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $addressRaw = $item['address'] ?? '';
        if (!\is_string($addressRaw)) {
            return $this->json([
                'error' => sprintf('orders[%s].address must be a string', $index),
            ], Response::HTTP_BAD_REQUEST);
        }
        $address = trim($addressRaw);
        if ('' === $address) {
            return $this->json([
                'error' => sprintf('orders[%s].address is required', $index),
            ], Response::HTTP_BAD_REQUEST);
        }

        $placeId = null;
        if (\array_key_exists('placeId', $item) && null !== $item['placeId'] && '' !== $item['placeId']) {
            if (!\is_string($item['placeId'])) {
                return $this->json([
                    'error' => sprintf('orders[%s].placeId must be a string', $index),
                ], Response::HTTP_BAD_REQUEST);
            }
            $placeId = trim($item['placeId']);
            if ('' === $placeId) {
                $placeId = null;
            }
        }

        if (null !== $placeId) {
            $details = $this->googleMaps->getPlaceDetails($placeId);
            if ($details['valid'] ?? false) {
                $formatted = $details['formattedAddress'] ?? $address;
                $lat = $details['lat'] ?? null;
                $lng = $details['lng'] ?? null;
                if (null !== $lat && null !== $lng && \is_string($formatted) && '' !== $formatted) {
                    $order
                        ->setAddress($formatted)
                        ->setFormattedAddress($formatted)
                        ->setLat($lat)
                        ->setLng($lng)
                        ->setPlaceId($details['placeId'] ?? $placeId)
                        ->setAddressValid(true);

                    return null;
                }
            }
        }

        $geocode = $this->googleMaps->geocodeAddress($address);
        if (!($geocode['valid'] ?? false)) {
            return $this->json([
                'error' => $geocode['error'] ?? 'Address not found in Google Maps',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $formatted = $geocode['formattedAddress'] ?? $address;
        $lat = $geocode['lat'] ?? null;
        $lng = $geocode['lng'] ?? null;
        if (null === $lat || null === $lng || !\is_string($formatted) || '' === $formatted) {
            return $this->json([
                'error' => 'Address not found in Google Maps',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $order
            ->setAddress($formatted)
            ->setFormattedAddress($formatted)
            ->setLat($lat)
            ->setLng($lng)
            ->setPlaceId($geocode['placeId'] ?? $placeId)
            ->setAddressValid(true);

        return null;
    }

    /**
     * @return list<array{id: string, text: string, color: string}>|JsonResponse
     */
    private function normalizeOrderComments(mixed $comments, string $index): array|JsonResponse
    {
        if (!\is_array($comments)) {
            return $this->json([
                'error' => sprintf('orders[%s].comments must be an array', $index),
            ], Response::HTTP_BAD_REQUEST);
        }

        $normalized = [];
        foreach ($comments as $commentIndex => $comment) {
            if (!\is_array($comment)) {
                return $this->json([
                    'error' => sprintf(
                        'orders[%s].comments[%s] must be an object',
                        $index,
                        (string) $commentIndex,
                    ),
                ], Response::HTTP_BAD_REQUEST);
            }

            $id = $comment['id'] ?? null;
            if (!\is_string($id) || '' === trim($id)) {
                return $this->json([
                    'error' => sprintf(
                        'orders[%s].comments[%s].id is required',
                        $index,
                        (string) $commentIndex,
                    ),
                ], Response::HTTP_BAD_REQUEST);
            }

            $text = $comment['text'] ?? null;
            if (!\is_string($text) || '' === trim($text)) {
                return $this->json([
                    'error' => sprintf(
                        'orders[%s].comments[%s].text is required',
                        $index,
                        (string) $commentIndex,
                    ),
                ], Response::HTTP_BAD_REQUEST);
            }

            $color = $comment['color'] ?? DeliveryOrder::COMMENT_COLOR_DEFAULT;
            if (!\is_string($color) || !\in_array($color, DeliveryOrder::COMMENT_COLORS, true)) {
                return $this->json([
                    'error' => sprintf(
                        'orders[%s].comments[%s].color must be one of: %s',
                        $index,
                        (string) $commentIndex,
                        implode(', ', DeliveryOrder::COMMENT_COLORS),
                    ),
                ], Response::HTTP_BAD_REQUEST);
            }

            $normalized[] = [
                'id' => trim($id),
                'text' => trim($text),
                'color' => $color,
            ];
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function wouldChangeOrigin(DeliveryRoute $route, array $payload): bool
    {
        $originTypeRaw = $payload['originType'] ?? null;
        $warehouseId = $payload['warehouseId'] ?? null;

        if (\is_string($originTypeRaw) && '' !== $originTypeRaw) {
            $originType = RouteOriginType::tryFrom($originTypeRaw);
            if (null === $originType) {
                return true;
            }
        } elseif (null !== $warehouseId) {
            $originType = RouteOriginType::Warehouse;
        } else {
            $originType = RouteOriginType::None;
        }

        if ($originType !== $route->getOriginType()) {
            return true;
        }

        if (RouteOriginType::Warehouse === $originType) {
            return $this->normalizeNullableId($warehouseId) !== $route->getWarehouse()?->getId();
        }

        return false;
    }

    private function normalizeNullableId(mixed $value): ?int
    {
        if (null === $value || '' === $value) {
            return null;
        }

        if (\is_int($value) || (\is_string($value) && ctype_digit($value))) {
            return (int) $value;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function applyOrigin(DeliveryRoute $route, array $payload): ?JsonResponse
    {
        $originTypeRaw = $payload['originType'] ?? null;
        $warehouseId = $payload['warehouseId'] ?? null;

        if (\is_string($originTypeRaw) && '' !== $originTypeRaw) {
            $originType = RouteOriginType::tryFrom($originTypeRaw);
            if (null === $originType) {
                return $this->json(['error' => 'originType is invalid'], Response::HTTP_BAD_REQUEST);
            }
        } elseif (null !== $warehouseId) {
            $originType = RouteOriginType::Warehouse;
        } else {
            $originType = RouteOriginType::None;
        }

        if (RouteOriginType::CourierLocation === $originType) {
            $route->setOriginType(RouteOriginType::CourierLocation);

            return null;
        }

        if (RouteOriginType::None === $originType) {
            $route->setOriginType(RouteOriginType::None);

            return null;
        }

        $warehouseResult = $this->resolveWarehouse($warehouseId);
        if ($warehouseResult instanceof JsonResponse) {
            return $warehouseResult;
        }
        if (null === $warehouseResult) {
            return $this->json(['error' => 'warehouseId is required for warehouse origin'], Response::HTTP_BAD_REQUEST);
        }

        $route->setWarehouse($warehouseResult);

        return null;
    }

    /**
     * @return Courier|JsonResponse|null
     */
    private function resolveCourier(mixed $courierId): mixed
    {
        if (null === $courierId || '' === $courierId) {
            return null;
        }

        if (!\is_int($courierId) && !(\is_string($courierId) && ctype_digit($courierId))) {
            return $this->json(['error' => 'courierId must be an integer or null'], Response::HTTP_BAD_REQUEST);
        }

        $courier = $this->couriers->find((int) $courierId);
        if (null === $courier) {
            return $this->json(['error' => 'Courier not found'], Response::HTTP_NOT_FOUND);
        }

        return $courier;
    }

    private function workWeekStart(\DateTimeImmutable $date): \DateTimeImmutable
    {
        $dayOfWeek = (int) $date->format('N'); // 1=Mon … 7=Sun
        if (1 === $dayOfWeek) {
            return $date->setTime(0, 0);
        }

        return $date->modify(sprintf('-%d days', $dayOfWeek - 1))->setTime(0, 0);
    }

    /**
     * @return \DateTimeImmutable|JsonResponse
     */
    private function parseScheduledDate(mixed $value): \DateTimeImmutable|JsonResponse
    {
        if (!\is_string($value) || '' === trim($value)) {
            return $this->json(['error' => 'scheduledDate is required (Y-m-d)'], Response::HTTP_BAD_REQUEST);
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($value));
        $errors = \DateTimeImmutable::getLastErrors();
        if (
            false === $date
            || (($errors['warning_count'] ?? 0) > 0)
            || (($errors['error_count'] ?? 0) > 0)
        ) {
            return $this->json(['error' => 'scheduledDate must be Y-m-d'], Response::HTTP_BAD_REQUEST);
        }

        return $date;
    }

    /**
     * @return \DateTimeImmutable|JsonResponse|null
     */
    private function parseScheduledStartTime(mixed $value): \DateTimeImmutable|JsonResponse|null
    {
        if (null === $value || '' === $value) {
            return null;
        }

        if (!\is_string($value)) {
            return $this->json(['error' => 'scheduledStartTime must be H:i'], Response::HTTP_BAD_REQUEST);
        }

        $time = \DateTimeImmutable::createFromFormat('!H:i', trim($value));
        $errors = \DateTimeImmutable::getLastErrors();
        if (
            false === $time
            || (($errors['warning_count'] ?? 0) > 0)
            || (($errors['error_count'] ?? 0) > 0)
        ) {
            return $this->json(['error' => 'scheduledStartTime must be H:i'], Response::HTTP_BAD_REQUEST);
        }

        return $time;
    }

    private function assertImportableDate(\DateTimeImmutable $date): ?JsonResponse
    {
        $dayOfWeek = (int) $date->format('N');
        if ($dayOfWeek > 5) {
            return $this->json(['error' => 'scheduledDate must be a weekday (Mon–Fri)'], Response::HTTP_BAD_REQUEST);
        }

        $today = BusinessTime::today();
        if ($date < $today) {
            return $this->json(['error' => 'scheduledDate cannot be in the past'], Response::HTTP_BAD_REQUEST);
        }

        return null;
    }

    private function normalizeTimeString(mixed $value): ?string
    {
        if (null === $value || '' === $value) {
            return null;
        }

        if (!\is_string($value)) {
            return null;
        }

        $time = \DateTimeImmutable::createFromFormat('!H:i', trim($value));

        return false === $time ? null : $time->format('H:i');
    }

    /**
     * @return \App\Entity\Warehouse|JsonResponse|null
     */
    private function resolveWarehouse(mixed $warehouseId): mixed
    {
        if (null === $warehouseId) {
            return null;
        }

        if (!\is_int($warehouseId) && !(\is_string($warehouseId) && ctype_digit($warehouseId))) {
            return $this->json(['error' => 'warehouseId must be an integer or null'], Response::HTTP_BAD_REQUEST);
        }

        $warehouse = $this->warehouses->find((int) $warehouseId);
        if (null === $warehouse) {
            return $this->json(['error' => 'Warehouse not found'], Response::HTTP_NOT_FOUND);
        }

        return $warehouse;
    }

    #[Route('/{id}', name: 'api_admin_routes_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function delete(int $id): JsonResponse
    {
        $route = $this->routes->find($id);
        if (!$route instanceof DeliveryRoute) {
            return $this->json(['error' => 'Route not found'], Response::HTTP_NOT_FOUND);
        }

        $this->em->remove($route);
        $this->em->flush();

        return $this->json(null, Response::HTTP_NO_CONTENT);
    }
}
