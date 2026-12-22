<?php

namespace App\Message;

/**
 * Pré-analyser un signalement ou un litige par l'IA (bouton du back-office,
 * ou app:moderation:ai-review). $requestedBy : l'administrateur qui l'a
 * demandée, null pour la pipeline planifiée.
 */
final readonly class ReviewCase
{
    public const REPORT = 'report';
    public const DISPUTE = 'dispute';

    public function __construct(
        public string $type,
        public string $id,
        public ?string $requestedBy = null,
    ) {
        if (!\in_array($type, [self::REPORT, self::DISPUTE], true)) {
            throw new \InvalidArgumentException('Type de dossier inconnu : '.$type);
        }
    }
}
