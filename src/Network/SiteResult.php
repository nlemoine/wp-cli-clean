<?php

namespace n5s\WpCliClean\Network;

/**
 * What a subcommand of `wp clean` did on one site of the network
 */
final readonly class SiteResult {

	/**
	 * @param list<array<string, int|float|string|null>> $rows The rows the subcommand printed, with the site first. Null is what a site could not tell.
	 * @param int $return_code What its process returned: 0 when all went well.
	 */
	public function __construct(
		public array $rows,
		public int $return_code,
	) {
	}

	/**
	 * Whether none of the tasks had anything it could do on the site
	 */
	public function had_nothing_to_do(): bool {
		return SiteRunner::NOTHING_TO_DO === $this->return_code;
	}

	/**
	 * Whether something went wrong on the site
	 */
	public function has_failed(): bool {
		return 0 !== $this->return_code && ! $this->had_nothing_to_do();
	}
}
