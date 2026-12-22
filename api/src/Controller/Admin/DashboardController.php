<?php

namespace App\Controller\Admin;

use App\Service\Admin\DashboardStats;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Le tableau de bord du back-office (maquette « Admin — Tableau de bord ») :
 * quatre indicateurs, les nouveaux inscrits de la semaine, ce qui est à
 * traiter en priorité et les dernières transactions. Réservé à ROLE_ADMIN
 * (access_control).
 *
 * Les indicateurs (comptages sur toutes les tables) sont gardés 60 s dans
 * le cache applicatif (Redis s'il est là) : recharger la page ou passer
 * d'un écran à l'autre ne relance pas les requêtes. « À traiter en
 * priorité » et les transactions restent lus à chaque fois.
 */
final class DashboardController extends AbstractController
{
    public const CACHE_TTL = 60;

    public function __construct(
        private readonly DashboardStats $stats,
        private readonly ClockInterface $clock,
        private readonly CacheInterface $cache,
    ) {
    }

    #[Route('/admin', name: 'admin_dashboard', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        // La date du jour et l'initiale des jours dans la langue de la page.
        $locale = $request->getLocale();
        $today = new \IntlDateFormatter($locale, \IntlDateFormatter::FULL, \IntlDateFormatter::NONE, null, null, 'ja' === $locale ? 'y年M月d日 EEEE' : 'EEEE d MMMM y');
        $kpis = $this->cache->get('admin.dashboard.kpis', function (ItemInterface $item): array {
            $item->expiresAfter(self::CACHE_TTL);

            return [
                'accounts' => $this->stats->accounts(),
                'scans' => $this->stats->scans(),
                'loans' => $this->stats->loans(),
                'possessions' => $this->stats->possessions(),
                'signups' => $this->stats->signupsLastWeek(),
            ];
        });
        $days = $kpis['signups'];
        $weekday = new \IntlDateFormatter($locale, \IntlDateFormatter::FULL, \IntlDateFormatter::NONE, null, null, 'EEEEE');

        return $this->render('admin/dashboard.html.twig', [
            'today' => ucfirst((string) $today->format($this->clock->now())),
            'accounts' => $kpis['accounts'],
            'scans' => $kpis['scans'],
            'loans' => $kpis['loans'],
            'possessions' => $kpis['possessions'],
            'signups' => array_map(static fn (array $d) => $d + ['letter' => mb_strtoupper((string) $weekday->format($d['date']))], $days),
            'signupsMax' => max(1, ...array_column($days, 'count')),
            'priorities' => $this->stats->priorities(),
            'orders' => $this->stats->latestOrders(),
        ]);
    }
}
