<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

/** Temporary plugin tree for gate tests: main file with a header and required files. */
final class PluginTree
{
	public readonly string $root;

	public function __construct(string $slug = 'plathix')
	{
		$this->root = sys_get_temp_dir() . '/plx-tree-' . bin2hex(random_bytes(6));
		mkdir($this->root . '/src', 0777, true);
		mkdir($this->root . '/tests', 0777, true);
		file_put_contents($this->root . '/' . $slug . '.php', "<?php\n/*\n * Plugin Name: Test\n */\n");
		file_put_contents($this->root . '/uninstall.php', "<?php\n");
		mkdir($this->root . '/bin', 0777, true);
		file_put_contents($this->root . '/bin/product-profile.json', (string) json_encode([
			'keys_owner_file'   => $slug === 'plathix' ? 'src/Infrastructure/Keys.php' : '',
			// version_constant: read by the published core-bin until it reads version_place.
			'version_constant'  => $slug === 'plathix' ? 'PLATHIX_VERSION' : 'PLATHIX_PRO_VERSION',
			'version_place'     => [
				'file'     => 'includes/bootstrap.php',
				'template' => "define('" . ( $slug === 'plathix' ? 'PLATHIX_VERSION' : 'PLATHIX_PRO_VERSION' ) . "', '{version}');",
			],
			'readme_stable_tag' => $slug === 'plathix',
		]));
	}

	/** Moves the profile's version place (a product that keeps its version elsewhere, e.g. in a class constant). */
	public function placeVersion(mixed $place): void
	{
		$file    = $this->root . '/bin/product-profile.json';
		$profile = (array) json_decode((string) file_get_contents($file), true);
		$profile['version_place'] = $place;
		file_put_contents($file, (string) json_encode($profile));
	}

	public function put(string $rel, string $content): void
	{
		$path = $this->root . '/' . $rel;
		if (! is_dir(dirname($path))) {
			mkdir(dirname($path), 0777, true);
		}
		file_put_contents($path, $content);
	}

	/** Makes the tree a git repository with every file in it tracked — what a scanner of the repository's files reads. */
	public function track(): void
	{
		\Plathix\DevBin\Support\Process::run([ 'git', '-C', $this->root, 'init', '-q' ]);
		\Plathix\DevBin\Support\Process::run([ 'git', '-C', $this->root, 'add', '-A' ]);
	}

	public function remove(): void
	{
		TempTree::remove($this->root);
	}
}
