<?php

namespace App\Modules\Gym\Setup;

use App\Core\Audit\AuditLogger;
use App\Core\Tenancy\TenantContext;
use App\Models\Branch;
use App\Models\User;
use App\Modules\Gym\Models\ClassSchedule;
use App\Modules\Gym\Models\ClassSession;
use App\Modules\Gym\Models\MembershipPlan;
use App\Modules\Gym\Models\Program;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Gym\Services\ScheduleService;
use App\Modules\Payroll\Models\Employee;
use App\Modules\Payroll\Models\JobTitle;
use App\Modules\Website\Content\SiteContent;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Writes ClientCatalogue into the club that is in context, once: each row is found by its name (or, for the timetable,
 * by its class, day and time) and created only when missing, so running it again changes nothing. Existing rows the
 * catalogue names are brought to its values; nothing is deleted.
 *
 * The demo rows the site showed before (plans, trainers, programs and their timetable) are hidden and stopped, not
 * deleted: a plan is taken off sale and off the site, a trainer off the site, a program off the site, and its weekly
 * slots stopped, which removes their future classes that nobody booked (ScheduleService::sync). Booked classes stay.
 *
 * The website's words (the services heading, the facilities section, the team heading, the opening hours) are saved
 * as a draft in «إدارة الموقع» for the owner to publish, unless $publishSite.
 */
final class ClientSetup
{
    /** @var list<array{area: string, action: string, item: string}> */
    private array $log = [];

    /** Settings key holding when the setup was first applied; after that a run only adds what is missing. */
    public const MARKER = 'client_setup_applied_at';

    private bool $first = true;

    public function __construct(
        private readonly ScheduleService $schedules,
        private readonly SiteContent $site,
        private readonly AuditLogger $audit,
        private readonly TenantContext $tenants,
    ) {}

    /** @return list<array{area: string, action: string, item: string}> what was done (or would be, in a dry run) */
    public function run(User $owner, bool $publishSite = false, ?CarbonImmutable $today = null): array
    {
        $this->log = [];
        $today ??= CarbonImmutable::today();
        $branchId = Branch::query()->count() === 1 ? Branch::query()->value('id') : null;
        $tenant = $this->tenants->require();
        // Once applied, the panel is the owner's: a later run adds what is missing and changes, hides or rewrites
        // nothing (a price she changed, a trainer she added, a heading she rewrote stay hers).
        $this->first = blank($tenant->setting(self::MARKER));

        $this->staff($branchId);
        $this->plans();
        $this->packages();
        $this->programs($today, $branchId);
        if ($this->first) {
            $this->website($owner, $publishSite);
            $tenant->forceFill(['settings' => array_merge($tenant->settings ?? [], [self::MARKER => now()->toIso8601String()])])->save();
        } else {
            $this->note('website', 'unchanged', 'طُبّق الإعداد من قبل؛ لم يُغيَّر محتوى الموقع');
        }

        $changed = array_values(array_filter($this->log, fn ($l) => $l['action'] !== 'unchanged'));
        if ($changed !== []) {
            $this->audit->log('club.client_setup', null, ['changes' => count($changed), 'site_published' => $publishSite]);
        }

        return $this->log;
    }

    private function note(string $area, string $action, string $item): void
    {
        $this->log[] = ['area' => $area, 'action' => $action, 'item' => $item];
    }

    /**
     * Fill a model with $values and save it, logging created/updated/unchanged.
     *
     * @param  array<string, mixed>  $values
     */
    private function put(string $area, Model $model, array $values, string $label): void
    {
        if ($model->exists && ! $this->first) {
            $this->note($area, 'unchanged', $label);

            return;
        }
        $model->forceFill($values);
        if (! $model->exists) {
            $model->save();
            $this->note($area, 'created', $label);
        } elseif ($model->isDirty()) {
            $fields = implode(', ', array_keys($model->getDirty()));
            $model->save();
            $this->note($area, 'updated', "$label ($fields)");
        } else {
            $this->note($area, 'unchanged', $label);
        }
    }

    private function staff(?int $branchId): void
    {
        $titles = [];
        foreach (ClientCatalogue::JOB_TITLES as $key => $name) {
            $title = JobTitle::firstOrCreate(['name' => $name]);
            if ($title->wasRecentlyCreated) {
                $this->note('staff', 'created', "المسمى الوظيفي: $name");
            }
            $titles[$key] = $title->id;
        }

        foreach (ClientCatalogue::STAFF as $person) {
            $trainerId = null;
            if (isset($person['team'])) {
                $team = $person['team'];
                $trainer = Trainer::withTrashed()->where('name', $person['name'])->first() ?? new Trainer;
                if ($trainer->trashed()) {
                    $trainer->restore();
                }
                $values = ['name' => $person['name'], 'role' => $team['role'], 'is_active' => true, 'is_public' => true];
                // The owner's own words, once written in the panel, are not overwritten by a later run.
                foreach (['name_en' => $team['name_en'], 'title' => $team['title'], 'title_en' => $team['title_en'], 'branch_id' => $branchId] as $field => $value) {
                    if (! $trainer->exists || blank($trainer->{$field})) {
                        $values[$field] = $value;
                    }
                }
                $this->put('team', $trainer, $values, $person['name']);
                $trainerId = $trainer->id;
            }

            $employee = Employee::where('name', $person['name'])->first() ?? new Employee;
            $values = ['name' => $person['name']];
            if (! $employee->exists) {
                $values += ['status' => 'active', 'branch_id' => $branchId];
            }
            if (blank($employee->job_title_id)) {
                $values['job_title_id'] = $titles[$person['job']];
            }
            if ($trainerId && blank($employee->trainer_id) && ! Employee::where('trainer_id', $trainerId)->whereKeyNot($employee->id ?? 0)->exists()) {
                $values['trainer_id'] = $trainerId;
            }
            $this->put('staff', $employee, $values, $person['name']);
        }

        if (! $this->first) {
            return;
        }
        // The demo team on the site: off the site, kept (their classes, packages and history stay as they are).
        $names = array_column(ClientCatalogue::STAFF, 'name');
        Trainer::query()->whereNotIn('name', $names)->where('is_public', true)->get()->each(function (Trainer $t) {
            $t->forceFill(['is_public' => false])->save();
            $this->note('team', 'hidden', $t->name);
        });
    }

    private function plans(): void
    {
        foreach (ClientCatalogue::PLANS as $plan) {
            $model = MembershipPlan::withTrashed()->where('name', $plan['name'])->first() ?? new MembershipPlan;
            if ($model->trashed()) {
                $model->restore();
            }
            $values = $plan + ['is_active' => true, 'is_public' => true, 'giftable' => true, 'signup_fee' => '0.000', 'sessions_limit' => null];
            $this->put('plans', $model, $values, $plan['name'].' — '.$plan['price']);
        }

        if (! $this->first) {
            return;
        }
        // The demo plans: off sale and off the site. Their memberships, invoices and gifts keep their snapshot.
        MembershipPlan::query()->whereNotIn('name', array_column(ClientCatalogue::PLANS, 'name'))
            ->where(fn ($q) => $q->where('is_active', true)->orWhere('is_public', true))->get()
            ->each(function (MembershipPlan $p) {
                $p->forceFill(['is_active' => false, 'is_public' => false])->save();
                $this->note('plans', 'hidden', $p->name);
            });
    }

    private function packages(): void
    {
        foreach (ClientCatalogue::PACKAGES as $package) {
            $model = PtPackage::withTrashed()->where('name', $package['name'])->first() ?? new PtPackage;
            if ($model->trashed()) {
                $model->restore();
            }
            $values = $package + ['is_active' => true, 'is_public' => true];
            // A validity the owner set since the first run is hers.
            if ($model->exists) {
                unset($values['validity_days'], $values['validity_months']);
            }
            $this->put('packages', $model, $values, $package['name'].' — '.$package['price']);
        }

        if (! $this->first) {
            return;
        }
        PtPackage::query()->whereNotIn('name', array_column(ClientCatalogue::PACKAGES, 'name'))->where('is_public', true)->get()
            ->each(function (PtPackage $p) {
                $p->forceFill(['is_active' => false, 'is_public' => false])->save();
                $this->note('packages', 'hidden', $p->name);
            });
    }

    private function programs(CarbonImmutable $today, ?int $branchId): void
    {
        // The site's programs section: the three, and nothing else.
        foreach (ClientCatalogue::LISTED_PROGRAMS as $name => $en) {
            $program = Program::where('name', $name)->first() ?? new Program;
            $values = ['name' => $name, 'is_public' => true, 'in_programs_section' => true, 'is_active' => true];
            if (! $program->exists) {
                $values += ['slug' => $this->slug($en), 'category' => $name === 'التدريب الشخصي' ? 'pt' : 'program', 'level' => 'all', 'sort' => count($this->log)];
            }
            if (blank($program->name_en)) {
                $values['name_en'] = $en;
            }
            $this->put('programs', $program, $values, $name);
        }

        // The timetable's classes: on the public schedule, not in the programs section.
        $classIds = [];
        $sort = 100;
        foreach (ClientCatalogue::CLASSES as $name => [$en, $color]) {
            $program = Program::where('name', $name)->orWhere('name_en', $en)->first() ?? new Program;
            $values = ['name' => $program->name ?? $name, 'category' => 'class', 'is_active' => true, 'is_public' => true, 'in_programs_section' => false];
            if (! $program->exists) {
                $values += ['name_en' => $en, 'slug' => $this->slug($en), 'color' => $color, 'duration_minutes' => ClientCatalogue::CLASS_MINUTES, 'level' => 'all', 'sort' => $sort];
            }
            $this->put('programs', $program, $values, $name);
            $classIds[$name] = $program->id;
            $sort += 10;
        }

        // Every other program: off the site (its sessions, bookings and plan links stay), and its weekly slots stopped.
        if ($this->first) {
            $this->hideOthers($classIds);
        }
        $this->timetable($classIds, $today, $branchId);
    }

    /** @param array<string, int> $classIds */
    private function hideOthers(array $classIds): void
    {
        $keep = array_merge(array_keys(ClientCatalogue::LISTED_PROGRAMS), array_keys(ClientCatalogue::CLASSES));
        Program::query()->whereNotIn('id', array_values($classIds))->whereNotIn('name', $keep)->get()->each(function (Program $p) {
            if ($p->is_public) {
                $p->forceFill(['is_public' => false])->save();
                $this->note('programs', 'hidden', $p->name);
            }
        });
        ClassSchedule::query()->where('is_active', true)->whereNotIn('program_id', array_values($classIds))->get()
            ->each(function (ClassSchedule $s) {
                $s->forceFill(['is_active' => false])->save();
                // Removes its future classes nobody booked; booked ones stay and are listed below.
                $this->schedules->sync($s);
                $booked = ClassSession::where('class_schedule_id', $s->id)->where('status', ClassSession::SCHEDULED)->where('starts_at', '>', now())->count();
                $this->note('timetable', 'stopped', 'الموعد الأسبوعي #'.$s->id.($booked ? " — بقيت $booked حصص محجوزة تُدار من «الحصص»" : ''));
            });

    }

    /** The 25 weekly classes, paused until the owner enters a capacity (the client gave none). @param array<string, int> $classIds */
    private function timetable(array $classIds, CarbonImmutable $today, ?int $branchId): void
    {
        foreach (ClientCatalogue::TIMETABLE as $weekday => $slots) {
            foreach ($slots as [$time, $class]) {
                $programId = $classIds[$class];
                $exists = ClassSchedule::where('program_id', $programId)->where('weekday', $weekday)->where('starts_at', 'like', $time.'%')->exists();
                $label = $class.' — '.self::dayName($weekday).' '.$time;
                if ($exists) {
                    $this->note('timetable', 'unchanged', $label);

                    continue;
                }
                ClassSchedule::create([
                    'program_id' => $programId, 'trainer_id' => null, 'branch_id' => $branchId, 'weekday' => $weekday,
                    'starts_at' => $time.':00', 'duration_minutes' => ClientCatalogue::CLASS_MINUTES,
                    'capacity' => 0, 'valid_from' => $today->toDateString(), 'is_active' => false,
                ]);
                $this->note('timetable', 'created', $label.' (متوقفة حتى إدخال السعة)');
            }
        }
    }

    private function website(User $owner, bool $publish): void
    {
        $site = $this->site->site();
        $doc = $this->site->editable($site);
        $before = json_encode($doc);
        $en = is_array($doc['en'] ?? null) ? $doc['en'] : [];
        $en['sections'] = is_array($en['sections'] ?? null) ? $en['sections'] : [];

        $sections = [];
        foreach ($doc['sections'] ?? [] as $section) {
            $data = $section['data'] ?? [];
            // «المرافق»: the facilities section goes, whatever it was renamed to.
            if ($section['id'] === 'amenities' || ($section['type'] === 'services' && ($data['eyebrow'] ?? '') === 'المرافق')) {
                $this->note('website', 'removed', 'قسم المرافق');
                unset($en['sections'][$section['id']]);

                continue;
            }
            if ($section['type'] === 'services' && ($section['id'] === 'facilities' || ($data['title'] ?? '') === 'تمرين وتدريب وتغذية في مكان واحد')
                && ($data['title'] ?? '') !== ClientCatalogue::SERVICES_TITLE[0]) {
                $section['data']['title'] = ClientCatalogue::SERVICES_TITLE[0];
                $en['sections'][$section['id']]['title'] = ClientCatalogue::SERVICES_TITLE[1];
                $this->note('website', 'updated', 'عنوان قسم الخدمات: '.ClientCatalogue::SERVICES_TITLE[0]);
            }
            if ($section['type'] === 'trainers' && ($data['title'] ?? '') !== ClientCatalogue::TEAM_TITLE[0]) {
                $section['data']['title'] = ClientCatalogue::TEAM_TITLE[0];
                $en['sections'][$section['id']]['title'] = ClientCatalogue::TEAM_TITLE[1];
                $this->note('website', 'updated', 'عنوان قسم الفريق: '.ClientCatalogue::TEAM_TITLE[0]);
            }
            $sections[] = $section;
        }
        $doc['sections'] = $sections;

        // Menu and footer links to the facilities section go with it.
        foreach (['header', 'footer'] as $part) {
            $links = $doc[$part]['links'] ?? [];
            $kept = array_values(array_filter($links, fn ($l) => ! str_ends_with((string) ($l['href'] ?? ''), '#amenities')));
            if (count($kept) !== count($links)) {
                $doc[$part]['links'] = $kept;
                $this->note('website', 'removed', "رابط المرافق من $part");
            }
        }

        // Opening hours, written as the client sent them.
        $current = array_map(fn ($h) => [$h['days'] ?? '', $h['hours'] ?? ''], $doc['contact']['hours'] ?? []);
        $wanted = array_map(fn ($h) => [$h['days'], $h['hours']], ClientCatalogue::HOURS);
        if ($current !== $wanted) {
            $doc['contact']['hours'] = [];
            $en['contact'] = is_array($en['contact'] ?? null) ? $en['contact'] : [];
            $en['contact']['hours'] = [];
            foreach (ClientCatalogue::HOURS as $h) {
                $id = Str::lower(Str::random(8));
                $doc['contact']['hours'][] = ['id' => $id, 'days' => $h['days'], 'hours' => $h['hours']];
                $en['contact']['hours'][$id] = ['days' => $h['days_en'], 'hours' => $h['hours_en']];
            }
            $this->note('website', 'updated', 'ساعات العمل');
        }
        $doc['en'] = $en;

        if (json_encode($doc) === $before) {
            $this->note('website', 'unchanged', 'محتوى الموقع');
        } else {
            $site = $this->site->saveDraft($doc, (int) $site->draft_version, $owner);
            $this->note('website', 'draft', 'حُفظت التعديلات مسودة في «إدارة الموقع»');
        }

        if ($publish && $this->site->status($site)['has_unpublished']) {
            $this->site->publish((int) $site->draft_version, $owner, 'متطلبات العميلة: الباقات والفريق والجدول وساعات العمل');
            $this->note('website', 'published', 'نُشرت المسودة');
        }
    }

    private function slug(string $name): string
    {
        $base = Str::slug($name) ?: 'class';
        $slug = $base;
        for ($i = 2; Program::withTrashed()->where('slug', $slug)->exists(); $i++) {
            $slug = "$base-$i";
        }

        return $slug;
    }

    private static function dayName(int $weekday): string
    {
        return ['الأحد', 'الاثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'][$weekday];
    }
}
