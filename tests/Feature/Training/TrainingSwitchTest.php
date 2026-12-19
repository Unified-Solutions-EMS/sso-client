<?php

declare(strict_types=1);

namespace Unified\SsoClient\Tests\Feature\Training;

use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Unified\SsoClient\Tests\Stubs\Models\User;
use Unified\SsoClient\Training\TrainingSwitch;

/**
 * DEV-423: the banner `<x-unified-assistant />` draws at the top of every page
 * in a training account, and the user menu's Switch to Training / Switch to
 * Live links, read from this app's synced tables.
 */
class TrainingSwitchTest extends TrainingTestCase
{
    private const BANNER = 'Training account: Advantage Care EMS. Nothing here is a real call, patient or claim.';

    private int $main;

    private int $training;

    protected function setUp(): void
    {
        parent::setUp();

        $this->main = $this->agency(216, name: 'Advantage Care EMS');
        $this->training = $this->agency(350, trainingFor: 216, name: 'Advantage Care Training');
    }

    private function person(int ...$companyIds): User
    {
        $user = User::create(['name' => 'Pat Medic', 'email' => 'pat@example.test', 'sso_id' => '7001']);
        $this->member($user->id, ...$companyIds);

        return $user;
    }

    protected function defineRoutes($router): void
    {
        $router->middleware([EncryptCookies::class, StartSession::class])
            ->get('/page', fn () => Blade::render((string) request()->query('blade')));
    }

    private function page(User $user, int $companyId, string $blade = '<x-unified-assistant />'): string
    {
        return (string) $this->actingAs($user)
            ->withSession(['selected_company_id' => $companyId])
            ->get('/page?'.http_build_query(['blade' => $blade]))
            ->assertOk()
            ->getContent();
    }

    public function test_a_training_account_gets_the_banner_with_switch_to_live_for_someone_in_both(): void
    {
        $html = $this->page($this->person($this->main, $this->training), $this->training);

        $this->assertStringContainsString(self::BANNER, $html);
        $this->assertStringContainsString('class="unified-training-banner unified-training-banner--top"', $html);
        $this->assertStringContainsString('document.body.insertBefore(banner', $html);
        $this->assertStringContainsString('data-unified-training-offset', $html);
        $this->assertStringContainsString('href="https://sso.test/switch-account?to=216&amp;app=testapp"', $html);
        $this->assertStringContainsString('Switch to Live', $html);
        $this->assertStringContainsString('--unified-training-banner-height', $html);
        $this->assertStringContainsString('data-unified-assistant=', $html);
        $this->assertStringNotContainsString('—', $html);
        $this->assertStringNotContainsString('close', strtolower(strip_tags($html)));
    }

    public function test_someone_only_in_training_sees_the_banner_without_the_button(): void
    {
        $html = $this->page($this->person($this->training), $this->training);

        $this->assertStringContainsString(self::BANNER, $html);
        $this->assertStringNotContainsString('Switch to Live', $html);
        $this->assertStringNotContainsString('switch-account', $html);
    }

    public function test_a_live_account_looks_the_same_as_before(): void
    {
        $html = $this->page($this->person($this->main, $this->training), $this->main);

        $this->assertStringNotContainsString('unified-training-banner', $html);
        $this->assertStringNotContainsString('--unified-training-banner-height', $html);
        $this->assertStringStartsWith('<script src="/assistant/widget.js', trim($html));
    }

    public function test_the_banner_shows_when_the_assistant_is_turned_off(): void
    {
        config(['sso.assistant.enabled' => false]);

        $html = $this->page($this->person($this->training), $this->training);

        $this->assertStringContainsString(self::BANNER, $html);
        $this->assertStringNotContainsString('data-unified-assistant=', $html);
    }

    public function test_staff_only_apps_and_sso_show_nothing(): void
    {
        $user = $this->person($this->main, $this->training);

        foreach (['crm', 'devops', 'sso'] as $slug) {
            config(['sso.app_slug' => $slug]);
            $html = $this->page($user, $this->training, '<x-unified-assistant /><x-unified-training-banner /><x-unified-training-switch-links />');

            $this->assertStringNotContainsString('Training account', $html, $slug);
            $this->assertStringNotContainsString('switch-account', $html, $slug);
            $this->assertSame([], TrainingSwitch::for($user, $this->training)->links(), $slug);
        }
    }

    public function test_an_unknown_company_shows_nothing(): void
    {
        $user = $this->person($this->main);

        $html = $this->page($user, 9999, '<x-unified-assistant /><x-unified-training-switch-links />');

        $this->assertStringNotContainsString('Training account', $html);
        $this->assertStringNotContainsString('switch-account', $html);
        $this->assertFalse(TrainingSwitch::for($user, 9999)->isTraining());
    }

    public function test_mounting_both_components_draws_one_banner(): void
    {
        $html = $this->page(
            $this->person($this->main, $this->training),
            $this->training,
            '<x-unified-training-banner class="app-strip" /><main>page</main><x-unified-assistant />',
        );

        $this->assertSame(1, substr_count($html, self::BANNER));
        $this->assertStringContainsString('app-strip', $html);
        $this->assertStringNotContainsString('class="unified-training-banner unified-training-banner--top"', $html);
        $this->assertStringContainsString('--unified-training-banner-height', $html);
        $this->assertStringContainsString('Switch to Live', $html);
    }

    public function test_menu_links_switch_to_training_from_the_main_agency(): void
    {
        $user = $this->person($this->main, $this->training);

        $html = $this->page($user, $this->main, '<x-unified-training-switch-links class="menu-item" />');

        $this->assertStringContainsString('<a href="https://sso.test/switch-account?to=350&amp;app=testapp" data-unified-training-switch="" class="menu-item">Switch to Training</a>', $html);

        $this->assertSame([
            'is_training' => false,
            'banner' => null,
            'live' => null,
            'links' => [['label' => 'Switch to Training', 'url' => 'https://sso.test/switch-account?to=350&app=testapp']],
        ], TrainingSwitch::for($user, $this->main)->toArray());
    }

    public function test_menu_links_switch_to_live_from_the_training_account(): void
    {
        $user = $this->person($this->main, $this->training);

        $this->assertSame([
            'is_training' => true,
            'banner' => self::BANNER,
            'live' => ['name' => 'Advantage Care EMS', 'url' => 'https://sso.test/switch-account?to=216&app=testapp'],
            'links' => [['label' => 'Switch to Live', 'url' => 'https://sso.test/switch-account?to=216&app=testapp']],
        ], TrainingSwitch::for($user, $this->training)->toArray());

        $html = $this->page($user, $this->training, '<x-unified-training-switch-links />');
        $this->assertStringContainsString('>Switch to Live</a>', $html);
    }

    public function test_only_people_in_both_accounts_get_links(): void
    {
        $onlyMain = $this->person($this->main);
        $this->assertSame([], TrainingSwitch::for($onlyMain, $this->main)->links());
        $this->assertSame('', trim($this->page($onlyMain, $this->main, '<x-unified-training-switch-links />')));

        $onlyTraining = User::create(['name' => 'Sam', 'email' => 'sam@example.test', 'sso_id' => '7002']);
        $this->member($onlyTraining->id, $this->training);
        $this->assertSame([], TrainingSwitch::for($onlyTraining, $this->training)->links());
        $this->assertTrue(TrainingSwitch::for($onlyTraining, $this->training)->isTraining());
    }

    public function test_more_than_one_training_account_names_each(): void
    {
        $second = $this->agency(351, trainingFor: 216, name: 'Advantage Care Academy');
        $user = $this->person($this->main, $this->training, $second);

        $this->assertSame(
            ['Switch to Advantage Care Academy', 'Switch to Advantage Care Training'],
            array_column(TrainingSwitch::for($user, $this->main)->links(), 'label'),
        );
    }

    public function test_signed_out_pages_show_nothing(): void
    {
        $this->assertSame('', trim(Blade::render('<x-unified-assistant /><x-unified-training-switch-links />')));
    }

    public function test_an_app_without_any_training_account_runs_no_query_for_the_menu(): void
    {
        DB::table('companies')->update(['training_for_sso_company_id' => null]);
        $user = $this->person($this->main);
        TrainingSwitch::for($user, $this->main);

        DB::enableQueryLog();
        DB::flushQueryLog();
        TrainingSwitch::for($user, $this->main);

        $this->assertSame([], DB::getQueryLog());
    }
}
