<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222171500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Scan asynchrone : le statut PENDING (en attente du worker) dans la contrainte chk_scan_status.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE scan DROP CONSTRAINT chk_scan_status');
        $this->addSql("ALTER TABLE scan ADD CONSTRAINT chk_scan_status CHECK (status IN ('SUCCESS', 'PARTIAL', 'FAILED', 'PENDING'))");
    }

    public function down(Schema $schema): void
    {
        // Un scan resté en attente n'a jamais été analysé : il compte comme un échec.
        $this->addSql("UPDATE scan SET status = 'FAILED' WHERE status = 'PENDING'");
        $this->addSql('ALTER TABLE scan DROP CONSTRAINT chk_scan_status');
        $this->addSql("ALTER TABLE scan ADD CONSTRAINT chk_scan_status CHECK (status IN ('SUCCESS', 'PARTIAL', 'FAILED'))");
    }
}
