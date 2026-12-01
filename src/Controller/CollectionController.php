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
use Symfony\Contracts\Translation\TranslatorInterface;

final class CollectionController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'collection';

    public const string RETURN_TO_CARD = 'card';

    private const int PER_PAGE = 24;

    public function __construct(
        private readonly CollectionEntryRepositoryInterface $collection,
        private readonly TranslatorInterface $translator,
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
        'id' => '\d{1,9}',
    ], methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function increase(Request $request, TcgCard $card): RedirectResponse
    {
        $this->denyUnlessTokenIsValid($request);
        $quantity = $this->collection->increase($this->currentUser(), $card);
        if ($quantity > 0) {
            $this->addFlash('success', $this->translator->trans('collection.flash.added', [
                'name' => $card->getName(),
                'quantity' => $quantity,
            ]));
        }

        return $this->backAfterChange($request, $card);
    }

    #[Route('/collection/card/{id}/decrease', name: 'app_collection_decrease', requirements: [
        'id' => '\d{1,9}',
    ], methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function decrease(Request $request, TcgCard $card): RedirectResponse
    {
        $this->denyUnlessTokenIsValid($request);
        $user = $this->currentUser();
        if ($this->collection->quantityOf($user, $card) > 0) {
            $quantity = $this->collection->decrease($user, $card);
            $this->addFlash('success', $quantity > 0
                ? $this->translator->trans('collection.flash.decreased', [
                    'name' => $card->getName(),
                    'quantity' => $quantity,
                ])
                : $this->translator->trans('collection.flash.removed', [
                    'name' => $card->getName(),
                ]));
        }

        return $this->backAfterChange($request, $card);
    }

    #[Route('/collection/card/{id}/remove', name: 'app_collection_remove', requirements: [
        'id' => '\d{1,9}',
    ], methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function remove(Request $request, TcgCard $card): RedirectResponse
    {
        $this->denyUnlessTokenIsValid($request);
        $user = $this->currentUser();
        if ($this->collection->quantityOf($user, $card) > 0) {
            $this->collection->remove($user, $card);
            $this->addFlash('success', $this->translator->trans('collection.flash.removed', [
                'name' => $card->getName(),
            ]));
        }

        return $this->backAfterChange($request, $card);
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
     * The forms on the card page send `return=card`; every other value (the collection forms send none) goes back to
     * the list. The target is chosen from this fixed set, a URL from the request is never used.
     */
    private function backAfterChange(Request $request, TcgCard $card): RedirectResponse
    {
        if ($request->request->getString('return') === self::RETURN_TO_CARD) {
            return $this->redirectToRoute('app_card_show', [
                'id' => $card->getId(),
            ]);
        }

        return $this->backToCollection($request);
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
