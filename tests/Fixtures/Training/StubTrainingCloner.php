<?php

namespace Unified\SsoClient\Tests\Fixtures\Training;

use Illuminate\Support\Str;
use Unified\SsoClient\Training\Clone\CloneContext;
use Unified\SsoClient\Training\Clone\ClonePlan;
use Unified\SsoClient\Training\Clone\CloneTable;
use Unified\SsoClient\Training\Contracts\TrainingCloner;

/** A small app's allow list: stations and their phones, units, templates; charts never. */
class StubTrainingCloner implements TrainingCloner
{
    public function plan(): ClonePlan
    {
        return ClonePlan::make()
            ->skip('divisions', 'A list SSO owns: SSO copies it, the mirror brings it here.')
            ->copy('stations', fn (CloneTable $t) => $t
                ->columns(['name', 'number'])
                ->remapMirrored('division_id', 'divisions', 'sso_division_id', 'divisions', CloneTable::NULL)
                ->where(fn ($q) => $q->where('active', true))
                ->set('active', true))
            ->copy('station_phones', fn (CloneTable $t) => $t
                ->childOf('station_id', 'stations')
                ->columns(['phone']))
            ->copy('station_notes', fn (CloneTable $t) => $t
                ->childOf('station_id', 'stations')
                ->columns(['note']))
            ->copy('units', fn (CloneTable $t) => $t
                ->columns(['name'])
                ->remap('station_id', 'stations')
                ->transform('settings', function (mixed $value, CloneContext $context): mixed {
                    $settings = json_decode((string) $value, true) ?: [];
                    $settings['home_station_id'] = $context->copyOf('stations', $settings['home_station_id'] ?? null);

                    return json_encode($settings);
                }))
            ->copy('templates', fn (CloneTable $t) => $t
                ->key('uuid', fn (): string => (string) Str::uuid())
                ->columns(['title']))
            ->skip('incidents', 'Patient charts are live patient data and are never copied.');
    }
}
