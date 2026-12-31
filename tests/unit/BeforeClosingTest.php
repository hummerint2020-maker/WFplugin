<?php
use PHPUnit\Framework\TestCase;
use WorkforceOne\Payroll\BeforeClosing as B;

/** 3.31.232 (#122): who somebody must look at before a month is closed. docs/tasks/net-below-zero.md §4 */
final class BeforeClosingTest extends TestCase
{
    private static function row(int $id, ?array $pay): array
    {
        return ['employee' => (object) ['id' => $id, 'name' => 'E' . $id], 'pay' => $pay];
    }

    private static function month(): array
    {
        return [
            self::row(1, null),
            self::row(2, ['net' => 5000.0, 'before_advance' => 5500.0, 'advance' => ['due' => 500.0, 'taken' => 500.0, 'left' => 0.0, 'open' => []], 'no_attendance' => null]),
            self::row(3, ['net' => -500.0, 'before_advance' => -500.0, 'advance' => null, 'no_attendance' => null]),
            self::row(4, ['net' => 0.0, 'before_advance' => 1000.0, 'advance' => ['due' => 10000.0, 'taken' => 1000.0, 'left' => 9000.0, 'open' => []], 'no_attendance' => null]),
            self::row(5, ['net' => 0.0, 'before_advance' => 0.0, 'advance' => null, 'no_attendance' => ['amount' => 1200.0]]),
            self::row(6, ['net' => 0.0, 'before_advance' => 0.0, 'advance' => null, 'no_attendance' => null]),
        ];
    }

    public function test_who_is_listed_and_why(): void
    {
        $list = B::people(self::month());
        $this->assertSame([3, 4, 5], array_column($list, 'id'));
        $this->assertSame([['below zero'], ['advance not covered'], ['no attendance']], array_map([B::class, 'reasons'], $list));
        $this->assertSame('1 below zero, 1 advance not covered, 1 no attendance', B::counts($list));
        $this->assertSame(['due' => 10000.0, 'taken' => 1000.0, 'left' => 9000.0], $list[1]['advance']);
        $this->assertSame('', B::counts([]));
        $this->assertSame('', B::text([]));
    }

    public function test_one_person_can_have_every_reason(): void
    {
        $list = B::people([self::row(7, ['net' => -1.0, 'before_advance' => -1.0, 'advance' => ['due' => 5.0, 'taken' => 0.0, 'left' => 5.0], 'no_attendance' => ['amount' => 3.0]])]);
        $this->assertSame(['below zero', 'advance not covered', 'no attendance'], B::reasons($list[0]));
    }

    public function test_the_text_is_the_same_only_for_the_same_figures(): void
    {
        $month = self::month();
        $text = B::text(B::people($month));
        $this->assertSame($text, B::text(B::people(array_reverse($month))), 'the order does not matter');
        $json = json_decode((string) json_encode(array_map(static function ($x) { return $x['pay']; }, $month)), true);
        foreach ($json as $i => $pay) $month[$i]['pay'] = $pay;
        $this->assertSame($text, B::text(B::people($month)), 'whole numbers come back from JSON as integers');
        $month[3]['pay']['advance']['taken'] = 1000.01;
        $this->assertNotSame($text, B::text(B::people($month)), 'one cent');
        $month = self::month();
        $month[1]['pay']['net'] = 4999.0;
        $this->assertSame($text, B::text(B::people($month)), 'somebody who is not on the list');
    }

    public function test_an_old_payslip(): void
    {
        $this->assertSame([], B::people([self::row(1, ['net' => 100.0])]));
        $this->assertSame(['below zero'], B::reasons(B::people([self::row(1, ['net' => -9032.25])])[0]));
    }
}
