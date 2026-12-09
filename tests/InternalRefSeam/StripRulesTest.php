<?php
/**
 * Tests for reading the tag pattern from the product's tag-stripping rules.
 *
 * @package Plathix\DevBin
 */

declare(strict_types=1);

namespace Plathix\DevBin\Tests\InternalRefSeam;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plathix\DevBin\InternalRefSeam\StripRules;

final class StripRulesTest extends TestCase {

	private string $fake = '';

	protected function setUp(): void {
		$this->fake  = sys_get_temp_dir() . '/core-tests-strip-rules-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->fake . '/bin', 0777, true );
	}

	protected function tearDown(): void {
		if ( is_file( $this->fake . '/bin/publish-strip-rules.json' ) ) {
			unlink( $this->fake . '/bin/publish-strip-rules.json' );
		}
		rmdir( $this->fake . '/bin' );
		rmdir( $this->fake );
	}

	public function test_the_pattern_is_the_wrapper_of_the_real_rules(): void {
		$root  = dirname( \Plathix\DevBin\Support\CoreBin::script( 'strip-comments' ), 2 );
		$rules = json_decode( (string) file_get_contents( $root . '/' . StripRules::RULES_FILE ), true );

		$this->assertIsArray( $rules );
		$this->assertSame( '~' . $rules['wrapper'] . '~u', StripRules::wrapperPattern( $root ) );
	}

	public function test_missing_rules_file_is_refused(): void {
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'tag-stripping rules not found' );
		StripRules::wrapperPattern( $this->fake );
	}

	public function test_rules_without_a_wrapper_are_refused(): void {
		file_put_contents( $this->fake . '/bin/publish-strip-rules.json', '{"marker":"PLX-[0-9]+"}' );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'non-empty string is required for wrapper' );
		StripRules::wrapperPattern( $this->fake );
	}

	public function test_a_wrapper_that_does_not_compile_is_refused(): void {
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'not a valid pattern' );
		StripRules::compile( 'tag\\([^()' );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function dialectSensitive(): array {
		return array(
			'whitespace class' => array( 'tag\\s' ),
			'word class'       => array( 'tag\\w+' ),
			'any character'    => array( 'tag.' ),
			'end anchor'       => array( 'tag$' ),
			'start anchor'     => array( '^tag' ),
			'inline flag'      => array( '(?i:tag)' ),
		);
	}

	#[DataProvider( 'dialectSensitive' )]
	public function test_constructs_read_differently_by_js_and_pcre_are_refused( string $wrapper ): void {
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'JS and PCRE read differently' );
		StripRules::compile( $wrapper );
	}

	public function test_escaped_and_class_forms_are_accepted(): void {
		$this->assertSame( '~a\\.b[^x/]~u', StripRules::compile( 'a\\.b[^x/]' ) );
	}
}
