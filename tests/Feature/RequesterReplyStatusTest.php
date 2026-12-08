<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * A requester's reply hands the ticket back to the team (reopenOnRequesterReply):
 * Waiting on Customer always goes back to the default new status (v2.252.0),
 * and a closed ticket reopens only inside its reopen-on-reply window.
 * Anyone other than the requester leaves the status alone.
 *
 * Runs in a rolled-back transaction.
 */
class RequesterReplyStatusTest extends TestCase
{
    private PDO $db;
    private array $settings;
    private int $requesterId;
    private int $otherId;
    private int $priorityId;

    protected function setUp(): void
    {
        require_once ROOT_DIR . '/src/Sla.php';
        $this->db = Database::connect();
        $users    = $this->db->query('SELECT id FROM users ORDER BY id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
        $priority = $this->db->query('SELECT id FROM ticket_priorities ORDER BY sort_order, id LIMIT 1')->fetchColumn();
        if (count($users) < 2 || $priority === false) {
            $this->markTestSkipped('Needs two users and a priority.');
        }
        [$this->requesterId, $this->otherId] = array_map('intval', $users);
        $this->priorityId = (int) $priority;

        $this->settings = settingsCache();
        $this->db->beginTransaction();
        setSetting('teams_enabled', '0'); // the status-change fan-out must not post anywhere
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->inTransaction()) {
            $this->db->rollBack();
            $cache = &settingsCache();
            $cache = $this->settings;
        }
    }

    private function ticket(string $status, ?string $reopenUntil = null): int
    {
        $this->db->prepare(
            'INSERT INTO tickets (subject, description, created_by, status, priority_id, reopen_on_reply_until) VALUES (?, ?, ?, ?, ?, ?)'
        )->execute(['Reply status fixture', 'body', $this->requesterId, $status, $this->priorityId, $reopenUntil]);
        return (int) $this->db->lastInsertId();
    }

    private function statusOf(int $id): string
    {
        $s = $this->db->prepare('SELECT status FROM tickets WHERE id = ?');
        $s->execute([$id]);
        return (string) $s->fetchColumn();
    }

    public function test_requester_reply_moves_waiting_on_customer_back_to_open(): void
    {
        $id = $this->ticket('waiting_on_customer');

        $this->assertFalse(reopenOnRequesterReply($this->db, $id, $this->requesterId), 'not announced as a reopen');
        $this->assertSame(ticketDefaultNewStatusSlug(), $this->statusOf($id));

        $log = $this->db->prepare("SELECT details FROM ticket_timeline WHERE ticket_id = ? AND action = 'status_changed'");
        $log->execute([$id]);
        $this->assertStringContainsString('the requester responded', (string) $log->fetchColumn());
    }

    public function test_someone_else_replying_leaves_waiting_on_customer_alone(): void
    {
        $id = $this->ticket('waiting_on_customer');

        $this->assertFalse(reopenOnRequesterReply($this->db, $id, $this->otherId));
        $this->assertSame('waiting_on_customer', $this->statusOf($id));
    }

    public function test_other_open_statuses_are_left_alone(): void
    {
        $id = $this->ticket('waiting_on_third_party');

        reopenOnRequesterReply($this->db, $id, $this->requesterId);
        $this->assertSame('waiting_on_third_party', $this->statusOf($id));
    }

    public function test_closed_ticket_still_reopens_only_inside_its_window(): void
    {
        $closed = ticketDefaultClosedStatusSlug();
        $inside = $this->ticket($closed, date('Y-m-d H:i:s', strtotime('+1 day')));
        $after  = $this->ticket($closed, date('Y-m-d H:i:s', strtotime('-1 day')));

        $this->assertTrue(reopenOnRequesterReply($this->db, $inside, $this->requesterId));
        $this->assertSame(ticketDefaultNewStatusSlug(), $this->statusOf($inside));
        $this->assertFalse(reopenOnRequesterReply($this->db, $after, $this->requesterId));
        $this->assertSame($closed, $this->statusOf($after));
    }
}
