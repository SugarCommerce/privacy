<?php
/**
 * Rows with the columns a person must not be handed taken out.
 *
 * @package   SugarCommerce\Privacy
 * @copyright Copyright (c) 2026, ArrayPress Limited
 * @license   GPL-2.0-or-later
 * @since     1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Privacy;

/**
 * Class Redact
 *
 * An access request is answered with everything held about a person — and
 * the easy mistake is handing it over with `SELECT *`. Some columns in
 * those rows must not leave: a download token is a credential that works
 * for whoever reads the export; a lookup hash means nothing to the person
 * and everything to whoever holds the key; a gift's recipient address is
 * somebody else's personal data.
 *
 * A deny-list per section, applied by name, so the export says plainly what
 * it leaves out and why. Names match whatever their case — SQLite's do, so
 * `Access_Token` is the column `access_token` and must go with it.
 *
 * A deny-list fails open: a credential column added next year is exported
 * until somebody adds it here. For a section whose columns you can name,
 * only() keeps those and nothing else.
 *
 * without(), only() and rows() look at top-level columns only. A column
 * holding JSON is one value to them; deep() and json() go inside, for a
 * stored webhook or API payload whose personal details sit at any depth.
 *
 * @since 1.0.0
 */
final readonly class Redact {

	/**
	 * What deep() and json() put in place of a redacted value.
	 *
	 * @since 1.0.0
	 */
	public const string MARK = '[redacted]';

	/**
	 * How json() writes a payload back: as close as PHP gets to what came
	 * in, so a stored event still reads like the gateway's own. Slashes
	 * and Unicode as they are, and 1.0 still 1.0, not 1.
	 *
	 * @since 1.0.0
	 */
	private const int JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

	/**
	 * A row mapper that drops columns, for array_map().
	 *
	 * @since 1.0.0
	 *
	 * @param string ...$columns Column names, in any case.
	 *
	 * @return \Closure(array<array-key, mixed>): array<array-key, mixed>
	 */
	public static function without( string ...$columns ): \Closure {
		$drop = array_flip( array_map( strtolower( ... ), $columns ) );

		return static fn ( array $row ): array => array_filter(
			$row,
			static fn ( int|string $name ): bool => ! isset( $drop[ strtolower( (string) $name ) ] ),
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * A row mapper that keeps only these columns, for array_map().
	 *
	 * The allow-list form: a column nobody named — one added after the
	 * export was written — stays out.
	 *
	 * @since 1.0.0
	 *
	 * @param string ...$columns Column names, in any case.
	 *
	 * @return \Closure(array<array-key, mixed>): array<array-key, mixed>
	 */
	public static function only( string ...$columns ): \Closure {
		$keep = array_flip( array_map( strtolower( ... ), $columns ) );

		return static fn ( array $row ): array => array_filter(
			$row,
			static fn ( int|string $name ): bool => isset( $keep[ strtolower( (string) $name ) ] ),
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * Rows with columns dropped.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, array<array-key, mixed>> $rows       Rows.
	 * @param string                              ...$columns Column names, in
	 *                                                        any case.
	 *
	 * @return array<int, array<array-key, mixed>>
	 */
	public static function rows( array $rows, string ...$columns ): array {
		return array_map( self::without( ...$columns ), $rows );
	}

	/**
	 * Data with the value of every listed key replaced, at any depth.
	 *
	 * A webhook payload is kept after it is handled -- to stop the same
	 * event twice, to replay it, to see what the gateway said -- and none
	 * of that needs who the buyer was. Their name and address are not in
	 * one column but anywhere in the tree: `customer_details`, a charge's
	 * `billing_details`, each line of a list.
	 *
	 * By key, not by leaf: a key on the list is replaced whatever it holds,
	 * a whole object or list included, which is the case a walk that only
	 * looks at leaves (array_walk_recursive()) misses. Keys match whatever
	 * their case, as the columns do.
	 *
	 * Null stays null: "there was none" is not personal, and says more
	 * than a mark would. Arrays stay arrays and objects stay objects, an
	 * empty one included, so the result encodes as the input did. Only
	 * plain objects (stdClass, as json_decode() makes them) are opened;
	 * any other object is a value, kept as it is or replaced whole. The
	 * input is never changed: objects are copied, not written into.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed              $data An array or stdClass; anything else
	 *                                 comes back as it is.
	 * @param array<int, string> $keys The keys whose values go, in any case.
	 * @param string             $mark What goes in their place.
	 *
	 * @return mixed
	 */
	public static function deep( mixed $data, array $keys, string $mark = self::MARK ): mixed {
		if ( ! is_array( $data ) && ! $data instanceof \stdClass ) {
			return $data;
		}

		return self::walk( $data, self::keyed( $keys ), $mark );
	}

	/**
	 * A JSON payload with the value of every listed key replaced, at any
	 * depth -- deep() on the decoded payload, written back.
	 *
	 * Decoded as objects, so an empty `{}` is still one when it is written
	 * back rather than turning into `[]`.
	 *
	 * What is not a JSON object or array comes back as it was: there is
	 * nothing in it to find by key. That includes JSON nested deeper than
	 * json_decode() reads (512 levels), which no gateway sends. An integer
	 * too big for PHP comes back as json_decode() read it, a float.
	 *
	 * @since 1.0.0
	 *
	 * @param string             $json The payload.
	 * @param array<int, string> $keys The keys whose values go, in any case.
	 * @param string             $mark What goes in their place.
	 *
	 * @return string
	 */
	public static function json( string $json, array $keys, string $mark = self::MARK ): string {
		$data = json_decode( $json );

		if ( ! is_array( $data ) && ! is_object( $data ) ) {
			return $json;
		}

		$redacted = json_encode( self::walk( $data, self::keyed( $keys ), $mark ), self::JSON_FLAGS );

		return false === $redacted ? $json : $redacted;
	}

	/**
	 * One level: replace what is on the list, go down into the rest.
	 *
	 * Built afresh rather than written into, so a caller's object is left
	 * alone and an empty key -- legal in JSON, not as a property to
	 * assign -- is no trouble.
	 *
	 * @since 1.0.0
	 *
	 * @param array<array-key, mixed>|\stdClass $data The data, or part of it.
	 * @param array<string, int>                $keys The keys, folded, as keys.
	 * @param string                            $mark What goes in their place.
	 *
	 * @return array<array-key, mixed>|\stdClass
	 */
	private static function walk( array|\stdClass $data, array $keys, string $mark ): array|\stdClass {
		$out = array();

		foreach ( (array) $data as $key => $value ) {
			// A list's index is never a key on the list.
			if ( is_string( $key ) && isset( $keys[ strtolower( $key ) ] ) ) {
				$value = null === $value ? null : $mark;
			} elseif ( is_array( $value ) || $value instanceof \stdClass ) {
				$value = self::walk( $value, $keys, $mark );
			}

			$out[ $key ] = $value;
		}

		return $data instanceof \stdClass ? (object) $out : $out;
	}

	/**
	 * The keys folded to lower case, as array keys for a lookup.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, string> $keys The keys.
	 *
	 * @return array<string, int>
	 */
	private static function keyed( array $keys ): array {
		return array_flip( array_map( static fn ( mixed $key ): string => strtolower( (string) $key ), $keys ) );
	}
}
