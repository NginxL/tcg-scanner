<?php

declare(strict_types=1);

namespace App\TcgCardMatching;

use App\Shared\TcgCard\Dto\CardRecognitionDto;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class CardAnalyzerService
{
    public function __construct(
        #[Autowire(service: 'ai.traceable_platform.vertexai')]
        private readonly PlatformInterface $platform,
        private readonly LoggerInterface $logger,
    ) {}
    public function analyzeImage(Image $image): CardRecognitionDto
    {
        // Scale image down to 600 px width, retain aspect ratio
        //$imageResource = \imagecreatefromstring(file_get_contents($image->asPath()));
        //if ($imageResource === false) {
        //    throw new \RuntimeException('Failed to create image resource');
        //}
        //
        //$originalWidth = \imagesx($imageResource);
        //$originalHeight = \imagesy($imageResource);
        //
        //if ($originalWidth > 1200) {
        //    $newWidth = 1200;
        //    $newHeight = (int)($originalHeight * ($newWidth / $originalWidth));
        //
        //    $scaledImage = \imagecreatetruecolor($newWidth, $newHeight);
        //    \imagesetinterpolation($scaledImage, IMG_SINC);
        //    \imagecopyresampled($scaledImage, $imageResource, 0, 0, 0, 0, $newWidth, $newHeight, $originalWidth, $originalHeight);
        //
        //    //\imagefilter($scaledImage, IMG_FILTER_GRAYSCALE);
        //    //\imagefilter($scaledImage, IMG_FILTER_CONTRAST, -25);
        //    //\imagefilter($scaledImage, IMG_FILTER_BRIGHTNESS, 15);
        //    //\imagefilter($scaledImage, IMG_FILTER_SMOOTH, -50);
        //
        //    ob_start();
        //    \imagejpeg($scaledImage, null, 100);
        //    $scaledImageData = ob_get_clean();
        //
        //    \imagedestroy($imageResource);
        //    \imagedestroy($scaledImage);
        //
        //    $tempFile = tempnam(sys_get_temp_dir(), 'scaled_image_').'.jpg';
        //    file_put_contents($tempFile, $scaledImageData);
        //    $image = Image::fromFile($tempFile);
        //} else {
        //    $enhancedImage = \imagecreatetruecolor($originalWidth, $originalHeight);
        //    \imagesetinterpolation($enhancedImage, IMG_SINC);
        //    \imagecopy($enhancedImage, $imageResource, 0, 0, 0, 0, $originalWidth, $originalHeight);
        //
        //    //\imagefilter($enhancedImage, IMG_FILTER_GRAYSCALE);
        //    //\imagefilter($enhancedImage, IMG_FILTER_CONTRAST, -25);
        //    //\imagefilter($enhancedImage, IMG_FILTER_BRIGHTNESS, 15);
        //    //\imagefilter($enhancedImage, IMG_FILTER_SMOOTH, -50);
        //
        //    ob_start();
        //    \imagejpeg($enhancedImage, null, 100);
        //    $enhancedImageData = ob_get_clean();
        //
        //    \imagedestroy($imageResource);
        //    \imagedestroy($enhancedImage);
        //
        //    $tempFile = tempnam(sys_get_temp_dir(), 'enhanced_image_').'.jpg';
        //    file_put_contents($tempFile, $enhancedImageData);
        //    $image = Image::fromFile($tempFile);
        //}


        $messageBag = new MessageBag(
            Message::forSystem(<<<PROMPT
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
            $result = $this->platform->invoke(
                'gemini-2.5-flash-lite',
                $messageBag,
                [
                    //'temperature' => 0.2,
                    //'max_output_tokens' => 2000,
                    'response_format' => CardRecognitionDto::class,
                ]
            );
        } catch (\Throwable $e) {
            $this->logger->error('Vertex AI card analysis failed', ['exception' => $e->getMessage()]);
            throw new \RuntimeException('Card analysis failed: ' . $e->getMessage(), 0, $e);
        }

        $cardRecognitionDto = $result->asObject();

        if (!$cardRecognitionDto instanceof CardRecognitionDto) {
            throw new \RuntimeException('Unexpected result type: ' . \get_class($result->getResult()));
        }

        return $cardRecognitionDto;
    }
}
