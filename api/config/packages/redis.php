<?php

use App\Message\AnalyzeScan;
use App\Message\ReviewCase;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/*
 * Redis, optionnel : la file des tâches IA (Messenger), le cache applicatif
 * et la limite de débit des scans.
 *
 *              avec REDIS_URL          sans REDIS_URL            tests
 *  Messenger   Redis (worker)          sync:// (dans la requête) in-memory://
 *  cache.app   Redis                   système de fichiers       array
 *  limiteur    Redis                   APCu (en mémoire)         système de fichiers
 *  file IA     Redis                   système de fichiers       système de fichiers
 *
 * « file IA » (cache.ai_queue) : la marque « analyse en cours » d'une
 * pré-analyse (AiReviewQueue). Un état partagé avec le worker, à part du
 * cache applicatif (qui est en array, donc vidé à chaque requête, en test).
 *
 * En PHP plutôt qu'en YAML : le choix dépend de la PRÉSENCE de REDIS_URL, ce
 * qu'une référence %env()% ne sait pas exprimer. Il est fait à la
 * compilation du conteneur : changer REDIS_URL demande un cache:clear.
 *
 * Tests : le limiteur et la file IA gardent leur état d'une requête à
 * l'autre (le client de test redémarre le noyau, ou vide les services,
 * entre deux requêtes : un cache array les perdrait) ; chaque test crée ses
 * comptes et ses dossiers, donc ses propres clés.
 */
return static function (ContainerConfigurator $container): void {
    $test = 'test' === $container->env();
    $redisUrl = $_SERVER['REDIS_URL'] ?? $_ENV['REDIS_URL'] ?? getenv('REDIS_URL');
    $redis = !$test && \is_string($redisUrl) && '' !== trim($redisUrl);

    $cache = ['pools' => [
        'cache.rate_limiter' => ['adapter' => $redis ? 'cache.adapter.redis' : ($test ? 'cache.adapter.filesystem' : 'cache.adapter.apcu')],
        'cache.ai_queue' => ['adapter' => $redis ? 'cache.adapter.redis' : 'cache.adapter.filesystem'],
    ]];
    if ($redis) {
        $cache['app'] = 'cache.adapter.redis';
        $cache['default_redis_provider'] = '%env(REDIS_URL)%';
    } elseif ($test) {
        $cache['app'] = 'cache.adapter.array';
    }

    $container->extension('framework', [
        'cache' => $cache,
        'rate_limiter' => [
            // 20 scans par heure et par compte, en fenêtre glissante (ScanController).
            'scan' => [
                'policy' => 'sliding_window',
                'limit' => 20,
                'interval' => '1 hour',
                'cache_pool' => 'cache.rate_limiter',
            ],
        ],
        'messenger' => [
            // Un message dont tous les essais échouent est gardé en base (messenger_messages)
            // pour être examiné : messenger:failed:show, messenger:failed:retry.
            'failure_transport' => 'failed',
            'transports' => [
                'async' => [
                    'dsn' => $test ? 'in-memory://' : ($redis ? '%env(MESSENGER_TRANSPORT_DSN)%' : 'sync://'),
                    // Un appel IA raté est déjà enregistré par le handler (scan échoué, analyse en
                    // échec) : on ne réessaie que sur une vraie panne (base, Redis), deux fois.
                    'retry_strategy' => ['max_retries' => 2, 'delay' => 5000, 'multiplier' => 3],
                ],
                'failed' => $test ? 'in-memory://' : 'doctrine://default?queue_name=failed&auto_setup=0',
            ],
            'routing' => [
                AnalyzeScan::class => 'async',
                ReviewCase::class => 'async',
            ],
        ],
    ]);
};
