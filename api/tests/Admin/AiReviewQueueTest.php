<?php

namespace App\Tests\Admin;

use App\Entity\Identity\Account;
use App\Entity\Identity\Profile;
use App\Entity\Inventory\Item;
use App\Entity\Moderation\AiReview;
use App\Entity\Notification\Report;
use App\Entity\Place\Place;
use App\Entity\Place\Room;
use App\Entity\Sharing\ItemComment;
use App\Enum\Identity\ProfileType;
use App\Enum\Moderation\AiReviewStatus;
use App\Enum\Notification\ModerationTargetType;
use App\Enum\Notification\ReportReason;
use App\Enum\Notification\ReportStatus;
use App\Message\ReviewCase;
use App\MessageHandler\ReviewCaseHandler;
use App\Tests\Support\OpenRouterMock;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * La pré-analyse IA dans le worker : le bouton du back-office et la
 * pipeline planifiée envoient un message ReviewCase ; le handler passe par
 * AiModerator, donc le seuil de 95 % et le journal ne changent pas.
 *
 * Le client garde le même noyau d'une requête à l'autre (disableReboot) :
 * la file en mémoire survit, et la marque « en cours » est sur disque (cache.ai_queue).
 */
final class AiReviewQueueTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Account $admin;
    private Profile $author;
    private Profile $reporter;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->client->setServerParameter('HTTP_ACCEPT_LANGUAGE', 'fr');
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->admin = $this->profile('camille', admin: true)->getAccount();
        $this->author = $this->profile('mathis');
        $this->reporter = $this->profile('julie');
        $this->client->loginUser($this->admin, 'admin');
        OpenRouterMock::$down = false;
        OpenRouterMock::$prompts = [];
    }

    private function profile(string $username, bool $admin = false): Profile
    {
        $account = new Account($username.'@exemple.fr');
        if ($admin) {
            $account->setRoles([Account::ROLE_ADMIN])->setTotpSecret(BackOfficeTest::TOTP_SECRET);
        }
        $profile = new Profile($account, ProfileType::Adult, ucfirst($username), 'Test', new \DateTimeImmutable('1990-01-01'), $username);
        $this->em->persist($account);
        $this->em->persist($profile);
        $this->em->flush();

        return $profile;
    }

    private function reportedComment(): Report
    {
        $place = new Place($this->reporter, 'Maison');
        $room = new Room($place, 'Chambre');
        $veste = new Item($this->reporter, 'Veste en jean', $room);
        $comment = new ItemComment($this->author, $veste, 'Belle veste !');
        $report = new Report($this->reporter, ModerationTargetType::Comment, $comment->getId(), ReportReason::Harassment, 'Je ne l’aime pas');
        foreach ([$place, $room, $veste, $comment, $report] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        return $report;
    }

    /** @param array<string, mixed> $answer */
    private function answer(array $answer): void
    {
        OpenRouterMock::$moderation = $answer + ['summary' => 'Résumé.', 'justification' => ['Raison.'], 'evidence' => ['Fait.'], 'message' => null];
    }

    /** @return list<ReviewCase> */
    private function queued(): array
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return array_values(array_filter(
            array_map(static fn ($envelope) => $envelope->getMessage(), $transport->getSent()),
            static fn (object $m) => $m instanceof ReviewCase,
        ));
    }

    private function work(ReviewCase $message): void
    {
        self::getContainer()->get(ReviewCaseHandler::class)($message);
    }

    private function latestReview(Report $report): ?AiReview
    {
        $this->em->clear();

        return $this->em->getRepository(AiReview::class)->findOneBy(['report' => $report->getId()], ['createdAt' => 'DESC']);
    }

    public function testTheButtonQueuesTheReviewAndTheWorkerAppliesItAboveTheThreshold(): void
    {
        $report = $this->reportedComment();
        $url = '/admin/signalements/'.$report->getId();

        $crawler = $this->client->request('GET', $url);
        $this->client->submit($crawler->selectButton('Analyser avec l’IA')->form());
        self::assertResponseRedirects($url);

        $messages = $this->queued();
        self::assertCount(1, $messages, 'le bouton envoie un message, sans appeler l\'IA');
        self::assertSame([ReviewCase::REPORT, (string) $report->getId(), (string) $this->admin->getId()], [$messages[0]->type, $messages[0]->id, $messages[0]->requestedBy]);
        self::assertSame([], OpenRouterMock::$prompts, 'aucun appel aux modèles dans la requête');
        self::assertNull($this->latestReview($report));

        $this->client->followRedirect();
        self::assertSelectorTextContains('section[aria-labelledby=pre-analyse-ia]', 'Analyse en cours');
        self::assertSelectorExists('meta[http-equiv=refresh]', 'la page se recharge jusqu\'au résultat');
        self::assertSelectorNotExists('section[aria-labelledby=pre-analyse-ia] button', 'pas de second lancement pendant l\'analyse');

        $this->answer(['verdict' => 'DISMISS', 'confidence' => 98]);
        $this->work($messages[0]);

        $review = $this->latestReview($report);
        self::assertSame(AiReviewStatus::Applied, $review?->getStatus(), '98 % ≥ 95 % : appliquée seule');
        self::assertTrue($review->getRequestedBy()?->getId()->equals($this->admin->getId()), 'demandée par l\'administrateur');
        $handled = $this->em->find(Report::class, $report->getId());
        self::assertSame(ReportStatus::Dismissed, $handled?->getStatus());
        self::assertSame(Account::AI_MODERATOR_ID, (string) $handled->getHandledBy()?->getId(), 'traité au nom de la modération IA');
        self::assertCount(1, $review->getAttempts(), 'la trace des modèles essayés est gardée');

        $this->client->request('GET', $url);
        self::assertSelectorTextNotContains('section[aria-labelledby=pre-analyse-ia]', 'Analyse en cours');
        self::assertSelectorTextContains('section[aria-labelledby=pre-analyse-ia]', 'Appliquée par l’IA');
    }

    public function testBelowTheThresholdTheWorkerOnlyProposes(): void
    {
        $report = $this->reportedComment();
        $this->answer(['verdict' => 'DISMISS', 'confidence' => 80]);
        $this->work(new ReviewCase(ReviewCase::REPORT, (string) $report->getId()));

        self::assertSame(AiReviewStatus::Proposed, $this->latestReview($report)?->getStatus());
        self::assertSame(ReportStatus::Open, $this->em->find(Report::class, $report->getId())?->getStatus(), 'le signalement attend un administrateur');
    }

    public function testAReportHandledMeanwhileIsNotReviewed(): void
    {
        $report = $this->reportedComment();
        $report->dismiss($this->admin, 'Traité à la main.');
        $this->em->flush();

        $this->work(new ReviewCase(ReviewCase::REPORT, (string) $report->getId()));
        self::assertNull($this->latestReview($report));
    }

    public function testThePipelineQueuesEachCaseOnce(): void
    {
        $report = $this->reportedComment();
        $tester = new CommandTester((new Application(self::$kernel))->find('app:moderation:ai-review'));

        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
        self::assertCount(1, $this->queued());
        self::assertStringContainsString('1 dossier(s) envoyé(s)', $tester->getDisplay());

        $tester->execute([]);
        self::assertCount(1, $this->queued(), 'déjà dans la file : pas renvoyé');
        self::assertStringContainsString('1 déjà dans la file', $tester->getDisplay());

        $this->answer(['verdict' => 'DISMISS', 'confidence' => 99]);
        $this->work($this->queued()[0]);
        $review = $this->latestReview($report);
        self::assertNotNull($review);
        self::assertSame(AiReviewStatus::Applied, $review->getStatus());
        self::assertNull($review->getRequestedBy(), 'pipeline planifiée : personne ne l\'a demandée');
    }
}
