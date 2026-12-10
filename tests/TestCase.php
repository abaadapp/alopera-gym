<?php

namespace Tests;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Request;
use Tests\Support\DatabaseIsolation;

abstract class TestCase extends BaseTestCase
{
    /**
     * The tests empty their database (RefreshDatabase runs migrate:fresh, the concurrency tests truncate theirs), so
     * they start only on a test database on this computer, checked before anything touches it: not the production
     * server, APP_ENV testing, no cached configuration (phpunit.xml would be ignored), PostgreSQL on a local host
     * without DB_URL, a name with "test" that is not the .env one, and PostgreSQL's own answer once connected
     * (Tests\Support\DatabaseIsolation).
     */
    public function createApplication()
    {
        $app = parent::createApplication();
        DatabaseIsolation::assert($app, ['testing'], 'The tests did not start, nothing was touched: ');

        return $app;
    }

    /**
     * As a sign-in does (SessionGuard::login): the session carries the password fingerprint of whoever acts now, so
     * auth.session (routes/web.php, the portal) treats a test that switches accounts like a real sign-in.
     */
    public function be(Authenticatable $user, $guard = null)
    {
        parent::be($user, $guard);
        $name = $guard ?? $this->app['auth']->getDefaultDriver();
        if ($user->getAuthPassword()) {
            $this->app['session']->put('password_hash_'.$name, $this->app['auth']->guard($name)->hashPasswordForCookie($user->getAuthPassword()));
        }

        return $this;
    }

    /**
     * The health questionnaire as a form sends it (App\Modules\Gym\Support\HealthQuestions): every question answered,
     * «نعم» with a short detail; with the member's own acknowledgment for the website's and the link's forms.
     *
     * @return array<string, mixed>
     */
    protected function healthForm(string $answer = 'no', bool $ack = false): array
    {
        $health = [];
        foreach (['chronic', 'injury', 'pregnancy', 'medication', 'doctor'] as $key) {
            $health[$key] = ['answer' => $answer, 'detail' => $answer === 'yes' ? 'تفاصيل '.$key : null];
        }

        return ['health' => $health] + ($ack ? ['health_ack' => true] : []);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    /**
     * A test run as production (env switched) passes the trusted-host check, which keeps its list in a static of the
     * request class: cleared, so the next test's hosts are not judged by it. Production clears it with each request.
     *
     * Eloquent keeps each model's column names (to check mass assignment against $guarded) in a static, read once per
     * process: a test that fills a model before the database is migrated (a unit test runs before the first
     * migrate:fresh) left the columns of an older schema, and a column added since was refused in every later test.
     * Cleared too, so each test reads the columns of its own database. Production reads them afresh with each request,
     * and deploy.sh restarts the queue workers after migrating.
     */
    protected function tearDown(): void
    {
        Request::setTrustedHosts([]);
        (new \ReflectionProperty(Model::class, 'guardableColumns'))->setValue(null, []);
        parent::tearDown();
    }
}
