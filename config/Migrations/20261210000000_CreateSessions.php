<?php
declare(strict_types=1);

use Migrations\AbstractMigration;
use Phinx\Db\Adapter\MysqlAdapter;

/**
 * Server-side session storage for CakePHP's DatabaseSession handler so
 * container redeploys or restarts do not sign out active users.
 *
 * NOTE: docker-start.sh does not run migrations, so on Railway apply the
 * equivalent SQL by hand before deploying the code that switches
 * Session.defaults to `database`, then record it with mark_migrated:
 *
 *   CREATE TABLE sessions (
 *     id CHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 *     created DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
 *     modified DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 *     data MEDIUMBLOB NULL,
 *     expires INT UNSIGNED NULL,
 *     PRIMARY KEY (id),
 *     KEY sessions_expires (expires)
 *   ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
 *   php bin/cake.php migrations mark_migrated --target 20261210000000 --only
 */
class CreateSessions extends AbstractMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        $this->table('sessions', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'char', [
                'limit' => 40,
                'null' => false,
                'encoding' => 'ascii',
                'collation' => 'ascii_bin',
            ])
            ->addColumn('created', 'datetime', [
                'null' => true,
                'default' => 'CURRENT_TIMESTAMP',
            ])
            ->addColumn('modified', 'datetime', [
                'null' => true,
                'default' => 'CURRENT_TIMESTAMP',
                'update' => 'CURRENT_TIMESTAMP',
            ])
            ->addColumn('data', 'blob', [
                'limit' => MysqlAdapter::BLOB_MEDIUM,
                'null' => true,
                'default' => null,
            ])
            ->addColumn('expires', 'integer', [
                'signed' => false,
                'null' => true,
                'default' => null,
            ])
            ->addIndex(['expires'], ['name' => 'sessions_expires'])
            ->create();
    }
}
