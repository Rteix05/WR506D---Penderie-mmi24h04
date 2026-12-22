<?php

namespace App\Controller\Inventory;

use App\Entity\Identity\Account;
use App\Entity\Inventory\Scan;
use App\Enum\Inventory\ScanKind;
use App\Enum\Inventory\ScanStatus;
use App\Message\AnalyzeScan;
use App\Security\CurrentProfile;
use App\Service\Scan\ScanAnalyzer;
use App\Service\Scan\ScanImageQueue;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Analyse d'une photo par l'IA : l'app envoie l'image, l'API renvoie de
 * quoi pré-remplir la fiche. Rien n'est créé côté inventaire ; l'app crée
 * ensuite l'objet ou le vêtement avec les champs que l'utilisateur garde.
 *
 * L'image n'est pas conservée (pas encore de stockage S3) : seule la trace
 * Scan l'est, y compris quand l'analyse échoue — l'app bascule alors sur
 * la saisie manuelle.
 *
 * Deux modes :
 *  - synchrone (par défaut, ce qu'utilise l'app) : la réponse (201) porte
 *    le résultat ; la requête dure le temps de l'analyse ;
 *  - asynchrone (?async=1) : la réponse (202) part tout de suite avec
 *    l'identifiant du scan, « pending » ; le worker Messenger analyse la
 *    photo, et GET /api/scans/{id} donne le résultat quand il est prêt.
 *
 * 20 scans par heure et par compte (fenêtre glissante, limiteur « scan ») :
 * les modèles gratuits d'OpenRouter ont un quota, un seul compte ne doit pas
 * l'épuiser. Au-delà : 429, avec Retry-After.
 */
final class ScanController extends AbstractController
{
    /** Au-delà, l'envoi en base64 à OpenRouter devient lent pour rien. */
    private const MAX_BYTES = 8 * 1024 * 1024;

    /** Les formats acceptés par les modèles de vision d'OpenRouter. */
    private const MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(
        private readonly CurrentProfile $current,
        private readonly ScanAnalyzer $analyzer,
        private readonly ScanImageQueue $images,
        private readonly MessageBusInterface $bus,
        private readonly EntityManagerInterface $em,
        private readonly TranslatorInterface $translator,
        #[Autowire(service: 'limiter.scan')]
        private readonly RateLimiterFactoryInterface $scanLimiter,
    ) {
    }

    /** Multipart : kind (PHOTO | LABEL_OCR) et image (fichier). Query : async=1 pour le mode asynchrone. */
    #[Route('/api/scans/analyze', name: 'api_scan_analyze', methods: ['POST'])]
    public function analyze(Request $request): JsonResponse
    {
        $kind = ScanKind::from((string) $request->request->get('kind', ScanKind::Photo->value));
        $file = $request->files->get('image');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            throw new BadRequestHttpException('Le champ « image » doit contenir une photo.');
        }
        if ($file->getSize() > self::MAX_BYTES) {
            throw new BadRequestHttpException('Image trop lourde (8 Mo au plus).');
        }
        $bytes = (string) file_get_contents($file->getPathname());
        $info = @getimagesizefromstring($bytes);
        $mimeType = false === $info ? null : $info['mime'];
        if (!\in_array($mimeType, self::MIME_TYPES, true)) {
            throw new BadRequestHttpException('Formats acceptés : JPEG, PNG, WebP.');
        }
        if (!\in_array($kind, [ScanKind::Photo, ScanKind::LabelOcr], true)) {
            // 422 comme avant (ScanAnalyzer le refusait) : vérifié ici pour qu'un scan asynchrone ne parte pas pour rien.
            throw new UnprocessableEntityHttpException('Seuls les scans PHOTO et LABEL_OCR passent par l\'analyse d\'image ; le code-barres et le QR code se décodent dans l\'app.');
        }

        // Compté après la validation : une photo refusée ne consomme pas de scan.
        $limited = $this->limit($request);
        if (null !== $limited) {
            return $limited;
        }

        $profile = $this->current->get();
        if ($request->query->getBoolean('async')) {
            $scan = new Scan($profile, $kind, ScanStatus::Pending, provider: ScanAnalyzer::PROVIDER);
            $this->em->persist($scan);
            $this->em->flush();
            $id = (string) $scan->getId();
            $this->images->put($id, $bytes, $mimeType);
            $this->bus->dispatch(new AnalyzeScan($id));

            // Sans Redis (sync://), l'analyse vient d'avoir lieu : la réponse le dit déjà.
            $this->em->refresh($scan);
            $response = $this->json($this->describe($scan), Response::HTTP_ACCEPTED);
            $response->headers->set('Location', $this->generateUrl('api_scan_show', ['id' => $id]));

            return $response;
        }

        $result = $this->analyzer->analyze($profile, $kind, $bytes, $mimeType);
        $scan = $result['scan'];

        return $this->json([
            'scanId' => (string) $scan->getId(),
            'kind' => $scan->getKind()->value,
            'status' => $scan->getStatus()->value,
            'model' => $scan->getRawData()['model'] ?? null,
            'suggestion' => $result['suggestion'],
            'error' => $result['error'],
        ], Response::HTTP_CREATED);
    }

    /**
     * Où en est un scan : state = pending (le worker ne l'a pas encore
     * analysé) | done (réussi ou partiel, avec la suggestion) | failed.
     * Seulement les scans du profil actif.
     */
    #[Route('/api/scans/{id}', name: 'api_scan_show', methods: ['GET'], requirements: ['id' => Requirement::UUID])]
    public function show(string $id): JsonResponse
    {
        $scan = $this->em->find(Scan::class, $id);
        if (null === $scan || !$scan->getProfile()->getId()->equals($this->current->get()->getId())) {
            throw new NotFoundHttpException('Scan introuvable.');
        }

        return $this->json($this->describe($scan));
    }

    /** @return array<string, mixed> */
    private function describe(Scan $scan): array
    {
        $result = $this->analyzer->result($scan);

        return [
            'scanId' => (string) $scan->getId(),
            'kind' => $scan->getKind()->value,
            'state' => match ($scan->getStatus()) {
                ScanStatus::Pending => 'pending',
                ScanStatus::Failed => 'failed',
                default => 'done',
            },
            'status' => $scan->getStatus()->value,
            'model' => $scan->getRawData()['model'] ?? null,
            'suggestion' => $result['suggestion'],
            'error' => $result['error'],
        ];
    }

    /** null si le scan peut partir ; sinon la réponse 429, dans la langue du compte. */
    private function limit(Request $request): ?JsonResponse
    {
        $account = $this->getUser();
        $key = $account instanceof Account ? (string) $account->getId() : (string) $request->getClientIp();
        $limit = $this->scanLimiter->create($key)->consume();
        if ($limit->isAccepted()) {
            return null;
        }
        $retryAfter = max(1, $limit->getRetryAfter()->getTimestamp() - time());
        $locale = $account instanceof Account ? substr($account->getLocale(), 0, 2) : ($request->getPreferredLanguage(['fr', 'en', 'ja']) ?? 'fr');
        $message = $this->translator->trans('scan.rateLimited', ['minutes' => (int) ceil($retryAfter / 60), 'limit' => $limit->getLimit()], 'api', $locale);

        return new JsonResponse(
            ['title' => 'Too Many Requests', 'status' => Response::HTTP_TOO_MANY_REQUESTS, 'detail' => $message],
            Response::HTTP_TOO_MANY_REQUESTS,
            ['Retry-After' => (string) $retryAfter, 'Content-Type' => 'application/problem+json'],
        );
    }
}
