<?php

declare(strict_types=1);

namespace Plathix\DevBin\Support;

/**
 * Where the plugin's version lives: the product profile's `version_place` — `file` (a path from the plugin root) and
 * `template` (the exact text of the line, with one `{version}`). The tools that set or check the version know neither a
 * file nor a form of their own: a product keeps its version in a `define()` of a bootstrap file or in a class constant,
 * and only its profile says which.
 */
final class VersionPlace
{
	private const PLACEHOLDER = '{version}';

	private function __construct(
		public readonly string $file,
		public readonly string $template,
	) {
	}

	/** The place from the profile's `version_place`, or null when the field is missing or malformed. */
	public static function fromProfile(mixed $value): ?self
	{
		if (! is_array($value) || ! is_string($value['file'] ?? null) || ! is_string($value['template'] ?? null)) {
			return null;
		}
		$file     = $value['file'];
		$template = $value['template'];
		$relative = $file !== '' && ! str_starts_with($file, '/') && ! in_array('..', explode('/', $file), true);
		if (! $relative || substr_count($template, self::PLACEHOLDER) !== 1) {
			return null;
		}
		return new self($file, $template);
	}

	/** The line as it must read for $version. */
	public function render(string $version): string
	{
		return str_replace(self::PLACEHOLDER, $version, $this->template);
	}

	/**
	 * A pattern of the line with any version in it: the template is matched literally, `{version}` by $versionPattern
	 * (a regex fragment without delimiters).
	 */
	public function pattern(string $versionPattern): string
	{
		[ $before, $after ] = explode(self::PLACEHOLDER, $this->template, 2);

		return '/' . preg_quote($before, '/') . $versionPattern . preg_quote($after, '/') . '/';
	}

	public function describe(): string
	{
		return "{$this->file} ({$this->template})";
	}
}
