<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Core\Tenancy\BranchContext;
use App\Core\Tenancy\TenantContext;
use App\Core\Tenancy\TenantRule;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Gym\Access\AccessControlService;
use App\Modules\Gym\Access\AccessDecision;
use App\Modules\Gym\Access\Drivers\DeviceDrivers;
use App\Modules\Gym\Access\ZkPush\ZkPushAttendance;
use App\Modules\Gym\Access\ZkPush\ZkPushCommands;
use App\Modules\Gym\Access\ZkPush\ZkPushDevices;
use App\Modules\Gym\Access\ZkPush\ZkPushProtocol;
use App\Modules\Gym\Models\AccessCredential;
use App\Modules\Gym\Models\AccessDevice;
use App\Modules\Gym\Models\CheckIn;
use App\Modules\Gym\Models\DeviceCommand;
use App\Modules\Gym\Models\DeviceEvent;
use App\Modules\Gym\Models\DevicePunch;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\StaffAttendance;
use App\Modules\Integrations\Services\IntegrationHub;
use App\Modules\Payroll\Models\Employee;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Door readers, fingerprint terminals and turnstiles — the devices card of «التطبيقات التكاملية». The device token
 * is shown once after creation/regeneration and never again.
 */
class DeviceController extends Controller
{
    public function index(IntegrationHub $hub): Response
    {
        $devices = BranchContext::scope(AccessDevice::with('branch:id,name'))->orderBy('name')->get();

        return Inertia::render('Integrations/Devices', [
            'devices' => $devices->map(fn (AccessDevice $d) => $d->only(
                'id', 'name', 'type', 'driver', 'vendor', 'model', 'serial_number', 'direction', 'purpose', 'token_last4', 'is_active', 'last_ip', 'branch_id'
            ) + [
                'branch' => $d->branch?->name,
                'last_seen_at' => $d->last_seen_at?->format('Y-m-d H:i'),
                'last_seen_ago' => $d->last_seen_at?->diffForHumans(),
                'online' => $d->isOnline(),
                'push' => $this->pushDetails($d),
            ]),
            'status' => $hub->devices($devices),
            'events' => $this->events($devices->pluck('id')->all()),
            'simulation' => session('device_simulation'),
            'drivers' => DeviceDrivers::catalog(),
            'staffCredentials' => AccessCredential::where('holder_type', 'user')->whereIn('holder_id', $this->reachableStaff()->select('id'))->get()->map(fn ($c) => ['identifier' => $c->shownIdentifier()] + $c->only('id', 'type', 'label', 'holder_id', 'is_active')),
            'staff' => $this->reachableStaff()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'branches' => app(BranchContext::class)->choices(),
            'types' => AccessDevice::TYPES,
            'apiBase' => url('/api/devices/v1'),
            'onlineMinutes' => AccessDevice::ONLINE_MINUTES,
            'lineEvents' => $this->lineEvents($devices->pluck('id')->all()),
            'knocking' => $this->knocking(),
            'pushAddress' => 'https://'.parse_url((string) config('app.url'), PHP_URL_HOST).':443',
        ]);
    }

    /**
     * What a ZKTeco PUSH device says about itself, in the owner's words: model, firmware, what it can read, how many
     * people and prints it holds. Null for other devices; empty fields until the device has described itself.
     *
     * @return array<string, mixed>|null
     */
    private function pushDetails(AccessDevice $device): ?array
    {
        if (! DeviceDrivers::isPush($device->driver)) {
            return null;
        }
        $push = $device->settings['push'] ?? [];
        $options = $push['options'] ?? [];
        $info = $push['info'] ?? [];
        $number = fn (...$values) => collect($values)->first(fn ($v) => is_string($v) && ctype_digit($v)) !== null
            ? (int) collect($values)->first(fn ($v) => is_string($v) && ctype_digit($v)) : null;
        $on = fn (string $key) => ($options[$key] ?? $options['~'.$key] ?? null) === '1';

        return [
            'model' => $options['~DeviceName'] ?? $options['DeviceName'] ?? $device->model,
            'firmware' => $push['firmware'] ?? ZkPushProtocol::firmware($info, $options),
            'protocol' => $push['pushver'] ?? null,
            'attendance_terminal' => ($push['device_type'] ?? null) === 'att',
            'reads' => array_values(array_filter([
                $on('FaceFunOn') ? 'الوجه' : null,
                $on('FingerFunOn') ? 'البصمة' : null,
                $on('PvFunOn') ? 'كف اليد' : null,
            ])),
            'users' => $number($info['users'] ?? null, $options['UserCount'] ?? null),
            'fingerprints' => $number($info['fingerprints'] ?? null, $options['FPCount'] ?? null),
            'faces' => $number($options['FaceCount'] ?? null),
            'records' => $number($info['records'] ?? null, $options['TransactionCount'] ?? null),
            'described' => $options !== [] || $info !== [],
            'handshake_ago' => isset($push['handshake_at']) ? CarbonImmutable::parse($push['handshake_at'])->diffForHumans() : null,
            'settings' => $options,
            // Shook hands before the system asked for entry records: it sends none until it takes the settings again.
            'stale' => isset($push['handshake_at']) && ($push['trans_flag'] ?? null) !== ZkPushProtocol::TRANS_FLAG,
            'handshake_at' => isset($push['handshake_at']) ? CarbonImmutable::parse($push['handshake_at'])->setTimezone($this->zone())->format('Y-m-d H:i') : null,
            'commands' => ZkPushCommands::deviceCommands($device),
            'punches' => $this->punches($device),
            'unlinked' => $this->unlinked($device),
        ];
    }

    /**
     * The device's latest entry records, newest first: when, the number on the device, who it is, what was made of it.
     *
     * @return list<array<string, mixed>>
     */
    private function punches(AccessDevice $device): array
    {
        $punches = DevicePunch::with(['checkIn:id,result,reason'])->where('access_device_id', $device->id)->latest('punched_at')->limit(15)->get();
        $members = Member::withTrashed()->whereIn('id', $punches->where('holder_type', 'member')->pluck('holder_id'))->pluck('full_name', 'id');
        $users = User::whereIn('id', $punches->where('holder_type', 'user')->pluck('holder_id'))->pluck('name', 'id');
        $employees = Employee::whereIn('id', $punches->where('holder_type', 'employee')->pluck('holder_id'))->pluck('name', 'id');

        return $punches->map(fn (DevicePunch $p) => [
            'id' => $p->id,
            'at' => $p->punched_at->format('Y-m-d H:i'),
            'ago' => $p->punched_at->diffForHumans(),
            'pin' => $p->pin,
            'method' => $p->verify === null ? null : DevicePunch::method($p->verify),
            'who' => match ($p->holder_type) {
                'member' => $members[$p->holder_id] ?? null,
                'user' => $users[$p->holder_id] ?? null,
                'employee' => $employees[$p->holder_id] ?? null,
                default => null,
            },
            'outcome' => $p->outcome,
            'outcome_label' => DevicePunch::OUTCOMES[$p->outcome] ?? $p->outcome,
            'result' => $p->checkIn?->result,
            'reason' => $p->checkIn ? (AccessDecision::REASONS[$p->checkIn->reason] ?? $p->checkIn->reason) : null,
        ])->all();
    }

    /**
     * Numbers on the device that read people in the last 30 days and are linked to nobody yet, most recent first: the
     * owner links each to a member (her page, «وسائل الدخول», type fingerprint) or a staff member (below).
     *
     * @return list<array{pin: string, scans: int, last_ago: string}>
     */
    private function unlinked(AccessDevice $device): array
    {
        $linked = AccessCredential::where('type', ZkPushAttendance::CREDENTIAL)->where('is_active', true)->pluck('identifier')->all();

        return DevicePunch::where('access_device_id', $device->id)->where('outcome', 'unlinked')
            ->where('punched_at', '>=', now()->subDays(30))
            ->whereNotIn('pin', $linked)
            ->groupBy('pin')
            ->selectRaw('pin, count(*) as scans, max(punched_at) as last_at')
            ->orderByDesc('last_at')->limit(20)->get()
            ->map(fn ($row) => ['pin' => (string) $row->pin, 'scans' => (int) $row->scans, 'last_ago' => CarbonImmutable::parse($row->last_at)->diffForHumans()])
            ->all();
    }

    /**
     * The line's story for the devices on the page, newest first: connected, new address, refused uploads — and the
     * serials nobody listed.
     *
     * @param  list<int>  $devices
     * @return list<array<string, mixed>>
     */
    private function lineEvents(array $devices): array
    {
        return DeviceEvent::with('device:id,name')
            ->where(fn ($q) => $q->whereIn('access_device_id', $devices)->orWhereNull('access_device_id'))
            ->latest('occurred_at')->limit(25)->get()
            ->map(fn (DeviceEvent $e) => [
                'id' => $e->id,
                'at' => $e->occurred_at->format('Y-m-d H:i'),
                'ago' => $e->occurred_at->diffForHumans(),
                'device' => $e->device?->name ?? $e->serial_number,
                'level' => $e->level,
                'message' => $e->message(),
                'detail' => $this->eventDetail($e),
            ])->all();
    }

    private function eventDetail(DeviceEvent $event): ?string
    {
        $c = $event->context ?? [];

        return match ($event->kind) {
            'ip_changed', 'firmware_changed' => isset($c['from'], $c['to']) ? $c['from'].' ← '.$c['to'] : null,
            'upload_deferred', 'biometric_discarded' => isset($c['table']) ? 'النوع: '.$c['table'] : null,
            'records_received' => isset($c['records']) ? 'عدد السجلات: '.$c['records'] : null,
            'records_skipped' => isset($c['lines']) ? 'عدد الأسطر: '.$c['lines'] : null,
            default => $event->ip,
        };
    }

    /**
     * ZKTeco devices that knocked in the last day with a serial no device is listed for: the owner adds one with a
     * click (its serial filled in), or ignores it. A device is never added by itself.
     *
     * @return list<array{serial: string, ip: ?string, ago: string, attendance_terminal: bool}>
     */
    private function knocking(): array
    {
        $listed = AccessDevice::where('driver', ZkPushDevices::DRIVER)->whereNotNull('serial_number')->pluck('serial_number')->map(fn ($s) => strtoupper($s))->all();

        return DeviceEvent::where('kind', 'unknown_device')->whereNull('access_device_id')->where('occurred_at', '>=', now()->subDay())
            ->latest('occurred_at')->get()
            ->unique(fn (DeviceEvent $e) => strtoupper((string) $e->serial_number))
            ->reject(fn (DeviceEvent $e) => in_array(strtoupper((string) $e->serial_number), $listed, true))
            ->take(5)
            ->map(fn (DeviceEvent $e) => [
                'serial' => strtoupper((string) $e->serial_number),
                'ip' => $e->ip,
                'ago' => $e->occurred_at->diffForHumans(),
                'attendance_terminal' => ($e->context['device_type'] ?? null) === 'att',
            ])->values()->all();
    }

    /**
     * The owner asks a ZKTeco device to take the system's settings again: «refresh» (CHECK) or «reboot» (REBOOT, as
     * switching it off and on). Nothing on the device is deleted; the command is done when the device shakes hands.
     */
    public function command(Request $request, AccessDevice $device, ZkPushCommands $commands): RedirectResponse
    {
        $data = $request->validate(['kind' => ['required', 'in:'.implode(',', DeviceCommand::DEVICE)]]);
        if (! DeviceDrivers::isPush($device->driver) || ! $device->is_active) {
            return back()->with('error', 'هذا الأمر لأجهزة ZKTeco المفعّلة فقط.');
        }
        $commands->forDevice($device, $data['kind'], $request->user());

        return back()->with('success', $data['kind'] === 'reboot'
            ? 'أُرسل أمر إعادة التشغيل. يتوقف الجهاز دقيقة تقريبًا ثم يعود ويتصل.'
            : 'أُرسل أمر تحديث الإعدادات. يصل للجهاز خلال ثوانٍ.');
    }

    private function zone(): string
    {
        return app(TenantContext::class)->get()?->timezone ?: (string) config('app.timezone');
    }

    /**
     * Try a reading as if this device had sent it, without the device and without recording anything: who the
     * credential belongs to and what the device would be told. Nothing is logged as an entry or attendance, and no
     * door is opened — the system never sends an open command.
     */
    public function simulate(Request $request, AccessDevice $device, AccessControlService $access): RedirectResponse
    {
        $reading = DeviceDrivers::for($device)->reading($request, ['qr', 'card', 'fingerprint', 'pin', 'barcode']);
        $holder = $access->resolve($reading['type'], $reading['value']);

        if (! $device->is_active) {
            $result = ['allowed' => false, 'message' => 'الجهاز موقوف: يُرفض اتصاله قبل قراءة أي شيء.', 'holder' => null];
        } elseif ($holder instanceof User || $holder instanceof Employee) {
            $result = $device->acceptsStaff()
                ? ['allowed' => true, 'message' => 'موظف: يُسجَّل حضوره أو انصرافه.', 'holder' => $holder->name]
                : ['allowed' => false, 'message' => 'الجهاز غير مخصص للموظفين.', 'holder' => $holder->name];
        } else {
            $member = $holder instanceof Member ? $holder : null;
            $decision = $device->acceptsMembers() ? $access->evaluate($member) : AccessDecision::deny('device_not_for_members', $member);
            $result = ['allowed' => $decision->allowed, 'message' => $decision->message(), 'holder' => $member?->full_name];
        }

        return back()->with('device_simulation', $result + [
            'device' => $device->name,
            'type' => $reading['type'],
            'credential' => AccessControlService::mask($reading['value']),
            'at' => now()->format('H:i:s'),
        ]);
    }

    /**
     * The latest readings from the devices on the page: members' entries (allowed, denied, repeated) and staff punches,
     * newest first.
     *
     * @param  list<int>  $devices
     * @return list<array<string, mixed>>
     */
    private function events(array $devices): array
    {
        $entries = CheckIn::with(['member:id,full_name', 'device:id,name'])->whereIn('access_device_id', $devices)->latest('checked_in_at')->limit(30)->get()
            ->map(fn (CheckIn $c) => [
                'key' => 'c'.$c->id, 'at' => $c->checked_in_at, 'device' => $c->device?->name, 'who' => $c->member?->full_name ?? 'غير معروف',
                'kind' => 'member', 'result' => $c->result, 'reason' => AccessDecision::REASONS[$c->reason] ?? $c->reason,
                'method' => $c->method, 'hint' => $c->credential_hint,
            ]);
        $punches = StaffAttendance::with(['employee:id,name', 'user:id,name', 'user.employee:id,user_id,name', 'device:id,name'])->whereIn('access_device_id', $devices)->latest('clock_in_at')->limit(20)->get()
            ->map(fn (StaffAttendance $a) => [
                'key' => 's'.$a->id, 'at' => $a->clock_out_at ?? $a->clock_in_at, 'device' => $a->device?->name, 'who' => $a->personName(),
                'kind' => 'staff', 'result' => 'allowed', 'reason' => $a->clock_out_at ? 'انصراف موظف' : 'حضور موظف',
                'method' => $a->method, 'hint' => null,
            ]);

        return $entries->concat($punches)->sortByDesc('at')->take(30)
            ->map(fn (array $e) => ['at' => $e['at']->format('Y-m-d H:i')] + $e)->values()->all();
    }

    public function store(Request $request): RedirectResponse
    {
        $device = new AccessDevice($this->validated($request));
        $device->branch_id = app(BranchContext::class)->assign($device->branch_id);
        $token = $device->issueToken();
        $device->save();

        // A ZKTeco PUSH device is known by its serial number; it has no use for a token, so none is shown.
        if (DeviceDrivers::isPush($device->driver)) {
            return back()->with('success', 'تمت إضافة الجهاز. سيظهر «متصل» خلال دقيقة من اتصاله بالنظام.');
        }

        return back()->with('success', 'تمت إضافة الجهاز. انسخ رمز الجهاز الآن؛ لن يظهر مرة أخرى.')->with('device_token', $token);
    }

    public function update(Request $request, AccessDevice $device): RedirectResponse
    {
        $device->update($this->validated($request, $device));

        return back()->with('success', 'تم حفظ الجهاز.');
    }

    public function destroy(AccessDevice $device): RedirectResponse
    {
        $device->delete();

        return back()->with('success', 'تم حذف الجهاز وإبطال رمزه.');
    }

    public function token(AccessDevice $device): RedirectResponse
    {
        $token = $device->issueToken();
        $device->save();

        return back()->with('success', 'تم إصدار رمز جديد؛ الرمز السابق لم يعد يعمل.')->with('device_token', $token);
    }

    public function storeStaffCredential(Request $request, TenantContext $tenants): RedirectResponse
    {
        $data = $request->validate([
            'holder_id' => ['required', Rule::exists('users', 'id')->where('tenant_id', $tenants->require()->id)->where(fn ($q) => $this->narrowToBranch($q))],
            'type' => ['required', 'in:'.implode(',', AccessCredential::TYPES)],
            'label' => ['nullable', 'string', 'max:80'],
        ]) + $request->validate(AccessCredential::identifierRules((string) $request->input('type')), AccessCredential::IDENTIFIER_MESSAGES);
        $request->validate(['identifier' => [TenantRule::unique('gym_access_credentials', 'identifier')->where('type', $data['type'])]],
            ['identifier.unique' => 'هذا المعرّف مسجّل لشخص آخر.']);

        AccessCredential::create($data + ['holder_type' => 'user']);

        return back()->with('success', 'تم ربط بصمة/بطاقة الموظف.');
    }

    public function destroyStaffCredential(AccessCredential $credential): RedirectResponse
    {
        abort_unless($credential->holder_type === 'user' && $this->reachableStaff()->whereKey($credential->holder_id)->exists(), 404);
        $credential->delete();

        return back()->with('success', 'تم حذف وسيلة دخول الموظف.');
    }

    /** The club's staff a user may give a door card to: all of them, or for a user tied to a branch that branch's. */
    private function reachableStaff(): Builder
    {
        return $this->narrowToBranch(User::ofTenant(app(TenantContext::class)->require()->id));
    }

    /**
     * @template T of BuilderContract
     *
     * @param  T  $query  users
     * @return T
     */
    private function narrowToBranch(BuilderContract $query): BuilderContract
    {
        $branch = Auth::user()?->branch_id;

        return $branch ? app(BranchContext::class)->narrow($query, (int) $branch) : $query;
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?AccessDevice $device = null): array
    {
        $push = DeviceDrivers::isPush((string) $request->input('driver', $device?->driver ?? 'generic_json'));
        if ($push && is_string($request->input('serial_number'))) {
            $request->merge(['serial_number' => strtoupper(trim($request->input('serial_number')))]);
        }

        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'type' => ['required', 'in:'.implode(',', AccessDevice::TYPES)],
            'driver' => ['sometimes', 'in:'.implode(',', array_keys(DeviceDrivers::ALL))],
            'vendor' => ['nullable', 'string', 'max:80'],
            'model' => ['nullable', 'string', 'max:80'],
            // A PUSH device names itself by its serial alone, so the serial is one device's across the system (the
            // index gym_access_devices_push_serial); it is not an id from the club's own records.
            'serial_number' => $push
                ? ['required', 'string', 'regex:/^[A-Z0-9]{6,32}$/', Rule::unique('gym_access_devices', 'serial_number')->where('driver', ZkPushDevices::DRIVER)->ignore($device?->id)]
                : ['nullable', 'string', 'max:80'],
            'direction' => ['required', 'in:in,out,both'],
            'purpose' => ['required', 'in:members,staff,both'],
            'branch_id' => ['nullable', ...app(BranchContext::class)->rule($device?->branch_id)],
            'is_active' => ['boolean'],
        ], [
            'serial_number.required' => 'أدخل الرقم التسلسلي كما يظهر في شاشة الجهاز (Device Info).',
            'serial_number.regex' => 'الرقم التسلسلي حروف إنجليزية وأرقام فقط، كما يظهر في شاشة الجهاز.',
            'serial_number.unique' => 'هذا الرقم التسلسلي مسجّل لجهاز آخر.',
        ]);
    }
}
