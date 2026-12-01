<?php

declare(strict_types=1);

namespace App\Demo;

use App\Demo\Exception\DemoSeedFailedException;
use App\Shared\TcgCard\Document\TcgCard as TcgCardDocument;
use App\Shared\TcgCard\Entity\TcgCard;
use App\Shared\TcgCard\Entity\TcgGame;
use App\Shared\TcgCard\Entity\TcgSet;
use App\Shared\TcgCard\Repository\TcgCardRepositoryInterface;
use App\Shared\TcgCard\Repository\TcgGameRepository;
use App\Shared\TcgCard\Repository\TcgSetRepository;
use App\Shared\TcgCard\ValueObject\CardNumber;
use App\Shared\TcgCard\ValueObject\Rarity;
use App\TcgCardMatching\CardMatcherInterface;
use App\TcgCardMatching\Document\MatchCandidate;
use App\TcgCardMatching\Query\MatchQuery;
use App\User\Entity\User;
use App\User\ValueObject\Email;
use Doctrine\ODM\MongoDB\DocumentManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Loads the sample cards into Postgres and MongoDB (with their stored vectors) and creates the demo user.
 * Idempotent: running it again leaves one set of cards and one user.
 */
#[When(DemoCatalog::ENVIRONMENT)]
final readonly class DemoSeeder
{
    /**
     * How far below the expected score of the sample image the best candidate may be and still count as found.
     */
    private const float SCORE_TOLERANCE = 0.01;

    public function __construct(
        private DemoCatalog $catalog,
        private EntityManagerInterface $entityManager,
        private DocumentManager $documentManager,
        private TcgGameRepository $gameRepository,
        private TcgSetRepository $setRepository,
        private TcgCardRepositoryInterface $cardRepository,
        private UserPasswordHasherInterface $passwordHasher,
        private CardMatcherInterface $cardMatcher,
    ) {
    }

    public function seed(): void
    {
        $schemaManager = $this->documentManager->getSchemaManager();
        $schemaManager->ensureIndexes();
        $schemaManager->createSearchIndexes();

        $this->seedRelationalData();
        $this->seedVectors();
        $this->seedUser();
    }

    /**
     * Polls the real match pipeline (demo vectorizer + vector search) until every sample card is found as the best
     * candidate with the score of its sample image: the Atlas search index is built asynchronously, so inserted
     * documents are not searchable right away.
     *
     * @return int number of cards that are searchable (all of them on success)
     */
    public function waitUntilSearchable(int $timeoutSeconds): int
    {
        $deadline = time() + $timeoutSeconds;
        do {
            $pending = array_filter($this->catalog->cards(), fn (DemoCard $card): bool => ! $this->isSearchable($card));
            if ($pending === []) {
                return \count($this->catalog->cards());
            }

            sleep(1);
        } while (time() < $deadline);

        throw new DemoSeedFailedException(\sprintf('The vector search index did not become queryable within %d seconds (%d of %d sample cards found).', $timeoutSeconds, \count($this->catalog->cards()) - \count($pending), \count($this->catalog->cards())));
    }

    private function isSearchable(DemoCard $card): bool
    {
        $path = $this->catalog->imagePath($card->imageFile);
        $bytes = $path === null ? false : file_get_contents($path);
        if ($bytes === false) {
            throw new DemoSeedFailedException(\sprintf('Cannot read the image of %s.', $card->findId()));
        }

        $best = $this->cardMatcher->match(new MatchQuery(null, 'data:image/png;base64,' . base64_encode($bytes)))[0] ?? null;

        return $best instanceof MatchCandidate && $best->tcgCard->findId === $card->findId() && $best->score >= $card->scanScore - self::SCORE_TOLERANCE;
    }

    private function seedRelationalData(): void
    {
        $game = $this->gameRepository->createOrGet($this->catalog->gameName, $this->catalog->gameLanguage, $this->imageUrl($this->catalog->logoFile));
        $set = $this->setRepository->createOrGet($game, $this->catalog->setName, $this->catalog->setCode);
        $this->entityManager->flush();

        foreach ($this->catalog->cards() as $card) {
            $this->seedCard($card, $game, $set);
        }

        $this->entityManager->flush();
    }

    private function seedCard(DemoCard $card, TcgGame $game, TcgSet $set): void
    {
        $existing = $this->cardRepository->findOneBy([
            'cardNumber' => $card->code,
            'rarity' => $card->rarity,
        ]);
        if ($existing instanceof TcgCard) {
            return;
        }

        $entity = new TcgCard()
            ->setName($card->name)
            ->setCardNumber(new CardNumber($card->code))
            ->setRarity(new Rarity($card->rarity))
            ->setImage($this->imageUrl($card->imageFile))
            ->setSetCode($this->catalog->setCode)
            ->setLanguage($game->getLanguage())
            ->setSourceData([
                'code' => $card->code,
                'rarity' => $card->rarity,
                'name' => $card->name,
                'image' => $card->imageFile,
            ]);
        $this->cardRepository->create($entity);
        $set->addCard($entity);

        if ($set->getPreviewImage() === null) {
            $set->setPreviewImage($this->imageUrl($card->imageFile));
        }
    }

    private function seedVectors(): void
    {
        $repository = $this->documentManager->getRepository(TcgCardDocument::class);
        foreach ($this->catalog->cards() as $card) {
            $document = $repository->findOneBy([
                'findId' => $card->findId(),
            ]);
            if ($document instanceof TcgCardDocument) {
                $document->embeddingVector = $card->vector();
                continue;
            }

            $this->documentManager->persist(new TcgCardDocument(
                findId: $card->findId(),
                summary: implode('. ', [$card->name, $card->code, $card->rarity]),
                imageUrls: [$this->imageUrl($card->imageFile)],
                embeddingVector: $card->vector(),
            ));
        }

        $this->documentManager->flush();
    }

    private function seedUser(): void
    {
        $user = $this->entityManager->getRepository(User::class)->findOneBy([
            'email' => DemoAccount::EMAIL,
        ]);
        if (! $user instanceof User) {
            $user = new User()->setEmail(new Email(DemoAccount::EMAIL));
            $this->entityManager->persist($user);
        }

        // Always reset the password and the verified flag: the documented credentials must work after every seed.
        $user->setPassword($this->passwordHasher->hashPassword($user, DemoAccount::PASSWORD));
        $user->setIsVerified(true);
        $this->entityManager->flush();
    }

    private function imageUrl(string $file): string
    {
        return $this->catalog->imageUrl($file);
    }
}
