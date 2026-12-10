<?php

namespace MediaWiki\Extension\VersionWatch;

/**
 * A published release of an extension or skin, such as a GitHub release.
 */
class Release {

	/**
	 * @param string $tag Git tag the release was made from, such as "v4.1.1"
	 * @param string $version Version the tag stands for, such as "4.1.1"
	 * @param string $downloadUrl Where to download the release
	 */
	public function __construct(
		public readonly string $tag,
		public readonly string $version,
		public readonly string $downloadUrl,
	) {
	}
}
