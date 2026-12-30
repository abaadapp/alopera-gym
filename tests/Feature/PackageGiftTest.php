<?php

namespace Tests\Feature;

use App\Core\Support\BusinessRuleException;
use App\Models\Tenant;
use App\Models\TenantIntegration;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Services\FinanceReports;
use App\Modules\Finance\Events\InvoicePaid;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Services\CreditNoteService;
use App\Modules\Finance\Services\PaymentService;
use App\Modules\Gym\Models\GiftMembership;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Gym\Services\GiftService;
use App\Modules\Gym\Services\GiftWhatsApp;
use App\Modules\Messaging\Models\Message;
use App\Modules\Messaging\Models\MessageTemplate;
use App\Modules\Messaging\Services\TemplateCatalog;
use App\Modules\Payroll\Models\Employee;
use App\Modules\Payroll\Models\PayrollCommission;
use App\Modules\Payroll\Models\PayrollRun;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsClubs;
use Tests\Concerns\SendsGiftWhatsApp;
use Tests\TestCase;

/**
 * Package gifts (client change request, 2026-12-02): a gift is a club membership (as before), a personal-training
 * package or a nutrition package. Same table, invoice, payment, link, WhatsApp, expiry and credit-note rules; the
 * redemption sells the recipient the package through PtService on a zero invoice, activated by ActivatePaidItems, once.
 * The money is counted once (the gift's invoice → 2105 → PT revenue 4102 on redemption), and so is the coach's
 * commission (on the gift's price, in the month the package was taken).
 */
class PackageGiftTest extends TestCase
{
    use BuildsClubs, RefreshDatabase, SendsGiftWhatsApp;

    private const GIVER = 'Hidden Giver';

    private function package(Tenant $club, string $service = 'training', array $attributes = []): PtPackage
    {
        return $this->asTenant($club, fn () => PtPackage::create($attributes + [
            'name' => $service === 'nutrition' ? 'برنامج تغذية' : 'تدريب 8 جلسات', 'name_en' => $service === 'nutrition' ? 'Nutrition plan' : 'PT 8 sessions',
            'sessions_count' => 8, 'session_minutes' => 60, 'validity_days' => 45, 'price' => '80.000', 'service' => $service,
        ]));
    }

    private function balance(Tenant $club, string $key): string
    {
        return $this->asTenant($club, fn () => app(FinanceReports::class)->balanceOf($key));
    }

    private function deskGift(Tenant $club, PtPackage $package, array $data = []): GiftMembership
    {
        return $this->asTenant($club, fn () => app(GiftService::class)->issue($package, $data + ['giver_name' => self::GIVER, 'recipient_name' => 'Noor', 'recipient_phone' => '95551234'], 'staff'));
    }

    private function pay(Tenant $club, GiftMembership $gift): GiftMembership
    {
        return $this->asTenant($club, function () use ($gift) {
            app(PaymentService::class)->record($gift->invoice->fresh(), $gift->invoice->fresh()->balance(), 'cash');

            return $gift->fresh();
        });
    }

    public function test_the_desk_issues_a_training_package_gift_it_is_paid_and_redeemed_into_the_package_once(): void
    {
        $club = $this->club();
        $package = $this->package($club);
        $coach = $this->asTenant($club, fn () => Trainer::create(['name' => 'Coach', 'is_active' => true]));
        $owner = $this->owner($club);

        // Type, package, giver, recipient (required number), hide the name, pay at the desk.
        $this->actingAs($owner)->post(route('club.gifts.store'), [
            'kind' => 'training', 'pt_package_id' => $package->id, 'giver_name' => 'Sara', 'recipient_name' => 'Noor',
            'recipient_phone' => '95551234', 'message_language' => 'ar', 'is_anonymous' => false, 'recipient_consent' => true, 'payment_method' => 'cash',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $gift = $this->asTenant($club, fn () => GiftMembership::sole());
        $this->assertSame([GiftMembership::PAID, 'training', $package->id, null], [$gift->status, $gift->kind, $gift->pt_package_id, $gift->membership_plan_id]);
        $this->assertSame('80.000', $gift->price);
        $this->assertSame(['sessions_count' => 8, 'session_minutes' => 60, 'validity_days' => 45], array_intersect_key($gift->plan_snapshot, array_flip(['sessions_count', 'session_minutes', 'validity_days'])));
        $this->asTenant($club, fn () => $this->assertSame('gift', $gift->invoice->type));
        $this->assertSame('80.000', $this->balance($club, 'gift_liability'));
        $this->assertSame('0.000', $this->balance($club, 'revenue_pt'));

        // The package changes after the purchase: the gift keeps what was bought.
        $this->asTenant($club, fn () => $package->update(['sessions_count' => 4, 'validity_days' => 10, 'price' => '999']));

        // A plan's fields are not asked for; the coach may be picked.
        $member = $this->member($club, ['full_name' => 'Noor', 'phone' => '95551234']);
        $this->actingAs($owner)->get(route('club.gifts.show', $gift))->assertInertia(fn (AssertableInertia $p) => $p
            ->where('gift.kind', 'training')->where('gift.kind_label', 'باقة تدريب شخصي')
            ->where('gift.package.sessions_count', 8)->where('gift.package.validity_days', 45)
            ->has('redeem.trainers', 1));
        $this->actingAs($owner)->post(route('club.gifts.redeem', $gift), ['mode' => 'existing', 'member_id' => $member->id, 'trainer_id' => $coach->id])
            ->assertSessionHasNoErrors();

        $this->asTenant($club, function () use ($gift, $member, $coach) {
            $gift = $gift->fresh();
            $subscription = PtSubscription::sole();
            $this->assertSame([GiftMembership::REDEEMED, $subscription->id, $member->id], [$gift->status, $gift->pt_subscription_id, $gift->member_id]);
            $this->assertNull($gift->membership_id);
            // Activated by ActivatePaidItems on its zero invoice, with the gift's terms, not today's package.
            $this->assertSame(PtSubscription::ACTIVE, $subscription->status);
            $this->assertSame([8, '0.000', $coach->id], [$subscription->sessions_total, $subscription->price, $subscription->trainer_id]);
            $this->assertSame(today()->addDays(45)->toDateString(), $subscription->expires_on->toDateString());
            $invoice = Invoice::find($subscription->invoice_id);
            $this->assertSame([Invoice::PAID, '0.000', 'pt'], [$invoice->status, $invoice->total, $invoice->type]);
            $this->assertSame(0, (int) DB::table('payments')->where('invoice_id', $invoice->id)->count(), 'no payment made up');
        });

        // The books: the liability became PT revenue, once.
        $this->assertSame('0.000', $this->balance($club, 'gift_liability'));
        $this->assertSame('80.000', $this->balance($club, 'revenue_pt'));
        $this->assertSame('0.000', $this->balance($club, 'revenue_membership'));
        $this->asTenant($club, fn () => $this->assertSame((string) JournalLine::sum('debit'), (string) JournalLine::sum('credit')));

        // Once: a second redemption (staff, then the link) is refused and nothing else is sold.
        $this->actingAs($owner)->post(route('club.gifts.redeem', $gift), ['mode' => 'existing', 'member_id' => $member->id])->assertSessionHasErrors();
        $this->asTenant($club, function () use ($gift, $member) {
            try {
                app(GiftService::class)->redeem($gift->fresh(), $member, null, 'link');
                $this->fail('redeemed twice');
            } catch (BusinessRuleException $e) {
                $this->assertSame('gift.redeemed', $e->rule);
            }
            $this->assertSame(1, PtSubscription::count());
            // The table itself refuses one subscription for two gifts.
            $this->expectException(QueryException::class);
            GiftMembership::create(array_merge($gift->fresh()->only(['kind', 'pt_package_id', 'plan_snapshot', 'price', 'source', 'giver_name', 'recipient_name', 'recipient_phone']), [
                'number' => 'GFT-X', 'token_hash' => str_repeat('a', 64), 'token' => 'x', 'pt_subscription_id' => $gift->fresh()->pt_subscription_id,
            ]));
        });
    }

    public function test_a_nutrition_gift_is_bought_on_the_site_and_redeemed_from_the_link_into_a_nutrition_package(): void
    {
        $club = $this->club();
        $this->asTenant($club, fn () => TenantIntegration::create([
            'provider' => 'paymob', 'is_enabled' => true, 'mode' => 'test',
            'credentials' => ['secret_key' => 'sk_test', 'public_key' => 'pk_test', 'hmac_secret' => 'h', 'integration_ids' => '111'],
        ]));
        $this->connectWhatsApp($club);
        $package = $this->package($club, 'nutrition', ['price' => '40.000', 'sessions_count' => 4, 'validity_days' => 30]);

        // The plans page offers it as a gift, and its gift page shows the package (sessions, validity), bilingual.
        $this->get(route('site.plans', ['club' => $club->slug]))->assertInertia(fn (AssertableInertia $p) => $p
            ->where('groups.0.kind', 'packages')->where('groups.0.items.0.gift_url', route('site.gift.package.create', ['club' => $club->slug, 'package' => $package->id])));
        $this->get(route('site.gift.package.create', ['club' => $club->slug, 'package' => $package->id]))->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->component('Site/GiftBuy')->where('plan', null)->where('package.kind', 'nutrition')->where('package.sessions_count', 4)->where('summary.total', '40.000'));
        $this->get('/c/'.$club->slug.'/en/gift/package/'.$package->id)->assertInertia(fn (AssertableInertia $p) => $p
            ->where('package.name', 'Nutrition plan')->where('package.kind_label', 'Nutrition package'));

        $this->post(route('site.gift.package.store', ['club' => $club->slug, 'package' => $package->id]), [
            'giver_name' => 'Sara', 'giver_phone' => '91234567', 'recipient_name' => 'Noor', 'recipient_phone' => '95551234', 'recipient_consent' => '1', 'accept_terms' => '1',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $gift = $this->asTenant($club, fn () => GiftMembership::sole());
        $this->assertSame(['nutrition', 'site', GiftMembership::PENDING], [$gift->kind, $gift->source, $gift->status]);

        $gift = $this->pay($club, $gift);
        $this->assertSame(GiftMembership::PAID, $gift->status);
        app()->setLocale('ar'); // the English page above left its language on the links made here

        // The card: what is given, its sessions and validity; the claim, then the portal without a date to choose.
        $token = $this->asTenant($club, fn () => $gift->linkToken());
        $this->flushSession();
        $this->get(route('site.gift.show', ['club' => $club->slug, 'token' => $token]))->assertInertia(fn (AssertableInertia $p) => $p
            ->where('gift.kind', 'nutrition')->where('gift.kind_label', 'باقة تغذية')->where('gift.plan_name', 'برنامج تغذية')
            ->where('gift.package.sessions_count', 4)->where('gift.package.validity_days', 30)->where('gift.giver_name', 'Sara'));
        $recipient = $this->member($club, ['full_name' => 'Noor', 'phone' => '95551234']);
        $this->actingAs($recipient, 'member')->get(route('portal.gift.redeem', ['club' => $club->slug, 'token' => $token]))
            ->assertInertia(fn (AssertableInertia $p) => $p->component('Portal/GiftRedeem')->where('choose_start', false));
        $this->actingAs($recipient, 'member')->post(route('portal.gift.redeem.store', ['club' => $club->slug, 'token' => $token]), [])
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->asTenant($club, function () use ($gift, $recipient, $package) {
            $subscription = PtSubscription::sole();
            $this->assertSame([$recipient->id, $package->id, PtSubscription::ACTIVE, 4], [$subscription->member_id, $subscription->pt_package_id, $subscription->status, $subscription->sessions_total]);
            $this->assertSame(['redeemed', 'link', $subscription->id], [$gift->fresh()->status, $gift->fresh()->redeemed_via, $gift->fresh()->pt_subscription_id]);
        });
        $this->assertSame('40.000', $this->balance($club, 'revenue_pt'));
        $this->assertSame('0.000', $this->balance($club, 'gift_liability'));

        // A second try from the link: refused, nothing more sold.
        $this->actingAs($recipient, 'member')->post(route('portal.gift.redeem.store', ['club' => $club->slug, 'token' => $token]), [])->assertSessionHasErrors();
        $this->asTenant($club, fn () => $this->assertSame(1, PtSubscription::count()));
    }

    public function test_a_package_not_open_to_gifting_or_not_on_the_site_cannot_be_bought_as_a_gift(): void
    {
        $club = $this->club();
        $closed = $this->package($club, 'training', ['giftable' => false]);
        $hidden = $this->package($club, 'training', ['is_public' => false]);
        $this->get(route('site.gift.package.create', ['club' => $club->slug, 'package' => $closed->id]))->assertNotFound();
        $this->get(route('site.gift.package.create', ['club' => $club->slug, 'package' => $hidden->id]))->assertNotFound();
        $this->asTenant($club, function () use ($closed) {
            try {
                app(GiftService::class)->issue($closed, ['giver_name' => 'A', 'recipient_name' => 'B', 'recipient_phone' => '95551234'], 'staff');
                $this->fail('issued a package closed to gifts');
            } catch (BusinessRuleException $e) {
                $this->assertSame('gift.package', $e->rule);
            }
        });
        // The desk: a nutrition type with a training package is refused; the hidden one is giftable at the desk.
        $owner = $this->owner($club);
        $this->actingAs($owner)->post(route('club.gifts.store'), ['kind' => 'nutrition', 'pt_package_id' => $hidden->id, 'giver_name' => 'A', 'recipient_name' => 'B', 'recipient_phone' => '95551234', 'recipient_consent' => true, 'payment_method' => 'later'])
            ->assertSessionHasErrors('pt_package_id');
        $this->actingAs($owner)->get(route('club.gifts.index'))->assertInertia(fn (AssertableInertia $p) => $p->has('packages', 1)->where('packages.0.id', $hidden->id));
    }

    public function test_an_anonymous_package_gift_never_names_the_giver_to_the_recipient_and_a_named_one_does(): void
    {
        $club = $this->club();
        $this->connectWhatsApp($club);
        $package = $this->package($club);

        $named = $this->deskGift($club, $package, ['giver_name' => 'Sara Named']);
        $hidden = $this->deskGift($club, $package, ['is_anonymous' => true]);
        $hiddenEn = $this->deskGift($club, $package, ['is_anonymous' => true, 'message_language' => 'en']);
        foreach ([$named, $hidden, $hiddenEn] as $gift) {
            $this->recipientConfirms($club, $gift)->assertOk();
            $this->pay($club, $gift);
        }

        $this->asTenant($club, function () use ($named, $hidden, $hiddenEn) {
            $byGift = Message::where('type', 'template')->get()->keyBy('related_id');
            // Named: the giver, the package, the link; the client's wording.
            $this->assertSame(['gift_received', 'Sara Named', 'تدريب 8 جلسات'], [$byGift[$named->id]->template_key, ...array_slice($byGift[$named->id]->template_params, 0, 2)]);
            $this->assertStringContainsString('أهداكِ Sara Named باقة تدريب 8 جلسات من نادي الأوبرا', $byGift[$named->id]->body);
            // Hidden: the anonymous template of its language, no giver among the values or in the text.
            $this->assertSame(['gift_received_anonymous', 2, 'تدريب 8 جلسات'], [$byGift[$hidden->id]->template_key, count($byGift[$hidden->id]->template_params), $byGift[$hidden->id]->template_params[0]]);
            $this->assertStringContainsString('وصلتكِ هدية مميزة من شخص يتمنى لكِ الصحة والسعادة', $byGift[$hidden->id]->body);
            $this->assertSame(['gift_received_anonymous_en', 'PT 8 sessions'], [$byGift[$hiddenEn->id]->template_key, $byGift[$hiddenEn->id]->template_params[0]]);
            $this->assertSame('alopera_gift_received_anonymous', $byGift[$hiddenEn->id]->template_name);
            foreach ([$hidden, $hiddenEn] as $g) {
                $this->assertStringNotContainsString(self::GIVER, json_encode($byGift[$g->id]->template_params).$byGift[$g->id]->body);
            }
        });

        // The public card, the claim page and the portal: the anonymous wording, never the name.
        $token = $this->asTenant($club, fn () => $hidden->fresh()->linkToken());
        $this->flushSession();
        foreach ([route('site.gift.show', ['club' => $club->slug, 'token' => $token]), '/c/'.$club->slug.'/en/gift/'.$token, route('site.gift.claim', ['club' => $club->slug, 'token' => $token])] as $url) {
            $this->assertStringNotContainsString(self::GIVER, $this->get($url)->assertOk()->getContent(), $url);
        }
        $recipient = $this->member($club, ['full_name' => 'Noor', 'phone' => '95551234']);
        $this->assertStringNotContainsString(self::GIVER, $this->actingAs($recipient, 'member')->get(route('portal.gift.redeem', ['club' => $club->slug, 'token' => $token]))->assertOk()->getContent());
        // Staff keep the real name.
        $this->actingAs($this->owner($club))->get(route('club.gifts.show', $hidden))->assertInertia(fn (AssertableInertia $p) => $p->where('gift.giver_name', self::GIVER)->where('gift.is_anonymous', true));
    }

    public function test_until_the_anonymous_template_is_approved_a_hidden_giver_goes_with_the_named_one_and_the_anonymous_wording(): void
    {
        $club = $this->club();
        $this->connectWhatsApp($club);
        $this->asTenant($club, fn () => MessageTemplate::whereIn('key', ['gift_received_anonymous', 'gift_received_anonymous_en'])->update(['status' => 'draft']));
        $gift = $this->deskGift($club, $this->package($club), ['is_anonymous' => true]);
        $this->recipientConfirms($club, $gift)->assertOk();
        $this->pay($club, $gift);

        $this->asTenant($club, function () {
            $message = Message::where('type', 'template')->sole();
            $this->assertSame('gift_received', $message->template_key);
            $this->assertSame(GiftMembership::ANONYMOUS_GIVER['ar'], $message->template_params[0]);
            $this->assertStringNotContainsString(self::GIVER, json_encode($message->template_params).$message->body);
        });
    }

    public function test_invoice_paid_twice_sends_one_message_and_nothing_goes_with_an_unapproved_template(): void
    {
        $club = $this->club();
        $this->connectWhatsApp($club);
        $gift = $this->deskGift($club, $this->package($club, 'nutrition'));
        $this->recipientConfirms($club, $gift)->assertOk();
        $gift = $this->pay($club, $gift);
        $this->asTenant($club, function () use ($gift) {
            InvoicePaid::dispatch($gift->invoice->fresh());
            InvoicePaid::dispatch($gift->invoice->fresh());
            app(GiftService::class)->reconcilePaid();
            app(GiftWhatsApp::class)->sendPending();
            $this->assertSame(1, Message::where('type', 'template')->where('related_id', $gift->id)->count());
            $this->assertSame('gift:'.$gift->id.':1', Message::where('type', 'template')->sole()->dedupe_key);
        });

        // Another club whose gift templates are not approved by Meta: nothing goes.
        $other = $this->club('Other');
        $this->connectWhatsApp($other, approved: false, pnid: 'PNID-OTHER');
        $waiting = $this->deskGift($other, $this->package($other));
        $this->asTenant($other, fn () => $waiting->forceFill(['phone_verified_at' => now()])->save());
        $this->pay($other, $waiting);
        $this->asTenant($other, function () use ($waiting) {
            $this->assertSame(0, Message::where('type', 'template')->count());
            $this->assertSame('waiting', app(GiftWhatsApp::class)->delivery($waiting->fresh())['state']);
        });
    }

    public function test_the_coach_earns_her_commission_once_on_the_gift_price_in_the_month_it_is_taken(): void
    {
        $club = $this->club();
        $this->fundAccounts($club);
        [$trainer, $employee] = $this->asTenant($club, function () {
            $trainer = Trainer::create(['name' => 'نورة', 'is_active' => true]);

            return [$trainer, Employee::create(['name' => 'نورة', 'trainer_id' => $trainer->id, 'basic_salary' => '300.000', 'status' => 'active',
                'training_commission' => '10', 'nutrition_commission' => '20'])];
        });
        $package = $this->package($club, 'nutrition', ['trainer_id' => $trainer->id, 'price' => '50.000']);
        $gift = $this->pay($club, $this->deskGift($club, $package));
        $this->actingAs($this->owner($club));
        $this->asTenant($club, fn () => app(GiftService::class)->redeem($gift, $this->member($club), null, 'staff'));

        $this->actingAs($this->owner($club))->post(route('club.payroll.store'), ['month' => now()->format('Y-m')])->assertSessionHasNoErrors();
        $run = $this->asTenant($club, fn () => PayrollRun::firstOrFail());
        $this->asTenant($club, function () use ($run) {
            $this->assertSame('10.000', $run->items()->sole()->commission); // 20% of the gift's 50, not of the zero invoice
            $commission = PayrollCommission::sole();
            $this->assertSame(['nutrition', '50.000'], [$commission->service, $commission->base]);
        });
        // Refreshing counts nothing twice.
        $this->actingAs($this->owner($club))->post(route('club.payroll.commissions', $run))->assertSessionHasNoErrors();
        $this->asTenant($club, fn () => $this->assertSame(1, PayrollCommission::count()));
        $this->asTenant($club, fn () => $this->assertSame('10.000', $run->items()->sole()->commission));
    }

    public function test_expiry_cancellation_credit_note_and_a_new_link_work_for_package_gifts(): void
    {
        $club = $this->club();
        $package = $this->package($club);

        // Expired: out of the liability into expired-gift income, and no longer redeemable.
        $expiring = $this->pay($club, $this->deskGift($club, $package));
        $this->asTenant($club, function () use ($expiring, $club) {
            $this->assertSame(1, app(GiftService::class)->expireDue(CarbonImmutable::today()->addDays(400)));
            $this->assertSame(GiftMembership::EXPIRED, $expiring->fresh()->status);
            $this->expectsRefusal(fn () => app(GiftService::class)->redeem($expiring->fresh(), $this->member($club), null, 'staff'), 'gift.expired');
        });
        $this->assertSame('80.000', $this->balance($club, 'revenue_gift_breakage'));

        // Cancelled before payment: its invoice is voided.
        $pending = $this->deskGift($club, $package);
        $this->asTenant($club, function () use ($pending) {
            app(GiftService::class)->cancel($pending, 'mistake');
            $this->assertSame([GiftMembership::CANCELLED, Invoice::VOID], [$pending->fresh()->status, $pending->invoice->fresh()->status]);
        });

        // Paid, a new link (the old one stops), then withdrawn in full by a credit note: refunded, money still due.
        $paid = $this->pay($club, $this->deskGift($club, $package));
        $old = $this->asTenant($club, fn () => $paid->linkToken());
        $this->asTenant($club, fn () => app(GiftService::class)->rotateLink($paid));
        $this->get(route('site.gift.show', ['club' => $club->slug, 'token' => $old]))->assertNotFound();
        $this->asTenant($club, function () use ($paid) {
            app(CreditNoteService::class)->issue($paid->invoice->fresh(), '80.000', 'Buyer changed their mind');
            $paid = $paid->fresh();
            $this->assertSame(GiftMembership::REFUNDED, $paid->status);
            $this->assertSame('due', $paid->refundState()['state']);
            $this->assertSame(0, PtSubscription::count());
        });
        $this->assertSame('0.000', $this->balance($club, 'gift_liability'));
        $this->assertSame('0.000', $this->balance($club, 'revenue_pt'));
    }

    public function test_the_gift_templates_are_drafts_with_the_clients_wording_and_an_untouched_old_default_takes_it(): void
    {
        $club = $this->club();
        $this->asTenant($club, function () {
            TemplateCatalog::seedDefaults();
            foreach (['gift_received', 'gift_received_en', 'gift_received_anonymous', 'gift_received_anonymous_en'] as $key) {
                $template = MessageTemplate::where('key', $key)->sole();
                $this->assertSame(['draft', TemplateCatalog::EVENTS[$key]['body']], [$template->status, $template->body], $key);
            }
            $this->assertSame(['alopera_gift_received_anonymous', 'en', ['plan_name', 'gift_link']], [
                MessageTemplate::where('key', 'gift_received_anonymous_en')->value('name'), MessageTemplate::where('key', 'gift_received_anonymous_en')->value('language'),
                MessageTemplate::where('key', 'gift_received_anonymous_en')->sole()->variables,
            ]);

            // A draft still holding the earlier default takes the new text; one the club rewrote, or approved, stays.
            MessageTemplate::where('key', 'gift_received')->update(['body' => TemplateCatalog::EVENTS['gift_received']['previous_bodies'][0]]);
            MessageTemplate::where('key', 'gift_received_en')->update(['body' => 'Our own text {{1}} {{2}} {{3}}']);
            TemplateCatalog::seedDefaults();
            $this->assertSame(TemplateCatalog::EVENTS['gift_received']['body'], MessageTemplate::where('key', 'gift_received')->value('body'));
            $this->assertSame('Our own text {{1}} {{2}} {{3}}', MessageTemplate::where('key', 'gift_received_en')->value('body'));
            foreach (['gift_received', 'gift_received_en', 'gift_received_anonymous', 'gift_received_anonymous_en'] as $key) {
                $this->assertStringEndsNotWith('}}', TemplateCatalog::EVENTS[$key]['body'], 'Meta refuses a body ending with a value');
            }
        });
    }

    private function expectsRefusal(callable $call, string $rule): void
    {
        try {
            $call();
            $this->fail('not refused: '.$rule);
        } catch (BusinessRuleException $e) {
            $this->assertSame($rule, $e->rule);
        }
    }
}
