<?php

declare(strict_types=1);

namespace Tests\Feature\Agent;

use Tests\Support\DatabaseSeeder;
use Tests\Support\TestCase;

/**
 * A requester who is also staff replies from the agent view, not the portal
 * (ticket 80277, 2026-12-09). Their public reply must still move a Waiting on
 * Customer ticket back to the default new status (v2.252.1).
 */
class StaffRequesterReplyStatusTest extends TestCase
{
    private int $ticketId = 0;

    protected function tearDown(): void
    {
        if ($this->ticketId > 0) {
            $db = \Database::connect();
            $db->prepare('DELETE FROM ticket_timeline WHERE ticket_id = ?')->execute([$this->ticketId]);
            $db->prepare('DELETE FROM tickets WHERE id = ?')->execute([$this->ticketId]);
        }
    }

    private function waitingTicket(int $createdBy): int
    {
        $db = \Database::connect();
        $db->prepare(
            "INSERT INTO tickets (subject, description, created_by, status) VALUES ('[TEST] staff requester reply', 'body', ?, 'waiting_on_customer')"
        )->execute([$createdBy]);
        return $this->ticketId = (int) $db->lastInsertId();
    }

    private function statusOf(int $id): string
    {
        $s = \Database::connect()->prepare('SELECT status FROM tickets WHERE id = ?');
        $s->execute([$id]);
        return (string) $s->fetchColumn();
    }

    public function test_agent_requester_reply_moves_waiting_on_customer_back_to_open(): void
    {
        $id = $this->waitingTicket(DatabaseSeeder::$agentId);

        $this->post($this->agentClient(), "/agent/tickets/{$id}/comment", ['message' => 'Still broken, thanks.']);

        $this->assertSame(ticketDefaultNewStatusSlug(), $this->statusOf($id));
    }

    public function test_agent_internal_note_leaves_waiting_on_customer_alone(): void
    {
        $id = $this->waitingTicket(DatabaseSeeder::$agentId);

        $this->post($this->agentClient(), "/agent/tickets/{$id}/comment", ['message' => 'note to self', 'is_internal' => '1']);

        $this->assertSame('waiting_on_customer', $this->statusOf($id));
    }
}
