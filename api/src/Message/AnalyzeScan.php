<?php

namespace App\Message;

/**
 * Analyser la photo d'un scan en attente (POST /api/scans/analyze?async=1).
 * Le message ne porte que l'identifiant : la photo attend dans var/scan-queue
 * (volume partagé par l'API et le worker), et ne passe jamais par Redis.
 */
final readonly class AnalyzeScan
{
    public function __construct(public string $scanId)
    {
    }
}
