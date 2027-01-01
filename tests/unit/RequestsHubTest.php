<?php
use PHPUnit\Framework\TestCase;
use WorkforceOne\Requests\Hub;

final class RequestsHubTest extends TestCase
{
    public function testDecisionOutcomes(): void
    {
        $this->assertTrue(Hub::isDecision('approve'));
        $this->assertTrue(Hub::isDecision('reject'));
        $this->assertFalse(Hub::isDecision('maybe'));
        $this->assertSame('approved', Hub::outcome('approve'));
        $this->assertSame('rejected', Hub::outcome('reject'));
    }

    public function testWorkflowOutcomeAdvancesUntilTheLastLevel(): void
    {
        $this->assertSame('approved', Hub::workflowOutcome('APPROVED'));
        $this->assertSame('rejected', Hub::workflowOutcome('rejected'));
        $this->assertSame('advanced', Hub::workflowOutcome('WAITING_FOR_LEVEL_2'));
        $this->assertTrue(Hub::isOpenApproval('WAITING_FOR_LEVEL_1'));
        $this->assertFalse(Hub::isOpenApproval('APPROVED'));
        $this->assertFalse(Hub::isOpenApproval(null));
    }

    public function testApprovalLabel(): void
    {
        $this->assertSame('Approval #7 · Level 2 · Assigned', Hub::approvalLabel('leave', 7, 2, true));
        $this->assertSame('Approval #7', Hub::approvalLabel('leave', 7, null, false));
        $this->assertSame('Peer', Hub::approvalLabel('shift_swap', 0, null, false));
        $this->assertSame('Legacy / direct', Hub::approvalLabel('overtime', 0, null, false));
        // QA 8: a level with the administrators says why; a row saved before the reason was kept is neutral.
        $this->assertSame('Approval #7 · Level 2 · For an administrator (the approver made the request)', Hub::approvalLabel('leave', 7, 2, false, true, 'self'));
        $this->assertSame('Approval #7 · Level 2 · For an administrator (no direct manager)', Hub::approvalLabel('leave', 7, 2, false, true, 'no_manager'));
        $this->assertSame('Approval #7 · Level 2 · For an administrator (HR not set)', Hub::approvalLabel('leave', 7, 2, false, true, 'no_hr'));
        $this->assertSame('Approval #7 · Level 2 · For an administrator', Hub::approvalLabel('leave', 7, 2, false, true, 'unknown'));
        $this->assertSame('Approval #7 · Level 2 · For an administrator', Hub::approvalLabel('leave', 7, 2, false, true));
    }

    public function testDetailsAndDuration(): void
    {
        $this->assertSame('1h 30m', Hub::duration(90));
        $this->assertSame('0h 45m', Hub::duration(45));
        $this->assertSame('2026-10-01 · 1h 0m', Hub::details('2026-10-01', Hub::duration(60), ''));
    }

    public function testRowsAreSortedOldestFirst(): void
    {
        $rows = Hub::sortOldestFirst([['requested_at' => '2026-10-02 09:00:00'], ['requested_at' => '2026-09-30 10:00:00'], ['requested_at' => '']]);
        $this->assertSame(['', '2026-09-30 10:00:00', '2026-10-02 09:00:00'], array_column($rows, 'requested_at'));
    }

    public function testNotices(): void
    {
        $this->assertSame('Approval recorded and moved to the next level.', Hub::hubNotice('advanced'));
        $this->assertNull(Hub::hubNotice('nope'));
        $this->assertStringContainsString('changed since the request', (string) Hub::hubNotice(Hub::CHANGED));
        $this->assertTrue(Hub::isErrorNotice(Hub::ERROR));
        $this->assertTrue(Hub::isErrorNotice(Hub::CHANGED));
        $this->assertFalse(Hub::isErrorNotice(Hub::ADVANCED));
        $this->assertFalse(Hub::isErrorNotice(''));
        $this->assertSame('Approval recorded and moved to the next level.', Hub::faceResetNotice('advanced'));
        $this->assertNull(Hub::faceResetNotice(''));
    }

    public function testMovedLevel(): void
    {
        $this->assertSame('moved', Hub::MOVED);
        $this->assertStringContainsString('moved to another level', (string) Hub::hubNotice(Hub::MOVED));
        $this->assertStringContainsString('nothing was changed', (string) Hub::faceResetNotice(Hub::MOVED));
        $this->assertTrue(Hub::isErrorNotice(Hub::MOVED));
        foreach ([Hub::PAYROLL_BUSY => 'try again in a moment', Hub::CLOSED_MONTH => 'record the leave from Leaves'] as $k => $said) {   // 3.31.235
            $this->assertTrue(Hub::isErrorNotice($k));
            $this->assertStringContainsString($said, (string) Hub::hubNotice($k));
        }
        $this->assertSame(Hub::MOVED, Hub::fromEngineError('approval_moved'));
        $this->assertSame(Hub::ERROR, Hub::fromEngineError('approval_not_authorized'));
        $this->assertSame(Hub::ERROR, Hub::fromEngineError(''));
    }
}
