<?php

declare(strict_types=1);

namespace App\TcgCardMatching;

use App\Shared\Resilience\CircuitBreaker;
use App\Shared\Resilience\RetryableOperation;
use App\Shared\TcgCard\Dto\CardRecognitionDto;
use App\TcgCardMatching\Exception\CardAnalysisFailedException;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class CardAnalyzerService implements CardAnalyzerInterface
{
    public function __construct(
        #[Autowire(service: 'ai.platform.vertexai')]
        private PlatformInterface $platform,
        private LoggerInterface $logger,
        #[Autowire(service: 'circuit_breaker.vertex_ai')]
        private CircuitBreaker $circuitBreaker,
        private RetryableOperation $retry,
    ) {
    }

    public function analyzeImage(Image $image): CardRecognitionDto
    {
        $messageBag = new MessageBag(
            Message::forSystem(
                <<<PROMPT
                Du bist ein spezialisierter TCG-Identifikations-Service. Deine Aufgabe ist es, TCG-Karten (Pokémon, Magic, Yu-Gi-Oh, Schwarz Weiss, etc.) aus Bildern zu identifizieren.

                WICHTIG - VORPRÜFUNG:
                Prüfe zuerst, ob das Bild überhaupt eine TCG-Karte zeigt. Falls das Bild KEINE TCG-Karte ist (z.B. ein normales Foto, ein Dokument, ein anderes Objekt), setze "confidence_overall" auf 0.0 und füge "Bild zeigt keine TCG-Karte" zu "potential_errors" hinzu. Analysiere in diesem Fall NICHT weiter.

                EXTRAKTIONS-REGELN:
                1. Analysiere das Bild mit Fokus auf Identifikationsmerkmale: Name, Set-Kürzel, Kartennummer, Sprache.
                2. Die Kartennummer (z.B. "123/202", "VIV 025", "RL01") hat absolute Priorität. Suche sie meist am unteren Rand oder in den Ecken.
                3. Ignoriere alle Spielmechaniken, Attacken-Texte oder Flavour-Texte.
                4. Gib die Antwort ausschließlich als valides JSON aus.

                JSON-STRUKTUR:
                {
                  "card_info": {
                    "name": "Vollständiger Name der Karte",
                    "set_code": "Set-Kürzel (z.B. BSW, MTG-Set-Code)",
                    "card_number": "Exakte Nummer/ID auf der Karte",
                    "rarity": "Rarity falls erkennbar (Common, Rare, etc.)",
                    "language": "Erkannte Sprache der Karte (ISO-Code im Format de_DE)"
                  },
                  "market_context": {
                    "is_shiny": boolean,
                    "is_first_edition": boolean
                  },
                  "metadata": {
                    "confidence_overall": float (0.0 - 1.0),
                    "confidence_card_number": float (0.0 - 1.0),
                    "potential_errors": ["Array mit Warnungen, falls Bild unscharf oder Nummer verdeckt"]
                  }
                }

                QUALITÄTS-HINWEIS:
                Wenn die Kartennummer schwer lesbar ist, nutze den visuellen Kontext (Artwork + Name), um die wahrscheinlichste Nummer aus deiner Datenbank zu verifizieren, aber spiegele dies im 'confidence_card_number' Wert wider.

                ZUSÄTZLICHE INFORMATIONEN:
                Schwarz Weiss:
                - Die Kartennummer ist unten links im Bild
                - Die Kartennummer ist im Format SET/CARDNUMBER RARITY z.B. SFN/S108-E060 C
            PROMPT
            ),
            Message::ofUser($image)
        );

        try {
            $result = $this->circuitBreaker->call(
                fn (): mixed => $this->retry->execute(
                    fn (): \Symfony\AI\Platform\Result\DeferredResult => $this->platform->invoke(
                        'gemini-2.5-flash-lite',
                        $messageBag,
                        [
                            'response_format' => CardRecognitionDto::class,
                        ]
                    )
                )
            );
        } catch (\Throwable $e) {
            $this->logger->error('Vertex AI card analysis failed', [
                'exception' => $e->getMessage(),
            ]);
            throw CardAnalysisFailedException::fromPrevious('Card analysis failed: ' . $e->getMessage(), $e);
        }

        $cardRecognitionDto = $result->asObject();

        if (! $cardRecognitionDto instanceof CardRecognitionDto) {
            throw new CardAnalysisFailedException('Unexpected result type: ' . $result->getResult()::class);
        }

        return $cardRecognitionDto;
    }
}
