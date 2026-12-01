<?php

declare(strict_types=1);

namespace App\Controller;

use App\User\Collection\CollectionCsvImporter;
use App\User\Collection\CollectionCsvWriter;
use App\User\Collection\CollectionImportResult;
use App\User\Collection\Exception\InvalidCollectionCsvException;
use App\User\Collection\SkippedRow;
use App\User\Entity\User;
use App\User\Repository\CollectionEntryRepositoryInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Download and upload of the whole collection as a CSV file. Always the collection of the logged-in user.
 */
final class CollectionTransferController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'collection_transfer';

    public function __construct(
        private readonly CollectionEntryRepositoryInterface $collection,
        private readonly CollectionCsvWriter $writer,
        private readonly CollectionCsvImporter $importer,
        private readonly ClockInterface $clock,
        #[Autowire(service: 'limiter.collection_import')]
        private readonly RateLimiterFactoryInterface $importLimiter,
    ) {
    }

    #[Route('/collection/export.csv', name: 'app_collection_export', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function export(): StreamedResponse
    {
        $user = $this->currentUser();
        $response = new StreamedResponse(function () use ($user): void {
            foreach ($this->writer->stream($this->collection->exportChunks($user)) as $text) {
                echo $text;
                flush();
            }
        });
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            sprintf('collection-%s.csv', $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d')),
        ));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    #[Route('/collection/import', name: 'app_collection_import', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function import(Request $request): RedirectResponse
    {
        $token = $request->request->get('_csrf_token');
        if (! $this->isCsrfTokenValid(self::CSRF_TOKEN_ID, \is_string($token) ? $token : null)) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $user = $this->currentUser();
        if (! $this->importLimiter->create($user->getUserIdentifier())->consume()->isAccepted()) {
            $this->addFlash('error', 'Too many imports. Please wait a minute and try again.');

            return $this->redirectToRoute('app_collection');
        }

        $this->importUpload($user, $request->files->get('file'));

        return $this->redirectToRoute('app_collection');
    }

    private function importUpload(User $user, mixed $file): void
    {
        if (! $file instanceof UploadedFile || ! $file->isValid()) {
            $this->addFlash('error', 'No file was uploaded, or it is larger than the server accepts. Choose a CSV file of at most 2 MB.');

            return;
        }

        try {
            $result = $this->importer->import($user, $file->getPathname());
        } catch (InvalidCollectionCsvException $exception) {
            $this->addFlash('error', 'Nothing was imported. ' . $exception->getMessage());

            return;
        }

        $this->flashResult($result);
    }

    private function flashResult(CollectionImportResult $result): void
    {
        $counts = $result->counts;
        $skipped = $result->skipped->count();
        $this->addFlash($skipped === 0 ? 'success' : 'warning', sprintf(
            'Import finished: %d added, %d changed, %d unchanged, %d skipped.',
            $counts->created,
            $counts->updated,
            $counts->unchanged,
            $skipped,
        ));
        if ($skipped > 0) {
            $this->addFlash('warning', sprintf(
                'Skipped rows (%s): %s',
                $skipped > \count($result->skipped->listed()) ? 'first ' . \count($result->skipped->listed()) . ' of ' . $skipped : (string) $skipped,
                implode('; ', array_map(static fn (SkippedRow $row): string => sprintf('row %d: %s', $row->row, $row->reason), $result->skipped->listed())),
            ));
        }
    }

    private function currentUser(): User
    {
        $user = $this->getUser();
        if (! $user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }
}
