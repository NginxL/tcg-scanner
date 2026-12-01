<?php

declare(strict_types=1);

namespace App\Demo\Controller;

use App\Demo\DemoCatalog;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Serves the bundled demo images from the app itself (no external image host).
 */
#[When(DemoCatalog::ENVIRONMENT)]
final class DemoImageController extends AbstractController
{
    public function __construct(
        private readonly DemoCatalog $catalog,
    ) {
    }

    #[Route(DemoCatalog::IMAGE_URL_PREFIX . '{file}', name: 'app_demo_image', requirements: [
        'file' => '[a-z0-9-]+\.png',
    ], methods: ['GET'], env: DemoCatalog::ENVIRONMENT)]
    #[IsGranted('ROLE_USER')]
    public function image(string $file): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        $path = $this->catalog->imagePath($file);
        if ($path === null) {
            throw new NotFoundHttpException('Unknown demo image.');
        }

        $response = new BinaryFileResponse($path, headers: [
            'Content-Type' => 'image/png',
        ]);
        $response->setPrivate();
        $response->setMaxAge(3600);

        return $response;
    }
}
