<?php
/**
 * The internal reference tag pattern, read from the rules the publication of the product strips the tag with.
 *
 * @package Plathix\DevBin
 */

declare(strict_types=1);

namespace Plathix\DevBin\InternalRefSeam;

/**
 * The only definition of the tag is the `wrapper` of the product's own `bin/publish-strip-rules.json` (the file `publish-snapshot`
 * of core-bin is given with `--strip-rules`): the seam check predicts what the publication leaves of a comment, so it cuts with
 * the same pattern instead of keeping a copy.
 */
final class StripRules {

	public const RULES_FILE = 'bin/publish-strip-rules.json';

	/**
	 * @throws \RuntimeException the rules file unreadable, or the wrapper missing or not a valid pattern
	 */
	public static function wrapperPattern( string $productRoot ): string {
		$file = rtrim( $productRoot, '/' ) . '/' . self::RULES_FILE;
		$json = is_file( $file ) ? file_get_contents( $file ) : false;
		if ( false === $json ) {
			throw new \RuntimeException( 'tag-stripping rules not found: ' . $file );
		}
		$rules = json_decode( $json, true );
		if ( ! is_array( $rules ) || ! is_string( $rules['wrapper'] ?? null ) || '' === $rules['wrapper'] ) {
			throw new \RuntimeException( 'tag-stripping rules: a non-empty string is required for wrapper (' . $file . ')' );
		}

		return self::compile( $rules['wrapper'] );
	}

	/**
	 * @throws \RuntimeException the wrapper does not compile as a PCRE pattern
	 */
	public static function compile( string $wrapper ): string {
		// The build runs the pattern in JS, this check in PCRE. Constructs whose meaning differs between the two (`\s`, `\w`, `\d`,
		// `\b`, `.`, `$`, `^` outside a class, groups with `(?`) are refused: the check would silently predict a different cut.
		if ( 1 === preg_match( '/\\\\[sSwWdDbB]|(?<!\\\\)[.$]|\(\?|(?<![\\\\[])\^/', $wrapper ) ) {
			throw new \RuntimeException( 'tag-stripping rules: wrapper uses a construct that JS and PCRE read differently: ' . $wrapper );
		}
		$pattern = '~' . str_replace( '~', '\~', $wrapper ) . '~u';
		if ( false === @preg_match( $pattern, '' ) ) {
			throw new \RuntimeException( 'tag-stripping rules: wrapper is not a valid pattern: ' . $wrapper );
		}

		return $pattern;
	}
}
