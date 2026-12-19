<?php

declare(strict_types=1);

namespace Unified\SsoClient\Tests\Feature\Training;

use Illuminate\Support\Facades\Blade;
use Unified\SsoClient\Training\TrainingBanner;

/** The optional banner apps can mount, and the words DEV-423 reuses. */
class TrainingBannerTest extends TrainingTestCase
{
    public function test_the_words_name_the_main_agency(): void
    {
        $this->agency(216, name: 'Advantage Care EMS');
        $training = $this->agency(350, trainingFor: 216, name: 'Advantage Care Training');

        $this->assertSame(
            'Training account: Advantage Care EMS. Nothing here is a real call, patient or claim.',
            TrainingBanner::text($training),
        );
    }

    public function test_without_the_main_agency_here_the_training_accounts_own_name_is_used(): void
    {
        $training = $this->agency(287, trainingFor: 227, name: "St. John's Training");

        $this->assertSame("Training account: St. John's Training. Nothing here is a real call, patient or claim.", TrainingBanner::text($training));
    }

    public function test_the_component_shows_only_for_a_training_account(): void
    {
        $live = $this->agency(216, name: 'Advantage Care EMS');
        $training = $this->agency(350, trainingFor: 216);

        $html = Blade::render('<x-unified-training-banner :company="$company" class="sticky top-0" />', ['company' => $training]);
        $this->assertStringContainsString('Training account: Advantage Care EMS. Nothing here is a real call, patient or claim.', $html);
        $this->assertStringContainsString('role="status"', $html);
        $this->assertStringContainsString('sticky top-0', $html);
        $this->assertStringNotContainsString('—', $html);

        $this->assertSame('', trim(Blade::render('<x-unified-training-banner :company="$company" />', ['company' => $live])));
        $this->assertSame('', trim(Blade::render('<x-unified-training-banner />')));
    }
}
