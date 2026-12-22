<?php

namespace App\MessageHandler;

use App\Entity\Inventory\Scan;
use App\Enum\Inventory\ScanStatus;
use App\Message\AnalyzeScan;
use App\Service\Scan\ScanAnalyzer;
use App\Service\Scan\ScanImageQueue;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Analyse la photo d'un scan asynchrone, avec le même ScanAnalyzer que le
 * scan synchrone : la trace Scan est identique (statut, modèle, échecs, temps).
 *
 * Dans le worker (ligne de commande, sans limite de 30 s), les modèles ont
 * 90 s, comme la pré-analyse planifiée. Sans Redis, le message est traité
 * dans la requête (sync://) : on garde alors le budget d'une requête web.
 */
#[AsMessageHandler]
final class AnalyzeScanHandler
{
    public const WORKER_BUDGET = 90.0;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ScanAnalyzer $analyzer,
        private readonly ScanImageQueue $images,
    ) {
    }

    public function __invoke(AnalyzeScan $message): void
    {
        $scan = $this->em->find(Scan::class, $message->scanId);
        // Déjà analysé (message rejoué) ou supprimé avec le profil : rien à faire.
        if (null === $scan || !$scan->isPending()) {
            $this->images->remove($message->scanId);

            return;
        }

        $image = $this->images->take($message->scanId);
        if (null === $image) {
            $scan->complete(ScanStatus::Failed, ScanAnalyzer::PROVIDER, ['error' => 'Photo introuvable : elle n\'a pas atteint le worker.', 'attempts' => []], 0);
            $this->em->flush();

            return;
        }

        try {
            $this->analyzer->analyze(
                $scan->getProfile(),
                $scan->getKind(),
                $image['bytes'],
                $image['mime'],
                \PHP_SAPI === 'cli' ? self::WORKER_BUDGET : null,
                $scan,
            );
        } finally {
            $this->images->remove($message->scanId);
        }
    }
}
