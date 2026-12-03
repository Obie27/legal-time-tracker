<?php
namespace App\Tests;

use PHPUnit\Framework\TestCase;

// The firm-scope guard: any SQL in the application that touches a firm-owned table must mention firm_id (a filter, or the column
// being inserted). A statement that is deliberately firm-less carries a "firm-scope-ok: reason" comment next to it.
// This catches the forgotten filter before it can leak one firm's rows to another. It reads the source; it needs no database.
final class SqlScopeTest extends TestCase {
    private const TABLES = ['user', 'client', 'matter', 'document', 'time_log', 'contract', 'bundle', 'disbursement', 'invoice', 'invoice_line', 'audit_log',
        'fee_schedule', 'fee_activity', 'fee_tier', 'precedent_source', 'session', 'firm_secret', 'support_grant', 'sso_state',
        'xero_connection', 'xero_consent', 'xero_ref', 'xero_setting', 'xero_sync', 'xero_oauth_state'];

    private static function files(): array {
        $root = dirname(__DIR__);
        $files = array_merge(glob("$root/core/*.php"), glob("$root/core/*/*.php"), glob("$root/modules/*/*.php"), [$root . '/routes/api.php', $root . '/public/index.php']);
        return array_values(array_filter($files, fn ($f) => !str_ends_with($f, 'Migrator.php')));
    }

    // Each SQL statement in a file: adjacent string pieces joined by "." become one. Returns [line, sql] pairs.
    private static function statements(string $source): array {
        $out = [];
        $current = null;
        $line = 0;
        foreach (token_get_all($source) as $t) {
            if (is_array($t) && in_array($t[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
                $current ??= '';
                $line = $line ?: $t[2];
                $current .= $t[1];
                continue;
            }
            if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT], true)) {
                continue; // a comment between pieces does not end the statement
            }
            if ($t === '.' || $t === '"' || (is_array($t) && $t[0] === T_VARIABLE)) {
                continue; // concatenation, or a variable inside a double-quoted string
            }
            if ($current !== null) {
                $out[] = [$line, $current];
            }
            $current = null;
            $line = 0;
        }
        return $out;
    }

    public function testEveryQueryOnAFirmTableMentionsFirmId(): void {
        $problems = [];
        foreach (self::files() as $file) {
            $source = file_get_contents($file);
            $lines = explode("\n", $source);
            foreach (self::statements($source) as [$line, $sql]) {
                if (!preg_match('/\b(SELECT|INSERT|UPDATE|DELETE|REPLACE)\b/', $sql)) {
                    continue;
                }
                foreach (self::TABLES as $table) {
                    if (!preg_match('/\b(FROM|JOIN|UPDATE|INTO)\s+`?' . $table . '`?(\s|$|\()/i', $sql)) {
                        continue;
                    }
                    $window = implode("\n", array_slice($lines, $line - 1, 8));
                    if (!str_contains($sql, 'firm_id') && !str_contains($window, 'firm-scope-ok')) {
                        $problems[] = basename($file) . ":$line touches `$table` without firm_id: " . substr(preg_replace('/\s+/', ' ', $sql), 0, 90);
                    }
                    break;
                }
            }
        }
        $this->assertSame([], $problems, "Queries on firm-owned tables must be scoped:\n" . implode("\n", $problems));
    }

    public function testTheGuardCatchesAMissingFilter(): void {
        $bad = '<?php $s = $pdo->prepare("SELECT * FROM matter WHERE id = ?");';
        $found = array_filter(self::statements($bad), fn ($s) => preg_match('/FROM\s+matter/', $s[1]) && !str_contains($s[1], 'firm_id'));
        $this->assertCount(1, $found);
    }
}
