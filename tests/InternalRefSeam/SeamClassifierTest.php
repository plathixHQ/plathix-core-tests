<?php
/**
 * Tests for the seam classifier.
 *
 * @package Plathix\DevBin
 */

declare(strict_types=1);

namespace Plathix\DevBin\Tests\InternalRefSeam;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plathix\DevBin\InternalRefSeam\SeamClassifier;

final class SeamClassifierTest extends TestCase {

	/**
	 * @return array<string, array{0: string, 1: string|null}>
	 */
	public static function lines(): array {
		return array(
			'tag at the end of a whole sentence'     => array( '// Whole sentence. @internal-ref(x)', null ),
			'comma after the tag is absorbed'        => array( '// a, @internal-ref(x), b', null ),
			'ellipsis is not a trace of the cut'     => array( '// call($a, ...) @internal-ref(x)', null ),
			'double colon operator is not flagged'   => array( '// Activator::run() @internal-ref(x)', null ),
			'nothing left of the comment'            => array( '// @internal-ref(x)', SeamClassifier::EMPTY_COMMENT ),
			'asterisk comment with nothing left'     => array( ' * @internal-ref(x)', SeamClassifier::EMPTY_COMMENT ),
			'comma left hanging'                     => array( '// see the docs, @internal-ref(x)', SeamClassifier::DANGLING_PUNCT ),
			'colon left hanging before comment end'  => array( '/* note: @internal-ref(x) */', SeamClassifier::DANGLING_PUNCT ),
			'full stop detached from its word'       => array( '// text @internal-ref(x).', SeamClassifier::DOUBLE_PUNCT ),
			'two full stops in a row'                => array( '// text.@internal-ref(x).', SeamClassifier::DOUBLE_PUNCT ),
			'lowercase sentence glued after a stop'  => array( '// First sentence. @internal-ref(x) then more', SeamClassifier::LOWERCASE_AFTER ),
			'lowercase at the start of the comment'  => array( '// @internal-ref(x) then more', SeamClassifier::LOWERCASE_AFTER ),
			'capital after the tag is whole'         => array( '// First sentence. @internal-ref(x) Then more', null ),
		);
	}

	#[DataProvider( 'lines' )]
	public function test_classification( string $line, ?string $expected_class ): void {
		$result = ( new SeamClassifier() )->classify( $line );

		if ( null === $expected_class ) {
			$this->assertNull( $result );
			return;
		}

		$this->assertNotNull( $result );
		$this->assertSame( $expected_class, $result[0] );
	}

	public function test_result_text_is_the_line_after_the_cut(): void {
		$result = ( new SeamClassifier() )->classify( '// see the docs, @internal-ref(x)' );

		$this->assertSame( array( SeamClassifier::DANGLING_PUNCT, '// see the docs,' ), $result );
	}

	public function test_cyrillic_lowercase_after_the_seam_is_detected(): void {
		$result = ( new SeamClassifier() )->classify( '// Первое предложение. @internal-ref(x) продолжение' );

		$this->assertNotNull( $result );
		$this->assertSame( SeamClassifier::LOWERCASE_AFTER, $result[0] );
	}
}
