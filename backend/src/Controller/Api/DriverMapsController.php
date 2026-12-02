<?php

namespace App\Controller\Api;

use App\Service\GoogleMapsService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/driver/maps')]
#[IsGranted('ROLE_COURIER')]
class DriverMapsController extends AbstractController
{
    public function __construct(
        private readonly GoogleMapsService $googleMaps,
    ) {
    }

    #[Route('/config', name: 'api_driver_maps_config', methods: ['GET'])]
    public function config(): JsonResponse
    {
        if (!$this->googleMaps->isConfigured()) {
            return $this->json(
                ['error' => 'GOOGLE_MAPS_API_KEY is not configured'],
                Response::HTTP_SERVICE_UNAVAILABLE,
            );
        }

        return $this->json(['apiKey' => $this->googleMaps->getApiKey()]);
    }
}
