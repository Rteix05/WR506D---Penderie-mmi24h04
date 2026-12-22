<?php

namespace App\Service\Moderation\Ai;

use App\Entity\Identity\Account;
use App\Message\ReviewCase;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Met une pré-analyse IA dans la file du worker (message ReviewCase), et
 * retient qu'elle est en cours : la page du dossier affiche « analyse en
 * cours » et se recharge jusqu'au résultat. Le bouton du back-office et la
 * pipeline planifiée (app:moderation:ai-review) passent par ici.
 *
 * La marque « en cours » est une entrée du pool cache.ai_queue (Redis,
 * partagé avec le worker ; sur disque sans Redis), effacée par le handler à
 * la fin de l'analyse. Elle expire
 * seule après 10 min : une analyse perdue (worker arrêté) ne bloque pas le
 * dossier, le bouton revient.
 */
final class AiReviewQueue
{
    private const TTL = 600;

    public function __construct(
        private readonly MessageBusInterface $bus,
        #[Autowire(service: 'cache.ai_queue')]
        private readonly CacheItemPoolInterface $cache,
    ) {
    }

    /**
     * @return bool vrai si l'analyse attend le worker ; faux si elle est
     *              déjà faite (sans Redis, le message est traité dans la requête)
     */
    public function queue(string $type, string $id, ?Account $requestedBy = null): bool
    {
        $item = $this->cache->getItem(self::key($type, $id))->set(true)->expiresAfter(self::TTL);
        $this->cache->save($item);
        $this->bus->dispatch(new ReviewCase($type, $id, null === $requestedBy ? null : (string) $requestedBy->getId()));

        return $this->isQueued($type, $id);
    }

    public function isQueued(string $type, string $id): bool
    {
        return $this->cache->hasItem(self::key($type, $id));
    }

    public function done(string $type, string $id): void
    {
        $this->cache->deleteItem(self::key($type, $id));
    }

    private static function key(string $type, string $id): string
    {
        return 'ai_review_queued.'.$type.'.'.$id;
    }
}
