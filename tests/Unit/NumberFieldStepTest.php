<?php

namespace MM\Meros\Tests\Unit;

use MM\Meros\App\Components\Fields\Number;
use MM\Meros\Facades\Components\Fields;
use MM\Meros\Testing\FeatureProvider;
use MM\Meros\Testing\TestCase;

require_once dirname(__DIR__) . '/Support/WordPressFunctionDoubles.php';

final class NumberFieldStepTest extends TestCase {
    public function test_a_default_step_is_rendered_and_can_be_overridden_or_removed(): void {
        $provider = new FeatureProvider($this->directory);
        Fields::checkout($provider)->register(NumberWithDefaultStep::class, 'number_with_default_step');

        foreach ([[[], 0.01], [['step' => '0.05'], 0.05], [['step' => ''], null]] as [$props, $expected]) {
            $field = Fields::checkout($provider)->makeFrom('number_with_default_step', $props);

            self::assertSame($expected, $field->toStorageArray()['step']);
            if ($expected === null) {
                self::assertFalse($field->hasAttribute('step'));
            } else {
                self::assertSame($expected, $field->toArray()['attributes']['step']);
            }
        }
    }

    public function test_number_field_rejects_non_positive_steps(): void {
        $provider = new FeatureProvider($this->directory);
        Fields::checkout($provider)->register(Number::class, 'number');

        self::assertFalse(Fields::checkout($provider)->makeFrom('number')->hasAttribute('step'));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid step bound');
        Fields::checkout($provider)->makeFrom('number', ['step' => 0]);
    }
}

class NumberWithDefaultStep extends Number {
    protected function configure(): void {
        parent::configure();
        $this->boundStep = 0.01;
    }
}
