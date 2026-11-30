<?php

declare(strict_types=1);

namespace Tests\Feature;

use Assets;
use Database;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Asset inventory core (v2.210.0): tag numbering and the ticket ⇄ asset link
 * that must write to both sides (ticket timeline + asset history).
 *
 * Every test runs inside a transaction that is rolled back.
 */
class AssetsTest extends TestCase
{
    private PDO $db;
    private int $userId;

    protected function setUp(): void
    {
        require_once ROOT_DIR . '/src/Assets.php';
        $this->db = Database::connect();
        $user = $this->db->query("SELECT id FROM users WHERE role = 'admin' LIMIT 1")->fetchColumn();
        if ($user === false) {
            $this->markTestSkipped('Needs an admin.');
        }
        $this->userId = (int) $user;
        $this->db->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->inTransaction()) {
            $this->db->rollBack();
        }
    }

    private ?int $model = null;

    private function asset(string $tag): int
    {
        if ($this->model === null) {
            $this->db->exec("INSERT INTO asset_categories (name) VALUES ('AT Laptops')");
            $cat = (int) $this->db->lastInsertId();
            $this->db->prepare("INSERT INTO asset_models (name, category_id) VALUES ('AT Latitude', ?)")->execute([$cat]);
            $this->model = (int) $this->db->lastInsertId();
        }
        $status = (int) $this->db->query('SELECT id FROM asset_statuses ORDER BY id LIMIT 1')->fetchColumn();
        $this->db->prepare('INSERT INTO assets (asset_tag, name, model_id, status_id) VALUES (?, ?, ?, ?)')
            ->execute([$tag, 'AT-HOST', $this->model, $status]);
        return (int) $this->db->lastInsertId();
    }

    private function ticket(): int
    {
        $this->db->prepare("INSERT INTO tickets (subject, description, created_by, status) VALUES ('AT ticket', 'x', ?, 'open')")
            ->execute([$this->userId]);
        return (int) $this->db->lastInsertId();
    }

    private function n(string $sql, array $params): int
    {
        $s = $this->db->prepare($sql);
        $s->execute($params);
        return (int) $s->fetchColumn();
    }

    public function test_next_tag_zero_fills_skips_taken_tags_and_advances_counter(): void
    {
        $this->db->exec("REPLACE INTO settings (setting_key, setting_value) VALUES ('asset_tag_prefix', 'AT-'), ('asset_tag_zerofill', '4'), ('asset_tag_next', '7')");
        $this->asset('AT-0007'); // already taken by hand

        $this->assertSame('AT-0008', Assets::nextTag($this->db));
        $this->assertSame('AT-0009', Assets::nextTag($this->db));
        $this->assertSame('10', $this->db->query("SELECT setting_value FROM settings WHERE setting_key = 'asset_tag_next'")->fetchColumn());
    }

    public function test_resolve_scan_matches_snipe_url_our_url_tag_padded_tag_and_serial(): void
    {
        $id = $this->asset('09926');
        $this->db->prepare('UPDATE assets SET snipeit_id = 999026, serial = ?, deleted_at = NULL WHERE id = ?')->execute(['SN-AT-26', $id]);
        $this->assertSame($id, Assets::resolveScan($this->db, 'https://inventory.wpl.ca/hardware/999026'));
        $this->assertSame($id, Assets::resolveScan($this->db, 'https://helpdesk.wpl.ca/inventory/' . $id));
        $this->assertSame($id, Assets::resolveScan($this->db, ' 09926 '));
        $this->assertSame($id, Assets::resolveScan($this->db, '9926'), 'digits zero-pad to the configured tag width');
        $this->assertSame($id, Assets::resolveScan($this->db, 'SN-AT-26'));
        $this->assertNull(Assets::resolveScan($this->db, 'https://inventory.wpl.ca/hardware/999027'));
        $this->assertNull(Assets::resolveScan($this->db, 'nope'));
        $this->db->prepare('UPDATE assets SET deleted_at = NOW() WHERE id = ?')->execute([$id]);
        $this->assertNull(Assets::resolveScan($this->db, '09926'), 'deleted assets never match');
    }

    public function test_audit_stamps_dates_logs_history_and_flags_location_mismatch(): void
    {
        $id = $this->asset('09927');
        $this->db->exec("INSERT INTO locations (name) VALUES ('AT Here')");
        $here = (int) $this->db->lastInsertId();
        $this->db->exec("INSERT INTO locations (name) VALUES ('AT There')");
        $there = (int) $this->db->lastInsertId();
        $this->db->prepare('UPDATE assets SET location_id = ? WHERE id = ?')->execute([$there, $id]);

        $d = Assets::audit($this->db, $id, $here, null, $this->userId);
        $this->assertTrue($d['mismatch']);
        $this->assertSame('AT Here', $d['at']['name']);
        $row = $this->db->query("SELECT last_audit_at, next_audit_date, location_id FROM assets WHERE id = {$id}")->fetch();
        $this->assertNotNull($row['last_audit_at']);
        $this->assertSame(date('Y-m-d', strtotime('+' . (int) getSetting('asset_audit_interval_months', '12') . ' months')), $row['next_audit_date']);
        $this->assertSame($there, (int) $row['location_id'], 'audit never moves the asset');
        $this->assertSame(1, $this->n("SELECT COUNT(*) FROM asset_history WHERE asset_id = ? AND action = 'audit' AND user_id = ?", [$id, $this->userId]));

        $d = Assets::audit($this->db, $id, $there, '2030-01-15', $this->userId);
        $this->assertArrayNotHasKey('mismatch', $d);
        $this->assertSame('2030-01-15', $this->db->query("SELECT next_audit_date FROM assets WHERE id = {$id}")->fetchColumn());
    }

    public function test_combined_assets_share_one_assignment_and_one_flat_group(): void
    {
        [$pc, $mon, $kb, $dock, $solo] = array_map([$this, 'asset'], ['AT-PC', 'AT-MON', 'AT-KB', 'AT-DOCK', 'AT-SOLO']);
        $this->db->exec("INSERT INTO locations (name) VALUES ('AT Desk')");
        $desk = (int) $this->db->lastInsertId();
        $who  = fn (int $id): array => array_values($this->db->query("SELECT assigned_type, assigned_id, combined_with_id FROM assets WHERE id = {$id}")->fetch(PDO::FETCH_NUM));

        Assets::checkout($this->db, $pc, 'user', $this->userId, $this->userId);
        Assets::checkout($this->db, $mon, 'location', $desk, $this->userId);
        $this->assertSame(['AT-MON'], Assets::combine($this->db, $mon, $pc, $this->userId));
        $this->assertEquals(['user', $this->userId, $pc], $who($mon), 'the item takes the main asset\'s assignment');

        Assets::combine($this->db, $kb, $mon, $this->userId); // added from an item's page: joins the main asset
        Assets::combine($this->db, $dock, $solo, $this->userId);
        $this->assertEqualsCanonicalizing(['AT-SOLO', 'AT-DOCK'], Assets::combine($this->db, $solo, $pc, $this->userId), 'a group joining brings its items along');
        $want = [$pc, $dock, $kb, $mon, $solo]; // main first, then items by tag
        $this->assertSame($want, Assets::group($this->db, $kb));
        $this->assertSame($want, Assets::group($this->db, $pc));
        $this->assertEquals(['user', $this->userId, $pc], $who($dock), 'flat: the dock now points at the main asset');

        foreach ([[$pc, $kb], [$pc, $pc]] as [$item, $with]) {
            try {
                Assets::combine($this->db, $item, $with, $this->userId);
                $this->fail('combining within the same group must be refused');
            } catch (\InvalidArgumentException) {
            }
        }
        $this->assertNull(Assets::checkout($this->db, $pc, 'asset', 'AT-KB', $this->userId), 'cannot check out to its own item');

        $this->assertNotNull(Assets::checkin($this->db, $kb, $this->userId));
        $this->assertSame(0, $this->n('SELECT COUNT(*) FROM assets WHERE id IN (?, ?, ?, ?, ?) AND assigned_type IS NOT NULL', $want), 'checking in one item checks in the group');
        Assets::checkout($this->db, $mon, 'location', $desk, $this->userId);
        $this->assertSame(5, $this->n("SELECT COUNT(*) FROM assets WHERE id IN (?, ?, ?, ?, ?) AND assigned_type = 'location' AND assigned_id = {$desk}", $want));

        $this->assertTrue(Assets::uncombine($this->db, $mon, $this->userId));
        $this->assertFalse(Assets::uncombine($this->db, $mon, $this->userId));
        $this->assertEquals(['location', $desk, null], $who($mon), 'taking it out keeps its assignment');
        $this->db->prepare('UPDATE assets SET deleted_at = NOW() WHERE id = ?')->execute([$dock]);
        $this->assertSame([$pc, $kb, $solo], Assets::group($this->db, $pc));
        $this->assertSame([$mon], Assets::group($this->db, $mon));
        $this->assertStringContainsString('Combined with', Assets::historyText('combined', ['item' => ['id' => $kb, 'tag' => 'AT-KB']]));

        $d = Assets::audit($this->db, $kb, null, null, $this->userId, 'AT-PC');
        $this->assertSame('AT-PC', $d['via']);
        $this->assertStringContainsString('scanned with', Assets::historyText('audit', $d));
    }

    public function test_checkout_follows_target_location_and_checkin_returns_to_default(): void
    {
        $id = $this->asset('AT-CO1');
        $this->db->exec("INSERT INTO locations (name) VALUES ('AT Home')");
        $home = (int) $this->db->lastInsertId();
        $this->db->exec("INSERT INTO locations (name) VALUES ('AT Branch')");
        $branch = (int) $this->db->lastInsertId();
        $this->db->prepare('UPDATE assets SET location_id = ?, default_location_id = ?, import_assignee = ? WHERE id = ?')->execute([$home, $home, 'ghost', $id]);

        $this->assertNull(Assets::checkout($this->db, $id, 'user', 0, $this->userId), 'unknown target writes nothing');
        $this->assertNull(Assets::checkout($this->db, $id, 'bogus', 1, $this->userId));
        $this->assertSame(0, $this->n("SELECT COUNT(*) FROM asset_history WHERE asset_id = ? AND action = 'checkout'", [$id]));

        $this->assertSame('AT Branch', Assets::checkout($this->db, $id, 'location', $branch, $this->userId, 'loaner'));
        $row = $this->db->query("SELECT assigned_type, assigned_id, location_id, import_assignee, last_checkout_at FROM assets WHERE id = {$id}")->fetch();
        $this->assertSame(['location', $branch, $branch, null], [$row['assigned_type'], (int) $row['assigned_id'], (int) $row['location_id'], $row['import_assignee']]);
        $this->assertNotNull($row['last_checkout_at']);
        $this->assertSame(1, $this->n("SELECT COUNT(*) FROM asset_history WHERE asset_id = ? AND action = 'checkout' AND user_id = ? AND details LIKE '%loaner%'", [$id, $this->userId]));

        $this->assertSame('AT Branch', Assets::checkin($this->db, $id, $this->userId));
        $row = $this->db->query("SELECT assigned_type, assigned_id, location_id FROM assets WHERE id = {$id}")->fetch();
        $this->assertSame([null, null, $home], [$row['assigned_type'], $row['assigned_id'], (int) $row['location_id']]);
        $this->assertNull(Assets::checkin($this->db, $id, $this->userId), 'already in: writes nothing');
        $this->assertSame(1, $this->n("SELECT COUNT(*) FROM asset_history WHERE asset_id = ? AND action = 'checkin'", [$id]));
    }

    public function test_status_label_shows_deployed_only_for_checked_out_deployable_assets(): void
    {
        $ready = ['status_kind' => 'deployable', 'status_name' => 'Ready to Deploy', 'status_color' => '#198754', 'assigned_type' => null];
        $this->assertSame('Ready to Deploy', Assets::statusLabel($ready));
        $this->assertSame('Deployed', Assets::statusLabel(['assigned_type' => 'user'] + $ready));
        $this->assertSame('Broken', Assets::statusLabel(['status_kind' => 'undeployable', 'status_name' => 'Broken', 'assigned_type' => 'user']));
        $this->assertStringContainsString('>Deployed<', Assets::statusBadgeHtml(['assigned_type' => 'location'] + $ready));
        $this->assertStringContainsString('>Ready to Deploy<', Assets::statusBadgeHtml($ready));
    }

    public function test_link_writes_map_timeline_and_history_and_is_idempotent(): void
    {
        $ticket = $this->ticket();
        $asset  = $this->asset('AT-LINK');

        $this->assertTrue(Assets::link($this->db, $ticket, $asset, $this->userId));
        $this->assertFalse(Assets::link($this->db, $ticket, $asset, $this->userId), 'second link is a no-op');

        $this->assertSame(1, $this->n('SELECT COUNT(*) FROM ticket_asset_map WHERE ticket_id = ? AND asset_id = ?', [$ticket, $asset]));
        $this->assertSame(1, $this->n("SELECT COUNT(*) FROM ticket_timeline WHERE ticket_id = ? AND action = 'asset_linked' AND is_internal = 1", [$ticket]));
        $this->assertSame(1, $this->n("SELECT COUNT(*) FROM asset_history WHERE asset_id = ? AND action = 'ticket_linked'", [$asset]));

        $s = $this->db->prepare("SELECT details FROM ticket_timeline WHERE ticket_id = ? AND action = 'asset_linked'");
        $s->execute([$ticket]);
        $this->assertSame('Linked asset AT-LINK — AT Latitude (AT-HOST)', $s->fetchColumn());
    }

    public function test_unlink_removes_map_and_logs_both_sides(): void
    {
        $ticket = $this->ticket();
        $asset  = $this->asset('AT-UNLINK');
        Assets::link($this->db, $ticket, $asset, $this->userId);

        $this->assertTrue(Assets::unlink($this->db, $ticket, $asset, $this->userId));
        $this->assertFalse(Assets::unlink($this->db, $ticket, $asset, $this->userId), 'nothing left to unlink');

        $this->assertSame(0, $this->n('SELECT COUNT(*) FROM ticket_asset_map WHERE ticket_id = ? AND asset_id = ?', [$ticket, $asset]));
        $this->assertSame(1, $this->n("SELECT COUNT(*) FROM ticket_timeline WHERE ticket_id = ? AND action = 'asset_unlinked'", [$ticket]));
        $this->assertSame(1, $this->n("SELECT COUNT(*) FROM asset_history WHERE asset_id = ? AND action = 'ticket_unlinked'", [$asset]));
    }

    public function test_merge_copies_linked_assets_to_the_target(): void
    {
        $source = $this->ticket();
        $target = $this->ticket();
        $both   = $this->asset('AT-MRG1');
        $only   = $this->asset('AT-MRG2');
        Assets::link($this->db, $source, $both, $this->userId);
        Assets::link($this->db, $source, $only, $this->userId);
        Assets::link($this->db, $target, $both, $this->userId);

        moveTicketThread($this->db, $source, $target);

        $this->assertSame(2, $this->n('SELECT COUNT(*) FROM ticket_asset_map WHERE ticket_id = ?', [$target]), 'already-linked asset is not duplicated');
        $this->assertSame(2, $this->n('SELECT COUNT(*) FROM ticket_asset_map WHERE ticket_id = ?', [$source]), 'source keeps its links');
    }

    public function test_merging_duplicate_assets_keeps_picked_fields_moves_everything_and_old_labels_resolve(): void
    {
        $keep  = $this->asset('AT-DUP1');
        $drop  = $this->asset('AT-DUP2');
        $child = $this->asset('AT-DUP3');
        $this->db->prepare("UPDATE assets SET serial = 'SER-K', notes = 'keep note', assigned_type = 'asset', assigned_id = ? WHERE id = ?")->execute([$drop, $keep]);
        $this->db->prepare("UPDATE assets SET serial = 'SER-D', notes = 'drop note', snipeit_id = 4000000001 WHERE id = ?")->execute([$drop]);
        $this->db->prepare("UPDATE assets SET assigned_type = 'asset', assigned_id = ? WHERE id = ?")->execute([$drop, $child]);
        [$shared, $dropOnly] = [$this->ticket(), $this->ticket()];
        Assets::link($this->db, $shared, $keep, $this->userId);
        Assets::link($this->db, $shared, $drop, $this->userId);
        Assets::link($this->db, $dropOnly, $drop, $this->userId);
        $this->db->prepare("INSERT INTO asset_files (asset_id, original_name, stored_name, mime_type, file_size) VALUES (?, 'r.pdf', 'r.pdf', 'application/pdf', 1)")->execute([$drop]);

        Assets::merge($this->db, $keep, $drop, ['asset_tag' => $drop, 'serial' => $drop, 'notes' => 'both'], $this->userId);

        $k = $this->db->query("SELECT * FROM assets WHERE id = {$keep}")->fetch(PDO::FETCH_ASSOC);
        $d = $this->db->query("SELECT * FROM assets WHERE id = {$drop}")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['AT-DUP2', 'SER-D', "keep note\n\ndrop note", 4000000001], [$k['asset_tag'], $k['serial'], $k['notes'], (int) $k['snipeit_id']]);
        $this->assertNull($k['assigned_type'], 'no longer checked out to its own duplicate');
        $this->assertSame(['AT-DUP1', $keep], [$d['asset_tag'], (int) $d['merged_into_id']], 'tags swap; the duplicate points at the kept record');
        $this->assertNotNull($d['deleted_at']);
        $this->assertSame(2, $this->n('SELECT COUNT(*) FROM ticket_asset_map WHERE asset_id = ?', [$keep]));
        $this->assertSame(0, $this->n('SELECT COUNT(*) FROM ticket_asset_map WHERE asset_id = ?', [$drop]));
        $this->assertSame(0, $this->n('SELECT COUNT(*) FROM asset_history WHERE asset_id = ?', [$drop]));
        $this->assertSame(1, $this->n('SELECT COUNT(*) FROM asset_files WHERE asset_id = ?', [$keep]));
        $this->assertSame($keep, $this->n('SELECT assigned_id FROM assets WHERE id = ?', [$child]));
        foreach (['AT-DUP1', 'AT-DUP2', '/inventory/' . $drop, 'https://x/hardware/4000000001'] as $label) {
            $this->assertSame($keep, Assets::resolveScan($this->db, $label), $label);
        }
        $this->expectException(\InvalidArgumentException::class);
        Assets::merge($this->db, $keep, $drop, [], $this->userId); // already merged
    }

    public function test_for_new_ticket_accepts_live_asset_ids_only(): void
    {
        $id = $this->asset('AT-NEW');
        $this->assertSame('AT-NEW', Assets::forNewTicket($this->db, (string) $id)['asset_tag']);
        $this->assertSame('AT Latitude', Assets::forNewTicket($this->db, $id)['model_name']);
        $this->assertNull(Assets::forNewTicket($this->db, 'abc'));
        $this->assertNull(Assets::forNewTicket($this->db, ['1']));
        $this->assertNull(Assets::forNewTicket($this->db, null));
        $this->db->prepare('UPDATE assets SET deleted_at = NOW() WHERE id = ?')->execute([$id]);
        $this->assertNull(Assets::forNewTicket($this->db, $id), 'deleted assets are never linked');
    }

    public function test_history_keeps_imported_actor_and_timestamp(): void
    {
        $asset = $this->asset('AT-HIST');
        $id = Assets::logHistory($this->db, $asset, 'checkout', ['to' => 'jdoe'], null, 'superadmin', '2024-03-01 09:30:00');

        $s = $this->db->prepare('SELECT user_id, actor_name, details, created_at FROM asset_history WHERE id = ?');
        $s->execute([$id]);
        $row = $s->fetch(PDO::FETCH_ASSOC);
        $this->assertNull($row['user_id']);
        $this->assertSame('superadmin', $row['actor_name']);
        $this->assertSame('{"to":"jdoe"}', $row['details']);
        $this->assertSame('2024-03-01 09:30:00', $row['created_at']);
    }
}
