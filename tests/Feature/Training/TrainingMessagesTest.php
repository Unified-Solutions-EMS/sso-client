<?php

declare(strict_types=1);

namespace Unified\SsoClient\Tests\Feature\Training;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Unified\SsoClient\Tests\Fixtures\Training\PasswordResetMail;
use Unified\SsoClient\Tests\Fixtures\Training\SendsWeeklyReport;
use Unified\SsoClient\Tests\Fixtures\Training\ShiftChangedNotification;
use Unified\SsoClient\Tests\Fixtures\Training\SignInCodeNotification;
use Unified\SsoClient\Tests\Fixtures\Training\WeeklyReportMail;
use Unified\SsoClient\Tests\Stubs\Models\NotifiableUser;
use Unified\SsoClient\Training\TrainingMessages;

/**
 * Training accounts never email, text or notify people; sign-in and security
 * codes always go. When the agency cannot be told, the message goes: a live
 * agency's message wrongly stopped is the worse mistake.
 */
class TrainingMessagesTest extends TrainingTestCase
{
    private int $live;

    private int $training;

    protected function setUp(): void
    {
        parent::setUp();

        $this->live = $this->agency(216, name: 'Advantage Care EMS');
        $this->training = $this->agency(350, trainingFor: 216, name: 'Advantage Care Training');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('mail.default', 'array');
        $app['config']->set('mail.mailers.array', ['transport' => 'array']);
        $app['config']->set('mail.from', ['address' => 'noreply@example.test', 'name' => 'Unified']);
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('queue.connections.database', ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90]);
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });

        Schema::create('jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });

        Schema::create('failed_jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });
    }

    protected function defineRoutes($router): void
    {
        $router->middleware('web')->post('/__notify/{user}', function (string $user): string {
            NotifiableUser::query()->findOrFail($user)->notify(new ShiftChangedNotification);

            return 'ok';
        });

        $router->middleware('web')->post('/__code/{user}', function (string $user): string {
            NotifiableUser::query()->findOrFail($user)->notify(new SignInCodeNotification);

            return 'ok';
        });

        $router->middleware('web')->post('/__mail', function (): string {
            Mail::to('someone@example.test')->send(new WeeklyReportMail);
            Mail::to('someone@example.test')->send(new PasswordResetMail);

            return 'ok';
        });

        $router->middleware('web')->post('/__queue', function (): string {
            SendsWeeklyReport::dispatch('someone@example.test')->onConnection('database');

            return 'ok';
        });
    }

    private function person(string $email = 'pat@example.test'): NotifiableUser
    {
        return NotifiableUser::query()->create(['name' => 'Pat Medic', 'email' => $email, 'sso_id' => (string) random_int(1000, 99999)]);
    }

    /** @return list<string> */
    private function sentSubjects(): array
    {
        return app('mailer')->getSymfonyTransport()->messages()
            ->map(fn ($sent): string => (string) $sent->getOriginalMessage()->getSubject())
            ->values()
            ->all();
    }

    /** Leave the web request, as a queue worker or scheduled command runs. */
    private function outsideARequest(): void
    {
        $this->app->instance('request', Request::create('/'));
    }

    public function test_a_training_account_does_not_email_but_keeps_the_bell(): void
    {
        $pat = $this->person();

        $this->withSession(['selected_company_id' => $this->training])->post("/__notify/{$pat->id}")->assertOk();

        $this->assertSame([], $this->sentSubjects());
        $this->assertSame(1, DB::table('notifications')->count(), 'The in-app notification still shows.');
    }

    public function test_a_live_agency_emails_as_before(): void
    {
        $pat = $this->person();

        $this->withSession(['selected_company_id' => $this->live])->post("/__notify/{$pat->id}")->assertOk();

        $this->assertSame(['Your shift changed'], $this->sentSubjects());
    }

    public function test_sign_in_codes_always_go(): void
    {
        $pat = $this->person();

        $this->withSession(['selected_company_id' => $this->training])->post("/__code/{$pat->id}")->assertOk();

        $this->assertSame(['Your sign-in code'], $this->sentSubjects());
    }

    public function test_plain_mail_from_a_training_account_is_stopped_except_security_mail(): void
    {
        $this->withSession(['selected_company_id' => $this->training])->post('/__mail')->assertOk();

        $this->assertSame(['Reset your password'], $this->sentSubjects());
    }

    public function test_plain_mail_from_a_live_agency_goes(): void
    {
        $this->withSession(['selected_company_id' => $this->live])->post('/__mail')->assertOk();

        $this->assertSame(['Weekly report', 'Reset your password'], $this->sentSubjects());
    }

    public function test_with_no_agency_known_someone_only_in_training_gets_nothing(): void
    {
        $trainee = $this->person('trainee@example.test');
        $this->member($trainee->id, $this->training);
        $this->outsideARequest();

        $trainee->notify(new ShiftChangedNotification);
        Mail::to('trainee@example.test')->send(new WeeklyReportMail);

        $this->assertSame([], $this->sentSubjects());
    }

    public function test_with_no_agency_known_someone_also_in_a_live_agency_still_gets_it(): void
    {
        $both = $this->person('both@example.test');
        $this->member($both->id, $this->live, $this->training);
        $nobody = $this->person('nobody@example.test');
        $this->outsideARequest();

        $both->notify(new ShiftChangedNotification);
        $nobody->notify(new ShiftChangedNotification);
        Mail::to('both@example.test')->send(new WeeklyReportMail);
        Mail::to('stranger@example.test')->send(new WeeklyReportMail);
        Mail::to(['trainee-not-here@example.test'])->send(new WeeklyReportMail);

        $this->assertSame(['Your shift changed', 'Your shift changed', 'Weekly report', 'Weekly report', 'Weekly report'], $this->sentSubjects());
    }

    public function test_a_job_or_command_names_its_agency_in_one_line(): void
    {
        $both = $this->person('both@example.test');
        $this->member($both->id, $this->live, $this->training);
        $this->outsideARequest();
        $messages = app(TrainingMessages::class);

        $messages->forCompany($this->training, fn () => Mail::to('both@example.test')->send(new WeeklyReportMail));
        $messages->forCompany($this->live, fn () => Mail::to('both@example.test')->send(new WeeklyReportMail));

        $this->assertSame(['Weekly report'], $this->sentSubjects());
        $this->assertTrue($messages->stops($this->training));
        $this->assertFalse($messages->stops($this->live));
        $this->assertFalse($messages->stops(null), 'An unknown agency is never stopped.');
        $this->assertTrue($messages->stopsForSsoCompany(350));
        $this->assertFalse($messages->stopsForSsoCompany(216));
        $this->assertFalse($messages->stopsForCurrent());
        $this->assertSame(true, $messages->forCompany($this->training, fn (): bool => $messages->stopsForCurrent()));
    }

    public function test_a_job_queued_from_a_training_account_stays_quiet_in_the_worker(): void
    {
        $this->withSession(['selected_company_id' => $this->training])->post('/__queue')->assertOk();
        $this->withSession(['selected_company_id' => $this->live])->post('/__queue')->assertOk();

        $payloads = DB::table('jobs')->orderBy('id')->pluck('payload')->map(fn (string $p): array => json_decode($p, true))->all();
        $this->assertSame($this->training, $payloads[0][TrainingMessages::PAYLOAD_KEY] ?? null);
        $this->assertArrayNotHasKey(TrainingMessages::PAYLOAD_KEY, $payloads[1], 'A live agency\'s jobs are left as they were.');

        $this->outsideARequest();
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true]);
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true]);

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(['Weekly report'], $this->sentSubjects(), 'Only the live agency\'s job emailed.');
        $this->assertNull(app(TrainingMessages::class)->currentCompanyId(), 'The worker forgets the agency after the job.');
    }

    public function test_a_check_that_fails_sends_the_message(): void
    {
        $pat = $this->person();
        $this->outsideARequest();
        Schema::drop('company_user');

        $pat->notify(new ShiftChangedNotification);

        $this->assertSame(['Your shift changed'], $this->sentSubjects());
    }

    public function test_notification_fakes_are_untouched(): void
    {
        Notification::fake();
        $pat = $this->person();

        $this->withSession(['selected_company_id' => $this->training])->post("/__notify/{$pat->id}")->assertOk();

        Notification::assertSentTo($pat, ShiftChangedNotification::class);
    }
}
