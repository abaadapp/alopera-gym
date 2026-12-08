<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The deploy's check of new migrations (scripts/migration-risk.php, run by scripts/deploy.sh before it pulls): what
 * cannot be undone by putting the old code back stops the deploy before anything changes on the server.
 */
class MigrationRiskTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/alopera-migration-risk-'.uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->dir]))->run();
        parent::tearDown();
    }

    private static function migration(string $up, string $down = '', string $doc = ''): string
    {
        return "<?php\n\nuse Illuminate\\Database\\Migrations\\Migration;\nuse Illuminate\\Database\\Schema\\Blueprint;\nuse Illuminate\\Support\\Facades\\DB;\nuse Illuminate\\Support\\Facades\\Schema;\n\n{$doc}\nreturn new class extends Migration\n{\n    public function up(): void\n    {\n{$up}\n    }\n\n    public function down(): void\n    {\n{$down}\n    }\n};\n";
    }

    /** @return array{0: int, 1: string} */
    private function scan(string $source): array
    {
        file_put_contents($file = $this->dir.'/'.uniqid().'_migration.php', $source);
        $process = new Process([PHP_BINARY, dirname(__DIR__, 2).'/scripts/migration-risk.php', $file]);
        $process->run();

        return [$process->getExitCode(), $process->getOutput()];
    }

    public function test_a_migration_that_only_adds_passes(): void
    {
        [$code, $out] = $this->scan(self::migration(
            "        Schema::create('t', function (Blueprint \$table) { \$table->id(); \$table->string('name')->index(); });\n        Schema::table('u', fn (Blueprint \$table) => \$table->string('x')->nullable());",
            "        Schema::dropIfExists('t');\n        Schema::table('u', fn (Blueprint \$table) => \$table->dropColumn('x'));",
            '/** Drops nothing; a comment saying dropColumn() is not code. */',
        ));

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('adds only', $out);
    }

    /** @return iterable<string, array{string}> */
    public static function destructive(): iterable
    {
        yield 'drop a table' => ["        Schema::drop('t');"];
        yield 'drop a column' => ["        Schema::table('t', function (Blueprint \$table) { \$table->dropColumn(['a', 'b']); });"];
        yield 'rename a column' => ["        Schema::table('t', fn (Blueprint \$table) => \$table->renameColumn('a', 'b'));"];
        yield 'change a column' => ["        Schema::table('t', fn (Blueprint \$table) => \$table->integer('a')->change());"];
        yield 'delete rows' => ["        DB::table('t')->where('x', 1)->delete();"];
        yield 'raw drop' => ["        DB::statement('ALTER TABLE t DROP COLUMN a');"];
        yield 'raw type change' => ['        DB::statement("ALTER TABLE t ALTER COLUMN a TYPE bigint");'];
        yield 'drop columns through Schema' => ["        Schema::dropColumns('t', ['a', 'b']);"];
        yield 'rename a table from its blueprint' => ["        Schema::table('t', fn (Blueprint \$table) => \$table->rename('u'));"];
        yield 'raw drop in a heredoc' => ["        DB::statement(<<<'SQL'\n            ALTER TABLE t DROP COLUMN a\n            SQL);"];
        yield 'raw drop put together' => ["        DB::statement('ALTER TABLE t '.'DROP '.'COLUMN a');"];
        yield 'drop a table from its blueprint' => ["        Schema::table('t', fn (Blueprint \$table) => \$table->drop());"];
        yield 'drop the database' => ["        Schema::dropDatabaseIfExists('alopera');"];
        yield 'drop a foreign id column for a model' => ["        Schema::table('t', fn (Blueprint \$table) => \$table->dropConstrainedForeignIdFor(\\App\\Models\\User::class));"];
        yield 'drop a unique key' => ["        Schema::table('t', fn (Blueprint \$table) => \$table->dropUnique(['a', 'b']));"];
        yield 'drop a foreign key' => ["        Schema::table('t', fn (Blueprint \$table) => \$table->dropForeign(['a']));"];
        yield 'destroy models' => ['        \\App\\Models\\User::destroy([1, 2]);'];
        yield 'raw type change without COLUMN' => ["        DB::statement('ALTER TABLE t ALTER a TYPE bigint');"];
        yield 'raw drop kept in a variable' => ["        \$sql = \"ALTER TABLE t DROP COLUMN {\$this->column}\";\n        DB::statement(\$sql);"];
    }

    /** @return iterable<string, array{string}> */
    public static function rewrites(): iterable
    {
        yield 'update()' => ["        DB::table('t')->whereNotNull('a')->update(['b' => DB::raw('a')]);"];
        yield 'UPDATE in a heredoc' => ["        DB::statement(<<<'SQL'\n            UPDATE t SET b = a\n            SQL);"];
    }

    #[DataProvider('rewrites')]
    public function test_rewriting_rows_is_reported_without_stopping(string $up): void
    {
        [$code, $out] = $this->scan(self::migration($up));
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('rewrites rows', $out);
        $this->assertStringNotContainsString('adds only', $out);
    }

    /** @return iterable<string, array{string}> what migrations usually do, none of it lost by going back */
    public static function safe(): iterable
    {
        yield 'a table with keys that cascade' => ["        Schema::create('t', function (Blueprint \$table) {\n            \$table->id();\n            \$table->foreignId('tenant_id')->constrained()->cascadeOnDelete()->cascadeOnUpdate();\n            \$table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();\n            \$table->foreignId('a_id')->constrained('a')->restrictOnDelete();\n            \$table->foreign('b_id')->references('id')->on('b')->onDelete('cascade')->onUpdate('cascade');\n            \$table->timestamp('seen_at')->useCurrentOnUpdate();\n            \$table->softDeletes();\n            \$table->timestamps();\n            \$table->unique(['tenant_id', 'user_id']);\n        });"];
        yield 'a column, an index and a comment on a table' => ["        Schema::table('t', function (Blueprint \$table) {\n            \$table->string('status')->default('active')->index()->comment('Drop-in or member');\n            \$table->index(['a', 'b']);\n        });"];
        yield 'rows added' => ["        DB::table('roles')->insert(['key' => 'coach', 'permissions' => json_encode(['classes.delete', 'classes.update'])]);"];
        yield 'raw SQL that adds' => ["        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');\n        DB::statement('ALTER TABLE t ADD CONSTRAINT t_a_positive CHECK (a >= 0)');\n        DB::statement('ALTER TABLE t ADD COLUMN type varchar(20)');"];
        yield 'guards' => ["        if (! Schema::hasColumn('t', 'a')) {\n            Schema::table('t', fn (Blueprint \$table) => \$table->string('a')->nullable());\n        }"];
    }

    #[DataProvider('safe')]
    public function test_what_usual_migrations_do_passes_as_adds_only(string $up): void
    {
        [$code, $out] = $this->scan(self::migration($up));

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('adds only', $out);
    }

    /** @return iterable<string, array{string}> */
    public static function uniqueOnRows(): iterable
    {
        yield 'unique() on a table made before' => ["        Schema::table('t', fn (Blueprint \$table) => \$table->unique(['a', 'b']));"];
        yield 'a unique column added to a table made before' => ["        Schema::table('t', function (Blueprint \$table) {\n            \$table->string('code')->nullable()->unique();\n        });"];
        yield 'raw CREATE UNIQUE INDEX' => ["        DB::statement('CREATE UNIQUE INDEX t_a_unique ON t (a) WHERE deleted_at IS NULL');"];
        yield 'raw ADD CONSTRAINT UNIQUE' => ["        DB::statement('ALTER TABLE t ADD CONSTRAINT t_a_unique UNIQUE (a)');"];
    }

    #[DataProvider('uniqueOnRows')]
    public function test_a_unique_key_on_a_table_with_rows_is_reported_without_stopping(string $up): void
    {
        [$code, $out] = $this->scan(self::migration($up));
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('adds a unique key', $out);
    }

    /** @return iterable<string, array{string}> code whose effect the scan cannot read */
    public static function callsOtherCode(): iterable
    {
        yield 'an artisan command' => ["        Artisan::call('gym:rebuild-balances', ['--force' => true]);"];
        yield 'the container' => ["        app(PermissionRegistry::class)->grantToRole('reception', 'members.view');"];
        yield 'resolve()' => ['        resolve(\\App\\Modules\\Gym\\Services\\MembershipService::class)->runDailyTransitions();'];
        yield 'a service made by hand' => ['        (new \\App\\Modules\\Finance\\Services\\PaymentService)->recalculate();'];
        yield 'a service called statically' => ['        OpeningBalanceService::rebuild();'];
        yield 'a job' => ['        dispatch(new RebuildLedger());'];
        yield 'an event' => ['        event(new BalancesMoved());'];
        yield 'a seeder' => ['        (new RolesSeeder)->run();'];
    }

    #[DataProvider('callsOtherCode')]
    public function test_a_migration_that_calls_other_code_is_reported_without_stopping(string $up): void
    {
        [$code, $out] = $this->scan(self::migration($up));

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('calls other code', $out);
        $this->assertStringNotContainsString('adds only', $out);
    }

    public function test_staff_attendance_by_employee_passes_the_deploy_gate(): void
    {
        $root = dirname(__DIR__, 2);
        $p = new Process([PHP_BINARY, $root.'/scripts/migration-risk.php', $root.'/app/Modules/Gym/Database/migrations/2026_12_08_000100_staff_attendance_by_employee.php']);
        $p->run();

        $this->assertSame(0, $p->getExitCode(), 'deploy.sh would stop: '.$p->getOutput());
    }

    public function test_no_migration_of_the_project_reads_as_calling_other_code(): void
    {
        $root = dirname(__DIR__, 2);
        $files = [...glob($root.'/database/migrations/*.php'), ...glob($root.'/app/Modules/*/Database/migrations/*.php')];
        $this->assertNotEmpty($files);

        $p = new Process([PHP_BINARY, $root.'/scripts/migration-risk.php', ...$files]);
        $p->run();

        $this->assertStringNotContainsString('calls other code', $p->getOutput(), 'a usual migration is not flagged');
    }

    public function test_a_unique_key_on_a_new_table_is_not_reported(): void
    {
        [$code, $out] = $this->scan(self::migration(
            "        Schema::create('t', function (Blueprint \$table) { \$table->id(); \$table->string('code')->unique(); \$table->unique(['id', 'code']); });\n        Schema::table('u', fn (Blueprint \$table) => \$table->string('x')->nullable());",
        ));
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('adds only', $out);
    }

    public function test_words_in_data_are_not_read_as_sql(): void
    {
        [$code, $out] = $this->scan(self::migration(
            "        DB::table('programs')->insert(['name' => 'Drop-in', 'note' => 'drop', 'permission' => 'members.delete']);\n        DB::statement('ALTER TABLE t ADD COLUMN type varchar(20)');",
        ));

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('adds only', $out);
    }

    #[DataProvider('destructive')]
    public function test_what_cannot_be_undone_stops_unless_marked_as_reviewed(string $up): void
    {
        [$code, $out] = $this->scan(self::migration($up));
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('NOT REVIEWED', $out);

        [$code, $out] = $this->scan(self::migration($up, doc: '/** Moves the data first, then drops the old column. @deploy-destructive-reviewed */'));
        $this->assertSame(0, $code, $out);
    }

    /** @var \Closure(string, string...): string */
    private \Closure $git;

    /**
     * A remote main with one commit deployed, then a commit adding a migration that drops a column.
     *
     * @return array{0: string, 1: string, 2: string} the server's tree, the deployed commit, main's new commit
     */
    private function serverAndMain(?string $up = null): array
    {
        $this->git = $git = function (string $cwd, string ...$args): string {
            $p = new Process(['git', '-c', 'user.name=t', '-c', 'user.email=t@t.test', '-c', 'init.defaultBranch=main', ...$args], $cwd);
            $p->mustRun();

            return trim($p->getOutput());
        };
        $origin = $this->dir.'/origin.git';
        $work = $this->dir.'/work';
        $app = $this->dir.'/app';
        $git($this->dir, 'init', '--bare', '-q', $origin);
        $git($this->dir, 'clone', '-q', $origin, $work);
        mkdir($work.'/database/migrations', 0777, true);
        mkdir($work.'/scripts');
        file_put_contents($work.'/README', "x\n");
        $git($work, 'add', '.');
        $git($work, 'commit', '-q', '-m', 'first');
        $git($work, 'push', '-q', 'origin', 'HEAD:main');
        $git($this->dir, 'clone', '-q', '-b', 'main', $origin, $app);
        $deployed = $git($app, 'rev-parse', 'HEAD');

        copy(dirname(__DIR__, 2).'/scripts/migration-risk.php', $work.'/scripts/migration-risk.php');
        file_put_contents($work.'/database/migrations/2030_01_01_000000_drop_old.php', self::migration($up ?? "        Schema::table('members', fn (Blueprint \$table) => \$table->dropColumn('phone'));"));
        $git($work, 'add', '.');
        $git($work, 'commit', '-q', '-m', 'drop a column');
        $git($work, 'push', '-q', 'origin', 'HEAD:main');

        return [$app, $deployed, $git($work, 'rev-parse', 'HEAD')];
    }

    private function deploy(string $app): Process
    {
        $deploy = new Process(['bash', dirname(__DIR__, 2).'/scripts/deploy.sh'], $app, [
            'DEPLOY_DETACHED' => '1', 'APP_DIR' => $app, 'STATE_DIR' => $this->dir.'/state', 'PHP_BIN' => PHP_BINARY,
        ]);
        $deploy->run();

        return $deploy;
    }

    public function test_the_deploy_stops_before_pulling_a_destructive_migration(): void
    {
        [$app, $deployed] = $this->serverAndMain();

        $deploy = $this->deploy($app);

        $this->assertSame(1, $deploy->getExitCode(), $deploy->getOutput().$deploy->getErrorOutput());
        $this->assertStringContainsString('NOT REVIEWED', $deploy->getOutput());
        $this->assertStringContainsString('nothing was changed on the server', $deploy->getErrorOutput());
        $this->assertSame($deployed, ($this->git)($app, 'rev-parse', 'HEAD'), 'not pulled');
        $this->assertFileDoesNotExist($app.'/database/migrations/2030_01_01_000000_drop_old.php');
    }

    public function test_a_deploy_that_pulled_then_failed_before_migrating_does_not_let_the_next_one_skip_the_check(): void
    {
        [$app, $deployed] = $this->serverAndMain();
        // The last deploy that finished, then one that pulled main (by hand, or an old deploy script) and failed
        // before migrating: the server's tree is main already, its migration has not run.
        mkdir($this->dir.'/state');
        file_put_contents($this->dir.'/state/DEPLOYED.txt', "v0.1\n{$deployed}\n2030-01-01T00:00:00+00:00\n");
        ($this->git)($app, 'pull', '-q', '--ff-only', 'origin', 'main');

        $deploy = $this->deploy($app);

        $this->assertSame(1, $deploy->getExitCode(), $deploy->getOutput().$deploy->getErrorOutput());
        $this->assertStringContainsString('NOT REVIEWED', $deploy->getOutput());
        $this->assertStringNotContainsString('nothing new', $deploy->getOutput(), 'stopped at the check, before going on');
    }

    public function test_what_is_reported_but_not_stopped_shows_as_a_warning_on_the_deploy_run(): void
    {
        [$app] = $this->serverAndMain("        DB::table('members')->whereNull('code')->update(['code' => DB::raw('id')]);");

        $deploy = $this->deploy($app);

        $this->assertStringContainsString('::warning title=migrations::', $deploy->getOutput(), $deploy->getErrorOutput());
        $this->assertStringContainsString('rewrites rows', $deploy->getOutput());
        $this->assertStringNotContainsString('NOT REVIEWED', $deploy->getOutput());
        $this->assertStringContainsString('new migration(s) checked before pulling', $deploy->getOutput());
    }

    public function test_an_unreadable_migrated_mark_falls_back_to_the_last_deploy(): void
    {
        [$app, $deployed] = $this->serverAndMain();
        mkdir($this->dir.'/state');
        file_put_contents($this->dir.'/state/MIGRATED.txt', "not a commit\n");
        file_put_contents($this->dir.'/state/DEPLOYED.txt', "v0.1\n{$deployed}\n2030-01-01T00:00:00+00:00\n");
        ($this->git)($app, 'pull', '-q', '--ff-only', 'origin', 'main');

        $deploy = $this->deploy($app);

        $this->assertSame(1, $deploy->getExitCode(), $deploy->getOutput().$deploy->getErrorOutput());
        $this->assertStringContainsString('NOT REVIEWED', $deploy->getOutput());
    }

    public function test_migrations_that_have_run_are_not_checked_again(): void
    {
        [$app, $deployed, $main] = $this->serverAndMain();
        // A deploy that migrated main, then failed later (a cache, the site check): MIGRATED.txt says so. The code was
        // then put back by hand (rollback-code.sh writes the older commit in DEPLOYED.txt): its migrations stay run.
        mkdir($this->dir.'/state');
        file_put_contents($this->dir.'/state/MIGRATED.txt', $main."\n");
        file_put_contents($this->dir.'/state/DEPLOYED.txt', "rollback\n{$deployed}\n2030-01-01T00:00:00+00:00\n");
        ($this->git)($app, 'pull', '-q', '--ff-only', 'origin', 'main');

        $deploy = $this->deploy($app);

        $this->assertStringNotContainsString('NOT REVIEWED', $deploy->getOutput(), $deploy->getErrorOutput());
        $this->assertStringContainsString('nothing new', $deploy->getOutput());
    }
}
