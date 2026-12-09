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
use Plathix\DevBin\InternalRefSeam\StripRules;

final class SeamClassifierTest extends TestCase {

	/** The tag is assembled from parts so that this repository never contains it as text. */
	private const TAG = '@internal' . '-ref(x)';

	/**
	 * @return array<string, array{0: string, 1: string|null}>
	 */
	public static function lines(): array {
		return array(
			'tag at the end of a whole sentence'     => array( '// Whole sentence. ' . self::TAG . '', null ),
			'comma after the tag is absorbed'        => array( '// a, ' . self::TAG . ', b', null ),
			'ellipsis is not a trace of the cut'     => array( '// call($a, ...) ' . self::TAG . '', null ),
			'double colon operator is not flagged'   => array( '// Activator::run() ' . self::TAG . '', null ),
			'nothing left of the comment'            => array( '// ' . self::TAG . '', SeamClassifier::EMPTY_COMMENT ),
			'asterisk comment with nothing left'     => array( ' * ' . self::TAG . '', SeamClassifier::EMPTY_COMMENT ),
			'comma left hanging'                     => array( '// see the docs, ' . self::TAG . '', SeamClassifier::DANGLING_PUNCT ),
			'colon left hanging before comment end'  => array( '/* note: ' . self::TAG . ' */', SeamClassifier::DANGLING_PUNCT ),
			'full stop detached from its word'       => array( '// text ' . self::TAG . '.', SeamClassifier::DOUBLE_PUNCT ),
			'two full stops in a row'                => array( '// text.' . self::TAG . '.', SeamClassifier::DOUBLE_PUNCT ),
			'lowercase sentence glued after a stop'  => array( '// First sentence. ' . self::TAG . ' then more', SeamClassifier::LOWERCASE_AFTER ),
			'lowercase at the start of the comment'  => array( '// ' . self::TAG . ' then more', SeamClassifier::LOWERCASE_AFTER ),
			'capital after the tag is whole'         => array( '// First sentence. ' . self::TAG . ' Then more', null ),
		);
	}

	#[DataProvider( 'lines' )]
	public function test_classification( string $line, ?string $expected_class ): void {
		$result = self::classifier()->classify( $line );

		if ( null === $expected_class ) {
			$this->assertNull( $result );
			return;
		}

		$this->assertNotNull( $result );
		$this->assertSame( $expected_class, $result[0] );
	}

	public function test_result_text_is_the_line_after_the_cut(): void {
		$result = self::classifier()->classify( '// see the docs, ' . self::TAG . '' );

		$this->assertSame( array( SeamClassifier::DANGLING_PUNCT, '// see the docs,' ), $result );
	}

	public function test_cyrillic_lowercase_after_the_seam_is_detected(): void {
		$result = self::classifier()->classify( '// First sentence. ' . self::TAG . ' continuation' );

		$this->assertNotNull( $result );
		$this->assertSame( SeamClassifier::LOWERCASE_AFTER, $result[0] );
	}

	public function test_the_tag_is_cut_by_the_wrapper_of_core_bin_not_by_a_copy(): void {
		// Real rules (core-bin publishes itself with them) absorb the comma after the tag; a wrapper without that part leaves it hanging. If the classifier kept its
		// own pattern again, both lines would classify the same.
		$line = '// a, ' . self::TAG . ', b';
		$own  = new SeamClassifier( StripRules::compile( '@internal' . '-ref\\([^()]*\\)' ) );

		$this->assertNull( self::classifier()->classify( $line ) );
		$this->assertSame( SeamClassifier::DOUBLE_PUNCT, $own->classify( $line )[0] ?? null );
	}

	private static function classifier(): SeamClassifier {
		return new SeamClassifier( StripRules::wrapperPattern( dirname( \Plathix\DevBin\Support\CoreBin::script( 'strip-comments' ), 2 ) ) );
	}
}
