<?php

namespace App\Service;

use App\Dto\RouteCompletionPdf\RouteCompletionPdfAccessory;
use App\Dto\RouteCompletionPdf\RouteCompletionPdfDocument;
use App\Dto\RouteCompletionPdf\RouteCompletionPdfHeader;
use App\Dto\RouteCompletionPdf\RouteCompletionPdfReturn;
use App\Dto\RouteCompletionPdf\RouteCompletionPdfStop;
use App\Entity\DeliveryOrder;
use App\Entity\DeliveryRoute;
use App\Enum\DeliveryMethod;
use App\Enum\DeliveryOrderStatus;
use App\Enum\DeliveryProofType;
use App\Util\AddressFormatter;

/**
 * Builds the route completion PDF document from a DeliveryRoute.
 *
 * Currently maps fields that already exist on the entity.
 * Optional / future fields can be supplied via $overrides:
 * - totalWeightKg
 * - mapImageDataUri
 * - accessories: list of RouteCompletionPdfAccessory|array
 * - per-stop customerRemark / driverRemark / weightKg (keyed by order id or position)
 */
class RouteCompletionPdfBuilder
{
    public function __construct(
        private readonly DeliveryProofService $proofService,
        private readonly RouteOverviewMapService $overviewMap,
    ) {
    }

    /**
     * @param array{
     *     totalWeightKg?: float|null,
     *     mapImageDataUri?: string|null,
     *     accessories?: list<RouteCompletionPdfAccessory|array{position: int, description: string, delivered?: bool}>,
     *     stopExtras?: array<int, array{
     *         customerRemark?: string|null,
     *         driverRemark?: string|null,
     *         weightKg?: float|null
     *     }>
     * } $overrides
     */
    public function build(DeliveryRoute $route, array $overrides = []): RouteCompletionPdfDocument
    {
        $driverName = $route->getCourier()?->getUser()?->getName() ?? '';
        $warehouseAddress = $this->warehouseAddress($route);
        $distanceKm = null !== $route->getTotalDistanceMeters()
            ? round($route->getTotalDistanceMeters() / 1000, 1)
            : null;

        $reportDate = ($route->getCompletedAt() ?? $route->getStartedAt() ?? $route->getCreatedAt())
            ->format('d.m.Y');

        $title = $this->buildTitle(
            $route->getName(),
            $overrides['totalWeightKg'] ?? null,
            $distanceKm,
        );

        $mapImageDataUri = \array_key_exists('mapImageDataUri', $overrides)
            ? $overrides['mapImageDataUri']
            : $this->overviewMap->buildDataUri($route);

        $header = new RouteCompletionPdfHeader(
            title: $title,
            driverName: $driverName,
            totalWeightKg: $overrides['totalWeightKg'] ?? null,
            totalDistanceKm: $distanceKm,
            reportDate: $reportDate,
            fromAddress: $warehouseAddress,
            toAddress: $warehouseAddress,
            mapImageDataUri: $mapImageDataUri,
        );

        $stopExtras = $overrides['stopExtras'] ?? [];
        $stops = [];
        $returns = [];

        foreach ($route->getOrders() as $order) {
            $extra = $this->resolveStopExtra($order, $stopExtras);
            $stops[] = $this->buildStop($order, $extra);

            if ($order->needsReturnDestination()) {
                $returns[] = $this->buildReturn(
                    $order,
                    $extra['customerRemark'] ?? $order->getCommentsText(),
                );
            }
        }

        $accessories = \array_key_exists('accessories', $overrides)
            ? $this->normalizeAccessories($overrides['accessories'] ?? [])
            : $this->buildAccessoriesFromOrders($route);

        $footerLabel = sprintf(
            'Route: %s%s',
            $title,
            '' !== $driverName ? ' | Fahrer: '.$driverName : '',
        );

        return new RouteCompletionPdfDocument(
            header: $header,
            stops: $stops,
            accessories: $accessories,
            returns: $returns,
            footerLabel: $footerLabel,
        );
    }

    /**
     * @param array{customerRemark?: string|null, driverRemark?: string|null, weightKg?: float|null} $extra
     */
    private function buildStop(DeliveryOrder $order, array $extra): RouteCompletionPdfStop
    {
        $completedAt = $order->getCompletedAt();
        $delivered = DeliveryOrderStatus::Delivered === $order->getStatus();

        $products = $order->getProducts();

        return new RouteCompletionPdfStop(
            position: $order->getPosition(),
            clientName: $order->getClientName(),
            phone: $order->getPhone(),
            address: AddressFormatter::withoutCountry(
                $order->getFormattedAddress() ?? $order->getAddress(),
            ) ?? $order->getAddress(),
            products: $products,
            weightKg: $extra['weightKg'] ?? $order->getWeightKg(),
            date: $completedAt?->format('d.m.Y'),
            time: $completedAt?->format('H:i'),
            delivered: $delivered,
            signatureImageDataUri: $this->signatureDataUri($order),
            customerRemark: $extra['customerRemark'] ?? $order->getCommentsText(),
            driverRemark: $extra['driverRemark'] ?? null,
            productBackgroundColors: $this->productBackgroundColorsFor($order, $products),
        );
    }

    private function buildReturn(DeliveryOrder $order, ?string $customerRemark): RouteCompletionPdfReturn
    {
        $destination = $order->getReturnDestination();

        return new RouteCompletionPdfReturn(
            position: $order->getPosition(),
            returnType: $destination?->labelDe() ?? '',
            clientName: $order->getClientName(),
            address: AddressFormatter::withoutCountry(
                $order->getFormattedAddress() ?? $order->getAddress(),
            ) ?? $order->getAddress(),
            products: $order->returnedProducts(),
            deliveredLabel: $this->returnDeliveredLabel($order),
            remark: $customerRemark,
        );
    }

    private function returnDeliveredLabel(DeliveryOrder $order): string
    {
        if (DeliveryOrderStatus::Refused === $order->getStatus()) {
            return 'Nein, Durch Dispo geschlossen';
        }

        $method = $order->getDeliveryMethod();
        if ($method instanceof DeliveryMethod) {
            return 'Ja, '.$method->labelDe();
        }

        return 'Ja, '.DeliveryMethod::Personal->labelDe();
    }

    private function signatureDataUri(DeliveryOrder $order): ?string
    {
        if (DeliveryProofType::Signature !== $order->getProofType()) {
            return null;
        }

        $path = $this->proofService->absoluteProofPath($order);
        if (null === $path) {
            return null;
        }

        $binary = @file_get_contents($path);
        if (false === $binary || '' === $binary) {
            return null;
        }

        $binary = $this->makeSignatureBackgroundTransparent($binary);

        return 'data:image/png;base64,'.base64_encode($binary);
    }

    /**
     * Remove opaque white canvas fill so the signature does not appear framed in the PDF cell.
     */
    private function makeSignatureBackgroundTransparent(string $pngBinary): string
    {
        if (!\function_exists('imagecreatefromstring')) {
            return $pngBinary;
        }

        $image = @imagecreatefromstring($pngBinary);
        if (false === $image) {
            return $pngBinary;
        }

        if (!imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }

        // Downscale before the per-pixel pass — large signature canvases otherwise
        // dominate route-finish latency on PHP-FPM (nginx 502 / fastcgi timeout).
        $maxEdge = 480;
        $srcW = imagesx($image);
        $srcH = imagesy($image);
        if ($srcW > $maxEdge || $srcH > $maxEdge) {
            $scale = min($maxEdge / $srcW, $maxEdge / $srcH);
            $dstW = max(1, (int) round($srcW * $scale));
            $dstH = max(1, (int) round($srcH * $scale));
            $scaled = imagecreatetruecolor($dstW, $dstH);
            if (false !== $scaled) {
                imagealphablending($scaled, false);
                imagesavealpha($scaled, true);
                $clear = imagecolorallocatealpha($scaled, 0, 0, 0, 127);
                imagefilledrectangle($scaled, 0, 0, $dstW, $dstH, $clear);
                imagecopyresampled($scaled, $image, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);
                imagedestroy($image);
                $image = $scaled;
            }
        }

        imagealphablending($image, false);
        imagesavealpha($image, true);

        $transparent = imagecolorallocatealpha($image, 0, 0, 0, 127);
        $width = imagesx($image);
        $height = imagesy($image);

        $minX = $width;
        $minY = $height;
        $maxX = -1;
        $maxY = -1;

        for ($y = 0; $y < $height; ++$y) {
            for ($x = 0; $x < $width; ++$x) {
                $rgba = imagecolorat($image, $x, $y);
                $r = ($rgba >> 16) & 0xFF;
                $g = ($rgba >> 8) & 0xFF;
                $b = $rgba & 0xFF;
                // Near-white pad background from the signature canvas.
                if ($r > 245 && $g > 245 && $b > 245) {
                    imagesetpixel($image, $x, $y, $transparent);
                    continue;
                }
                $minX = min($minX, $x);
                $minY = min($minY, $y);
                $maxX = max($maxX, $x);
                $maxY = max($maxY, $y);
            }
        }

        // Crop to ink, then fit the fixed PDF signature slot so the column never grows.
        if ($maxX >= $minX && $maxY >= $minY) {
            $pad = 2;
            $cropX = max(0, $minX - $pad);
            $cropY = max(0, $minY - $pad);
            $cropW = min($width - $cropX, ($maxX - $minX + 1) + (2 * $pad));
            $cropH = min($height - $cropY, ($maxY - $minY + 1) + (2 * $pad));
            $cropped = imagecreatetruecolor($cropW, $cropH);
            if (false !== $cropped) {
                imagealphablending($cropped, false);
                imagesavealpha($cropped, true);
                $clear = imagecolorallocatealpha($cropped, 0, 0, 0, 127);
                imagefilledrectangle($cropped, 0, 0, $cropW, $cropH, $clear);
                imagecopy($cropped, $image, 0, 0, $cropX, $cropY, $cropW, $cropH);
                imagedestroy($image);
                $image = $cropped;
                $width = $cropW;
                $height = $cropH;
            }
        }

        $maxDisplayW = 224; // 2× CSS slot (112×56) for sharper print
        $maxDisplayH = 112;
        if ($width > $maxDisplayW || $height > $maxDisplayH) {
            $scale = min($maxDisplayW / $width, $maxDisplayH / $height);
            $fitW = max(1, (int) round($width * $scale));
            $fitH = max(1, (int) round($height * $scale));
            $fitted = imagecreatetruecolor($fitW, $fitH);
            if (false !== $fitted) {
                imagealphablending($fitted, false);
                imagesavealpha($fitted, true);
                $clear = imagecolorallocatealpha($fitted, 0, 0, 0, 127);
                imagefilledrectangle($fitted, 0, 0, $fitW, $fitH, $clear);
                imagecopyresampled($fitted, $image, 0, 0, 0, 0, $fitW, $fitH, $width, $height);
                imagedestroy($image);
                $image = $fitted;
            }
        }

        ob_start();
        imagepng($image, null, 6);
        $out = ob_get_clean();
        imagedestroy($image);

        return false === $out || '' === $out ? $pngBinary : $out;
    }

    /**
     * @param list<string> $products
     *
     * @return list<string|null>
     */
    private function productBackgroundColorsFor(DeliveryOrder $order, array $products): array
    {
        $colors = $order->getProductBackgroundColors() ?? [];
        $aligned = [];
        foreach (array_keys($products) as $index) {
            $aligned[] = $colors[$index] ?? null;
        }

        return $aligned;
    }

    private function warehouseAddress(DeliveryRoute $route): ?string
    {
        $warehouse = $route->getWarehouse();
        if (null === $warehouse) {
            return null;
        }

        return AddressFormatter::withoutCountry(
            $warehouse->getFormattedAddress() ?? $warehouse->getAddress(),
        );
    }

    private function buildTitle(string $routeName, ?float $totalWeightKg, ?float $totalDistanceKm): string
    {
        $parts = [trim($routeName)];
        if (null !== $totalWeightKg) {
            $parts[] = sprintf('%s KG', $this->formatNumber($totalWeightKg));
        }
        if (null !== $totalDistanceKm) {
            $parts[] = sprintf('%s KM', $this->formatNumber($totalDistanceKm));
        }

        return implode(' ', array_filter($parts, static fn (string $p): bool => '' !== $p));
    }

    /**
     * @param array<int, array{customerRemark?: string|null, driverRemark?: string|null, weightKg?: float|null}> $stopExtras
     *
     * @return array{customerRemark?: string|null, driverRemark?: string|null, weightKg?: float|null}
     */
    private function resolveStopExtra(DeliveryOrder $order, array $stopExtras): array
    {
        $orderId = $order->getId();
        if (null !== $orderId && \array_key_exists($orderId, $stopExtras)) {
            return $stopExtras[$orderId];
        }

        $position = $order->getPosition();
        if (\array_key_exists($position, $stopExtras)) {
            return $stopExtras[$position];
        }

        return [];
    }

    /**
     * @return list<RouteCompletionPdfAccessory>
     */
    private function buildAccessoriesFromOrders(DeliveryRoute $route): array
    {
        $accessories = [];
        foreach ($route->getOrders() as $order) {
            $indexes = $order->getAccessoryProductIndexes() ?? [];
            if ([] === $indexes) {
                continue;
            }

            $products = $order->getProducts();
            $deliveredIndexes = $order->getDeliveredProductIndexes();
            $stopDelivered = DeliveryOrderStatus::Delivered === $order->getStatus();

            foreach ($indexes as $index) {
                if (!\array_key_exists($index, $products)) {
                    continue;
                }

                $delivered = $stopDelivered && (
                    null === $deliveredIndexes || \in_array($index, $deliveredIndexes, true)
                );

                $accessories[] = new RouteCompletionPdfAccessory(
                    position: $order->getPosition(),
                    description: $products[$index],
                    delivered: $delivered,
                );
            }
        }

        return $accessories;
    }

    /**
     * @param list<RouteCompletionPdfAccessory|array{position: int, description: string, delivered?: bool}> $accessories
     *
     * @return list<RouteCompletionPdfAccessory>
     */
    private function normalizeAccessories(array $accessories): array
    {
        $normalized = [];
        foreach ($accessories as $row) {
            if ($row instanceof RouteCompletionPdfAccessory) {
                $normalized[] = $row;
                continue;
            }

            $normalized[] = new RouteCompletionPdfAccessory(
                position: (int) $row['position'],
                description: (string) $row['description'],
                delivered: (bool) ($row['delivered'] ?? true),
            );
        }

        return $normalized;
    }

    private function formatNumber(float $value): string
    {
        if (abs($value - round($value)) < 0.05) {
            return (string) (int) round($value);
        }

        return rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');
    }
}
