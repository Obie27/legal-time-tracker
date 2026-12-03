<?php
namespace App\Modules\Tracker;

use App\Core\ApiException;
use App\Core\Audit;
use App\Core\Clock;
use App\Core\Db;
use App\Core\Env;
use App\Core\Money;
use App\Core\Tenant;
use App\Core\Time;
use App\Core\Uuid;
use App\Modules\Billing\Pricing;
use App\Modules\Fees\Fees;

// Clients, matters, documents (our own viewer), standard contracts, bundles and disbursements: the things time is logged against.
class Directory {
    public const MAX_UPLOAD_BYTES = 20 * 1024 * 1024;

    private static function text(mixed $v, string $label, int $min = 2): string {
        if (!is_string($v) || mb_strlen(trim($v)) < $min) {
            throw ApiException::bad("$label is required (at least $min characters)");
        }
        return trim($v);
    }

    private static function one(string $sql, array $args): ?array {
        $stmt = Db::pdo()->prepare($sql);
        $stmt->execute($args);
        return $stmt->fetch() ?: null;
    }

    // Everything the screens need to fill their dropdowns and tables, in one call.
    public static function setup(): array {
        $pdo = Db::pdo();
        $fees = Fees::load();
        $now = Clock::utcStamp();
        $firm = Tenant::id();
        $list = function (string $sql) use ($pdo, $firm): array {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$firm]);
            return $stmt->fetchAll();
        };
        $bundles = [];
        foreach ($list('SELECT b.*, c.name AS client_name, (SELECT COUNT(*) FROM contract k WHERE k.firm_id = b.firm_id AND k.bundle_id = b.id) AS used
                        FROM bundle b JOIN client c ON c.firm_id = b.firm_id AND c.id = b.client_id WHERE b.firm_id = ? ORDER BY b.purchased_at DESC') as $b) {
            $bundles[] = [
                'id' => $b['id'], 'client_id' => $b['client_id'], 'client_name' => $b['client_name'], 'contracts_total' => (int) $b['contracts_total'],
                'price_cents' => Money::cents($b['price']), 'purchased_at' => Time::iso($b['purchased_at']), 'expires_at' => Time::iso($b['expires_at']),
                'invoice_id' => $b['invoice_id'], 'used' => (int) $b['used'], 'remaining' => (int) $b['contracts_total'] - (int) $b['used'],
                'expired' => $b['expires_at'] < $now,
            ];
        }
        $contracts = [];
        foreach ($list('SELECT k.*, m.ref AS matter_ref FROM contract k JOIN matter m ON m.firm_id = k.firm_id AND m.id = k.matter_id WHERE k.firm_id = ? ORDER BY k.created_at DESC') as $k) {
            $contracts[] = [
                'id' => $k['id'], 'matter_id' => $k['matter_id'], 'matter_ref' => $k['matter_ref'], 'title' => $k['title'], 'fee_cents' => Money::cents($k['fee']),
                'revision_rounds' => (int) $k['revision_rounds'], 'hourly_notice_at' => Time::iso($k['hourly_notice_at']), 'bundle_id' => $k['bundle_id'],
                'invoice_id' => $k['invoice_id'], 'created_at' => Time::iso($k['created_at']),
            ];
        }
        $disbursements = [];
        foreach ($list('SELECT d.*, m.ref AS matter_ref FROM disbursement d JOIN matter m ON m.firm_id = d.firm_id AND m.id = d.matter_id WHERE d.firm_id = ? ORDER BY d.disb_date DESC') as $d) {
            $disbursements[] = [
                'id' => $d['id'], 'matter_id' => $d['matter_id'], 'matter_ref' => $d['matter_ref'], 'date' => $d['disb_date'], 'description' => $d['description'],
                'amount_cents' => Money::cents($d['amount']), 'client_approved_at' => Time::iso($d['client_approved_at']), 'invoice_id' => $d['invoice_id'],
            ];
        }
        return [
            'activities' => $fees['activities'], 'tiers' => $fees['tiers'], 'max_revision_rounds' => $fees['max_revision_rounds'], 'flat_fee_cents' => $fees['flat_fee_cents'],
            'clients' => $list('SELECT id, name, email, vat_number FROM client WHERE firm_id = ? ORDER BY name'),
            'matters' => $list('SELECT m.id, m.client_id, m.ref, m.title, c.name AS client_name FROM matter m JOIN client c ON c.firm_id = m.firm_id AND c.id = m.client_id WHERE m.firm_id = ? ORDER BY m.ref'),
            'documents' => array_map(fn ($d) => $d + ['uploaded_at' => Time::iso($d['uploaded_at'])],
                $list('SELECT id, matter_id, title, size_bytes, uploaded_at FROM document WHERE firm_id = ? ORDER BY uploaded_at DESC')),
            'contracts' => $contracts, 'bundles' => $bundles, 'disbursements' => $disbursements,
        ];
    }

    public static function addClient(string $userId, array $b): array {
        $client = ['id' => Uuid::v4(), 'name' => self::text($b['name'] ?? null, 'Name'), 'email' => ($b['email'] ?? null) ?: null, 'vat_number' => ($b['vat_number'] ?? null) ?: null];
        Db::pdo()->prepare('INSERT INTO client (firm_id, id, name, email, vat_number) VALUES (?,?,?,?,?)')->execute([Tenant::id(), ...array_values($client)]);
        Audit::log($userId, 'client', $client['id'], 'create', null, $client);
        return $client;
    }

    public static function addMatter(string $userId, array $b): array {
        if (!self::one('SELECT id FROM client WHERE firm_id = ? AND id = ?', [Tenant::id(), $b['client_id'] ?? ''])) {
            throw ApiException::bad('Client not found');
        }
        $matter = ['id' => Uuid::v4(), 'client_id' => $b['client_id'], 'ref' => self::text($b['ref'] ?? null, 'Reference'), 'title' => self::text($b['title'] ?? null, 'Title')];
        if (self::one('SELECT id FROM matter WHERE firm_id = ? AND ref = ?', [Tenant::id(), $matter['ref']])) {
            throw ApiException::conflict('That matter reference already exists');
        }
        Db::pdo()->prepare('INSERT INTO matter (firm_id, id, client_id, ref, title) VALUES (?,?,?,?,?)')->execute([Tenant::id(), ...array_values($matter)]);
        Audit::log($userId, 'matter', $matter['id'], 'create', null, $matter);
        return $matter;
    }

    // ---------- documents (the own-viewer document source) ----------
    private static function storageDir(): string {
        $dir = Env::get('STORAGE_PATH') ?: __DIR__ . '/../../storage';
        $dir .= '/' . Tenant::id() . '/documents'; // one folder per firm
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        return $dir;
    }

    public static function upload(string $userId, string $matterId, string $title, string $bytes): array {
        if (!self::one('SELECT id FROM matter WHERE firm_id = ? AND id = ?', [Tenant::id(), $matterId])) {
            throw ApiException::bad('Matter not found');
        }
        $title = self::text($title, 'Title', 1);
        if ($bytes === '') {
            throw ApiException::bad('Empty file');
        }
        if (strlen($bytes) > self::MAX_UPLOAD_BYTES) {
            throw new ApiException(413, 'File is too large (20 MB limit)');
        }
        // Word files are converted to PDF once, here, so what is stored and viewed is always a PDF.
        if (\App\Core\Convert::isDocx($bytes)) {
            $bytes = \App\Core\Convert::docxToPdf($bytes);
            if (strlen($bytes) > self::MAX_UPLOAD_BYTES) {
                throw new ApiException(413, 'The converted PDF is too large (20 MB limit)');
            }
        }
        // Validated by content, not by the name or type the browser sent.
        if (substr($bytes, 0, 5) !== '%PDF-' || (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) !== 'application/pdf') {
            throw ApiException::bad('Only PDF and Word (.docx) files are accepted');
        }
        \App\Modules\Firms\Firms::assertStorageRoom(strlen($bytes));
        $id = Uuid::v4();
        $stored = "$id.pdf"; // generated name: the uploaded file's own name is never used on disk
        file_put_contents(self::storageDir() . '/' . $stored, $bytes);
        Db::pdo()->prepare('INSERT INTO document (firm_id, id, matter_id, title, stored_name, size_bytes, uploaded_by, uploaded_at) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([Tenant::id(), $id, $matterId, $title, $stored, strlen($bytes), $userId, Clock::utcStamp()]);
        Audit::log($userId, 'document', $id, 'upload', null, ['matter_id' => $matterId, 'title' => $title, 'size_bytes' => strlen($bytes)]);
        return ['id' => $id, 'title' => $title];
    }

    public static function fileBytes(string $id): string {
        $doc = self::one('SELECT stored_name FROM document WHERE firm_id = ? AND id = ?', [Tenant::id(), $id]) ?: throw ApiException::notFound('Document not found');
        return file_get_contents(self::storageDir() . '/' . $doc['stored_name']);
    }

    // ---------- bundles, contracts, disbursements ----------
    public static function addBundle(string $userId, array $b): array {
        $fees = Fees::load();
        $count = $b['contracts'] ?? null;
        $tier = is_int($count) ? Pricing::bundleTierFor($count, $fees['tiers']) : null;
        if (!$tier) {
            throw ApiException::bad('A bundle needs at least 2 contracts');
        }
        if (!self::one('SELECT id FROM client WHERE firm_id = ? AND id = ?', [Tenant::id(), $b['client_id'] ?? ''])) {
            throw ApiException::bad('Client not found');
        }
        $now = Clock::instant();
        $bundle = [
            'id' => Uuid::v4(), 'client_id' => $b['client_id'], 'contracts_total' => $count, 'price_cents' => $count * $tier['rate_cents'],
            'purchased_at' => $now->format('Y-m-d H:i:s'), 'expires_at' => $now->modify("+{$tier['months']} months")->format('Y-m-d H:i:s'),
        ];
        Db::pdo()->prepare('INSERT INTO bundle (firm_id, id, client_id, contracts_total, price, purchased_at, expires_at) VALUES (?,?,?,?,?,?,?)')
            ->execute([Tenant::id(), $bundle['id'], $bundle['client_id'], $count, Money::dec($bundle['price_cents']), $bundle['purchased_at'], $bundle['expires_at']]);
        Audit::log($userId, 'bundle', $bundle['id'], 'create', null, $bundle + ['tier' => $tier['name']]);
        return $bundle;
    }

    public static function addContract(string $userId, array $b): array {
        $matter = self::one('SELECT id, client_id FROM matter WHERE firm_id = ? AND id = ?', [Tenant::id(), $b['matter_id'] ?? '']) ?: throw ApiException::bad('Matter not found');
        if (!empty($b['bundle_id'])) {
            $bundle = self::one('SELECT * FROM bundle WHERE firm_id = ? AND id = ?', [Tenant::id(), $b['bundle_id']]) ?: throw ApiException::bad('Bundle not found');
            $used = (int) self::one('SELECT COUNT(*) AS n FROM contract WHERE firm_id = ? AND bundle_id = ?', [Tenant::id(), $bundle['id']])['n'];
            if ($bundle['client_id'] !== $matter['client_id']) {
                throw ApiException::bad('That bundle belongs to a different client');
            }
            if ($bundle['expires_at'] < Clock::utcStamp()) {
                throw ApiException::bad('That bundle has expired');
            }
            if ($used >= $bundle['contracts_total']) {
                throw ApiException::bad('That bundle has no credits left');
            }
        }
        $fees = Fees::load();
        $contract = ['id' => Uuid::v4(), 'matter_id' => $matter['id'], 'title' => self::text($b['title'] ?? null, 'Title'),
            'fee_cents' => $fees['flat_fee_cents'], 'bundle_id' => ($b['bundle_id'] ?? null) ?: null, 'created_at' => Clock::utcStamp()];
        Db::pdo()->prepare('INSERT INTO contract (firm_id, id, matter_id, title, fee, bundle_id, created_at) VALUES (?,?,?,?,?,?,?)')
            ->execute([Tenant::id(), $contract['id'], $contract['matter_id'], $contract['title'], Money::dec($contract['fee_cents']), $contract['bundle_id'], $contract['created_at']]);
        Audit::log($userId, 'contract', $contract['id'], 'create', null, $contract);
        return $contract;
    }

    public static function addRevision(string $userId, string $contractId): array {
        $contract = self::one('SELECT * FROM contract WHERE firm_id = ? AND id = ?', [Tenant::id(), $contractId]) ?: throw ApiException::notFound('Contract not found');
        $rounds = (int) $contract['revision_rounds'] + 1;
        Db::pdo()->prepare('UPDATE contract SET revision_rounds = ? WHERE firm_id = ? AND id = ?')->execute([$rounds, Tenant::id(), $contractId]);
        Audit::log($userId, 'contract', $contractId, 'revision', ['revision_rounds' => (int) $contract['revision_rounds']], ['revision_rounds' => $rounds]);
        return ['revision_rounds' => $rounds, 'over_limit' => $rounds > Fees::load()['max_revision_rounds']];
    }

    // Records the written notice that further work on this contract is billed hourly (the schedule's Scope Transition Rule).
    public static function recordHourlyNotice(string $userId, string $contractId, array $b): array {
        $contract = self::one('SELECT * FROM contract WHERE firm_id = ? AND id = ?', [Tenant::id(), $contractId]) ?: throw ApiException::notFound('Contract not found');
        if ($contract['hourly_notice_at']) {
            throw ApiException::conflict('Notice already recorded');
        }
        $reason = self::text($b['reason'] ?? null, 'Reason (e.g. third-party negotiation, third revision round)', 3);
        $at = Clock::utcStamp();
        Db::pdo()->prepare('UPDATE contract SET hourly_notice_at = ?, hourly_notice_by = ? WHERE firm_id = ? AND id = ?')->execute([$at, $userId, Tenant::id(), $contractId]);
        Audit::log($userId, 'contract', $contractId, 'hourly_notice', null, ['hourly_notice_at' => $at], $reason);
        return ['hourly_notice_at' => Time::iso($at)];
    }

    public static function addDisbursement(string $userId, array $b): array {
        if (!self::one('SELECT id FROM matter WHERE firm_id = ? AND id = ?', [Tenant::id(), $b['matter_id'] ?? ''])) {
            throw ApiException::bad('Matter not found');
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($b['date'] ?? ''))) {
            throw ApiException::bad('date must be YYYY-MM-DD');
        }
        $cents = $b['amount_cents'] ?? null;
        if (!is_int($cents) || $cents <= 0) {
            throw ApiException::bad('Amount must be above zero');
        }
        $row = ['id' => Uuid::v4(), 'matter_id' => $b['matter_id'], 'date' => $b['date'], 'description' => self::text($b['description'] ?? null, 'Description'),
            'amount_cents' => $cents, 'client_approved_at' => !empty($b['client_approved']) ? Clock::utcStamp() : null];
        Db::pdo()->prepare('INSERT INTO disbursement (firm_id, id, matter_id, disb_date, description, amount, client_approved_at) VALUES (?,?,?,?,?,?,?)')
            ->execute([Tenant::id(), $row['id'], $row['matter_id'], $row['date'], $row['description'], Money::dec($cents), $row['client_approved_at']]);
        Audit::log($userId, 'disbursement', $row['id'], 'create', null, $row);
        return $row;
    }

    public static function approveDisbursement(string $userId, string $id): void {
        self::one('SELECT id FROM disbursement WHERE firm_id = ? AND id = ?', [Tenant::id(), $id]) ?: throw ApiException::notFound('Disbursement not found');
        Db::pdo()->prepare('UPDATE disbursement SET client_approved_at = ? WHERE firm_id = ? AND id = ?')->execute([Clock::utcStamp(), Tenant::id(), $id]);
        Audit::log($userId, 'disbursement', $id, 'client_approved');
    }
}
