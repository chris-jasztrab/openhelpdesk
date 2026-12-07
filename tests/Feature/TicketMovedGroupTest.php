<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;
use Sla;

/**
 * Moving an open ticket from one group to another (v2.250.0) hands the new
 * team a fresh SLA clock and tells the requester who has the ticket now.
 * Anything that isn't such a move must leave the clock and the inbox alone —
 * a restart is only fair when the ticket really changed hands.
 *
 * Runs in a rolled-back transaction; mail lands in mail_queue because the test
 * instance has MAIL_ENABLED=false.
 */
class TicketMovedGroupTest extends TestCase
{
    private PDO $db;
    private array $settings;
    private int $priorityId;
    private int $requesterId;
    private int $actorId;
    /** @var array<int, string> two groups, id => name */
    private array $groups;

    protected function setUp(): void
    {
        if (env('MAIL_ENABLED', 'true') !== 'false') {
            $this->markTestSkipped('Needs MAIL_ENABLED=false so nothing is really sent.');
        }
        require_once ROOT_DIR . '/src/Sla.php';
        $this->db = Database::connect();

        $priority  = $this->db->query('SELECT id FROM ticket_priorities ORDER BY sort_order, id LIMIT 1')->fetchColumn();
        $requester = $this->db->query(
            "SELECT id FROM users WHERE email <> '' AND notify_ticket_assigned = 1 ORDER BY id LIMIT 1"
        )->fetchColumn();
        $actor     = $this->db->query('SELECT id FROM users WHERE id <> ' . (int) $requester . ' ORDER BY id LIMIT 1')->fetchColumn();
        $groups    = $this->db->query('SELECT id, name FROM `groups` ORDER BY id LIMIT 2')->fetchAll(PDO::FETCH_KEY_PAIR);
        if ($priority === false || $requester === false || $actor === false || count($groups) < 2) {
            $this->markTestSkipped('Needs a priority, two users (one taking assignment emails) and two groups.');
        }
        $this->priorityId  = (int) $priority;
        $this->requesterId = (int) $requester;
        $this->actorId     = (int) $actor;
        $this->groups      = $groups;

        $this->settings = settingsCache();
        $this->db->beginTransaction();
        // 24/7 hours and one 60/120-minute policy, so "restarted" means due
        // exactly 60 and 120 minutes from now whenever the suite runs.
        setSetting('sla_enabled', '1');
        setSetting('business_hours_timezone', date_default_timezone_get());
        setSetting('business_hours_schedule', json_encode(array_fill_keys(Sla::DAY_KEYS, ['00:00', '23:59'])));
        setSetting('email_notify:requester_ticket_moved', '1');
        $this->db->exec('DELETE FROM sla_policies');
        $this->db->prepare(
            'INSERT INTO sla_policies (type_id, priority_id, first_response_minutes, resolution_minutes) VALUES (NULL, ?, 60, 120)'
        )->execute([$this->priorityId]);
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->inTransaction()) {
            $this->db->rollBack();
            $cache = &settingsCache();
            $cache = $this->settings;
        }
    }

    /** A ticket opened three days ago, answered, and long past both due dates. */
    private function overdueTicket(?int $groupId, ?string $status = null): int
    {
        $created = new DateTimeImmutable('-3 days');
        $at      = static fn (string $offset): string => $created->modify($offset)->format('Y-m-d H:i:s');
        $this->db->prepare(
            'INSERT INTO tickets (subject, description, created_by, created_at, sla_started_at, status, priority_id,
                                  group_id, first_response_due_at, resolution_due_at, first_responded_at, sla_state, sla_exempt)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)'
        )->execute([
            'Moved ticket fixture', 'body', $this->requesterId, $at('+0 minutes'), $at('+0 minutes'),
            $status ?? ticketOpenBucketSlugs()[0], $this->priorityId, $groupId,
            $at('+60 minutes'), $at('+120 minutes'), $at('+30 minutes'), 'breached',
        ]);
        return (int) $this->db->lastInsertId();
    }

    /** Put the ticket in $toGroup, report the move from $fromGroup, and return the mail it queued. */
    private function move(int $id, ?int $fromGroup, int $toGroup, bool $notify = true): array
    {
        $after = (int) $this->db->query('SELECT COALESCE(MAX(id), 0) FROM mail_queue')->fetchColumn();
        $this->db->prepare('UPDATE tickets SET group_id = ? WHERE id = ?')->execute([$toGroup, $id]);
        ticketMovedGroup($this->db, $id, $fromGroup, $this->actorId, $notify);
        $mail = $this->db->prepare('SELECT subject, html_body FROM mail_queue WHERE ticket_id = ? AND id > ?');
        $mail->execute([$id, $after]);
        return $mail->fetchAll(PDO::FETCH_ASSOC);
    }

    private function ticket(int $id): array
    {
        $stmt = $this->db->prepare(
            'SELECT sla_started_at, first_response_due_at, resolution_due_at, first_responded_at, sla_state FROM tickets WHERE id = ?'
        );
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    private function minutesFromNow(?string $datetime): float
    {
        return (strtotime((string) $datetime) - time()) / 60;
    }

    public function testMoveRestartsTheClockAndTellsTheRequester(): void
    {
        [$from, $to] = array_keys($this->groups);
        $id   = $this->overdueTicket($from);
        $mail = $this->move($id, $from, $to);
        $t    = $this->ticket($id);

        $this->assertEqualsWithDelta(0, $this->minutesFromNow($t['sla_started_at']), 5);
        $this->assertEqualsWithDelta(60, $this->minutesFromNow($t['first_response_due_at']), 5);
        $this->assertEqualsWithDelta(120, $this->minutesFromNow($t['resolution_due_at']), 5);
        $this->assertNull($t['first_responded_at'], ' — the new team owes its own first response');
        $this->assertSame('on_track', $t['sla_state']);

        $note = $this->db->prepare("SELECT details FROM ticket_timeline WHERE ticket_id = ? AND action = 'sla_set'");
        $note->execute([$id]);
        $this->assertStringContainsString(
            'SLA restarted: ticket moved from ' . $this->groups[$from] . ' to ' . $this->groups[$to],
            (string) $note->fetchColumn()
        );

        $this->assertCount(1, $mail);
        $this->assertStringContainsString('Moved to ' . $this->groups[$to], $mail[0]['subject']);
        $this->assertStringContainsString(htmlspecialchars($this->groups[$from], ENT_QUOTES, 'UTF-8'), $mail[0]['html_body']);
    }

    public function testBulkMoveRestartsTheClockQuietly(): void
    {
        [$from, $to] = array_keys($this->groups);
        $id   = $this->overdueTicket($from);
        $mail = $this->move($id, $from, $to, false);

        $this->assertEqualsWithDelta(60, $this->minutesFromNow($this->ticket($id)['first_response_due_at']), 5);
        $this->assertSame([], $mail);
    }

    public function testWhatIsNotAMoveLeavesClockAndInboxAlone(): void
    {
        [$from, $to] = array_keys($this->groups);
        $cases = [
            'same group'        => [$this->overdueTicket($from), $from, $from],
            'closed ticket'     => [$this->overdueTicket($from, ticketClosedBucketSlugs()[0]), $from, $to],
            'first routing'     => [$this->overdueTicket(null), null, $to],
        ];
        foreach ($cases as $label => [$id, $fromGroup, $toGroup]) {
            $before = $this->ticket($id);
            $mail   = $this->move($id, $fromGroup, $toGroup);
            $this->assertSame($before, $this->ticket($id), " — {$label}: SLA must not move");
            $this->assertSame([], $mail, " — {$label}: nothing to tell the requester");
        }
    }
}
