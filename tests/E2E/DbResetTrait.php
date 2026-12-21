<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use Doctrine\ORM\EntityManagerInterface;

/**
 * Shared schema reset for the E2E suite. Used by both the Panther base
 * (`E2ETestCase`) and in-process `WebTestCase` tests, which can't share a base
 * class, so the truncate logic lives here to avoid drifting copies.
 */
trait DbResetTrait
{
    /**
     * The current kernel's EntityManager, cleared. Fetch it again after every request.
     * The test client boots a new kernel before each request after the first (it always
     * has), and since Symfony 8.2 a repository from the manager fetched before that is
     * bound to yet another manager: the old manager's clear() doesn't reach it, so a
     * second read of an entity returns the old object, and changes to an entity loaded
     * through it aren't flushed. The old manager's DQL, raw SQL and new entities still
     * work, which is why many tests kept passing; fetching again avoids the difference.
     */
    protected function freshEm(): EntityManagerInterface
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        return $em;
    }

    /** Truncate every app table so each test starts from a known-empty schema. */
    protected function truncateAll(EntityManagerInterface $em): void
    {
        $conn = $em->getConnection();
        $tables = $conn->fetchFirstColumn(
            'SELECT table_name FROM information_schema.tables WHERE table_schema = ?',
            [$conn->getDatabase()]
        );

        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach ($tables as $table) {
            if (\in_array($table, ['doctrine_migration_versions', 'messenger_messages'], true)) {
                continue;
            }
            $conn->executeStatement('TRUNCATE TABLE ' . $conn->quoteIdentifier($table));
        }
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=1');
    }
}
