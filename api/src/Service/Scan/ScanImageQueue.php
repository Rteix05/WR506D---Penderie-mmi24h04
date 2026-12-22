<?php

namespace App\Service\Scan;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * La photo d'un scan asynchrone, le temps que le worker l'analyse. Elle
 * attend dans var/scan-queue (volume Docker partagé par l'API et le
 * worker), jamais dans Redis : un message reste léger, et une photo de
 * 8 Mo n'encombre pas la file. Supprimée dès l'analyse faite, réussie ou non.
 */
final class ScanImageQueue
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/var/scan-queue')]
        private readonly string $dir,
        private readonly Filesystem $fs = new Filesystem(),
    ) {
    }

    public function put(string $scanId, string $bytes, string $mimeType): void
    {
        $this->fs->dumpFile($this->path($scanId), $mimeType."\n".$bytes);
    }

    /** @return array{bytes: string, mime: string}|null null si la photo n'est plus là */
    public function take(string $scanId): ?array
    {
        $path = $this->path($scanId);
        if (!is_file($path)) {
            return null;
        }
        [$mime, $bytes] = explode("\n", (string) file_get_contents($path), 2) + [1 => ''];

        return ['bytes' => $bytes, 'mime' => $mime];
    }

    public function remove(string $scanId): void
    {
        $this->fs->remove($this->path($scanId));
    }

    private function path(string $scanId): string
    {
        // L'identifiant vient de nous (UUID), mais on ne fabrique jamais un chemin avec autre chose.
        if (1 !== preg_match('/^[0-9a-f-]{36}$/', $scanId)) {
            throw new \InvalidArgumentException('Identifiant de scan invalide.');
        }

        return $this->dir.'/'.$scanId;
    }
}
