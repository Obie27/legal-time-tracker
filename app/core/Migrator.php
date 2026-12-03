<?php
namespace App\Core;

use PDO;
use RuntimeException;

// Versioned, reversible migrations (global data-custody rule). Files:
//   YYYY-MM-DD_NN_name.sql           forward
//   YYYY-MM-DD_NN_name_rollback.sql  paired rollback, mandatory
// Applied names are recorded in the `migrations` table.
class Migrator {
    public function __construct(private string $dir, private ?PDO $pdo = null) {}

    // Returns [name => ['up' => path, 'down' => path]] sorted by name.
    // Throws if a forward migration has no rollback, or a rollback has no forward file.
    public function discover(): array {
        $found = [];
        foreach (glob($this->dir . '/*.sql') as $path) {
            $file = basename($path, '.sql');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}_\d{2}_[a-z0-9_]+$/', $file)) {
                throw new RuntimeException("Bad migration file name: $file.sql (use YYYY-MM-DD_NN_name.sql)");
            }
            if (str_ends_with($file, '_rollback')) {
                $found[substr($file, 0, -9)]['down'] = $path;
            } else {
                $found[$file]['up'] = $path;
            }
        }
        ksort($found);
        foreach ($found as $name => $pair) {
            if (!isset($pair['up'])) {
                throw new RuntimeException("Rollback without a forward migration: $name");
            }
            if (!isset($pair['down'])) {
                throw new RuntimeException("Migration has no rollback: $name");
            }
        }
        return $found;
    }

    // Read-only: never creates the migrations table (CREATE TABLE commits any open transaction, and a
    // status check must not change the database). up() creates it before it needs it.
    public function applied(): array {
        $exists = $this->pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'migrations'")->fetchColumn();
        if (!$exists) {
            return [];
        }
        return $this->pdo->query('SELECT migration FROM migrations ORDER BY migration')->fetchAll(PDO::FETCH_COLUMN);
    }

    public function pending(): array {
        return array_values(array_diff(array_keys($this->discover()), $this->applied()));
    }

    public function up(): array {
        $this->ensureTable();
        $all = $this->discover();
        $ran = [];
        foreach ($this->pending() as $name) {
            $this->run($all[$name]['up']);
            $this->pdo->prepare('INSERT INTO migrations (migration) VALUES (?)')->execute([$name]);
            $ran[] = $name;
        }
        return $ran;
    }

    // Rolls back only the most recently applied migration.
    public function down(): ?string {
        $applied = $this->applied();
        if (!$applied) {
            return null;
        }
        $name = end($applied);
        $all = $this->discover();
        if (!isset($all[$name])) {
            throw new RuntimeException("Applied migration $name has no file on disk");
        }
        $this->run($all[$name]['down']);
        $this->pdo->prepare('DELETE FROM migrations WHERE migration = ?')->execute([$name]);
        return $name;
    }

    private function run(string $path): void {
        // DDL (CREATE/DROP TABLE) commits implicitly in MySQL and MariaDB, so those migrations
        // cannot be made atomic: keep them small and their rollbacks exact. Data-only migrations
        // (seeds and their rollbacks) are wrapped so a failure part-way leaves nothing changed.
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $this->pdo->exec(file_get_contents($path));
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private function ensureTable(): void {
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS migrations (
            migration VARCHAR(190) NOT NULL PRIMARY KEY,
            executed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }
}
