<?php
/**
 * Tests for the seam check command: usage error, clean tree, defects, excluded directories.
 *
 * @package Plathix\DevBin
 */

declare(strict_types=1);

namespace Plathix\DevBin\Tests\InternalRefSeam;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\InternalRefSeam\Command;

final class CommandTest extends TestCase {

	/** The tag is assembled from parts so that this repository never contains it as text. */
	private const TAG = '@internal' . '-ref(x)';

	private string $root = '';

	protected function setUp(): void {
		$this->root = sys_get_temp_dir() . '/core-tests-seam-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->root, 0777, true );
		// The check runs from the product root and reads its tag-stripping rules; the real rules of core-bin stand in for them.
		$this->write( 'bin/publish-strip-rules.json', (string) file_get_contents( dirname( \Plathix\DevBin\Support\CoreBin::script( 'strip-comments' ), 2 ) . '/bin/publish-strip-rules.json' ) );
	}

	protected function tearDown(): void {
		$this->remove( $this->root );
	}

	public function test_no_paths_is_a_usage_error(): void {
		list( $code, , $stderr ) = $this->run_command( array() );

		$this->assertSame( 2, $code );
		$this->assertStringContainsString( 'Usage: check-internal-ref-seam', $stderr );
	}

	public function test_without_the_product_rules_the_check_refuses(): void {
		$this->write( 'src/a.php', "<?php\n// see the docs, " . self::TAG . "\n" );
		unlink( $this->root . '/bin/publish-strip-rules.json' );

		list( $code, $stdout, $stderr ) = $this->run_command( array( $this->root . '/src' ) );

		$this->assertSame( 2, $code );
		$this->assertSame( '', $stdout );
		$this->assertStringContainsString( 'tag-stripping rules not found', $stderr );
	}

	public function test_clean_tree_exits_zero_and_counts_the_tag_lines(): void {
		$this->write( 'src/a.php', "<?php\n// Whole sentence. " . self::TAG . "\n" );

		list( $code, $stdout, $stderr ) = $this->run_command( array( $this->root . '/src' ) );

		$this->assertSame( 0, $code );
		$this->assertSame( '', $stdout );
		$this->assertStringContainsString( 'lines with the tag:   1', $stderr );
		$this->assertStringContainsString( 'need fixing:       0', $stderr );
		$this->assertStringContainsString( 'already intact:    1', $stderr );
	}

	public function test_a_ragged_comment_exits_one_with_file_line_class_and_text(): void {
		$this->write( 'src/a.php', "<?php\n\n// see the docs, " . self::TAG . "\n" );

		list( $code, $stdout, $stderr ) = $this->run_command( array( $this->root . '/src' ) );

		$this->assertSame( 1, $code );
		$this->assertSame( $this->root . "/src/a.php:3\tdangling-punctuation\t// see the docs,\n", $stdout );
		$this->assertStringContainsString( '  dangling-punctuation: 1', $stderr );
		$this->assertStringContainsString( 'need fixing:       1', $stderr );
	}

	public function test_a_single_file_path_is_scanned_when_it_is_php(): void {
		$file = $this->write( 'one.php', "<?php\n// " . self::TAG . "\n" );
		$text = $this->write( 'two.txt', "// " . self::TAG . "\n" );

		list( $code ) = $this->run_command( array( $file, $text ) );

		$this->assertSame( 1, $code );
	}

	public function test_excluded_directories_are_not_scanned(): void {
		$this->write( 'src/vendor/a.php', "<?php\n// " . self::TAG . "\n" );
		$this->write( 'src/PhpstanRules/b.php', "<?php\n// " . self::TAG . "\n" );
		$this->write( 'src/__tests__/c.php', "<?php\n// " . self::TAG . "\n" );

		list( $code, , $stderr ) = $this->run_command( array( $this->root . '/src' ) );

		$this->assertSame( 0, $code );
		$this->assertStringContainsString( 'lines with the tag:   0', $stderr );
	}

	public function test_classes_are_listed_by_descending_count(): void {
		$this->write(
			'src/a.php',
			"<?php\n// a, " . self::TAG . "\n// b, " . self::TAG . "\n// c " . self::TAG . ".\n"
		);

		list( , , $stderr ) = $this->run_command( array( $this->root . '/src' ) );

		$this->assertLessThan(
			strpos( $stderr, 'double-mark: 1' ),
			strpos( $stderr, 'dangling-punctuation: 2' )
		);
	}

	public function test_invalid_utf8_files_are_skipped_not_fatal(): void {
		$this->write( 'src/bad.php', "<?php\n// \xff\xfe " . self::TAG . "\n" );

		list( $code ) = $this->run_command( array( $this->root . '/src' ) );

		$this->assertSame( 0, $code );
	}

	/**
	 * @param list<string> $paths
	 * @return array{0: int, 1: string, 2: string}
	 */
	private function run_command( array $paths ): array {
		$stdout = fopen( 'php://memory', 'w+' );
		$stderr = fopen( 'php://memory', 'w+' );
		$this->assertIsResource( $stdout );
		$this->assertIsResource( $stderr );

		$cwd = (string) getcwd();
		chdir( $this->root );
		try {
			$code = ( new Command() )->run( $paths, $stdout, $stderr );
		} finally {
			chdir( $cwd );
		}

		rewind( $stdout );
		rewind( $stderr );

		return array( $code, (string) stream_get_contents( $stdout ), (string) stream_get_contents( $stderr ) );
	}

	private function write( string $relative, string $content ): string {
		$path = $this->root . '/' . $relative;
		if ( ! is_dir( dirname( $path ) ) ) {
			mkdir( dirname( $path ), 0777, true );
		}
		file_put_contents( $path, $content );

		return $path;
	}

	private function remove( string $path ): void {
		if ( is_dir( $path ) ) {
			foreach ( (array) scandir( $path ) as $entry ) {
				if ( '.' !== $entry && '..' !== $entry ) {
					$this->remove( $path . '/' . $entry );
				}
			}
			rmdir( $path );
			return;
		}
		if ( is_file( $path ) ) {
			unlink( $path );
		}
	}
}
