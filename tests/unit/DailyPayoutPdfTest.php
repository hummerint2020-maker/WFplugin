<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use WorkforceOne\DailyWorkers\PayoutPdf;
use WorkforceOne\Pdf\TrueTypeFont;

/** The printed sheet says what is missing (3.31.236): a long list goes on to the next page, never below the paper's edge. */
final class DailyPayoutPdfTest extends TestCase
{
    /** @return array{0:int,1:list<float>} pages, and how high on the paper every line of text sits */
    private function sheet(string $missing): array
    {
        $pdf = PayoutPdf::render(TrueTypeFont::fromFile(dirname(__DIR__, 2) . '/workforce-one/assets/vendor/dejavu/DejaVuSans.ttf'), [
            'rtl' => true, 'company' => 'C', 'title' => 'T', 'subtitle' => 'S', 'meta' => [['a', 'b']], 'heads' => array_fill(0, 10, 'h'), 'rows' => array_fill(0, 12, array_fill(0, 10, 'x')),
            'total_label' => 'Total', 'totals' => ['1', '2', '3'], 'cancelled' => '', 'missing' => $missing, 'note' => 'note', 'signatures' => ['one', 'two'], 'generated' => 'now', 'empty' => '']);
        $y = [];
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $m);
        foreach ($m[1] as $s) {
            $s = (string) @gzuncompress($s);
            if (strpos($s, 'BT') !== false && preg_match_all('/([\d.-]+) T[dm]\b/', $s, $at)) foreach ($at[1] as $v) $y[] = (float) $v;
        }
        return [preg_match_all('~/Type\s*/Page\b(?!s)~', $pdf), $y];
    }

    public function testALongListGoesOnToTheNextPage(): void
    {
        [$pages, $y] = $this->sheet('One day');
        $this->assertSame(1, $pages);
        $this->assertNotEmpty($y);
        [$pages, $long] = $this->sheet(implode("\n", array_fill(0, 130, str_repeat('name, ', 12))));
        $this->assertGreaterThanOrEqual(3, $pages);
        $this->assertGreaterThan(130, count($long), 'every line is drawn');
        $this->assertGreaterThan(0.0, min($long), 'inside the paper');
    }
}
