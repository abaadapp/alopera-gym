<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The panel says «المشتركين» for the club's members (owner's request, 2026-12-08): the built-in texts a club already
 * holds as rows follow — the reception and trainer role descriptions and the members' receivables account. Only rows
 * still carrying the built-in text change; anything a club wrote itself is left alone.
 */
return new class extends Migration
{
    /** @var array<string, array{0: string, 1: string}> role key => [old built-in description, new one] */
    public const ROLES = [
        'reception' => [
            'العمل اليومي: الأعضاء والعضويات والحجوزات والدخول، بيع التدريب الشخصي والتغذية والمنتجات والهدايا، الفواتير والتحصيل والطباعة. دون لوحة التحكم والأرقام المالية والرواتب والإعدادات.',
            'العمل اليومي: المشتركين والعضويات والحجوزات والدخول، بيع التدريب الشخصي والتغذية والمنتجات والهدايا، الفواتير والتحصيل والطباعة. دون لوحة التحكم والأرقام المالية والرواتب والإعدادات.',
        ],
        'trainer' => [
            'عرض فقط: الأعضاء والعضويات والباقات والحصص وجداولها، وجلساته واشتراكاته في التدريب الشخصي، وتسجيل حضور أعضائه.',
            'عرض فقط: المشتركين والعضويات والباقات والحصص وجداولها، وجلساته واشتراكاته في التدريب الشخصي، وتسجيل حضور مشتركيه.',
        ],
    ];

    public function up(): void
    {
        foreach (self::ROLES as $key => [$old, $new]) {
            DB::table('roles')->where('key', $key)->where('is_system', true)->where('description', $old)->update(['description' => $new]);
        }

        DB::table('gym_accounts')->where('system_key', 'receivable')->where('name', 'ذمم الأعضاء')->update(['name' => 'ذمم المشتركين']);
    }

    public function down(): void
    {
        // Wording only.
    }
};
