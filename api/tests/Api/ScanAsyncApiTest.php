<?php

namespace App\Tests\Api;

use App\Entity\Inventory\Scan;
use App\Enum\Inventory\ScanStatus;
use App\Message\AnalyzeScan;
use App\MessageHandler\AnalyzeScanHandler;
use App\Tests\Support\OpenRouterMock;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Le scan asynchrone (POST /api/scans/analyze?async=1, puis GET
 * /api/scans/{id}) et la limite de 20 scans par heure. En test, la file
 * est en mémoire (in-memory://) : on y lit le message, puis on le fait
 * traiter par son handler, comme le ferait le worker.
 *
 * @phpstan-import-type TestUser from ApiTestBase
 */
final class ScanAsyncApiTest extends ApiTestBase
{
    /** Un PNG de 1 × 1 pixel. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    protected function tearDown(): void
    {
        OpenRouterMock::$down = false;
        parent::tearDown();
    }

    /** @param TestUser $user */
    private function upload(array $user, bool $async, string $kind = 'PHOTO'): ResponseInterface
    {
        $path = tempnam(sys_get_temp_dir(), 'scan');
        file_put_contents($path, base64_decode(self::PNG));

        return $this->client->request('POST', '/api/scans/analyze'.($async ? '?async=1' : ''), [
            'headers' => ['Authorization' => 'Bearer '.$user['token'], 'Content-Type' => 'multipart/form-data'],
            'extra' => [
                'parameters' => ['kind' => $kind],
                'files' => ['image' => new UploadedFile($path, 'photo.png', 'image/png', null, true)],
            ],
        ]);
    }

    /** @return list<AnalyzeScan> les messages partis dans la file, à lire juste après la requête */
    private function queued(): array
    {
        $transport = static::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return array_values(array_filter(
            array_map(static fn ($envelope) => $envelope->getMessage(), $transport->getSent()),
            static fn (object $m) => $m instanceof AnalyzeScan,
        ));
    }

    private function work(AnalyzeScan $message): void
    {
        static::getContainer()->get(AnalyzeScanHandler::class)($message);
    }

    public function testTheWorkerGivesTheSameResultAsTheSynchronousScan(): void
    {
        $alice = $this->signUp('alice');
        $sync = $this->upload($alice, false)->toArray();
        self::assertResponseStatusCodeSame(201);

        $response = $this->upload($alice, true);
        self::assertResponseStatusCodeSame(202);
        $accepted = $response->toArray();
        self::assertSame('pending', $accepted['state']);
        self::assertSame('PENDING', $accepted['status']);
        self::assertNull($accepted['suggestion']);
        self::assertStringEndsWith('/api/scans/'.$accepted['scanId'], $response->getHeaders()['location'][0]);

        $messages = $this->queued();
        self::assertCount(1, $messages, 'un message AnalyzeScan dans la file');
        self::assertSame($accepted['scanId'], $messages[0]->scanId);

        self::assertSame('pending', $this->call('GET', '/api/scans/'.$accepted['scanId'], $alice)->toArray()['state'], 'pas encore analysé');

        $this->work($messages[0]);

        $done = $this->call('GET', '/api/scans/'.$accepted['scanId'], $alice)->toArray();
        self::assertResponseIsSuccessful();
        self::assertSame('done', $done['state']);
        foreach (['kind', 'status', 'model', 'suggestion', 'error'] as $field) {
            self::assertSame($sync[$field], $done[$field], $field.' : même résultat qu\'en synchrone');
        }

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $syncScan = $em->find(Scan::class, $sync['scanId']);
        $asyncScan = $em->find(Scan::class, $accepted['scanId']);
        self::assertNotNull($syncScan);
        self::assertNotNull($asyncScan);
        self::assertSame(ScanStatus::Success, $asyncScan->getStatus());
        self::assertSame('openrouter', $asyncScan->getProvider());
        self::assertNotNull($asyncScan->getDurationMs());
        // Tout sauf les durées, qui varient d'un appel à l'autre.
        $trace = static function (Scan $s): array {
            $raw = array_diff_key($s->getRawData() ?? [], ['modelMs' => true]);
            $raw['attempts'] = array_map(static fn (array $a): array => array_diff_key($a, ['ms' => true]), $raw['attempts'] ?? []);

            return $raw;
        };
        self::assertEquals($trace($syncScan), $trace($asyncScan), 'même trace : modèle, échecs, réponse, image');

        $this->work($messages[0]);
        self::assertSame('done', $this->call('GET', '/api/scans/'.$accepted['scanId'], $alice)->toArray()['state'], 'un message rejoué ne refait rien');
    }

    public function testAFailedAsynchronousScanIsRecorded(): void
    {
        OpenRouterMock::$down = true;
        $alice = $this->signUp('alice');
        $id = $this->upload($alice, true)->toArray()['scanId'];
        $this->work($this->queued()[0]);

        $body = $this->call('GET', '/api/scans/'.$id, $alice)->toArray();
        self::assertSame('failed', $body['state']);
        self::assertNull($body['suggestion']);
        self::assertNotNull($body['error']);
        $scan = static::getContainer()->get(EntityManagerInterface::class)->find(Scan::class, $id);
        self::assertCount(4, $scan?->getRawData()['attempts'] ?? [], 'l\'échec de chaque modèle est gardé, comme en synchrone');
    }

    public function testAScanIsOnlyVisibleToItsProfile(): void
    {
        $alice = $this->signUp('alice');
        $bob = $this->signUp('bob');
        $id = $this->upload($alice, true)->toArray()['scanId'];

        $this->call('GET', '/api/scans/'.$id, $bob);
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheTwentyFirstScanOfTheHourIsRefused(): void
    {
        $alice = $this->signUp('alice');
        for ($i = 1; $i <= 20; ++$i) {
            $this->upload($alice, true);
            self::assertResponseStatusCodeSame(202, 'scan n°'.$i);
        }

        $response = $this->upload($alice, false);
        self::assertResponseStatusCodeSame(429);
        $retryAfter = (int) $response->getHeaders(false)['retry-after'][0];
        self::assertGreaterThan(0, $retryAfter);
        self::assertLessThanOrEqual(3600, $retryAfter);
        self::assertStringContainsString('20 scans dans l’heure', $response->toArray(false)['detail'], 'dans la langue du compte (fr)');

        $bob = $this->signUp('bob');
        $this->upload($bob, true);
        self::assertResponseStatusCodeSame(202, 'la limite est par compte');
    }

    public function testARefusedPhotoDoesNotCount(): void
    {
        $alice = $this->signUp('alice');
        $this->upload($alice, true, 'BARCODE');
        self::assertResponseStatusCodeSame(422);
        self::assertSame([], $this->queued(), 'rien dans la file');
    }
}
