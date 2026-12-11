<?php
use PHPUnit\Framework\TestCase;
use WorkforceOne\Settings\FeatureSections as FS;
use WorkforceOne\Settings\SignInEvidence;

/**
 * Feature Configuration sections (3.31.184, docs/tasks/features-safety.md): every field on the page and every option the save
 * writes belongs to exactly one section, so saving one section can never reset another.
 */
final class FeatureSectionsTest extends TestCase
{
    private function root(): string
    {
        return dirname(__DIR__, 2) . '/workforce-one/';
    }

    /** @return list<string> the field names the page posts */
    private function pageFields(): array
    {
        $names = [];
        foreach (['templates/admin/features.php', 'templates/admin/features-whatsapp.php', 'includes/trait-privacy.php'] as $f) {
            $src = (string) file_get_contents($this->root() . $f);
            preg_match_all('/name="([a-zA-Z0-9_]+)/', $src, $m);
            preg_match_all("/\\\$switch\\('([a-z0-9_]+)'/", $src, $m2);
            $names = array_merge($names, $m[1], $m2[1]);
        }
        return array_values(array_unique($names));
    }

    public function testEverySectionIsComplete(): void
    {
        foreach (FS::all() as $k => $s) {
            $this->assertArrayHasKey($s['tab'], FS::TABS, $k . ': its tab');
            $this->assertContains($s['cap'], FS::CAPS, $k . ': who may save it');
            $this->assertNotSame('', $s['label'], $k);
            $this->assertNotEmpty($s['options'], $k . ': the options it writes');
            foreach ($s['required'] as $r) $this->assertSame($k, FS::ownerOf($r), $k . ': required ' . $r . ' is its own field');
            foreach ($s['audited'] as $a) $this->assertContains($a, $s['options'], $k . ': audited ' . $a . ' is its own option');
            foreach ($s['dependents'] as $d) {
                $this->assertNotNull(FS::get($d[0]), $k . ': dependent ' . $d[0]);
                $this->assertContains($d[1], $s['fields'], $k . ': the switch ' . $d[1] . ' is its own field');
            }
        }
    }

    public function testNoFieldOwnedTwice(): void
    {
        $seen = [];
        foreach (FS::all() as $k => $s) foreach ($s['fields'] as $f) {
            $this->assertArrayNotHasKey($f, $seen, $f . ' is owned by ' . ($seen[$f] ?? '') . ' and ' . $k);
            $seen[$f] = $k;
        }
    }

    public function testEveryPageFieldHasAnOwner(): void
    {
        foreach ($this->pageFields() as $f) {
            if (in_array($f, FS::FORM, true)) continue;
            $this->assertNotSame('', FS::ownerOf($f), 'the page posts "' . $f . '" but no section owns it: a section save would ignore it');
        }
    }

    public function testEveryOptionTheSaveWritesHasAnOwner(): void
    {
        $src = (string) file_get_contents($this->root() . 'includes/trait-features.php');
        $run = substr($src, (int) strpos($src, 'private function features_save_run'), (int) strpos($src, 'features_save_section') - (int) strpos($src, 'private function features_save_run'));
        preg_match_all("/(?:update|delete)_option\\('(ews_[a-z0-9_]+)'/", $run, $m);
        $owned = [];
        foreach (FS::all() as $s) $owned = array_merge($owned, $s['options']);
        $internal = ['ews_week_lock_notified'];   // bookkeeping, not a setting
        foreach (array_unique($m[1]) as $o) {
            if (in_array($o, $internal, true)) continue;
            $this->assertContains($o, $owned, $o . ' is written by the save but owned by no section');
        }
        $this->assertGreaterThan(30, count(array_unique($m[1])), 'the scan found the save');
    }

    public function testStripKeepsOnlyTheSection(): void
    {
        $post = ['_wpnonce' => 'n', 'action' => 'ews31_features_save', 'section' => 'tasks', 'tasks_enabled' => '1', 'overtime_enabled' => '1',
            'break_enabled' => '1', 'wa_daily_limit' => '5', 'face_signin_settings' => ['x' => 1]];
        $this->assertSame(['_wpnonce' => 'n', 'action' => 'ews31_features_save', 'section' => 'tasks', 'tasks_enabled' => '1'], FS::strip($post, 'tasks'));
        $this->assertSame('whatsapp', FS::ownerOf('wa_daily_limit'), 'WhatsApp limits by prefix');
        $this->assertSame('face', FS::ownerOf('face_signin_settings[threshold]'), 'arrays by their base name');
        $this->assertSame(['breaks_per_day', 'break_duration', 'break_escalation'], FS::missing(['break_enabled' => '1'], 'breaks'));
        $this->assertSame([], FS::missing(['breaks_per_day' => 3, 'break_duration' => 30, 'break_escalation' => 45], 'breaks'));
        $this->assertContains('pwa_splash[title]', FS::missing(['pwa_splash' => ['duration_ms' => 600]], 'splash'), 'an array field key by key');
        $this->assertNotContains('pwa_splash[duration_ms]', FS::missing(['pwa_splash' => ['duration_ms' => 600]], 'splash'));
    }

    public function testChanges(): void
    {
        $show = function ($n, $v) { return $v ? 'On' : 'Off'; };
        $this->assertSame([], FS::changes(['ews_feature_tasks' => 1], ['ews_feature_tasks' => true], $show), 'the same value: no row');
        $this->assertSame([['setting' => 'ews_feature_tasks', 'before' => 'On', 'after' => 'Off']], FS::changes(['ews_feature_tasks' => 1], ['ews_feature_tasks' => 0], $show));
        $rows = FS::changes(['ews_advance_settings' => ['max_amount' => 1000, 'one_open' => 1]], ['ews_advance_settings' => ['max_amount' => 2000, 'one_open' => 1]], $show);
        $this->assertSame([['setting' => 'ews_advance_settings.max_amount', 'before' => '1000', 'after' => '2000']], $rows, 'arrays key by key');
        $sec = FS::changes(['ews_ai_groq_key' => 'old-sealed'], ['ews_ai_groq_key' => 'new-sealed'], $show, ['ews_ai_groq_key']);
        $this->assertSame([['setting' => 'ews_ai_groq_key', 'before' => 'Set', 'after' => 'Replaced']], $sec, 'a secret: never its value');
        $this->assertStringNotContainsString('sealed', json_encode($sec));
    }

    public function testEvidenceParts(): void
    {
        $saved = ['attempts' => 1, 'attempt_days' => 90, 'alert' => 5, 'photo' => 1, 'photo_days' => 45, 'photo_viewers' => 'hr'];
        $a = SignInEvidence::mergePart($saved, ['evidence_attempt_days' => '30', 'evidence_alert' => '2'], 'attempts');
        $this->assertSame([0, 30, 2], [$a['attempts'], $a['attempt_days'], $a['alert']], 'the attempts part from the post');
        $this->assertSame([1, 45], [$a['photo'], $a['photo_days']], 'the photo part as saved');
        $p = SignInEvidence::mergePart($saved, ['evidence_photo' => '1', 'evidence_photo_days' => '60', 'evidence_photo_viewers' => 'hr'], 'photo');
        $this->assertSame([1, 90, 5], [$p['attempts'], $p['attempt_days'], $p['alert']], 'the attempts part as saved');
        $this->assertSame(60, $p['photo_days']);
    }
}
