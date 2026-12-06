<?php

declare(strict_types=1);

namespace Plathix\DevBin\I18nCatalog;

/** Translation settings of the repository from `bin/build-i18n.config.json` (the single owner of the domain and the locale list). */
final class Config
{
	/**
	 * @param list<string> $locales
	 */
	private function __construct(public readonly string $textDomain, public readonly array $locales)
	{
	}

	/**
	 * @throws \RuntimeException there is no config or it lacks the required keys
	 */
	public static function load(string $root): self
	{
		$file = rtrim($root, '/') . '/bin/build-i18n.config.json';
		if (! is_file($file)) {
			throw new \RuntimeException('bin/build-i18n.config.json is missing in ' . $root);
		}
		$data    = json_decode((string) file_get_contents($file), true);
		$domain  = is_array($data) ? ( $data['text_domain'] ?? null ) : null;
		$locales = is_array($data) ? ( $data['locales'] ?? null ) : null;
		if (! is_string($domain) || $domain === '' || ! is_array($locales) || $locales === []) {
			throw new \RuntimeException($file . ' has no text_domain or locales');
		}
		return new self($domain, array_values(array_map('strval', $locales)));
	}
}
