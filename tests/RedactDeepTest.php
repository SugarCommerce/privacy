<?php
/**
 * Redact::deep() and Redact::json(): personal details out of a payload, at
 * any depth.
 *
 * @package   SugarCommerce\Privacy
 * @copyright Copyright (c) 2026, ArrayPress Limited
 * @license   GPL-2.0-or-later
 * @since     1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Privacy\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCommerce\Privacy\Redact;

/**
 * Class RedactDeepTest
 *
 * A stored webhook keeps its ids and amounts and loses who the buyer was --
 * and reads, byte for byte where nothing was taken, as the gateway wrote it.
 */
final class RedactDeepTest extends TestCase {

	/* ─── deep() ───────────────────────────────────────────────────────── */

	public function test_a_key_is_replaced_at_any_depth_in_arrays(): void {
		$data = array(
			'id'   => 'evt_1',
			'data' => array( 'object' => array( 'email' => 'ada@example.com', 'amount' => 900 ) ),
		);

		$this->assertSame(
			array(
				'id'   => 'evt_1',
				'data' => array( 'object' => array( 'email' => '[redacted]', 'amount' => 900 ) ),
			),
			Redact::deep( $data, array( 'email' ) )
		);
	}

	/**
	 * A key on the list goes whatever it holds: a whole object, not just
	 * its leaves.
	 */
	public function test_a_whole_object_or_list_under_a_key_is_replaced(): void {
		$data = (object) array(
			'customer_details' => (object) array( 'name' => 'Ada', 'address' => (object) array( 'city' => 'London' ) ),
			'tax_ids'          => array( 'GB123', 'GB456' ),
			'amount'           => 900,
		);

		$this->assertEquals(
			(object) array( 'customer_details' => 'X', 'tax_ids' => 'X', 'amount' => 900 ),
			Redact::deep( $data, array( 'customer_details', 'tax_ids' ), 'X' )
		);
	}

	public function test_each_object_in_a_list_is_walked(): void {
		$data = (object) array(
			'lines' => array(
				(object) array( 'id' => 'li_1', 'name' => 'Ada' ),
				(object) array( 'id' => 'li_2', 'name' => 'Bo' ),
			),
		);

		$this->assertEquals(
			(object) array(
				'lines' => array(
					(object) array( 'id' => 'li_1', 'name' => '[redacted]' ),
					(object) array( 'id' => 'li_2', 'name' => '[redacted]' ),
				),
			),
			Redact::deep( $data, array( 'name' ) )
		);
	}

	/**
	 * "There was none" is not personal, and says more than a mark.
	 */
	public function test_null_stays_null(): void {
		$this->assertSame( array( 'phone' => null, 'email' => '[redacted]' ), Redact::deep( array( 'phone' => null, 'email' => 'a@b.c' ), array( 'phone', 'email' ) ) );
	}

	public function test_keys_match_whatever_their_case(): void {
		$this->assertSame( array( 'Email' => '[redacted]', 'EMAIL' => '[redacted]' ), Redact::deep( array( 'Email' => 'a', 'EMAIL' => 'b' ), array( 'email' ) ) );
		$this->assertSame( array( 'email' => '[redacted]' ), Redact::deep( array( 'email' => 'a' ), array( 'Email' ) ) );
	}

	/**
	 * Exact keys only: `name` is not `customer_name`.
	 */
	public function test_a_key_is_matched_whole(): void {
		$data = array( 'customer_name' => 'Ada', 'name' => 'Ada' );

		$this->assertSame( array( 'customer_name' => 'Ada', 'name' => '[redacted]' ), Redact::deep( $data, array( 'name' ) ) );
	}

	/**
	 * A list's index is not a key: `0` on the list does not take the first
	 * item of every list.
	 */
	public function test_list_indexes_are_not_keys(): void {
		$this->assertSame( array( 'a', 'b' ), Redact::deep( array( 'a', 'b' ), array( '0' ) ) );
	}

	public function test_the_callers_object_is_left_alone(): void {
		$inner = (object) array( 'email' => 'ada@example.com' );
		$data  = (object) array( 'customer' => $inner );

		$out = Redact::deep( $data, array( 'email' ) );

		$this->assertSame( '[redacted]', $out->customer->email );
		$this->assertSame( 'ada@example.com', $inner->email );
		$this->assertSame( $inner, $data->customer );
	}

	/**
	 * Only plain objects are opened; another object is a value.
	 */
	public function test_other_objects_are_values(): void {
		$when = new \DateTimeImmutable( '2026-01-01' );
		$out  = Redact::deep( array( 'at' => $when, 'email' => new \ArrayObject( array( 'x' ) ) ), array( 'email' ) );

		$this->assertSame( $when, $out['at'] );
		$this->assertSame( '[redacted]', $out['email'] );
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public static function scalars(): array {
		return array(
			'string' => array( 'ada@example.com' ),
			'int'    => array( 5 ),
			'null'   => array( null ),
		);
	}

	#[DataProvider( 'scalars' )]
	public function test_a_scalar_comes_back_as_it_is( mixed $value ): void {
		$this->assertSame( $value, Redact::deep( $value, array( 'email' ) ) );
	}

	/* ─── json() ───────────────────────────────────────────────────────── */

	public function test_a_payload_keeps_everything_but_the_keys(): void {
		$json = '{"id":"evt_1","livemode":false,"data":{"object":{"customer_details":{"email":"ada@example.com","name":"Ada"},"amount_total":900,"shipping":null}}}';

		$this->assertSame(
			'{"id":"evt_1","livemode":false,"data":{"object":{"customer_details":"[redacted]","amount_total":900,"shipping":null}}}',
			Redact::json( $json, array( 'customer_details', 'shipping' ) )
		);
	}

	public function test_a_list_of_objects_in_a_payload_is_walked(): void {
		$json = '{"purchase_units":[{"reference_id":"a","payee":{"email_address":"x@y.z"}},{"reference_id":"b","payee":{"email_address":"p@q.r"}}]}';

		$this->assertSame(
			'{"purchase_units":[{"reference_id":"a","payee":{"email_address":"[redacted]"}},{"reference_id":"b","payee":{"email_address":"[redacted]"}}]}',
			Redact::json( $json, array( 'email_address' ) )
		);
	}

	/**
	 * Decoded as an array, `{}` would come back as `[]`.
	 */
	public function test_an_empty_object_stays_an_object(): void {
		$json = '{"metadata":{},"lines":[],"email":"a@b.c"}';

		$this->assertSame( '{"metadata":{},"lines":[],"email":"[redacted]"}', Redact::json( $json, array( 'email' ) ) );
		$this->assertSame( '{}', Redact::json( '{}', array( 'email' ) ) );
	}

	public function test_slashes_unicode_and_fractions_are_written_as_they_came(): void {
		$json = '{"url":"https://example.com/a/b","city":"Zürich","rate":1.0,"name":"Zoë"}';

		$this->assertSame( '{"url":"https://example.com/a/b","city":"Zürich","rate":1.0,"name":"[redacted]"}', Redact::json( $json, array( 'name' ) ) );
	}

	public function test_the_mark_can_be_chosen(): void {
		$this->assertSame( '{"email":"***","phone":null}', Redact::json( '{"email":"a@b.c","phone":null}', array( 'email', 'phone' ), '***' ) );
	}

	public function test_a_top_level_list_is_walked(): void {
		$this->assertSame( '[{"email":"[redacted]"},{"id":2}]', Redact::json( '[{"email":"a@b.c"},{"id":2}]', array( 'email' ) ) );
	}

	/**
	 * An empty key is legal JSON, if not a property PHP will assign.
	 */
	public function test_an_empty_key_is_no_trouble(): void {
		$this->assertSame( '{"":{"email":"[redacted]"}}', Redact::json( '{"":{"email":"a@b.c"}}', array( 'email' ) ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function not_payloads(): array {
		return array(
			'not json'  => array( 'email=ada@example.com' ),
			'truncated' => array( '{"email":"ada@example.com"' ),
			'empty'     => array( '' ),
			'a string'  => array( '"ada@example.com"' ),
			'a number'  => array( '42' ),
			'null'      => array( 'null' ),
		);
	}

	#[DataProvider( 'not_payloads' )]
	public function test_what_is_not_a_json_object_or_list_comes_back_as_it_was( string $text ): void {
		$this->assertSame( $text, Redact::json( $text, array( 'email' ) ) );
	}
}
