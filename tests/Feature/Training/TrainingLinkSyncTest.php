<?php

declare(strict_types=1);

namespace Unified\SsoClient\Tests\Feature\Training;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Unified\SsoClient\SsoUserSynchronizer;
use Unified\SsoClient\Tests\Stubs\Models\TrainingAwareCompany;
use Unified\SsoClient\Training\TrainingAccounts;

/**
 * SSO says which main agency a training account is for: `/api/user`
 * `companies[].training_for_company_id` at sign-in, and the same key on every
 * webhook company block. A missing key leaves the stored link alone; an
 * explicit null clears it.
 */
class TrainingLinkSyncTest extends TrainingTestCase
{
    /**
     * @param  array<string, mixed>  $company
     */
    private function signIn(array $company): void
    {
        app(SsoUserSynchronizer::class)->synchronize([
            'user' => ['id' => '900', 'email' => 'pat900@example.test', 'displayName' => 'Pat Medic'],
            'companies' => [$company + ['roles' => ['User']]],
            'staffRoles' => [],
        ]);
    }

    public function test_the_migration_adds_a_nullable_column(): void
    {
        $this->agency(350);

        $this->assertTrue(Schema::hasColumn('companies', TrainingAccounts::COLUMN));
        $this->assertNull($this->linkOf(350));
    }

    public function test_sign_in_sets_and_clears_the_link(): void
    {
        $this->agency(350);

        $this->signIn(['id' => 350, 'name' => 'Agency 350', 'training_for_company_id' => 216, 'training_company_ids' => []]);
        $this->assertSame('216', $this->linkOf(350));

        $this->signIn(['id' => 350, 'name' => 'Agency 350']);
        $this->assertSame('216', $this->linkOf(350), 'A missing key leaves the link alone.');

        $this->signIn(['id' => 350, 'name' => 'Agency 350', 'training_for_company_id' => null]);
        $this->assertNull($this->linkOf(350), 'An explicit null clears it.');
    }

    public function test_a_company_created_at_sign_in_gets_its_link(): void
    {
        $this->signIn(['id' => 287, 'name' => 'Agency 287', 'training_for_company_id' => 227]);

        $this->assertSame('227', $this->linkOf(287));
    }

    public function test_company_updated_sets_and_clears_the_link(): void
    {
        $this->agency(350);

        $this->postWebhook('company.updated', ['company' => ['id' => 350, 'name' => 'Agency 350', 'training_for_company_id' => 216]])->assertOk();
        $this->assertSame('216', $this->linkOf(350));

        $this->postWebhook('company.updated', ['company' => ['id' => 350, 'name' => 'Agency 350']])->assertOk();
        $this->assertSame('216', $this->linkOf(350));

        $this->postWebhook('company.updated', ['company' => ['id' => 350, 'name' => 'Agency 350', 'training_for_company_id' => null]])->assertOk();
        $this->assertNull($this->linkOf(350));
    }

    public function test_a_user_event_carries_the_link_of_each_company(): void
    {
        $this->agency(216);
        $this->agency(350);

        $this->postWebhook('user.updated', [
            'user' => ['id' => 900, 'email' => 'pat900@example.test', 'first_name' => 'Pat', 'last_name' => 'Medic'],
            'companies' => [
                ['id' => 216, 'name' => 'Agency 216', 'training_for_company_id' => null, 'training_company_ids' => [350], 'roles' => ['User']],
                ['id' => 350, 'name' => 'Agency 350', 'training_for_company_id' => 216, 'training_company_ids' => [], 'roles' => ['User']],
            ],
        ])->assertOk();

        $this->assertNull($this->linkOf(216));
        $this->assertSame('216', $this->linkOf(350));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function valuesLeftAlone(): array
    {
        return [
            'not a number' => ['abc'],
            'a list' => [[216]],
            'a boolean' => [true],
        ];
    }

    #[DataProvider('valuesLeftAlone')]
    public function test_a_value_sso_does_not_send_leaves_the_link_alone(mixed $value): void
    {
        $this->agency(350, trainingFor: 216);

        $this->postWebhook('company.updated', ['company' => ['id' => 350, 'training_for_company_id' => $value]])->assertOk();

        $this->assertSame('216', $this->linkOf(350));
    }

    public function test_the_company_helper_follows_the_link(): void
    {
        $live = TrainingAwareCompany::query()->findOrFail($this->agency(216));
        $training = TrainingAwareCompany::query()->findOrFail($this->agency(350, trainingFor: 216));

        $this->assertFalse($live->isTraining());
        $this->assertTrue($training->isTraining());
        $this->assertSame('216', $training->trainingForSsoCompanyId());
        $this->assertSame([$training->id], TrainingAwareCompany::query()->training()->pluck('id')->all());
        $this->assertSame([$live->id], TrainingAwareCompany::query()->notTraining()->pluck('id')->all());
        $this->assertTrue(TrainingAccounts::isTraining($training->id));
        $this->assertTrue(TrainingAccounts::isTrainingSsoCompany(350));
        $this->assertFalse(TrainingAccounts::isTrainingSsoCompany(216));
    }

    public function test_the_answer_follows_sso_within_one_company_event(): void
    {
        $id = $this->agency(350);
        $this->assertFalse(TrainingAccounts::isTraining($id));

        $this->postWebhook('company.updated', ['company' => ['id' => 350, 'training_for_company_id' => 216]])->assertOk();
        $this->assertTrue(TrainingAccounts::isTraining($id));

        $this->postWebhook('company.updated', ['company' => ['id' => 350, 'training_for_company_id' => null]])->assertOk();
        $this->assertFalse(TrainingAccounts::isTraining($id));
    }

    public function test_the_current_session_company_answers_too(): void
    {
        $id = $this->agency(350, trainingFor: 216);

        $this->withSession(['selected_company_id' => $id])->get('/__probe');

        $this->assertTrue(TrainingAccounts::currentIsTraining());
    }

    public function test_an_app_without_the_column_is_untouched(): void
    {
        Schema::table('companies', function (Blueprint $table): void {
            $table->dropIndex(['training_for_sso_company_id']);
            $table->dropColumn(TrainingAccounts::COLUMN);
        });
        TrainingAccounts::flushSchemaCache();

        $live = TrainingAwareCompany::query()->create(['name' => 'Agency 216', 'sso_company_id' => '216']);

        $this->signIn(['id' => 216, 'name' => 'Agency 216', 'training_for_company_id' => 1]);
        $this->postWebhook('company.updated', ['company' => ['id' => 216, 'training_for_company_id' => 1]])->assertOk();

        $this->assertFalse($live->isTraining());
        $this->assertSame([], TrainingAwareCompany::query()->training()->pluck('id')->all());
    }

    protected function defineRoutes($router): void
    {
        $router->middleware('web')->get('/__probe', fn () => 'ok');
    }
}
