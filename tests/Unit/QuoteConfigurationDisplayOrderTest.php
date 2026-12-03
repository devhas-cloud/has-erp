<?php

namespace Tests\Unit;

use App\Models\Division;
use App\Models\QuoteConfiguration;
use Tests\TestCase;

class QuoteConfigurationDisplayOrderTest extends TestCase
{
    public function test_configurations_sorted_water_ih_gas_enviro_ims_then_others(): void
    {
        $make = function (int $id, string $division) {
            $c = new QuoteConfiguration();
            $c->id = $id;
            $c->setRelation('division', new Division(['division_name' => $division]));

            return $c;
        };

        $sorted = QuoteConfiguration::sortForDisplay(collect([
            $make(1, 'IMS'), $make(2, 'PD'), $make(3, 'Enviro'), $make(4, 'Gas'),
            $make(5, 'IH'), $make(6, 'Water'), $make(7, 'Water'),
        ]));

        $this->assertSame([6, 7, 5, 4, 3, 1, 2], $sorted->pluck('id')->all());
    }
}
