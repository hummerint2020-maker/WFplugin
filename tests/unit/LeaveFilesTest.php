<?php
use PHPUnit\Framework\TestCase;
use WorkforceOne\Approvals\ApprovalReads;
use WorkforceOne\Leave\LeaveFileRules as R;
use WorkforceOne\Settings\LeaveFileSettings as S;

/** Leave attachments: the pure parts (3.31.174, docs/tasks/leave-attachments.md). */
final class LeaveFilesTest extends TestCase
{
    public function testSniffKnowsOnlyPhotosAndPdfs(): void
    {
        $this->assertSame('jpeg', R::sniff("\xFF\xD8\xFF\xE0\x00\x10JFIF\x00"));
        $this->assertSame('png', R::sniff("\x89PNG\r\n\x1A\n\x00\x00\x00\x0DIHDR"));
        $this->assertSame('pdf', R::sniff("%PDF-1.7\n%\xE2\xE3"));
        $this->assertSame('heic', R::sniff("\x00\x00\x00\x18ftypheic\x00\x00\x00\x00"));
        $this->assertSame('heic', R::sniff("\x00\x00\x00\x18ftypmif1\x00\x00\x00\x00mif1heic"), 'mif1 with heic among its brands (Android)');
        $this->assertNull(R::sniff("\x00\x00\x00\x1Cftypavif\x00\x00\x00\x00avifmif1miaf"), 'AVIF is not HEIC');
        $this->assertNull(R::sniff("\x00\x00\x00\x1Cftypmif1\x00\x00\x00\x00mif1miafavif"), 'mif1 without a HEIC brand (AVIF) is not HEIC');
        $this->assertNull(R::sniff('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'));
        $this->assertNull(R::sniff('<!doctype html><html>%PDF-1.4'), 'HTML with %PDF- inside is not a PDF');
        $this->assertNull(R::sniff('RIFF....WEBPVP8 '), 'WebP is not one of the owner\'s kinds');
        $this->assertNull(R::sniff('GIF89a'));
        $this->assertNull(R::sniff(''));
        $this->assertSame('jpeg', R::sniff("\xFF\xD8\xFF<script>alert(1)</script>"), 'a JPEG header keeps it a JPEG: it is served as image/jpeg with nosniff');
    }

    public function testKindsKeysAndNames(): void
    {
        $this->assertSame('image/jpeg', R::contentType('jpeg'));
        $this->assertSame('application/pdf', R::contentType('pdf'));
        $this->assertSame('application/octet-stream', R::contentType('svg'));
        $this->assertSame('jpg', R::extension('jpeg'));
        $key = str_repeat('aB3', 10) . 'xy.jpg';
        $this->assertTrue(R::validKey($key));
        $this->assertTrue(R::validKey(R::thumbKey($key)));
        $this->assertSame(str_repeat('aB3', 10) . 'xy_t.jpg', R::thumbKey($key));
        $this->assertSame('x.pdf', R::thumbKey('x.pdf'), 'a PDF has no thumbnail');
        $this->assertFalse(R::validKey('../' . $key));
        $this->assertFalse(R::validKey(str_repeat('a', 32) . '.svg'));
        $this->assertFalse(R::validKey(str_repeat('a', 31) . '.jpg'));
        $this->assertSame('leave-123-2.pdf', R::displayName(123, 2, 'pdf'));
        $this->assertSame('leave-5-1.jpg', R::displayName(5, 0, 'jpeg'));
        $this->assertSame('report.jpg', R::cleanName('C:\\Users\\mona\\report.jpg'));
        $this->assertSame('evil.pdf', R::cleanName("../../\u{202E}evil.pdf"));
        $this->assertSame('file', R::cleanName("\x00\x01"));
        $this->assertSame('report.jpg', R::cleanName("report\u{1F637}.jpg"), 'an emoji is left out (an older table cannot hold it)');
        $this->assertSame(120, mb_strlen(R::cleanName(str_repeat('ب', 300) . '.pdf')));
    }

    public function testCreateFollowsTheTypesRule(): void
    {
        $this->assertNull(R::checkCreate(R::NONE, 0));
        $this->assertSame('files_type', R::checkCreate(R::NONE, 1));
        $this->assertNull(R::checkCreate(R::OPTIONAL, 0));
        $this->assertNull(R::checkCreate(R::OPTIONAL, 3));
        $this->assertSame('files_count', R::checkCreate(R::OPTIONAL, 4));
        $this->assertSame('files_required', R::checkCreate(R::REQUIRED, 0));
        $this->assertNull(R::checkCreate(R::REQUIRED, 1));
    }

    public function testAddingWhileItWaitsUpToThree(): void
    {
        $f = ['rule' => R::OPTIONAL, 'pending' => true, 'live' => 1, 'adding' => 2];
        $this->assertNull(R::checkAdd($f));
        $this->assertSame('files_count', R::checkAdd(['adding' => 3] + $f));
        $this->assertSame('files_count', R::checkAdd(['adding' => 0] + $f));
        $this->assertSame('files_locked', R::checkAdd(['pending' => false] + $f));
        $this->assertSame('files_type', R::checkAdd(['rule' => R::NONE] + $f), 'a type changed to no files: nothing more is added');
    }

    public function testRemovingBeforeAnyLevelActsNeverTheLastRequiredOne(): void
    {
        $f = ['rule' => R::OPTIONAL, 'pending' => true, 'acted' => false, 'live' => 1];
        $this->assertNull(R::checkRemove($f));
        $this->assertSame('files_acted', R::checkRemove(['acted' => true] + $f), 'owner Q4: after level 1, add but not remove');
        $this->assertSame('files_locked', R::checkRemove(['pending' => false] + $f));
        $this->assertSame('files_last', R::checkRemove(['rule' => R::REQUIRED] + $f));
        $this->assertNull(R::checkRemove(['rule' => R::REQUIRED, 'live' => 2] + $f));
    }

    public function testRetentionCutoffKeepsMonthEnds(): void
    {
        $this->assertSame('2025-11-30', R::purgeCutoff('2026-11-30', 12));
        $this->assertSame('2026-02-28', R::purgeCutoff('2026-03-31', 1));
        $this->assertSame('2024-02-29', R::purgeCutoff('2024-08-31', 6));
        $this->assertSame('2023-11-15', R::purgeCutoff('2026-11-15', 36));
        $this->assertSame('2026-09-01', R::purgeCutoff('2026-12-01', 3));
    }

    public function testJpegLosesExifAndKeepsTheImage(): void
    {
        $exif = "\xFF\xE1\x00\x10Exif\x00\x00GPS-DATA";          // APP1, 16 bytes with its length
        $iptc = "\xFF\xED\x00\x06ABCD";
        $app0 = "\xFF\xE0\x00\x07JFIF\x00";
        $scan = "\xFF\xDA\x00\x04\x01\x02IMAGEDATA\xFF\xD9";
        $in = "\xFF\xD8" . $app0 . $exif . $iptc . $scan;
        $out = R::stripJpegMeta($in);
        $this->assertSame("\xFF\xD8" . $app0 . $scan, $out);
        $this->assertStringNotContainsString('GPS', $out);
        $this->assertSame('not a jpeg', R::stripJpegMeta('not a jpeg'));
        $this->assertSame("\xFF\xD8\xFF\xE1\xFF\xFF", R::stripJpegMeta("\xFF\xD8\xFF\xE1\xFF\xFF"), 'a broken length: unchanged');
    }

    public function testPngLosesTextChunks(): void
    {
        $chunk = function (string $type, string $data): string { return pack('N', strlen($data)) . $type . $data . "\x00\x00\x00\x00"; };
        $png = "\x89PNG\r\n\x1A\n" . $chunk('IHDR', str_repeat("\x01", 13)) . $chunk('tEXt', 'Location 30.0,31.2') . $chunk('eXIf', 'MM') . $chunk('IDAT', 'xx') . $chunk('IEND', '');
        $out = R::stripPngMeta($png);
        $this->assertStringNotContainsString('Location', $out);
        $this->assertStringNotContainsString('eXIf', $out);
        $this->assertStringContainsString('IDAT', $out);
        $this->assertStringEndsWith('IEND' . "\x00\x00\x00\x00", $out);
    }

    public function testSettingsKeepOnlyWhatDiffers(): void
    {
        $this->assertSame(['types' => [], 'months' => 12], S::config(null));
        $this->assertSame(['types' => [4 => 'optional'], 'months' => 6], S::config(['types' => [4 => 'optional', 5 => 'none', 0 => 'required', 6 => 'x'], 'months' => 6]));
        $this->assertSame(12, S::config(['months' => 7])['months'], 'not one of the choices: the default');
        $c = S::withType(S::config(null), 9, 'required');
        $this->assertSame('required', S::rule($c, 9));
        $this->assertSame('none', S::rule($c, 8));
        $this->assertSame(['types' => [9 => 'required']], S::stored($c));
        $this->assertNull(S::stored(S::withType($c, 9, 'none')), 'back to the defaults: nothing is stored');
        $this->assertSame(['months' => 24], S::stored(['types' => [], 'months' => 24]));
        $this->assertSame(24, S::monthsFromPost('24'));
        $this->assertNull(S::monthsFromPost('5'));
        $this->assertNull(S::monthsFromPost('12abc'));
    }

    public function testWhoIsOnTheApprovalPath(): void
    {
        $st = function (array $f) { return (object) ($f + ['status' => 'PENDING', 'approver_wp_user_id' => null, 'acted_by_wp_user_id' => null, 'escalated_from_wp_user_id' => null, 'for_employee_id' => null]); };
        $steps = [
            $st(['status' => 'APPROVED', 'approver_wp_user_id' => 10, 'acted_by_wp_user_id' => 11]),   // a substitute (11) decided level 1
            $st(['approver_wp_user_id' => 20, 'escalated_from_wp_user_id' => 21, 'for_employee_id' => 7]),
            $st(['status' => 'WAITING', 'approver_wp_user_id' => 30]),
            $st(['status' => 'SKIPPED', 'approver_wp_user_id' => 40]),
        ];
        foreach ([10, 11, 20, 21, 30, 70] as $u) $this->assertTrue(ApprovalReads::userOnPath($steps, $u, [7 => 70]), 'user ' . $u);
        $this->assertFalse(ApprovalReads::userOnPath($steps, 40, [7 => 70]), 'a skipped level is not on the path');
        $this->assertFalse(ApprovalReads::userOnPath($steps, 99, [7 => 70]));
        $this->assertFalse(ApprovalReads::userOnPath($steps, 0, [7 => 0]), 'nobody logged in');
        $this->assertFalse(ApprovalReads::userOnPath([], 10, []));
    }
}
