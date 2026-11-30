<?php

declare(strict_types=1);

/**
 * Asset inventory — the small set of writes that must stay consistent no
 * matter which page triggers them: tag numbering, the history log, and the
 * ticket ⇄ asset link that is also mirrored into the ticket timeline.
 *
 * Everything here takes an explicit PDO so cron scripts and the importer can
 * use it without bootstrap.php.
 */
class Assets
{
    /**
     * Allocate the next auto-numbered asset tag (prefix + zero-filled counter)
     * and advance the counter. Skips tags that already exist, so a manually
     * typed tag never blocks the sequence.
     */
    public static function nextTag(PDO $db): string
    {
        $get = $db->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
        $read = static function (string $k, string $d) use ($get): string {
            $get->execute([$k]);
            $v = $get->fetchColumn();
            return $v === false ? $d : (string) $v;
        };
        $prefix = $read('asset_tag_prefix', '');
        $pad    = max(0, (int) $read('asset_tag_zerofill', '5'));
        $next   = max(1, (int) $read('asset_tag_next', '1'));

        $exists = $db->prepare('SELECT 1 FROM assets WHERE asset_tag = ?');
        do {
            $tag = $prefix . str_pad((string) $next, $pad, '0', STR_PAD_LEFT);
            $next++;
            $exists->execute([$tag]);
        } while ($exists->fetchColumn() !== false);

        $db->prepare(
            "INSERT INTO settings (setting_key, setting_value) VALUES ('asset_tag_next', ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
        )->execute([(string) $next]);

        return $tag;
    }

    /**
     * Append a row to the asset's history. $details is stored as JSON;
     * $actorName covers imported rows whose actor is not a helpdesk user.
     */
    public static function logHistory(
        PDO $db,
        int $assetId,
        string $action,
        array $details = [],
        ?int $userId = null,
        ?string $actorName = null,
        ?string $createdAt = null
    ): int {
        $db->prepare(
            'INSERT INTO asset_history (asset_id, user_id, actor_name, action, details, created_at)
             VALUES (?, ?, ?, ?, ?, COALESCE(?, NOW()))'
        )->execute([
            $assetId,
            $userId,
            $actorName,
            $action,
            $details === [] ? null : json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $createdAt,
        ]);
        return (int) $db->lastInsertId();
    }

    /**
     * Turn whatever a barcode scanner or camera produced into a live asset id.
     * Accepts, in order: a Snipe-IT URL (.../hardware/{snipeit_id}), one of
     * our URLs (.../inventory/{id}), an exact asset tag, the tag zero-padded
     * to the configured width ("26" → "00026"), then a serial number.
     */
    public static function resolveScan(PDO $db, string $code): ?int
    {
        $code = trim($code);
        if ($code === '') {
            return null;
        }
        // A merged duplicate's labels resolve to the live record it was merged into.
        $sel  = 'SELECT COALESCE(k.id, a.id) FROM assets a LEFT JOIN assets k ON k.id = a.merged_into_id AND k.deleted_at IS NULL WHERE ';
        $live = ' AND (a.deleted_at IS NULL OR k.id IS NOT NULL)';
        if (preg_match('~/hardware/(\d+)(?:[/?#]|$)~i', $code, $m)) {
            $s = $db->prepare($sel . 'a.snipeit_id = ?' . $live);
            $s->execute([(int) $m[1]]);
            return ($id = $s->fetchColumn()) !== false ? (int) $id : null;
        }
        if (preg_match('~/inventory/(\d+)(?:[/?#]|$)~i', $code, $m)) {
            $s = $db->prepare($sel . 'a.id = ?' . $live);
            $s->execute([(int) $m[1]]);
            return ($id = $s->fetchColumn()) !== false ? (int) $id : null;
        }
        $candidates = [$code];
        if (ctype_digit($code)) {
            $candidates[] = getSetting('asset_tag_prefix', '') . str_pad($code, (int) getSetting('asset_tag_zerofill', '5'), '0', STR_PAD_LEFT);
        }
        foreach ($candidates as $tag) {
            $s = $db->prepare($sel . 'a.asset_tag = ?' . $live);
            $s->execute([$tag]);
            if (($id = $s->fetchColumn()) !== false) {
                return (int) $id;
            }
        }
        $s = $db->prepare($sel . 'a.serial = ?' . $live . ' ORDER BY a.deleted_at IS NOT NULL LIMIT 1');
        $s->execute([$code]);
        return ($id = $s->fetchColumn()) !== false ? (int) $id : null;
    }

    /**
     * Stamp one audit: last_audit_at = now, next_audit_date = the typed date
     * or today + the configured interval (0 months = leave as is). The
     * asset's own location is never changed; a mismatch is only recorded.
     * Returns the history details that were written.
     */
    public static function audit(PDO $db, int $assetId, ?int $atLocationId, ?string $nextDate, ?int $userId, ?string $via = null): array
    {
        $s = $db->prepare('SELECT a.location_id, l.name AS location_name, al.name AS at_name
                           FROM assets a LEFT JOIN locations l ON l.id = a.location_id LEFT JOIN locations al ON al.id = ?
                           WHERE a.id = ?');
        $s->execute([$atLocationId, $assetId]);
        $a = $s->fetch();
        if ($nextDate === null || $nextDate === '') {
            $months   = (int) getSetting('asset_audit_interval_months', '12');
            $nextDate = $months > 0 ? date('Y-m-d', strtotime("+{$months} months")) : null;
        }
        $db->prepare('UPDATE assets SET last_audit_at = NOW(), next_audit_date = COALESCE(?, next_audit_date) WHERE id = ?')
           ->execute([$nextDate, $assetId]);
        $details = array_filter([
            'at'       => $atLocationId !== null ? ['id' => $atLocationId, 'name' => $a['at_name']] : null,
            'expected' => $a['location_id'] !== null ? ['id' => (int) $a['location_id'], 'name' => $a['location_name']] : null,
            'mismatch' => $atLocationId !== null && $a['location_id'] !== null && (int) $a['location_id'] !== $atLocationId,
            'next'     => $nextDate,
            'via'      => $via,
        ], static fn ($v) => $v !== null && $v !== false);
        self::logHistory($db, $assetId, 'audit', $details, $userId);
        return $details;
    }

    /**
     * Every asset combined with this one (a computer and its monitor): the
     * group's main asset first, then its live items by tag. Groups are flat —
     * items point at the main asset via combined_with_id, never at each other.
     */
    public static function group(PDO $db, int $assetId): array
    {
        $s = $db->prepare('SELECT t.id FROM assets a JOIN assets t ON t.id = a.combined_with_id AND t.deleted_at IS NULL WHERE a.id = ?');
        $s->execute([$assetId]);
        $top = (int) ($s->fetchColumn() ?: $assetId);
        $s = $db->prepare('SELECT id FROM assets WHERE combined_with_id = ? AND deleted_at IS NULL ORDER BY asset_tag');
        $s->execute([$top]);
        return array_merge([$top], array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * Combine an item with an asset (joins that asset's group). Anything
     * already combined with the item comes along, and every moved item takes
     * the group's assignment — checked out to the same person, location or
     * asset, or checked in when the group's main asset is not checked out.
     * Caller owns the transaction. Returns the tags that joined.
     */
    public static function combine(PDO $db, int $itemId, int $withId, ?int $userId): array
    {
        $group = self::group($db, $withId);
        if (in_array($itemId, $group, true)) {
            throw new InvalidArgumentException($itemId === $withId ? 'An asset cannot be combined with itself.' : 'That item is already part of this asset.');
        }
        $top = $group[0];
        $s = $db->prepare("SELECT a.id, a.asset_tag, a.assigned_type, a.assigned_id, pa.asset_tag AS assigned_asset_tag
                           FROM assets a LEFT JOIN assets pa ON a.assigned_type = 'asset' AND pa.id = a.assigned_id
                           WHERE a.deleted_at IS NULL AND (a.id IN (?, ?) OR a.combined_with_id = ?) ORDER BY a.asset_tag");
        $s->execute([$top, $itemId, $itemId]);
        $rows = array_column($s->fetchAll(PDO::FETCH_ASSOC), null, 'id');
        if (!isset($rows[$top], $rows[$itemId])) {
            throw new InvalidArgumentException('Both assets must exist and not be deleted.');
        }
        $main = $rows[$top];
        unset($rows[$top]);
        $target = $main['assigned_type'] === null ? null
            : self::target($db, $main['assigned_type'], $main['assigned_type'] === 'asset' ? (string) $main['assigned_asset_tag'] : (int) $main['assigned_id'], [$top, ...array_keys($rows)]);

        $db->prepare('UPDATE assets SET combined_with_id = ? WHERE id IN (' . implode(',', array_fill(0, count($rows), '?')) . ')')
           ->execute([$top, ...array_keys($rows)]);
        foreach ($rows as $id => $r) {
            self::logHistory($db, $id, 'combined', ['with' => ['id' => $top, 'tag' => $main['asset_tag']]], $userId);
            self::logHistory($db, $top, 'combined', ['item' => ['id' => $id, 'tag' => $r['asset_tag']]], $userId);
            if ($r['assigned_type'] === $main['assigned_type'] && (int) $r['assigned_id'] === (int) $main['assigned_id']) {
                continue;
            }
            $target ? self::assign($db, $id, $main['assigned_type'], $target, $userId, 'Combined with ' . $main['asset_tag'])
                    : self::checkinOne($db, $id, $userId, 'Combined with ' . $main['asset_tag']);
        }
        logAudit('asset.combined', $top, 'asset', 'items=' . implode(',', array_column($rows, 'asset_tag')));
        return array_column($rows, 'asset_tag');
    }

    /** Take an item out of its group. Its assignment stays as it is. Returns false when it was not combined. */
    public static function uncombine(PDO $db, int $itemId, ?int $userId): bool
    {
        $s = $db->prepare('SELECT a.asset_tag, t.id AS top_id, t.asset_tag AS top_tag FROM assets a JOIN assets t ON t.id = a.combined_with_id WHERE a.id = ?');
        $s->execute([$itemId]);
        $r = $s->fetch(PDO::FETCH_ASSOC);
        if (!$r) {
            return false;
        }
        $db->prepare('UPDATE assets SET combined_with_id = NULL WHERE id = ?')->execute([$itemId]);
        self::logHistory($db, $itemId, 'uncombined', ['with' => ['id' => (int) $r['top_id'], 'tag' => $r['top_tag']]], $userId);
        self::logHistory($db, (int) $r['top_id'], 'uncombined', ['item' => ['id' => $itemId, 'tag' => $r['asset_tag']]], $userId);
        logAudit('asset.uncombined', (int) $r['top_id'], 'asset', 'item=' . $r['asset_tag']);
        return true;
    }

    /**
     * Link an asset to a ticket. Idempotent — a second call for the same pair
     * is a no-op and returns false. Writes an internal timeline row on the
     * ticket and a history row on the asset.
     */
    public static function link(PDO $db, int $ticketId, int $assetId, ?int $userId): bool
    {
        $ins = $db->prepare('INSERT IGNORE INTO ticket_asset_map (ticket_id, asset_id, linked_by) VALUES (?, ?, ?)');
        $ins->execute([$ticketId, $assetId, $userId]);
        if ($ins->rowCount() === 0) {
            return false;
        }
        $db->prepare(
            'INSERT INTO ticket_timeline (ticket_id, user_id, action, details, is_internal) VALUES (?, ?, ?, ?, 1)'
        )->execute([$ticketId, $userId, 'asset_linked', 'Linked asset ' . self::describe($db, $assetId)]);
        self::logHistory($db, $assetId, 'ticket_linked', ['ticket_id' => $ticketId], $userId);
        return true;
    }

    /**
     * Link every live device checked out to a person to a ticket (task tickets
     * set to "link the person's devices"). When they have none, an internal
     * note says so, so IT knows there is nothing to collect. Returns the count.
     */
    public static function linkUserDevices(PDO $db, int $ticketId, int $userId): int
    {
        $s = $db->prepare("SELECT id FROM assets WHERE assigned_type = 'user' AND assigned_id = ? AND deleted_at IS NULL ORDER BY asset_tag");
        $s->execute([$userId]);
        $n = 0;
        foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $assetId) {
            $n += (int) self::link($db, $ticketId, (int) $assetId, null);
        }
        if ($n === 0) {
            $u = $db->prepare("SELECT CONCAT(first_name, ' ', last_name) FROM users WHERE id = ?");
            $u->execute([$userId]);
            $db->prepare('INSERT INTO ticket_timeline (ticket_id, user_id, action, details, is_internal) VALUES (?, NULL, ?, ?, 1)')
               ->execute([$ticketId, 'asset_linked', 'No devices are checked out to ' . ($u->fetchColumn() ?: 'this person') . '.']);
        }
        return $n;
    }

    /** Remove a ticket ⇄ asset link. Returns false when there was nothing to remove. */
    public static function unlink(PDO $db, int $ticketId, int $assetId, ?int $userId): bool
    {
        $del = $db->prepare('DELETE FROM ticket_asset_map WHERE ticket_id = ? AND asset_id = ?');
        $del->execute([$ticketId, $assetId]);
        if ($del->rowCount() === 0) {
            return false;
        }
        $db->prepare(
            'INSERT INTO ticket_timeline (ticket_id, user_id, action, details, is_internal) VALUES (?, ?, ?, ?, 1)'
        )->execute([$ticketId, $userId, 'asset_unlinked', 'Unlinked asset ' . self::describe($db, $assetId)]);
        self::logHistory($db, $assetId, 'ticket_unlinked', ['ticket_id' => $ticketId], $userId);
        return true;
    }

    /** May the current user open the inventory at all? (assets.manage implies view; admins hold both.) */
    public static function canView(): bool
    {
        return Auth::can('assets.view') || Auth::can('assets.manage');
    }

    /** May the current user create, edit, check out/in, delete assets and maintain the catalog? */
    public static function canManage(): bool
    {
        return Auth::can('assets.manage');
    }

    /**
     * The device a New Ticket form was opened for: ?asset_id= from the asset
     * page or a scanned label, then the form's hidden field. Live assets only.
     * Carries tag + model only — the form also serves portal users.
     */
    public static function forNewTicket(PDO $db, mixed $raw): ?array
    {
        $id = is_scalar($raw) && ctype_digit((string) $raw) ? (int) $raw : 0;
        if ($id <= 0) {
            return null;
        }
        $s = $db->prepare(
            'SELECT a.id, a.asset_tag, a.location_id, m.name AS model_name
             FROM assets a JOIN asset_models m ON m.id = a.model_id WHERE a.id = ? AND a.deleted_at IS NULL'
        );
        $s->execute([$id]);
        return $s->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** New Ticket for this asset: the staff form for staff, the portal form for everyone else. */
    public static function newTicketUrl(int $assetId): string
    {
        $base = Auth::isAdmin() ? '/admin' : (Auth::isStaff() ? '/agent' : '/portal');
        return $base . '/tickets/create?asset_id=' . $assetId;
    }

    /** Image types accepted for asset photos (never SVG — it can carry scripts). */
    public const IMAGE_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];

    /**
     * {field: {old, new}} for every key in $fields whose value changed —
     * the same shape the importer stores, so the History tab renders both.
     */
    public static function changes(array $before, array $after, array $fields): array
    {
        $out = [];
        foreach ($fields as $f) {
            $o = $before[$f] ?? null;
            $n = $after[$f] ?? null;
            if ((string) $o !== (string) $n) {
                $out[$f] = ['old' => $o, 'new' => $n];
            }
        }
        return $out;
    }

    /**
     * Set the same column values on many live assets (the list's bulk edit and
     * the CSV import's "update existing"). Each asset that actually changes
     * gets its own 'update' history row with the diff. Returns how many changed.
     * $set is trusted column => value; callers validate it.
     */
    public static function bulkUpdate(PDO $db, array $ids, array $set, ?int $userId): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === [] || $set === []) {
            return 0;
        }
        $rows = $db->prepare('SELECT * FROM assets WHERE deleted_at IS NULL AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $rows->execute($ids);
        $n = 0;
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $before) {
            $changes = self::changes($before, $set, array_keys($set));
            if ($changes === []) {
                continue;
            }
            $cols = array_keys($changes);
            $db->prepare('UPDATE assets SET ' . implode(', ', array_map(static fn(string $c): string => "`$c` = ?", $cols)) . ' WHERE id = ?')
               ->execute([...array_map(static fn(string $c) => $set[$c], $cols), (int) $before['id']]);
            self::logHistory($db, (int) $before['id'], 'update', ['changes' => $changes], $userId);
            $n++;
        }
        return $n;
    }

    /** What the merge screen lets you pick, key => [label, columns that move together]. */
    public const MERGE_FIELDS = [
        'asset_tag'           => ['Asset tag', ['asset_tag']],
        'name'                => ['Name', ['name']],
        'serial'              => ['Serial', ['serial']],
        'model_id'            => ['Model', ['model_id']],
        'status_id'           => ['Status', ['status_id']],
        'assigned'            => ['Checked out to', ['assigned_type', 'assigned_id', 'import_assignee', 'last_checkout_at', 'last_checkin_at']],
        'location_id'         => ['Location', ['location_id']],
        'default_location_id' => ['Default location', ['default_location_id']],
        'supplier_id'         => ['Supplier', ['supplier_id']],
        'order_number'        => ['Order number', ['order_number']],
        'purchase_date'       => ['Purchase date', ['purchase_date']],
        'purchase_cost'       => ['Purchase cost', ['purchase_cost']],
        'warranty_months'     => ['Warranty months', ['warranty_months']],
        'warranty'            => ['Warranty lookup', ['warranty_start', 'warranty_end', 'warranty_service', 'warranty_checked_at', 'warranty_error']],
        'eol_date'            => ['End of life', ['eol_date']],
        'audit'               => ['Audit', ['last_audit_at', 'next_audit_date']],
        'image'               => ['Photo', ['image']],
        'notes'               => ['Notes', ['notes']],
    ];

    /**
     * Merge a duplicate into the record being kept. $pick maps a MERGE_FIELDS
     * key to the asset id whose value wins ('both' joins the two notes); keys
     * left out keep the kept record's value. Tickets, history, files and
     * anything checked out to the duplicate move over. The duplicate is
     * soft-deleted with merged_into_id set, so its link and labels lead to the
     * kept record; when its tag is picked the two tags swap, so every tag ever
     * printed still resolves. Caller owns the transaction. Returns the changes.
     */
    public static function merge(PDO $db, int $keepId, int $dropId, array $pick, ?int $userId): array
    {
        $s = $db->prepare('SELECT * FROM assets WHERE id IN (?, ?) AND deleted_at IS NULL');
        $s->execute([$keepId, $dropId]);
        $rows = array_column($s->fetchAll(PDO::FETCH_ASSOC), null, 'id');
        if ($keepId === $dropId || !isset($rows[$keepId], $rows[$dropId])) {
            throw new InvalidArgumentException('Both assets must exist and not be deleted.');
        }
        [$keep, $drop] = [$rows[$keepId], $rows[$dropId]];

        $set = [];
        foreach (self::MERGE_FIELDS as $key => [, $cols]) {
            $from = $pick[$key] ?? $keepId;
            if ($key === 'notes' && $from === 'both') {
                $both = array_unique(array_filter([trim((string) $keep['notes']), trim((string) $drop['notes'])], static fn(string $n): bool => $n !== ''));
                $set['notes'] = $both === [] ? null : implode("\n\n", $both);
            } elseif ($from === $dropId) {
                foreach ($cols as $c) {
                    $set[$c] = $drop[$c];
                }
            }
        }
        if ($keep['snipeit_id'] === null && $drop['snipeit_id'] !== null) {
            $set['snipeit_id'] = $drop['snipeit_id']; // the legacy Snipe-IT label is on this device too
        }
        $changes = self::changes($keep, $set, array_keys($set));

        // Free the duplicate's unique tag / Snipe-IT id before the kept record takes them.
        if (isset($changes['asset_tag'])) {
            $db->prepare('UPDATE assets SET asset_tag = ? WHERE id = ?')->execute(['~merging-' . $dropId, $dropId]);
        }
        if (isset($changes['snipeit_id'])) {
            $db->prepare('UPDATE assets SET snipeit_id = NULL WHERE id = ?')->execute([$dropId]);
        }
        if ($changes !== []) {
            $cols = array_keys($changes);
            $db->prepare('UPDATE assets SET ' . implode(', ', array_map(static fn(string $c): string => "`$c` = ?", $cols)) . ' WHERE id = ?')
               ->execute([...array_map(static fn(string $c) => $set[$c], $cols), $keepId]);
        }

        $db->prepare('UPDATE IGNORE ticket_asset_map SET asset_id = ? WHERE asset_id = ?')->execute([$keepId, $dropId]);
        $db->prepare('DELETE FROM ticket_asset_map WHERE asset_id = ?')->execute([$dropId]); // tickets already linked to both
        $db->prepare('UPDATE asset_history SET asset_id = ? WHERE asset_id = ?')->execute([$keepId, $dropId]);
        $db->prepare('UPDATE asset_files SET asset_id = ? WHERE asset_id = ?')->execute([$keepId, $dropId]);
        $db->prepare("UPDATE assets SET assigned_id = ? WHERE assigned_type = 'asset' AND assigned_id = ? AND id <> ?")->execute([$keepId, $dropId, $keepId]);
        // One record was checked out to the other: it would now be checked out to itself.
        $db->prepare("UPDATE assets SET assigned_type = NULL, assigned_id = NULL WHERE id = ? AND assigned_type = 'asset' AND assigned_id IN (?, ?)")->execute([$keepId, $keepId, $dropId]);
        $db->prepare('UPDATE assets SET merged_into_id = ? WHERE merged_into_id = ?')->execute([$keepId, $dropId]);
        // Items combined with the duplicate join the kept record's group (kept flat).
        if ((int) $keep['combined_with_id'] === $dropId) {
            $db->prepare('UPDATE assets SET combined_with_id = NULL WHERE id = ?')->execute([$keepId]);
            $keep['combined_with_id'] = null;
        }
        $keepTop = $keep['combined_with_id'] !== null ? (int) $keep['combined_with_id'] : $keepId;
        $db->prepare('UPDATE assets SET combined_with_id = ? WHERE combined_with_id = ? AND id <> ?')->execute([$keepTop, $dropId, $keepTop]);
        $db->prepare('UPDATE assets SET asset_tag = ?, deleted_at = NOW(), assigned_type = NULL, assigned_id = NULL, merged_into_id = ? WHERE id = ?')
           ->execute([isset($changes['asset_tag']) ? $keep['asset_tag'] : $drop['asset_tag'], $keepId, $dropId]);

        self::logHistory($db, $keepId, 'merged', array_filter(['from' => ['id' => $dropId, 'tag' => $drop['asset_tag']], 'changes' => $changes]), $userId);
        logAudit('asset.merged', $keepId, 'asset', 'from=' . $drop['asset_tag'] . ' fields=' . implode(',', array_keys($changes)));
        return $changes;
    }

    /**
     * Check an asset out to a user, location or another asset. $key is the
     * user/location id, or the asset tag for type "asset". The asset's location
     * follows the target (a user's home location, the location itself, the
     * parent asset's location) when known. Everything combined with the asset
     * goes along. Returns the target's display name, or null when the target
     * does not exist — nothing is written then.
     */
    public static function checkout(PDO $db, int $assetId, string $type, string|int $key, ?int $userId, string $note = ''): ?string
    {
        $group  = self::group($db, $assetId);
        $target = self::target($db, $type, $key, $group);
        if ($target === null) {
            return null;
        }
        foreach ($group as $id) {
            self::assign($db, $id, $type, $target, $userId, $note);
        }
        return (string) $target['name'];
    }

    /** The user / location / asset (by tag, never one of $exclude) to check out to, or null. */
    private static function target(PDO $db, string $type, string|int $key, array $exclude): ?array
    {
        if ($type === 'user') {
            $s = $db->prepare('SELECT id, CONCAT(first_name, " ", last_name) AS name, location_id FROM users WHERE id = ?');
            $s->execute([(int) $key]);
        } elseif ($type === 'location') {
            $s = $db->prepare('SELECT id, name, id AS location_id FROM locations WHERE id = ?');
            $s->execute([(int) $key]);
        } elseif ($type === 'asset') {
            $s = $db->prepare('SELECT id, asset_tag AS name, location_id FROM assets WHERE asset_tag = ? AND deleted_at IS NULL AND id NOT IN (' . implode(',', array_map('intval', $exclude ?: [0])) . ')');
            $s->execute([trim((string) $key)]);
        } else {
            return null;
        }
        return $s->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function assign(PDO $db, int $assetId, string $type, array $target, ?int $userId, string $note): void
    {
        $location = $target['location_id'] !== null ? (int) $target['location_id'] : null;
        $db->prepare('UPDATE assets SET assigned_type = ?, assigned_id = ?, import_assignee = NULL, location_id = COALESCE(?, location_id), last_checkout_at = NOW() WHERE id = ? AND deleted_at IS NULL')
           ->execute([$type, (int) $target['id'], $location, $assetId]);
        self::logHistory($db, $assetId, 'checkout', array_filter(['target' => ['type' => $type, 'id' => (int) $target['id'], 'name' => $target['name']], 'note' => $note ?: null]), $userId);
        logAudit('asset.checked_out', $assetId, 'asset', $type . '=' . $target['name']);
    }

    /**
     * Check an asset in: clears the assignee (including an unmatched Snipe-IT
     * one) and returns it to its default location. Everything combined with
     * it comes back too. Returns who it came back from, or null when it was
     * not checked out.
     */
    public static function checkin(PDO $db, int $assetId, ?int $userId, string $note = ''): ?string
    {
        $from = null;
        foreach (self::group($db, $assetId) as $id) {
            $f = self::checkinOne($db, $id, $userId, $note);
            $from = $id === $assetId ? $f : $from;
        }
        return $from;
    }

    private static function checkinOne(PDO $db, int $assetId, ?int $userId, string $note): ?string
    {
        $s = $db->prepare('SELECT a.assigned_type, a.assigned_id, a.import_assignee,
                                  CONCAT(u.first_name, " ", u.last_name) AS assigned_user_name, al.name AS assigned_location_name, pa.asset_tag AS assigned_asset_tag
                           FROM assets a
                           LEFT JOIN users u      ON a.assigned_type = "user" AND u.id = a.assigned_id
                           LEFT JOIN locations al ON a.assigned_type = "location" AND al.id = a.assigned_id
                           LEFT JOIN assets pa    ON a.assigned_type = "asset" AND pa.id = a.assigned_id
                           WHERE a.id = ?');
        $s->execute([$assetId]);
        $a = $s->fetch();
        if (!$a || ($a['assigned_type'] === null && $a['import_assignee'] === null)) {
            return null;
        }
        $from = self::assigneeLabel($a);
        $db->prepare('UPDATE assets SET assigned_type = NULL, assigned_id = NULL, import_assignee = NULL, location_id = COALESCE(default_location_id, location_id), last_checkin_at = NOW() WHERE id = ?')
           ->execute([$assetId]);
        self::logHistory($db, $assetId, 'checkin', array_filter(['target' => ['type' => $a['assigned_type'] ?? 'user', 'id' => $a['assigned_id'] !== null ? (int) $a['assigned_id'] : null, 'name' => $from], 'note' => $note ?: null]), $userId);
        logAudit('asset.checked_in', $assetId, 'asset', 'from=' . $from);
        return $from;
    }

    /** A deployable asset that is checked out is "Deployed" — it is no longer ready to deploy. */
    public static function isDeployed(array $a): bool
    {
        return ($a['status_kind'] ?? null) === 'deployable' && ($a['assigned_type'] ?? null) !== null;
    }

    /** Status text for lists, CSV and JSON: "Deployed" overrides the stored status while checked out. */
    public static function statusLabel(array $a): string
    {
        return self::isDeployed($a) ? 'Deployed' : (string) $a['status_name'];
    }

    /** Badge colour matching statusLabel() for JSON consumers that paint their own badge. */
    public static function statusColor(array $a): string
    {
        return self::isDeployed($a) ? '#0d6efd' : (string) $a['status_color'];
    }

    /** Escaped status badge matching statusLabel(). */
    public static function statusBadgeHtml(array $a): string
    {
        if (self::isDeployed($a)) {
            return '<span class="badge bg-primary-subtle text-primary border">Deployed</span>';
        }
        return '<span class="badge" style="background:' . e((string) $a['status_color']) . ';color:' . ticketStatusTextColor((string) $a['status_color']) . ';">' . e((string) $a['status_name']) . '</span>';
    }

    /** Plain-text assignee for a row carrying the assetSelect() join columns. */
    public static function assigneeLabel(array $a): string
    {
        return match ($a['assigned_type'] ?? null) {
            'user'     => (string) ($a['assigned_user_name'] ?? ''),
            'location' => (string) ($a['assigned_location_name'] ?? ''),
            'asset'    => (string) ($a['assigned_asset_tag'] ?? ''),
            default    => $a['import_assignee'] ?? '',
        };
    }

    /** Linked/escaped assignee for templates; unmatched Snipe-IT assignees are flagged. */
    public static function assigneeHtml(array $a): string
    {
        return match ($a['assigned_type'] ?? null) {
            'user'     => '<a href="/admin/users/' . (int) $a['assigned_id'] . '" class="text-decoration-none">' . e((string) $a['assigned_user_name']) . '</a>',
            'location' => '<i class="bi bi-geo-alt text-muted me-1"></i>' . e((string) $a['assigned_location_name']),
            'asset'    => '<a href="/inventory/' . (int) $a['assigned_id'] . '" class="text-decoration-none font-monospace">' . e((string) $a['assigned_asset_tag']) . '</a>',
            default    => $a['import_assignee']
                ? '<span class="text-muted fst-italic" title="Checked out in Snipe-IT to an account that does not exist here">' . e((string) $a['import_assignee']) . ' <i class="bi bi-question-circle"></i></span>'
                : '<span class="text-muted">—</span>',
        };
    }

    public static function historyIcon(string $action): string
    {
        return match ($action) {
            'checkout'        => 'bi-box-arrow-right',
            'checkin'         => 'bi-box-arrow-in-left',
            'update'          => 'bi-pencil',
            'create'          => 'bi-plus-circle',
            'delete'          => 'bi-trash',
            'restore'         => 'bi-arrow-counterclockwise',
            'audit'           => 'bi-clipboard-check',
            'file_uploaded'   => 'bi-paperclip',
            'file_deleted'    => 'bi-paperclip',
            'ticket_linked'   => 'bi-link-45deg',
            'ticket_unlinked' => 'bi-x-circle',
            'merged'          => 'bi-union',
            'combined'        => 'bi-collection',
            'uncombined'      => 'bi-collection',
            default           => 'bi-dot',
        };
    }

    /** One escaped HTML sentence for a history row. */
    public static function historyText(string $action, array $d): string
    {
        $target = isset($d['target']['name']) && $d['target']['name'] !== null ? e((string) $d['target']['name']) : null;
        if (isset($d['target']['type'], $d['target']['id']) && $d['target']['id'] !== null && $target !== null) {
            $url = $d['target']['type'] === 'user' ? '/admin/users/' . (int) $d['target']['id'] : null;
            $target = $url ? '<a href="' . $url . '" class="text-decoration-none">' . $target . '</a>' : $target;
        }
        $ticket = isset($d['ticket_id']) ? '<a href="' . e(staffTicketUrl((int) $d['ticket_id'])) . '" class="text-decoration-none">#' . (int) $d['ticket_id'] . '</a>' : null;
        return match ($action) {
            'checkout'        => 'Checked out' . ($target ? ' to ' . $target : ''),
            'checkin'         => 'Checked in' . ($target ? ' from ' . $target : ''),
            'update'          => 'Updated',
            'create'          => 'Created',
            'delete'          => 'Deleted',
            'restore'         => 'Restored',
            'audit'           => 'Audited' . (isset($d['at']['name']) ? ' at ' . e((string) $d['at']['name']) : '')
                . (isset($d['via']) ? ' — scanned with <span class="font-monospace">' . e((string) $d['via']) . '</span>' : '')
                . (!empty($d['mismatch']) && isset($d['expected']['name']) ? ' <span class="badge bg-warning text-dark">expected ' . e((string) $d['expected']['name']) . '</span>' : ''),
            'file_uploaded'   => 'Uploaded ' . e((string) ($d['filename'] ?? 'a file')),
            'file_deleted'    => 'Removed file ' . e((string) ($d['filename'] ?? '')),
            'ticket_linked'   => 'Linked to ticket ' . ($ticket ?? ''),
            'ticket_unlinked' => 'Unlinked from ticket ' . ($ticket ?? ''),
            'merged'          => 'Merged in duplicate <span class="font-monospace">' . e((string) ($d['from']['tag'] ?? '')) . '</span> — its tickets, history and files are now here',
            'combined', 'uncombined' => (isset($d['item'])
                ? ($action === 'combined' ? 'Combined with ' : 'No longer combined with ') . self::tagLink($d['item'])
                : ($action === 'combined' ? 'Combined with ' : 'Taken out of ') . self::tagLink($d['with'] ?? [])),
            default          => e(ucfirst(str_replace('_', ' ', $action))),
        };
    }

    /** Escaped monospace tag linked to the asset, from a history ['id' => …, 'tag' => …] pair. */
    private static function tagLink(array $a): string
    {
        $tag = '<span class="font-monospace">' . e((string) ($a['tag'] ?? '')) . '</span>';
        return isset($a['id']) ? '<a href="/inventory/' . (int) $a['id'] . '" class="text-decoration-none">' . $tag . '</a>' : $tag;
    }

    /** "00123 — Dell Latitude 5540 (HC04)" for timeline text. */
    public static function describe(PDO $db, int $assetId): string
    {
        $s = $db->prepare(
            'SELECT a.asset_tag, a.name, m.name AS model FROM assets a JOIN asset_models m ON m.id = a.model_id WHERE a.id = ?'
        );
        $s->execute([$assetId]);
        $a = $s->fetch(PDO::FETCH_ASSOC);
        if (!$a) {
            return '#' . $assetId;
        }
        $label = $a['asset_tag'] . ' — ' . $a['model'];
        return $a['name'] !== null && $a['name'] !== '' ? $label . ' (' . $a['name'] . ')' : $label;
    }
}
