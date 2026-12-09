<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The website speaks to women and says «اشتراك», not «عضوية» (owner's decisions, 2026-12-09): «اشتركي الآن» for «اشترك
 * الآن», «ابدئي اشتراككِ» for «ابدئي عضويتكِ», and the pages' default lines and legal texts with them. The defaults
 * changed in the code (SitePages, SectionTypes, SiteDefaults, TenantProvisioner, legal/*.md); a club's stored site
 * (its published and draft documents, and the starter text of its old site columns) changes here, ONLY where a text is
 * still exactly the old default: anything the owner wrote herself stays as she wrote it. English and Urdu are unchanged
 * (their dictionaries follow the new Arabic). Plain rows only.
 */
return new class extends Migration
{
    /** Old default => new one, wherever a text of the document is exactly the old one. */
    public const TEXTS = [
        'اشترك الآن' => 'اشتركي الآن',
        'ابدئي عضويتكِ' => 'ابدئي اشتراككِ',
        'اختر الباقة وأكمل بياناتك.' => 'اختاري الباقة وأكملي بياناتكِ.',
        'باقات العضوية المتاحة في النادي وأسعارها.' => 'باقات الاشتراك المتاحة في النادي وأسعارها.',
        'شروط العضوية واستخدام الموقع.' => 'شروط الاشتراك واستخدام الموقع.',
    ];

    /** The legal pages' starting text: what changed in each (new => old), to know the old text from the new file. */
    public const LEGAL = [
        'privacy' => [
            '- بيانات الاشتراك: الباقة وتواريخها،' => '- بيانات العضوية: الباقة، وتواريخ الاشتراك،',
            'طوال مدة اشتراككِ،' => 'طوال مدة عضويتكِ،',
        ],
        'terms' => [
            "## الاشتراك\n- الاشتراك شخصي، ولا يجوز نقله أو مشاركته مع غيركِ." => "## العضوية\n- العضوية شخصية، ولا يجوز نقلها أو مشاركتها مع غيركِ.",
            '- يبدأ الاشتراك بعد تأكيد الدفع، وينتهي في' => '- تبدأ العضوية بعد تأكيد الدفع، وتنتهي في',
            '- يمكن تجميد الاشتراك في' => '- يمكن تجميد العضوية في',
            'وللنادي إيقاف الاشتراك عند' => 'وللنادي إيقاف العضوية عند',
        ],
    ];

    public function up(): void
    {
        $legal = [];
        foreach (self::LEGAL as $page => $changes) {
            $new = trim((string) @file_get_contents(base_path('app/Modules/Website/Content/legal/'.$page.'.md')));
            $old = strtr($new, $changes);
            if ($new !== '' && $old !== $new) {
                $legal[$page] = [$old, $new];
            }
        }

        foreach (DB::table('site_settings')->orderBy('id')->get(['id', 'tenant_id', 'published', 'draft', 'draft_version', 'published_draft_version', 'hero_cta_label', 'seo_description']) as $site) {
            $row = [];
            foreach (['published', 'draft'] as $column) {
                $doc = is_string($site->{$column}) ? json_decode($site->{$column}, true) : null;
                if (! is_array($doc)) {
                    continue;
                }
                $patched = $this->texts($doc);
                foreach ($legal as $page => [$old, $new]) {
                    $body = $patched['pages'][$page]['body'] ?? null;
                    if (is_string($body) && trim($body) === $old) {
                        $patched['pages'][$page]['body'] = $new;
                    }
                }
                if ($patched === $doc) {
                    continue;
                }
                $row[$column] = json_encode($patched, JSON_UNESCAPED_UNICODE);
                if ($column === 'draft') {
                    $row['draft_version'] = (int) $site->draft_version + 1;
                    if ((int) $site->published_draft_version === (int) $site->draft_version) {
                        $row['published_draft_version'] = $row['draft_version'];
                    }
                }
            }

            // The old site columns hold the starter text a club was set up with (TenantProvisioner).
            if ($site->hero_cta_label === 'اشترك الآن') {
                $row['hero_cta_label'] = 'اشتركي الآن';
            }
            $name = DB::table('tenants')->where('id', $site->tenant_id)->value('name');
            if ($name !== null && $site->seo_description === 'اشترك في '.$name.': باقات مرنة، حصص جماعية، تدريب شخصي، وحجز أونلاين.') {
                $row['seo_description'] = 'اشتركي في '.$name.': باقات مرنة، حصص جماعية، تدريب شخصي، وحجز أونلاين.';
            }

            if ($row !== []) {
                DB::table('site_settings')->where('id', $site->id)->update($row);
            }
        }
    }

    public function down(): void
    {
        // Wording only.
    }

    /** Every text of the document that is exactly an old default takes the new one. */
    private function texts(mixed $value): mixed
    {
        if (is_string($value)) {
            return self::TEXTS[$value] ?? $value;
        }
        if (is_array($value)) {
            return array_map(fn ($v) => $this->texts($v), $value);
        }

        return $value;
    }
};
