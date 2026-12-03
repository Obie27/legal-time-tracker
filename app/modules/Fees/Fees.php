<?php
namespace App\Modules\Fees;

use App\Core\ApiException;
use App\Core\Audit;
use App\Core\Db;
use App\Core\Money;
use App\Core\Tenant;
use App\Modules\Billing\Pricing;

// The firm's fee schedule: one settings row, the activities people can time, and the bundle tiers. The Fees page
// edits these; the billing run reads them through load(). Approved invoices keep their own amounts and VAT rate.
class Fees {
    // setting => [min, max, label, whole number?]
    private const BOUNDS = [
        'default_hourly_cents' => [1, 100000000, 'Hourly rate', true], 'per_page_cents' => [1, 100000000, 'Per-page rate', true],
        'flat_fee_cents' => [1, 100000000, 'Fixed fee', true], 'words_per_page' => [50, 5000, 'Words per page', true],
        'short_limit_minutes' => [1, 240, 'Short-drafting limit', true], 'max_revision_rounds' => [0, 20, 'Included revision rounds', true],
        'vat_rate' => [0, 0.3, 'VAT rate', false],
    ];

    // Current fees as one plain array: settings at the top level (money in cents), activities keyed, tiers ascending.
    public static function load(): array {
        $pdo = Db::pdo();
        $stmt = $pdo->prepare('SELECT * FROM fee_schedule WHERE firm_id = ? AND id = 1');
        $stmt->execute([Tenant::id()]);
        $s = $stmt->fetch();
        $fees = [
            'default_hourly_cents' => Money::cents($s['default_hourly']), 'per_page_cents' => Money::cents($s['per_page']),
            'words_per_page' => (int) $s['words_per_page'], 'short_limit_minutes' => (int) $s['short_limit_minutes'],
            'flat_fee_cents' => Money::cents($s['flat_fee']), 'max_revision_rounds' => (int) $s['max_revision_rounds'],
            'vat_rate' => (float) $s['vat_rate'], 'rounding' => $s['rounding'], 'activities' => [], 'tiers' => [],
        ];
        $stmt = $pdo->prepare('SELECT activity_key, label, basis, active FROM fee_activity WHERE firm_id = ? ORDER BY sort, activity_key');
        $stmt->execute([Tenant::id()]);
        foreach ($stmt as $a) {
            $fees['activities'][$a['activity_key']] = ['label' => $a['label'], 'basis' => $a['basis'], 'active' => (bool) $a['active']];
        }
        $stmt = $pdo->prepare('SELECT contracts, name, discount, rate, months FROM fee_tier WHERE firm_id = ? ORDER BY contracts');
        $stmt->execute([Tenant::id()]);
        foreach ($stmt as $t) {
            $fees['tiers'][] = ['contracts' => (int) $t['contracts'], 'name' => $t['name'], 'discount' => $t['discount'],
                'rate_cents' => Money::cents($t['rate']), 'months' => (int) $t['months']];
        }
        return $fees;
    }

    // Replaces the fee settings in one transaction. Only a partner may call this (checked by the route).
    public static function save(string $userId, array $body): array {
        $reason = self::text($body['reason'] ?? null, 'Reason for the change');
        $before = self::load();
        $s = $body['settings'] ?? [];
        $settings = [];
        foreach (self::BOUNDS as $key => [$min, $max, $label, $whole]) {
            $value = $s[$key] ?? null;
            if (!is_numeric($value) || $value < $min || $value > $max) {
                throw ApiException::bad("$label must be between $min and $max");
            }
            if ($whole && (float) $value != (int) $value) {
                throw ApiException::bad("$label must be a whole number");
            }
            $settings[$key] = $value + 0;
        }
        if (!in_array($s['rounding'] ?? null, ['up', 'nearest', 'down'], true)) {
            throw ApiException::bad('Rounding must be up, nearest or down');
        }
        $settings['rounding'] = $s['rounding'];

        $activities = self::cleanActivities($body['activities'] ?? null, $before);
        $tiers = self::cleanTiers($body['tiers'] ?? null);

        $pdo = Db::pdo();
        Db::transaction(function () use ($pdo, $settings, $activities, $tiers) {
            $pdo->prepare('UPDATE fee_schedule SET default_hourly = ?, per_page = ?, words_per_page = ?, short_limit_minutes = ?, flat_fee = ?,
                           max_revision_rounds = ?, vat_rate = ?, rounding = ? WHERE firm_id = ? AND id = 1')
                ->execute([Money::dec((int) $settings['default_hourly_cents']), Money::dec((int) $settings['per_page_cents']), $settings['words_per_page'],
                    $settings['short_limit_minutes'], Money::dec((int) $settings['flat_fee_cents']), $settings['max_revision_rounds'],
                    $settings['vat_rate'], $settings['rounding'], Tenant::id()]);
            $upsert = $pdo->prepare('INSERT INTO fee_activity (firm_id, activity_key, label, basis, active, sort) VALUES (?,?,?,?,?,?)
                                     ON DUPLICATE KEY UPDATE label = VALUES(label), basis = VALUES(basis), active = VALUES(active), sort = VALUES(sort)');
            foreach ($activities as $a) {
                $upsert->execute([Tenant::id(), $a['key'], $a['label'], $a['basis'], $a['active'], $a['sort']]);
            }
            $pdo->prepare('DELETE FROM fee_tier WHERE firm_id = ?')->execute([Tenant::id()]);
            $insert = $pdo->prepare('INSERT INTO fee_tier (firm_id, contracts, name, discount, rate, months) VALUES (?,?,?,?,?,?)');
            foreach ($tiers as $t) {
                $insert->execute([Tenant::id(), $t['contracts'], $t['name'], $t['discount'], Money::dec($t['rate_cents']), $t['months']]);
            }
        });
        $after = self::load();
        Audit::log($userId, 'fees', 'schedule', 'update', $before, $after, $reason);
        return $after;
    }

    // The starting fee schedule for a new firm: the same defaults as the original Schedule of Fees. The firm's partner edits them.
    public static function seedDefaults(string $firmId): void {
        $pdo = Db::pdo();
        $pdo->prepare("INSERT INTO fee_schedule (firm_id, id, default_hourly, per_page, words_per_page, short_limit_minutes, flat_fee, max_revision_rounds, vat_rate, rounding)
                       VALUES (?, 1, 1750.00, 185.00, 450, 15, 2000.00, 2, 0.1500, 'up')")->execute([$firmId]);
        $activity = $pdo->prepare('INSERT INTO fee_activity (firm_id, activity_key, label, basis, active, sort) VALUES (?,?,?,?,1,?)');
        $list = [['complex_drafting', 'Complex drafting / redline', 'hourly'], ['consultation', 'Consultation / meeting / call', 'hourly'], ['research', 'Legal research', 'hourly'],
            ['short_drafting', 'Short drafting / substantive email', 'short_drafting'], ['standard_contract', 'Standard contract (fixed fee)', 'flat'], ['non_billable', 'Non-billable / admin', 'non_billable']];
        foreach ($list as $i => [$key, $label, $basis]) {
            $activity->execute([$firmId, $key, $label, $basis, $i]);
        }
        $tier = $pdo->prepare('INSERT INTO fee_tier (firm_id, contracts, name, discount, rate, months) VALUES (?,?,?,?,?,?)');
        foreach ([[2, 'Essentials Pack', '10%', 1800.00, 3], [4, 'Startup / Launch Pack', '15%', 1700.00, 6], [6, 'Scale-Up Pack', '20%', 1600.00, 9], [10, 'Enterprise Suite', '25%', 1500.00, 12]] as $t) {
            $tier->execute([$firmId, ...$t]);
        }
    }

    // Sets one fee-earner's hourly rate (partner only, with a reason).
    public static function saveRate(string $actorId, string $targetId, array $body): void {
        $stmt = Db::pdo()->prepare('SELECT * FROM `user` WHERE firm_id = ? AND id = ?');
        $stmt->execute([Tenant::id(), $targetId]);
        $target = $stmt->fetch() ?: throw ApiException::notFound('User not found');
        $reason = self::text($body['reason'] ?? null, 'Reason for the change');
        $cents = $body['rate_cents'] ?? null;
        if (!is_int($cents) || $cents < 1 || $cents > 100000000) {
            throw ApiException::bad('Rate must be above zero');
        }
        Db::pdo()->prepare('UPDATE `user` SET hourly_rate = ? WHERE firm_id = ? AND id = ?')->execute([Money::dec($cents), Tenant::id(), $targetId]);
        Audit::log($actorId, 'fees', "user:$targetId", 'update_rate',
            ['name' => $target['name'], 'rate_cents' => Money::cents($target['hourly_rate'])], ['name' => $target['name'], 'rate_cents' => $cents], $reason);
    }

    public static function history(): array {
        $stmt = Db::pdo()->prepare("SELECT a.at, COALESCE(u.name, 'Platform support') AS user_name, a.reason, a.before_json, a.after_json
            FROM audit_log a LEFT JOIN `user` u ON u.firm_id = a.firm_id AND u.id = a.user_id WHERE a.firm_id = ? AND a.entity = 'fees' ORDER BY a.id DESC LIMIT 20");
        $stmt->execute([Tenant::id()]);
        return $stmt->fetchAll();
    }

    private static function text(mixed $v, string $label, int $min = 3): string {
        if (!is_string($v) || mb_strlen(trim($v)) < $min) {
            throw ApiException::bad("$label is required (at least $min characters)");
        }
        return trim($v);
    }

    // Activities not submitted stay as they are: logs refer to them, so they are never deleted.
    private static function cleanActivities(mixed $activities, array $before): array {
        if (!is_array($activities)) {
            throw ApiException::bad('Activities are required');
        }
        $clean = [];
        $seen = [];
        foreach (array_values($activities) as $i => $a) {
            $label = mb_substr(self::text($a['label'] ?? null, 'Activity name', 2), 0, 60);
            if (!isset(Pricing::BASES[$a['basis'] ?? ''])) {
                throw ApiException::bad("Unknown billing basis for $label");
            }
            $key = $a['key'] ?? null;
            if ($key) {
                if (!isset($before['activities'][$key])) {
                    throw ApiException::bad('Unknown activity');
                }
            } else {
                $base = trim(preg_replace('/[^a-z0-9]+/', '_', mb_strtolower($label)), '_') ?: 'activity';
                $key = $base;
                for ($n = 2; isset($before['activities'][$key]) || isset($seen[$key]); $n++) {
                    $key = "{$base}_$n";
                }
            }
            $seen[$key] = true;
            $clean[] = ['key' => $key, 'label' => $label, 'basis' => $a['basis'], 'active' => empty($a['active']) ? 0 : 1, 'sort' => $i];
        }
        if (!array_filter($clean, fn ($a) => $a['active'] && $a['basis'] !== 'non_billable')) {
            throw ApiException::bad('Keep at least one billable activity active');
        }
        return $clean;
    }

    private static function cleanTiers(mixed $tiers): array {
        if (!is_array($tiers)) {
            throw ApiException::bad('Bundle tiers are required');
        }
        $clean = [];
        $counts = [];
        foreach ($tiers as $t) {
            $row = ['contracts' => $t['contracts'] ?? null, 'name' => mb_substr(self::text($t['name'] ?? null, 'Tier name', 2), 0, 60),
                'discount' => mb_substr((string) ($t['discount'] ?? ''), 0, 20), 'rate_cents' => $t['rate_cents'] ?? null, 'months' => $t['months'] ?? null];
            if (!is_int($row['contracts']) || $row['contracts'] < 2) {
                throw ApiException::bad('A bundle tier needs at least 2 contracts');
            }
            if (isset($counts[$row['contracts']])) {
                throw ApiException::bad('Two bundle tiers have the same contract count');
            }
            $counts[$row['contracts']] = true;
            if (!is_int($row['rate_cents']) || $row['rate_cents'] < 1 || $row['rate_cents'] > 100000000) {
                throw ApiException::bad('Bundle rate must be above zero');
            }
            if (!is_int($row['months']) || $row['months'] < 1 || $row['months'] > 36) {
                throw ApiException::bad('Bundle validity must be 1 to 36 months');
            }
            $clean[] = $row;
        }
        if (!$clean) {
            throw ApiException::bad('Keep at least one bundle tier');
        }
        return $clean;
    }
}
