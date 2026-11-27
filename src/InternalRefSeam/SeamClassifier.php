<?php
/**
 * Classifies what is left of a comment line after an internal reference tag is removed.
 *
 * @package Plathix\DevBin
 */

declare(strict_types=1);

namespace Plathix\DevBin\InternalRefSeam;

/**
 * Four shapes of a ragged comment are reported; everything else is considered whole.
 */
final class SeamClassifier {

	public const EMPTY_COMMENT     = 'пустой-комментарий';
	public const DANGLING_PUNCT    = 'висячая-пунктуация';
	public const DOUBLE_PUNCT      = 'двойной-знак';
	public const LOWERCASE_AFTER   = 'строчная-после-шва';
	public const TAG_PATTERN       = '/@internal' . '-ref\([^()]*\)[:,;]?[ \t]?/u';

	/**
	 * Returns [class, text left after the cut] or null when the cut leaves a whole sentence.
	 *
	 * @return array{0: string, 1: string}|null
	 */
	public function classify( string $line ): ?array {
		$out  = self::rtrim( (string) preg_replace( self::TAG_PATTERN, '', $line ) );
		$body = self::trim( ltrim( ltrim( self::trim( $out ), '*' ), '/' ) );

		if ( '' === $body || '*' === $body || '*/' === $body ) {
			return array( self::EMPTY_COMMENT, self::trim( $out ) );
		}

		if ( 1 === preg_match( '/[,;:]\s*(\*\/)?$/u', $out ) ) {
			return array( self::DANGLING_PUNCT, self::trim( $out ) );
		}

		// Two marks in a row, or a mark detached from its word by a space. Three dots (an ellipsis) and
		// the double colon operator are not a trace of the cut and are deliberately not matched.
		if ( 1 === preg_match( '/(,\s*,|(?<!\.)\.\s*\.(?!\.)|;\s*;)/u', $out ) || 1 === preg_match( '/\S\s+[.,;:]\s*(\*\/)?$/u', $out ) ) {
			return array( self::DOUBLE_PUNCT, self::trim( $out ) );
		}

		if ( 1 === preg_match( self::TAG_PATTERN, $line, $match, PREG_OFFSET_CAPTURE ) ) {
			$offset = (int) $match[0][1];
			$length = strlen( $match[0][0] );
			$left   = self::trim( ltrim( ltrim( self::rtrim( substr( $line, 0, $offset ) ), '*' ), '/' ) );
			$right  = self::ltrim( substr( $line, $offset + $length ) );
			if ( '' !== $right && 1 === preg_match( '/^\p{Ll}/u', $right ) ) {
				$last = '' === $left ? '' : mb_substr( $left, -1 );
				if ( '' === $left || '.' === $last || '!' === $last || '?' === $last ) {
					return array( self::LOWERCASE_AFTER, self::trim( $out ) );
				}
			}
		}

		return null;
	}

	/**
	 * Unicode-aware whitespace trimming (the built-in functions only know ASCII whitespace).
	 */
	private static function trim( string $text ): string {
		return (string) preg_replace( '/^\s+|\s+$/u', '', $text );
	}

	private static function rtrim( string $text ): string {
		return (string) preg_replace( '/\s+$/u', '', $text );
	}

	private static function ltrim( string $text ): string {
		return (string) preg_replace( '/^\s+/u', '', $text );
	}
}
