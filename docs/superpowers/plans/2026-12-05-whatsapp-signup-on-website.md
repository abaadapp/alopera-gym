# WhatsApp sign-up completed on the website — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A new customer who picks a plan in the WhatsApp assistant is sent to the website's sign-up page (`/join`) with the plan chosen and her WhatsApp number filled in and locked, where she writes her details and a discount code and pays; a member renewing from WhatsApp gets a discount-code field on the payment page.

**Architecture:** The assistant stops registering anyone from the chat. It keeps a random token on the conversation (`assistant.join_token`, valid 24 h) and links to `/join?plan=<id>&wa=<token>`. `/join` resolves the token to the conversation, shows its number locked, and on submit takes the number from the conversation, not from the form. The language switch keeps the query string (SiteLayout), so the token survives it — no signed URL (its path changes under `/en`). The payment page (`CheckoutPay`) of a WhatsApp checkout gets a coupon form that re-opens the checkout with the code through `MembershipCheckouts::open`.

**Tech Stack:** Laravel 13 / PHP 8.4 / PostgreSQL 16 / Inertia 3 / React 19 / TypeScript.

**Spec:** `docs/superpowers/specs/2026-12-05-whatsapp-signup-on-website-design.md`

## Global Constraints

- Work on a new branch from `main`: `claude/feat/whatsapp-signup-on-website`. Never commit to main, never merge (CLAUDE.md). The spec and this plan are committed in Task 1.
- Nothing is sold before the money: keep using `MembershipCheckouts::open` — no `MembershipService::sell` from a controller.
- Club data only inside the tenant context; `Conversation`, `Member`, `MembershipCheckout` are tenant-scoped already.
- Ids from requests are validated with `TenantRule::exists()` (the plan id already is).
- Every new Arabic UI string used with `t(...)` on a site page gets its English in `resources/js/i18n/site.en.json`.
- WhatsApp CTA button labels are cut at 20 characters (`link()` does it); keep labels ≤ 20.
- Checks before each commit: `php artisan test --filter=<the task's tests>`, and at the end the full `php artisan test`, `npx tsc --noEmit -p tsconfig.json`, `npm test`, `vendor/bin/pint`.

## Review Focus

1. **A token that is expired, unknown, or another club's** → `/join` behaves as plain `/join` (empty, editable phone; source `website`). Test in Task 2.
2. **A typed phone sent alongside a valid token** (someone edits the request) → the conversation's number wins. Test in Task 2.
3. **The number got registered between the link and the form** (she also joined at the desk) → the usual «رقم الهاتف مسجّل مسبقًا» error under the phone field, nothing created. Test in Task 2.
4. **Applying a coupon after she already opened Paymob's page** → `open()` refuses (`checkout.open`); the message shows under the coupon field, the checkout and its address stay. Test in Task 3.
5. **A coupon worth the whole price** → the sale completes at once; she lands on a page saying it is paid, not on a dead link. Test in Task 3.

---

### Task 1: The assistant sends new customers to `/join`

**Files:**
- Modify: `app/Modules/Messaging/Services/WhatsAppAssistant.php` (header docblock lines 23-37; `TEXT`; `handle()` name step; `buy()`; remove `named()`)
- Test: `tests/Feature/WhatsAppAssistantTest.php`
- Add: `docs/superpowers/specs/2026-12-05-whatsapp-signup-on-website-design.md`, this plan

**Interfaces:**
- Produces: `WhatsAppAssistant::joinConversation(?string $token): ?Conversation` — public static; null unless `$token` matches `/^[A-Za-z0-9]{40}$/` and a conversation (current tenant) has `assistant->join_token = $token` and `assistant->join_until` in the future. Used by Task 2.
- Produces: `WhatsAppAssistant::forgetJoin(Conversation $c): void` — public static; sets `join_token` and `join_until` to null in `assistant`. Used by Task 2.
- Produces: the link `route('site.join', ['club' => slug, 'plan' => $plan->id, 'wa' => $token])`, built inside `SiteLanguage::in($lang, ...)` so an English chat gets `/en/join`.

- [ ] **Step 1: Create the branch and add the spec and plan**

```bash
git switch main && git pull && git switch -c claude/feat/whatsapp-signup-on-website
```
Expected: the new branch; the untracked spec and plan files come along (they were never committed to the ZK branch).

- [ ] **Step 2: Rewrite the new-customer test and add three tests**

Rename `test_a_new_customer_chooses_her_language_a_plan_writes_her_name_and_gets_the_payment_link` to `test_a_new_customer_chooses_her_language_a_plan_and_gets_the_sign_up_link`. Keep everything up to the `a:buy` tap; replace what follows with:

```php
$this->tap('a:buy:'.$plan->id, 'اشتركي الآن');
$sent = $this->lastSent($club);
$this->assertSame('cta_url', $sent['interactive']['type']);
$this->assertSame('أكملي التسجيل والدفع', $sent['interactive']['action']['parameters']['display_text']);
$url = $sent['interactive']['action']['parameters']['url'];
$this->assertStringContainsString('/c/'.$club->slug.'/join?', $url);
$this->assertStringContainsString('plan='.$plan->id, $url);
$this->assertStringContainsString('25.000', $sent['body']);
$this->asTenant($club, function () use ($url) {
    $this->assertSame(0, Member::count(), 'nobody is registered from the chat');
    $this->assertSame(0, MembershipCheckout::count());
    $state = Conversation::sole()->assistant;
    $this->assertStringContainsString('wa='.$state['join_token'], $url);
    $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}$/', $state['join_token']);
});
```

New tests:
- `test_tapping_subscribe_again_within_a_day_sends_the_same_link`: tap `a:buy` twice → both CTA urls are equal.
- `test_a_chat_left_waiting_for_her_name_gets_the_sign_up_link`: set `Conversation::assistant` to `['lang' => 'ar', 'step' => 'name', 'plan' => $plan->id, 'at' => now()->toIso8601String()]` (create the conversation by `say('مرحبا')` first, then `forceFill`), `say('سارة')` → last sent is `cta_url` to `/join?`, and `Member::count() === 0`.
- `test_with_sign_up_closed_it_hands_the_chat_to_the_team`: club setting `member_signup_enabled => false`; tap `a:buy` → last sent is text containing `سيتواصل معكِ فريقنا`, and `Conversation::sole()->assistant_paused_until` is in the future.
- `test_an_english_chat_gets_the_english_sign_up_page`: choose `a:lang:en`, tap `a:buy` → url contains `/en/join?`, `display_text` is `Sign up & pay`.

- [ ] **Step 3: Run them to see them fail**

Run: `php artisan test --filter=WhatsAppAssistantTest`
Expected: the 5 new or changed tests FAIL (a `text` message asking for the name instead of a `cta_url`).

- [ ] **Step 4: Implement in `WhatsAppAssistant`**

- `TEXT`: remove `ask_name`, `bad_name`; add, verbatim:
  - `'join' => ['ar' => "تمام ✅\nباقة :plan — :amount\nاضغطي «أكملي التسجيل والدفع» واكتبي بياناتك وكود الخصم إن وُجد، ثم ادفعي بأمان. يتفعّل اشتراكك فور الدفع، وتصلك الفاتورة هنا.", 'en' => "Great ✅\n:plan plan — :amount\nTap «Sign up & pay», fill in your details and a discount code if you have one, then pay securely. Your membership starts as soon as you pay, and the invoice reaches you here."]`
  - `'join_button' => ['ar' => 'أكملي التسجيل والدفع', 'en' => 'Sign up & pay']`
- `private function joinLink(Conversation $conversation, string $lang, MembershipPlan $plan): void` — if `member_signup_enabled` is off or `OnlinePaymentService::available()` is false: send `offline`, `self::pause()`, return. Else reuse `assistant.join_token` while `join_until` is future, otherwise `Str::random(40)`; `remember(['step' => null, 'join_token' => …, 'join_until' => now()->addDay()->toIso8601String()])`; amount = `Money::add($plan->price, $plan->signup_fee)` normalized + `self::currency($lang)`; plan name via `SiteLanguage::in($lang, fn () => SiteLanguage::pick($plan->name, $plan->name_en))`; send with `link()`.
- `buy()`: no member → `joinLink()` (instead of remembering the name step).
- `handle()`: the `step === 'name'` branch (still within `STEP_MINUTES`) → load `MembershipPlan::public()->find($state['plan'])`; found → `joinLink()`, else `plans()`; return true. Delete `named()`.
- Add `joinConversation()` and `forgetJoin()` (Interfaces). Query: `Conversation::where('assistant->join_token', $token)->first()`, then compare `join_until` in PHP.
- Update the class docblock's `subscribe →` line: a new customer gets a link to the sign-up page (`/join`), writes her details there and pays; a member renews by the payment page.

- [ ] **Step 5: Run the tests**

Run: `php artisan test --filter=WhatsAppAssistantTest`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add app/Modules/Messaging/Services/WhatsAppAssistant.php tests/Feature/WhatsAppAssistantTest.php docs/superpowers
git commit -m "feat(whatsapp): send new customers to the website sign-up page instead of registering them from the chat"
```

---

### Task 2: `/join` takes the WhatsApp link

**Files:**
- Modify: `app/Modules/Website/Http/Controllers/PortalAuthController.php` (`register()` 41-50, `storeRegistration()` 52-122)
- Modify: `resources/js/Pages/Site/Join.tsx` (Props, `useForm` 70-83, `useCarryOver` 86, phone field ~256)
- Modify: `resources/js/i18n/site.en.json`
- Test: `tests/Feature/WhatsAppJoinTest.php` (new; reuse the club/WhatsApp/Paymob setup and `receive()`/`tap()` helpers from `WhatsAppAssistantTest`, copied into the class)

**Interfaces:**
- Consumes: `WhatsAppAssistant::joinConversation(?string $token): ?Conversation`, `WhatsAppAssistant::forgetJoin(Conversation $c): void` (Task 1).
- Produces: `Site/Join` props `whatsappPhone: string | null` (the conversation's number, for display) and `wa: string | null` (the valid token, posted back as `wa`).

- [ ] **Step 1: Write the failing tests** (each gets the token by tapping `a:buy` as a new customer, then reading `Conversation::sole()->assistant['join_token']`)

- `test_the_link_opens_join_with_the_plan_chosen_and_her_number`: `get(route('site.join', ['club' => slug, 'plan' => $plan->id, 'wa' => $token]))` → Inertia `selected === $plan->id`, `whatsappPhone === '96891110000'`, `wa === $token`.
- `test_signing_up_from_the_link_takes_the_number_from_the_chat_and_applies_the_coupon`: `Coupon::create(['code' => 'WELCOME10', 'type' => 'percent', 'value' => 10, 'plan_ids' => [$plan->id]])`; post `site.join.store` with `wa => $token`, `phone => '99999999'`, `coupon_code => 'WELCOME10'`, name, password, terms, `pay_now => true` → `Member::sole()`: `phone === Phone::normalize('96891110000')`, `source === 'whatsapp'`, `whatsapp_opt_in` true; `Conversation::sole()->member_id === member id`, its `assistant['join_token']` null; `MembershipCheckout::sole()->coupon_code === 'WELCOME10'` and its invoice total `'22.500'` (plan price 25).
- `test_an_expired_or_unknown_token_is_plain_join`: `travel(25)->hours()`; get with the token → `whatsappPhone` null, `wa` null; get with `wa => str_repeat('a', 40)` → same; post with the expired token and `phone => '9123 4567'` → member phone is `Phone::normalize('9123 4567')`, `source === 'website'`.
- `test_a_number_registered_meanwhile_is_refused`: after getting the token, `$this->member($club, ['phone' => '96891110000'])`; post with `wa` → `assertSessionHasErrors('phone')`, `Member::count() === 1`.

- [ ] **Step 2: Run them to see them fail**

Run: `php artisan test --filter=WhatsAppJoinTest`
Expected: FAIL (`whatsappPhone` missing from props; member phone is the typed one).

- [ ] **Step 3: Implement the controller**

- `register()`: `$chat = WhatsAppAssistant::joinConversation($request->query('wa'))`; add props `'whatsappPhone' => $chat?->phone`, `'wa' => $chat ? $request->query('wa') : null`.
- `storeRegistration()`: before `validate`, `$chat = WhatsAppAssistant::joinConversation($request->input('wa'))`; when found, `$request->merge(['phone' => $chat->phone])`. Add rule `'wa' => ['nullable', 'string', 'max:40']`. In `$members->create([...])`: `'source' => $chat ? 'whatsapp' : 'website'`, and with a chat `'message_language' => SiteLanguage::current()`. Inside the same transaction, after the member is created: with a chat, `$chat->forceFill(['member_id' => $member->id])->save()` and `WhatsAppAssistant::forgetJoin($chat)`. The checkout channel stays `'website'`.

- [ ] **Step 4: Implement the page**

- Props: `whatsappPhone: string | null; wa: string | null`.
- `useForm`: `phone: whatsappPhone ?? ''`, add `wa: wa ?? ''`.
- `useCarryOver` restore: keep `phone` and `wa` from the props when `whatsappPhone` is set (spread them after `saved`).
- Phone field: with `whatsappPhone`, `readOnly`, `aria-readonly`, and hint `t('رقم الواتساب الذي تواصلتِ منه معنا')` instead of the usual one.
- `site.en.json`: `"رقم الواتساب الذي تواصلتِ منه معنا": "The WhatsApp number you messaged us from"`.

- [ ] **Step 5: Run the checks**

Run: `php artisan test --filter='WhatsAppJoinTest|SiteAndPortalTest|MembershipCheckoutTest' && npx tsc --noEmit -p tsconfig.json && npm test`
Expected: all PASS.

- [ ] **Step 6: Commit**

```bash
git add app/Modules/Website/Http/Controllers/PortalAuthController.php resources/js/Pages/Site/Join.tsx resources/js/i18n/site.en.json tests/Feature/WhatsAppJoinTest.php
git commit -m "feat(site): sign-up from the WhatsApp link with her number locked and the chat linked to the new member"
```

---

### Task 3: Discount code on the WhatsApp payment page

**Files:**
- Modify: `app/Modules/Website/Http/site-routes.php` (after line 46)
- Modify: `app/Modules/Website/Http/Controllers/PayController.php` (`checkout()` 146-162; new `applyCoupon()`)
- Modify: `app/Modules/Gym/Services/MembershipCheckouts.php` (`open()`, the zero-total `MembershipCheckout::create` ~line 80)
- Modify: `resources/js/Pages/Site/CheckoutPay.tsx`, `resources/js/i18n/site.en.json`
- Test: `tests/Feature/MembershipCheckoutTest.php`

**Interfaces:**
- Produces: route `POST /pay/checkout/{token}/coupon` → `PayController::applyCoupon(string $token, Request $request, MembershipCheckouts $checkouts): RedirectResponse`, name `site.checkout.coupon`, token `[A-Za-z0-9]{48}`, `throttle:public-forms`.
- Produces: `Site/CheckoutPay` prop `coupon: { url: string; applied: string | null } | null` — non-null only for an open checkout with `channel === 'whatsapp'`.

- [ ] **Step 1: Write the failing tests** (open the checkout in the tenant with `app(MembershipCheckouts::class)->open($member, $plan, Membership::KIND_RENEWAL, 'whatsapp')`, plan price 25, member with an active membership)

- `test_a_whatsapp_checkout_takes_a_coupon_and_moves_to_its_new_total`: `WELCOME10` percent 10 → post `site.checkout.coupon` with `coupon_code => 'WELCOME10'` → redirect to `site.checkout.show` of a new token; the old checkout `ABANDONED`; the new one `OPEN`, `coupon_code === 'WELCOME10'`, invoice total `'22.500'`; GET the new page → prop `coupon.applied === 'WELCOME10'`.
- `test_a_wrong_coupon_is_refused_under_its_field`: post `NOPE` → `assertSessionHasErrors('coupon_code')`; the checkout still `OPEN` with the same token.
- `test_after_opening_paymob_the_coupon_is_refused_and_nothing_moves`: post `site.checkout.start` first (Paymob faked as in `onlineClub()`), then the coupon → `assertSessionHasErrors('coupon_code')`; same checkout still `OPEN`.
- `test_a_full_discount_lands_on_the_paid_page`: coupon percent 100 → redirect to a new token whose page has `state === 'completed'`.
- `test_a_reception_link_has_no_coupon_field`: checkout opened with channel `'link'` → page prop `coupon` null; posting a coupon redirects to the same page and changes nothing.

- [ ] **Step 2: Run them to see them fail**

Run: `php artisan test --filter=MembershipCheckoutTest`
Expected: the 5 new tests FAIL (route `site.checkout.coupon` not defined).

- [ ] **Step 3: Implement**

- Route as in Interfaces.
- `MembershipCheckouts::open()`: the zero-total `create` also gets `'token' => in_array($channel, ['link', 'whatsapp'], true) ? Str::random(48) : null`, so a fully discounted checkout has a page.
- `applyCoupon()`: validate `coupon_code` required, string, max 40; load the checkout by token; unless `OPEN` and `channel === 'whatsapp'`, redirect to its show page. Call `$checkouts->open($checkout->member, $checkout->plan, $checkout->kind, 'whatsapp', $code, $checkout->options ?? [])`; on `BusinessRuleException $e` → `back()->withErrors(['coupon_code' => $e->getMessage()])`. Success → redirect to `site.checkout.show` with the returned checkout's token.
- `checkout()`: add the `coupon` prop.
- `CheckoutPay.tsx`: with `coupon`, above the pay button: a `useForm({ coupon_code: coupon.applied ?? '' })` input labelled `t('كود الخصم')`, button `t('تطبيق')` posting to `coupon.url`, the field's error under it, and with `coupon.applied` the line `t('كود الخصم :code مطبّق', { code })`. Match the page's existing classes.
- `site.en.json`: `"كود الخصم"` → `"Discount code"` (skip if present), `"تطبيق"` → `"Apply"`, `"كود الخصم :code مطبّق"` → `"Discount code :code applied"`.

- [ ] **Step 4: Run the checks**

Run: `php artisan test --filter='MembershipCheckoutTest|PaidSalesTest' && npx tsc --noEmit -p tsconfig.json && npm test`
Expected: all PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Modules/Website/Http/site-routes.php app/Modules/Website/Http/Controllers/PayController.php app/Modules/Gym/Services/MembershipCheckouts.php resources/js/Pages/Site/CheckoutPay.tsx resources/js/i18n/site.en.json tests/Feature/MembershipCheckoutTest.php
git commit -m "feat(site): discount code on the WhatsApp payment page"
```

---

### Task 4: Whole-branch checks

- [ ] **Step 1:** `php artisan test` → all PASS.
- [ ] **Step 2:** `vendor/bin/pint` then `npx tsc --noEmit -p tsconfig.json && npm run build && npm test` → clean.
- [ ] **Step 3:** Browser check with `scripts/serve-isolated.sh whatsapp_join_testing 8010`: open `/c/<club>/join?plan=<id>&wa=<token from a seeded conversation>` → phone shown and locked; switch to English → still locked; open a WhatsApp checkout page → coupon field applies `WELCOME10`.
- [ ] **Step 4:** Commit any style fixes (`style: pint`), then stop. The pull request and merging are the owner's decision.
