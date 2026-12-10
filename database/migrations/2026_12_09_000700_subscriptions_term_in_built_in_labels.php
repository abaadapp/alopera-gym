<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The panel says «الاشتراكات» for memberships (owner's decision, 2026-12-09), completing «المشتركين» (#294): the
 * built-in texts a club already holds as rows follow — the reception, trainer and point-of-sale role descriptions and
 * the memberships' revenue account. Only rows still carrying the built-in text change; anything a club wrote itself is
 * left alone.
 */
return new class extends Migration
{
    /** @var array<string, array{0: string, 1: string}> role key => [old built-in description, new one] */
    public const ROLES = [
        'reception' => [
            'العمل اليومي: المشتركين والعضويات والحجوزات والدخول، بيع التدريب الشخصي والتغذية والمنتجات والهدايا، الفواتير والتحصيل والطباعة. دون لوحة التحكم والأرقام المالية والرواتب والإعدادات.',
            'العمل اليومي: المشتركين والاشتراكات والحجوزات والدخول، بيع التدريب الشخصي والتغذية والمنتجات والهدايا، الفواتير والتحصيل والطباعة. دون لوحة التحكم والأرقام المالية والرواتب والإعدادات.',
        ],
        'trainer' => [
            'عرض فقط: المشتركين والعضويات والباقات والحصص وجداولها، وجلساته واشتراكاته في التدريب الشخصي، وتسجيل حضور مشتركيه.',
            'عرض فقط: المشتركين والاشتراكات والباقات والحصص وجداولها، وجلساته واشتراكاته في التدريب الشخصي، وتسجيل حضور مشتركيه.',
        ],
        'cashier' => [
            'البيع من نقطة البيع: المنتجات والعضويات وتجديدها والتدريب الشخصي، وطباعة الإيصالات.',
            'البيع من نقطة البيع: المنتجات والاشتراكات وتجديدها والتدريب الشخصي، وطباعة الإيصالات.',
        ],
    ];

    /** @var array{0: string, 1: string} the memberships' revenue account: [old built-in name, new one] */
    public const REVENUE = ['إيرادات العضويات', 'إيرادات الاشتراكات'];

    public function up(): void
    {
        foreach (self::ROLES as $key => [$old, $new]) {
            DB::table('roles')->where('key', $key)->where('is_system', true)->where('description', $old)->update(['description' => $new]);
        }

        DB::table('gym_accounts')->where('system_key', 'revenue_membership')->where('name', self::REVENUE[0])->update(['name' => self::REVENUE[1]]);
    }

    public function down(): void
    {
        // Wording only.
    }
};
