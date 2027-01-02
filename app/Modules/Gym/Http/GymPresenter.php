<?php

namespace App\Modules\Gym\Http;

use App\Core\Support\Money;
use App\Core\Support\Phone;
use App\Core\Support\SiteLanguage;
use App\Core\Tenancy\TenantContext;
use App\Models\User;
use App\Modules\Gym\Models\ClassSession;
use App\Modules\Gym\Models\GiftMembership;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Models\MembershipPlan;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Gym\Services\GiftWhatsApp;
use App\Modules\Gym\Services\MembershipService;
use App\Modules\Website\Support\GiftLinks;

/** Shapes gym models into the arrays the pages receive. */
final class GymPresenter
{
    /** What a membership was sold for and the invoice behind it: the keys membership() leaves out for staff without the money. */
    public const MEMBERSHIP_MONEY = ['total', 'discount', 'credit_applied', 'invoice_id'];

    /**
     * Whether the staff member sees what members paid: whoever sells memberships or sees the invoices, as the PT price
     * (PtController). Not a view-only trainer, who sees the members and their periods only.
     */
    public static function seesMembershipMoney(?User $user): bool
    {
        return (bool) $user?->canAny(['memberships.sell', 'invoices.view']);
    }

    /**
     * @param  bool  $money  false: without the price and the invoice (seesMembershipMoney), not sent rather than hidden
     * @return array<string, mixed>
     */
    public static function memberRow(Member $m, bool $money = true): array
    {
        $current = $m->relationLoaded('currentMembership') ? $m->currentMembership : null;
        $current ??= $m->relationLoaded('upcomingMembership') ? $m->upcomingMembership : null;

        return [
            'id' => $m->id,
            'member_no' => $m->member_no,
            'full_name' => $m->full_name,
            'phone' => $m->phone,
            'phone_display' => Phone::display($m->phone),
            'email' => $m->email,
            'status' => $m->status,
            'photo_url' => $m->photoThumbUrl(),
            'joined_on' => $m->joined_on?->toDateString(),
            'last_check_in_at' => $m->last_check_in_at?->format('Y-m-d H:i'),
            'enrolled' => $m->isEnrolled(),
            'device_suspended' => $m->isDeviceSuspended(),
            'membership' => $current ? self::membership($current, $money) : null,
            'training' => $m->relationLoaded('currentTraining') ? self::training($m->currentTraining) : null,
        ];
    }

    /**
     * The training package that counts as her membership (Member::currentTraining), for the screens that show one.
     *
     * @return array{plan: string, ends_on: ?string, sessions_left: int}|null
     */
    public static function training(?PtSubscription $s): ?array
    {
        return $s ? ['plan' => (string) $s->package?->name, 'ends_on' => $s->expires_on?->toDateString(), 'sessions_left' => $s->sessionsRemaining()] : null;
    }

    /**
     * @param  bool  $money  false: without the price and the invoice (seesMembershipMoney), not sent rather than hidden
     * @return array<string, mixed>
     */
    public static function membership(Membership $m, bool $money = true): array
    {
        $row = [
            'id' => $m->id,
            'plan' => $m->plan_snapshot['name'] ?? '',
            'plan_id' => $m->membership_plan_id,
            'kind' => $m->kind,
            'status' => $m->status,
            'starts_on' => $m->starts_on->toDateString(),
            'ends_on' => $m->ends_on->toDateString(),
            'days_left' => $m->daysRemaining(),
            'sessions_total' => $m->sessions_total,
            'sessions_used' => $m->sessions_used,
            'sessions_left' => $m->sessionsRemaining(),
            'total' => $m->total,
            'discount' => $m->discount,
            'credit_applied' => $m->credit_applied,
            'freeze_days_used' => $m->freeze_days_used,
            'freezes_count' => $m->freezes_count,
            'freeze_allowed' => (bool) ($m->plan_snapshot['freeze_allowed'] ?? false),
            'max_freeze_days' => (int) ($m->plan_snapshot['max_freeze_days'] ?? 0),
            'max_freezes' => (int) ($m->plan_snapshot['max_freezes'] ?? 0),
            // The plan's freezes or freeze days all used: why no freeze is offered (MembershipService refuses it alike).
            'freeze_refusal' => MembershipService::freezesUsedUp($m)[1] ?? null,
            // What this period gives, as it was sold (a period sold before the rule keeps both).
            'opens_door_any_day' => $m->opensDoorAnyDay(),
            'books_classes' => $m->booksClasses(),
            'invoice_id' => $m->invoice_id,
            'cancel_reason' => $m->cancel_reason,
            // Waiting for her first day (2026-12-10): its dates are provisional until she comes.
            'waiting' => $m->isWaiting(),
            'activated_at' => $m->activated_at?->format('Y-m-d H:i'),
            'created_at' => $m->created_at?->format('Y-m-d H:i'),
        ];

        return $money ? $row : array_diff_key($row, array_flip(self::MEMBERSHIP_MONEY));
    }

    /**
     * The nutrition and training packages offered beside the plans where memberships are sold (the subscriber's file,
     * reception): only to whoever sells them (pt.sell). «due» is what the sale collects: VAT goes on top when the
     * invoice is issued (InvoiceService: round(taxable × rate / 100) in thousandths).
     *
     * @return list<array<string, mixed>>
     */
    public static function salePackages(?User $user): array
    {
        if (! $user?->can('pt.sell')) {
            return [];
        }
        $rate = (float) app(TenantContext::class)->require()->setting('vat_rate', 0);

        return PtPackage::where('is_active', true)->orderBy('sort')->orderBy('price')->orderBy('id')->get()
            ->map(fn (PtPackage $p) => $p->only('id', 'name', 'sessions_count', 'price', 'trainer_id') + [
                'service' => $p->serviceKind(),
                'validity_label' => $p->validityLabel(),
                'due' => Money::add($p->price, Money::fromMinor((int) round(Money::toMinor($p->price) * $rate / 100))),
            ])->values()->all();
    }

    /** @return array<string, mixed> */
    public static function plan(MembershipPlan $p): array
    {
        return $p->only('id', 'name', 'name_en', 'type', 'description', 'description_en', 'duration_value', 'duration_unit', 'price', 'signup_fee', 'sessions_limit',
            'freeze_allowed', 'max_freeze_days', 'max_freezes', 'features', 'features_en', 'color', 'is_public', 'is_featured', 'is_active', 'giftable', 'sort', 'category') + [
                'offer_starts_on' => $p->offer_starts_on?->toDateString(),
                'offer_ends_on' => $p->offer_ends_on?->toDateString(),
                // Inside its offer window today (always, without one): outside it the plan is not sold.
                'on_offer' => $p->onOffer(),
                'duration_label' => $p->durationLabel(),
                'type_label' => MembershipPlan::TYPES[$p->type] ?? $p->type,
                // What a sale of it gives now (the panel's switches, the website's and portal's lists).
                'allows_gym' => $p->allowsGym(),
                'allows_classes' => $p->allowsClasses(),
                'program_ids' => $p->relationLoaded('programs') ? $p->programs->pluck('id')->all() : [],
            ];
    }

    /** A gift membership (#192) as the panel lists and shows it: its own terms, never the link's token. @return array<string, mixed> */
    public static function gift(GiftMembership $g): array
    {
        $status = $g->displayStatus();
        $snapshot = $g->plan_snapshot ?? [];
        $invoice = $g->relationLoaded('invoice') ? $g->invoice : null;

        return [
            'id' => $g->id,
            'number' => $g->number,
            'status' => $status,
            'status_label' => GiftMembership::STATUS_LABELS[$status] ?? $status,
            'status_label_en' => GiftMembership::STATUS_LABELS_EN[$status] ?? $status,
            'source' => $g->source,
            'giver_name' => $g->giver_name,
            'giver_phone' => $g->giver_phone,
            'giver_email' => $g->giver_email,
            'recipient_name' => $g->recipient_name,
            'recipient_phone' => $g->recipient_phone,
            'message' => $g->message,
            // Staff see the real giver; these say how the recipient gets it (#192): the message's language, chosen by the
            // giver, and whether the giver's name is hidden from her.
            'message_language' => $g->messageLanguage(),
            'message_language_label' => GiftMembership::LANGUAGES[$g->messageLanguage()],
            'is_anonymous' => (bool) $g->is_anonymous,
            'public_giver_name' => $g->publicGiverName($g->messageLanguage()),
            // What is given: a membership plan, or a training / nutrition package (its sessions and validity as bought).
            'kind' => $g->kind(),
            'kind_label' => GiftMembership::KIND_LABELS[$g->kind()],
            'kind_label_en' => GiftMembership::KIND_LABELS_EN[$g->kind()],
            'plan' => [
                'id' => $g->isPackage() ? $g->pt_package_id : $g->membership_plan_id,
                'name' => $snapshot['name'] ?? '',
                'name_en' => $snapshot['name_en'] ?? null,
                'duration_label' => $g->itemDuration() ?: null,
            ],
            'package' => $g->isPackage() ? [
                'id' => $g->pt_package_id,
                'service' => $snapshot['service'] ?? $g->kind(),
                'sessions_count' => (int) ($snapshot['sessions_count'] ?? 0),
                'session_minutes' => (int) ($snapshot['session_minutes'] ?? 0),
                'validity_days' => isset($snapshot['validity_days']) ? (int) $snapshot['validity_days'] : null,
            ] : null,
            'pt_subscription_id' => $g->pt_subscription_id,
            'price' => $g->price,
            'invoice' => $invoice ? [
                'id' => $invoice->id, 'number' => $invoice->number, 'status' => $invoice->status,
                'total' => $invoice->total, 'paid_total' => $invoice->paid_total, 'balance' => $invoice->balance(),
            ] : null,
            'paid_at' => $g->paid_at?->toIso8601String(),
            'expires_on' => $g->expires_on?->toDateString(),
            'redeemed_at' => $g->redeemed_at?->toIso8601String(),
            'redeemed_via' => $g->redeemed_via,
            'member' => $g->relationLoaded('member') && $g->member ? $g->member->only('id', 'full_name', 'member_no') : null,
            'membership_id' => $g->membership_id,
            'cancelled_at' => $g->cancelled_at?->toIso8601String(),
            'cancel_reason' => $g->cancel_reason,
            'refunded_at' => $g->refunded_at?->toIso8601String(),
            // Withdrawn by a credit note: whether the money is actually back with the buyer (not the note itself).
            'refund' => $g->refundState(),
            // The recipient's WhatsApp: confirmed by her message, and where the gift's message is (#192).
            'phone_verified_at' => $g->phone_verified_at?->toIso8601String(),
            'recipient_consent_at' => $g->consentRecorded() ? $g->recipient_consent_at->toIso8601String() : null,
            'delivery' => (function () use ($g) {
                $state = GiftWhatsApp::stateOf($g, $g->relationLoaded('whatsappMessage') ? $g->whatsappMessage : $g->whatsappMessage()->first());

                return ['state' => $state, 'label' => GiftMembership::DELIVERY_LABELS[$state] ?? $state];
            })(),
            'expired_at' => $g->expired_at?->toIso8601String(),
            'created_at' => $g->created_at?->toIso8601String(),
        ];
    }

    /** A plan as the website and portal show it, in the page's language (the English words when written). @return array<string, mixed> */
    public static function sitePlan(MembershipPlan $p, ?bool $siteSellsGifts = null): array
    {
        return [
            'name' => SiteLanguage::pick($p->name, $p->name_en, $p->name_ur),
            'description' => SiteLanguage::pick($p->description, $p->description_en, $p->description_ur),
            'features' => SiteLanguage::pickList($p->features, $p->features_en, $p->features_ur),
            'duration_label' => $p->siteDurationLabel(),
            'type_label' => SiteLanguage::word(MembershipPlan::TYPES[$p->type] ?? $p->type),
            // «إهداء هذه الباقة» (#192): only on a plan the club offers as a gift, while the website can sell one.
            'gift_url' => app(GiftLinks::class)->buy($p, $siteSellsGifts),
        ] + self::plan($p);
    }

    /** A class as the website and portal show it, in the page's language. @return array<string, mixed> */
    public static function siteSession(ClassSession $s): array
    {
        return [
            'program' => $s->relationLoaded('program') ? SiteLanguage::pick($s->program?->name, $s->program?->name_en, $s->program?->name_ur) : null,
            'trainer' => $s->relationLoaded('trainer') ? SiteLanguage::pick($s->trainer?->name, $s->trainer?->name_en, $s->trainer?->name_ur) : null,
        ] + self::session($s);
    }

    /** @return array<string, mixed> */
    public static function session(ClassSession $s): array
    {
        return [
            'id' => $s->id,
            'program' => $s->relationLoaded('program') ? $s->program?->name : null,
            'program_id' => $s->program_id,
            'color' => $s->relationLoaded('program') ? $s->program?->color : null,
            'trainer' => $s->relationLoaded('trainer') ? $s->trainer?->name : null,
            'trainer_id' => $s->trainer_id,
            'starts_at' => $s->starts_at->format('Y-m-d H:i'),
            'ends_at' => $s->ends_at->format('Y-m-d H:i'),
            'date' => $s->starts_at->toDateString(),
            'time' => $s->starts_at->format('H:i'),
            'end_time' => $s->ends_at->format('H:i'),
            'capacity' => $s->capacity,
            'booked' => $s->booked_count,
            'seats_left' => $s->seatsLeft(),
            'is_full' => $s->isFull(),
            'room' => $s->room,
            'status' => $s->status,
        ];
    }
}
