<?php

declare(strict_types=1);

namespace App\Controller;

use App\Shared\TcgCard\Entity\TcgCard;
use App\User\Collection\CollectionFilter;
use App\User\Entity\User;
use App\User\Repository\CollectionEntryRepositoryInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class CollectionController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'collection';

    private const int PER_PAGE = 24;

    public function __construct(
        private readonly CollectionEntryRepositoryInterface $collection,
    ) {
    }

    #[Route('/collection', name: 'app_collection', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function index(Request $request): Response
    {
        $user = $this->currentUser();
        $filter = CollectionFilter::fromInput($request->query->all());

        return $this->render('collection/index.html.twig', [
            'page' => $this->collection->findPage($user, $filter, $request->query->getInt('page', 1), self::PER_PAGE),
            'totals' => $this->collection->totals($user),
            'options' => $this->collection->filterOptions($user),
            'filter' => $filter,
        ]);
    }

    #[Route('/collection/card/{id}/increase', name: 'app_collection_increase', requirements: [
        'id' => '\d+',
    ], methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function increase(Request $request, TcgCard $card): RedirectResponse
    {
        $this->denyUnlessTokenIsValid($request);
        $this->collection->increase($this->currentUser(), $card);

        return $this->backToCollection($request);
    }

    #[Route('/collection/card/{id}/decrease', name: 'app_collection_decrease', requirements: [
        'id' => '\d+',
    ], methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function decrease(Request $request, TcgCard $card): RedirectResponse
    {
        $this->denyUnlessTokenIsValid($request);
        $this->collection->decrease($this->currentUser(), $card);

        return $this->backToCollection($request);
    }

    #[Route('/collection/card/{id}/remove', name: 'app_collection_remove', requirements: [
        'id' => '\d+',
    ], methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function remove(Request $request, TcgCard $card): RedirectResponse
    {
        $this->denyUnlessTokenIsValid($request);
        $this->collection->remove($this->currentUser(), $card);

        return $this->backToCollection($request);
    }

    private function currentUser(): User
    {
        $user = $this->getUser();
        if (! $user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    /**
     * Stateless CSRF protection like logout: the token field is a placeholder, the check is the same-origin test of
     * SameOriginCsrfTokenManager on Origin / Sec-Fetch-Site (see config/packages/csrf.yaml).
     */
    private function denyUnlessTokenIsValid(Request $request): void
    {
        $token = $request->request->get('_csrf_token');
        if (! $this->isCsrfTokenValid(self::CSRF_TOKEN_ID, \is_string($token) ? $token : null)) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
    }

    /**
     * Back to the list with the search, filters and page that were active; the values are re-validated, never echoed.
     */
    private function backToCollection(Request $request): RedirectResponse
    {
        $parameters = CollectionFilter::fromInput($request->request->all())->toParameters();
        $page = $request->request->getInt('page', 1);
        if ($page > 1) {
            $parameters['page'] = $page;
        }

        return $this->redirectToRoute('app_collection', $parameters);
    }
}
