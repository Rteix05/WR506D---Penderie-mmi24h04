<?php

namespace App\MessageHandler;

use App\Entity\Identity\Account;
use App\Entity\Notification\Report;
use App\Entity\Sale\Dispute;
use App\Message\ReviewCase;
use App\Service\Moderation\Ai\AiModerator;
use App\Service\Moderation\Ai\AiReviewQueue;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Pré-analyse un dossier dans le worker, par AiModerator tel quel : seuil
 * d'application automatique, journal (AiReview, ModerationAction) et
 * annulation par un administrateur ne changent pas.
 *
 * 90 s laissées aux modèles dans le worker (au lieu des 24 s d'une page
 * web) : c'est ce qui manquait aux modèles lents (journal IA du 17/11).
 */
#[AsMessageHandler]
final class ReviewCaseHandler
{
    public const WORKER_BUDGET = 90.0;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AiModerator $ai,
        private readonly AiReviewQueue $queue,
    ) {
    }

    public function __invoke(ReviewCase $message): void
    {
        try {
            $subject = ReviewCase::REPORT === $message->type
                ? $this->em->find(Report::class, $message->id)
                : $this->em->find(Dispute::class, $message->id);
            // Disparu, ou un signalement traité entre-temps par un administrateur : rien à analyser.
            if (null === $subject || ($subject instanceof Report && !$subject->getStatus()->isPending())) {
                return;
            }
            $requestedBy = null === $message->requestedBy ? null : $this->em->find(Account::class, $message->requestedBy);
            $this->ai->review($subject, $requestedBy, \PHP_SAPI === 'cli' ? self::WORKER_BUDGET : null);
        } finally {
            $this->queue->done($message->type, $message->id);
        }
    }
}
