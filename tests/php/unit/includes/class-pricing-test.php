<?php
/**
 * @package TwentyOnePress\Sigma\Tests
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Tests\Unit;

use TwentyOnePress\Sigma\Pricing;
use TwentyOnePress\Sigma\Tests\Support\Source;
use TwentyOnePress\Sigma\Tests\Support\Unit_Test_Case;

/**
 * @covers \TwentyOnePress\Sigma\Pricing
 */
final class Pricing_Test extends Unit_Test_Case {

	protected function set_up(): void {
		parent::set_up();
		Source::load( 'includes/class-pricing.php' );
	}

	public function test_a_warm_haiku_question(): void {
		$cost = Pricing::cost(
			'claude-haiku-5-5',
			array(
				'input'      => 22000,
				'cache_read' => 3400,
				'output'     => 400,
			)
		);
		$this->assertEqualsWithDelta( 0.002434, $cost, 0.000001, '22k in at $0.10, 3.4k cache read at $0.01, 400 out at $0.50 per million' );
	}

	public function test_haiku_bills_five_times_past_100k_prompt_tokens(): void {
		$under = Pricing::cost( 'claude-haiku-5-5', array( 'cache_read' => 99000 ) );
		$over  = Pricing::cost( 'claude-haiku-5-5', array( 'cache_read' => 101000 ) );
		$this->assertEqualsWithDelta( $under / 99000 * 101000 * 5, $over, 0.0000001 );
	}

	public function test_every_model_in_settings_has_a_price(): void {
		\TwentyOnePress\Sigma\Tests\Support\Source::load( 'includes/class-settings.php' );
		foreach ( \TwentyOnePress\Sigma\Settings::models() as $provider => $list ) {
			foreach ( $list as $m ) {
				$this->assertArrayHasKey( $m['id'], Pricing::table(), "{$provider} {$m['id']} is priced" );
			}
		}
	}

	public function test_claude_fable_5_2_is_priced_as_its_page_says(): void {
		$this->assertSame(
			array(
				'input'       => 8.00,
				'cache_write' => 10.00,
				'cache_read'  => 0.20,
				'output'      => 40.00,
			),
			Pricing::table()['claude-fable-5-2'],
			'platform.claude.com pricing, 2026-12-11: 5 min write 1.25x, read 0.025x'
		);
	}

	public function test_an_unknown_model_is_priced_as_the_dearest_known_one(): void {
		$this->assertSame( max( array_column( Pricing::table(), 'output' ) ), Pricing::for_model( 'claude-new-model' )['output'], 'a new model can never slip under the cap' );
		$this->assertSame( 40.0, Pricing::for_model( 'claude-new-model' )['output'], 'GPT-6.2 Astra, the dearest listed model' );
	}

	public function test_an_unknown_model_of_a_compatible_provider_costs_nothing_as_an_estimate(): void {
		$usage = array(
			'input'  => 1000,
			'output' => 100,
		);
		$this->assertSame( 0.0, Pricing::cost( 'meta/llama-4', $usage, true ), '§21.5: no price, $0, marked estimated by the caller' );
		$this->assertFalse( Pricing::known( 'meta/llama-4' ) );
		$this->assertGreaterThan( 0.0, Pricing::cost( 'meta/llama-4', $usage ), 'a native provider keeps the dearest price' );
		$this->assertSame( Pricing::cost( 'gpt-6-luna', $usage ), Pricing::cost( 'gpt-6-luna', $usage, true ), 'a known model keeps its price' );
	}

	public function test_google_models_are_priced(): void {
		$this->assertEqualsWithDelta( 0.30 + 2.50, Pricing::cost( 'gemini-3.5-flash-lite', array( 'input' => 1000000, 'output' => 1000000 ) ), 0.000001 );
	}
}
