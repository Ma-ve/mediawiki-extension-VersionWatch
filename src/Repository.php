<?php

namespace MediaWiki\Extension\VersionWatch;

use LogicException;

/**
 * Where the upstream code of an extension or skin lives.
 */
class Repository {

	public const GERRIT = 'gerrit';
	public const GITHUB = 'github';

	/**
	 * @param string $host One of the class constants
	 * @param string $path Project path, such as "mediawiki/extensions/Echo" on Gerrit
	 *  or "owner/repo" on GitHub
	 * @param string $branch Branch to compare against; "HEAD" means the default branch. For a
	 *  release, the release's tag
	 * @param string|null $fallbackBranch Branch to compare against instead if $branch does not
	 *  exist, for a release branch that nobody chose
	 * @param string|null $missingBranch For a fallback, the branch that does not exist
	 * @param Release|null $release The release this is compared against, instead of a branch
	 */
	public function __construct(
		public readonly string $host,
		public readonly string $path,
		public readonly string $branch,
		public readonly ?string $fallbackBranch = null,
		public readonly ?string $missingBranch = null,
		public readonly ?Release $release = null,
	) {
	}

	/**
	 * The same repository, compared against a release's tag instead of a branch.
	 */
	public function withRelease( Release $release ): self {
		return new self( $this->host, $this->path, $release->tag, null, null, $release );
	}

	/**
	 * The same repository on the fallback branch.
	 */
	public function withFallback(): self {
		if ( $this->fallbackBranch === null ) {
			throw new LogicException( "Repository {$this->path} has no fallback branch" );
		}
		return new self( $this->host, $this->path, $this->fallbackBranch, null, $this->branch );
	}

	/**
	 * The same repository on another branch, keeping the fallback.
	 */
	public function withBranch( string $branch ): self {
		return new self( $this->host, $this->path, $branch, $this->fallbackBranch );
	}

	/**
	 * Whether this follows the repository's default branch rather than a named one.
	 */
	public function isDefaultBranch(): bool {
		return $this->branch === 'HEAD';
	}

	/**
	 * Where to browse the branch in a web browser.
	 */
	public function getWebUrl(): string {
		if ( $this->host === self::GITHUB ) {
			return "https://github.com/{$this->path}" . ( $this->branch === 'HEAD' ? '' : "/tree/{$this->branch}" );
		}
		return "https://gerrit.wikimedia.org/r/plugins/gitiles/{$this->path}/+/refs/heads/{$this->branch}";
	}

	public function getCommitUrl( string $sha ): string {
		return $this->host === self::GITHUB
			? "https://github.com/{$this->path}/commit/$sha"
			: "https://gerrit.wikimedia.org/r/plugins/gitiles/{$this->path}/+/$sha";
	}

	/**
	 * Where to see every commit on the branch that $sha does not have.
	 */
	public function getChangesUrl( string $sha ): string {
		return $this->host === self::GITHUB
			? "https://github.com/{$this->path}/compare/$sha...{$this->branch}"
			: "https://gerrit.wikimedia.org/r/plugins/gitiles/{$this->path}/+log/$sha..{$this->branch}";
	}
}
