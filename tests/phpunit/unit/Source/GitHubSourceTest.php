<?php

namespace MediaWiki\Extension\VersionWatch\Tests\Unit\Source;

use MediaWiki\Extension\VersionWatch\CheckResult;
use MediaWiki\Extension\VersionWatch\Component;
use MediaWiki\Extension\VersionWatch\Repository;
use MediaWiki\Extension\VersionWatch\Requirements;
use MediaWiki\Extension\VersionWatch\Source\GitHubSource;
use MediaWiki\Extension\VersionWatch\Tests\MockHttpTrait;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\VersionWatch\Source\GitHubSource
 * @covers \MediaWiki\Extension\VersionWatch\Source\GitSource
 */
class GitHubSourceTest extends MediaWikiUnitTestCase {
	use MockHttpTrait;

	private const LOCAL_COMMIT = '0123456789abcdef0123456789abcdef01234567';
	private const HEAD_URL = 'https://api.github.com/repos/example/GTag/commits/HEAD';
	private const COMPARE_URL = 'https://api.github.com/repos/example/GTag/compare/' . self::LOCAL_COMMIT . '...HEAD';
	private const MANIFEST_URL = 'https://raw.githubusercontent.com/example/GTag/HEAD/extension.json';
	private const RELEASE_URL = 'https://api.github.com/repos/example/GTag/releases/latest';

	private const HEAD_RESPONSE = [
		'sha' => 'fedcba9876543210fedcba9876543210fedcba98',
		'commit' => [ 'committer' => [ 'date' => '2026-11-01T12:00:00Z' ] ],
	];

	/**
	 * @param array $responses Responses by URL; the branch's extension.json and the newest
	 *  release default to missing
	 * @param string|null $token
	 * @param string|null $commit Installed commit, or null for an install without git
	 * @param string $branch
	 */
	private function check(
		array $responses,
		?string $token = null,
		?string $commit = self::LOCAL_COMMIT,
		string $branch = 'HEAD'
	): CheckResult {
		$responses += [ self::MANIFEST_URL => [ 'code' => 404 ], self::RELEASE_URL => [ 'code' => 404 ] ];
		$source = new GitHubSource( $this->newHttpRequestFactory( $responses ), [ 'Translation updater bot' ], $token );
		$targets = $source->withLatestReleases( [ [
			new Component( Component::EXTENSION, 'GTag', '1.3.0', $commit ),
			new Repository( Repository::GITHUB, 'example/GTag', $branch ),
		] ] );
		return $source->check( $targets )[0];
	}

	private static function json( array $data ): array {
		return [ 'body' => json_encode( $data ) ];
	}

	public function testTruncatedComparisonCountsUnlistedCommits() {
		// GitHub lists at most 250 commits but reports the full count in ahead_by.
		$result = $this->check( [
			self::HEAD_URL => self::json( self::HEAD_RESPONSE ),
			self::COMPARE_URL => self::json( [
				'ahead_by' => 300,
				'commits' => [
					[
						'sha' => sha1( 'first' ),
						'commit' => [
							'message' => 'Localisation updates',
							'author' => [ 'name' => 'Translation updater bot' ],
						],
					],
					[
						'sha' => sha1( 'second' ),
						'commit' => [
							'message' => 'Localisation updates',
							'author' => [ 'name' => 'Translation updater bot' ],
						],
					],
				],
			] ),
		] );

		$this->assertSame( CheckResult::OUTDATED, $result->status );
		$this->assertNull( $result->latest );
		$this->assertSame( self::HEAD_RESPONSE['sha'], $result->latestCommit );
		$this->assertSame( '20261101120000', $result->latestDate );
		$this->assertSame( 'versionwatch-note-commits-behind-default', $result->note, 'Not "the HEAD branch"' );
		$this->assertSame( [ 298, 'HEAD' ], $result->noteParams );
	}

	public function testTokenIsSentToApiOnly() {
		$this->check( [
			self::HEAD_URL => self::json( self::HEAD_RESPONSE ),
			self::COMPARE_URL => self::json( [ 'ahead_by' => 0, 'commits' => [] ] ),
		], 'secret' );

		$this->assertSame( 'Bearer secret', $this->sentRequests[self::HEAD_URL]['headers']['Authorization'] );
		$this->assertArrayNotHasKey( 'headers', $this->sentRequests[self::MANIFEST_URL] );
	}

	public function testVersionOnBranchIsShown() {
		$result = $this->check( [
			self::HEAD_URL => self::json( self::HEAD_RESPONSE ),
			self::COMPARE_URL => self::json( [ 'ahead_by' => 0, 'commits' => [] ] ),
			self::MANIFEST_URL => self::json( [ 'name' => 'GTag', 'version' => '1.4.0' ] ),
		] );

		$this->assertSame( CheckResult::CURRENT, $result->status, 'A git checkout is compared by commit' );
		$this->assertSame( '1.4.0', $result->latest );
	}

	public function testRateLimit() {
		$limited = [ 'code' => 403, 'headers' => [ 'x-ratelimit-remaining' => '0' ] ];
		$result = $this->check( [ self::HEAD_URL => $limited, self::COMPARE_URL => $limited ] );

		$this->assertSame( CheckResult::UNKNOWN, $result->status );
		$this->assertSame( 'versionwatch-note-github-rate-limit', $result->note );
	}

	public function testForbiddenWithoutRateLimitIsAFailedRequest() {
		$forbidden = [ 'code' => 403, 'headers' => [ 'x-ratelimit-remaining' => '42' ] ];
		$result = $this->check( [ self::HEAD_URL => $forbidden, self::COMPARE_URL => $forbidden ] );

		$this->assertSame( 'versionwatch-note-request-failed', $result->note );
		$this->assertSame( [ 'github.com', 'HTTP 403' ], $result->noteParams );
	}

	public function testMissingBranch() {
		$result = $this->check( [
			self::HEAD_URL => [ 'code' => 422 ],
			self::COMPARE_URL => [ 'code' => 404 ],
		] );

		$this->assertSame( 'versionwatch-note-no-branch', $result->note );
	}

	public function testMissingRepository() {
		$result = $this->check( [
			self::HEAD_URL => [ 'code' => 404 ],
			self::COMPARE_URL => [ 'code' => 404 ],
		] );

		$this->assertSame( 'versionwatch-note-repo-not-found', $result->note );
		$this->assertSame( [ 'example/GTag', 'github.com' ], $result->noteParams );
	}

	public function testSecurityFixInCommitMessage() {
		$result = $this->check( [
			self::HEAD_URL => self::json( self::HEAD_RESPONSE ),
			self::COMPARE_URL => self::json( [
				'ahead_by' => 1,
				'commits' => [ [
					'sha' => sha1( 'fix' ),
					'commit' => [
						'message' => "SECURITY: Escape the tracking ID\n\nDetails",
						'author' => [ 'name' => 'Owner' ],
					],
				] ],
			] ),
		] );

		$this->assertSame( CheckResult::SECURITY, $result->status );
		$this->assertSame( 'https://github.com/example/GTag/commit/' . sha1( 'fix' ), $result->changes[0]['url'] );
		$this->assertSame(
			'https://github.com/example/GTag/compare/' . self::LOCAL_COMMIT . '...HEAD',
			$result->changesUrl
		);
	}

	public function testDownloadIsZipOfBranch() {
		$result = $this->check( [
			self::HEAD_URL => self::json( self::HEAD_RESPONSE ),
			self::COMPARE_URL => self::json( [ 'ahead_by' => 3, 'commits' => [] ] ),
		] );

		$this->assertSame( 'https://github.com/example/GTag/archive/HEAD.zip', $result->downloadUrl );
	}

	private const TAB_API = 'https://api.github.com/repos/example/TabberNeue/';
	private const TAB_RAW = 'https://raw.githubusercontent.com/example/TabberNeue/';
	private const TAB_RELEASE_COMMIT = '4f422def2d4dd031834a3a5ad2ef8c68257d7ef8';

	/**
	 * Like TabberNeue: the default branch is developing the next version and already needs
	 * MediaWiki 1.47, while the newest release, v4.1.1, works with 1.43.
	 *
	 * @param string|null $commit Installed commit, or null for an install without git
	 * @param array $release The release GitHub returns
	 * @param array $responses More responses by URL
	 */
	private function checkTabberNeue( ?string $commit, array $release = [], array $responses = [] ): CheckResult {
		$responses += [
			self::TAB_API . 'releases/latest' => self::json( $release + [
				'tag_name' => 'v4.1.1',
				'html_url' => 'https://github.com/example/TabberNeue/releases/tag/v4.1.1',
				'assets' => [],
			] ),
			self::TAB_API . 'commits/v4.1.1' => self::json( [
				'sha' => self::TAB_RELEASE_COMMIT,
				'commit' => [ 'committer' => [ 'date' => '2026-11-12T19:36:26Z' ] ],
			] ),
			self::TAB_RAW . 'v4.1.1/extension.json' => self::json( [
				'version' => '4.1.1',
				'requires' => [ 'MediaWiki' => '>= 1.43.0' ],
			] ),
			// Never asked for: the default branch is not compared when there is a release.
			self::TAB_RAW . 'HEAD/extension.json' => self::json( [
				'version' => '4.1.1',
				'requires' => [ 'MediaWiki' => '>= 1.47.0' ],
			] ),
		];
		$source = new GitHubSource(
			$this->newHttpRequestFactory( $responses ), [], null, new Requirements( '1.43.13', '8.3.0' )
		);
		$targets = $source->withLatestReleases( [ [
			new Component( Component::EXTENSION, 'TabberNeue', '2.7.1', $commit ),
			new Repository( Repository::GITHUB, 'example/TabberNeue', 'HEAD' ),
		] ] );
		return $source->check( $targets )[0];
	}

	public function testNewestReleaseIsComparedInsteadOfTheDefaultBranch() {
		$result = $this->checkTabberNeue( null );

		$this->assertSame( CheckResult::OUTDATED, $result->status );
		$this->assertSame( '4.1.1', $result->latest );
		$this->assertSame( self::TAB_RELEASE_COMMIT, $result->latestCommit, 'The commit of the release tag' );
		$this->assertSame( [], $result->unmetRequirements, 'The requirements of the release, not of the branch' );
		$this->assertSame( 'https://github.com/example/TabberNeue/releases/tag/v4.1.1', $result->downloadUrl );
		$this->assertSame( 'v4.1.1', $result->release );
		$this->assertArrayNotHasKey( self::TAB_RAW . 'HEAD/extension.json', $this->sentRequests );
	}

	public function testCheckoutIsComparedWithTheReleaseTag() {
		$result = $this->checkTabberNeue( self::LOCAL_COMMIT, [], [
			self::TAB_API . 'compare/' . self::LOCAL_COMMIT . '...v4.1.1' => self::json( [
				'ahead_by' => 2,
				'commits' => [
					[ 'sha' => sha1( 'a' ), 'commit' => [ 'message' => 'Fix tabs', 'author' => [ 'name' => 'Dev' ] ] ],
					[ 'sha' => sha1( 'b' ), 'commit' => [ 'message' => 'Fix more', 'author' => [ 'name' => 'Dev' ] ] ],
				],
			] ),
		] );

		$this->assertSame( CheckResult::OUTDATED, $result->status );
		$this->assertSame( 'versionwatch-note-commits-behind-release', $result->note );
		$this->assertSame( [ 2, 'v4.1.1' ], $result->noteParams );
		$this->assertSame(
			'https://github.com/example/TabberNeue/compare/' . self::LOCAL_COMMIT . '...v4.1.1',
			$result->changesUrl
		);
	}

	public function testZipAttachedToTheReleaseIsPreferred() {
		$result = $this->checkTabberNeue( null, [ 'assets' => [
			[ 'name' => 'checksums.txt', 'browser_download_url' => 'https://example.org/checksums.txt' ],
			[ 'name' => 'TabberNeue-4.1.1.zip', 'browser_download_url' => 'https://example.org/TabberNeue.zip' ],
		] ] );

		$this->assertSame( 'https://example.org/TabberNeue.zip', $result->downloadUrl );
	}

	public function testReleaseTagWithoutV() {
		$result = $this->checkTabberNeue( null, [ 'tag_name' => '4.1.1' ], [
			self::TAB_API . 'commits/4.1.1' => self::json( self::HEAD_RESPONSE ),
			self::TAB_RAW . '4.1.1/extension.json' => self::json( [ 'version' => '4.1.1' ] ),
		] );

		$this->assertSame( '4.1.1', $result->latest );
		$this->assertSame( '4.1.1', $result->release );
	}

	public function testWithoutReleasesTheDefaultBranchIsCompared() {
		$result = $this->check( [
			self::HEAD_URL => self::json( self::HEAD_RESPONSE ),
			self::MANIFEST_URL => self::json( [ 'name' => 'GTag', 'version' => '1.4.0' ] ),
		], null, null );

		$this->assertSame( '1.4.0', $result->latest );
		$this->assertNull( $result->release );
		$this->assertSame( 'https://github.com/example/GTag/archive/HEAD.zip', $result->downloadUrl );
	}

	public function testReleasesAreNotLookedUpForOtherBranches() {
		$this->check( [
			'https://api.github.com/repos/example/GTag/commits/develop' => self::json( self::HEAD_RESPONSE ),
			'https://api.github.com/repos/example/GTag/compare/' . self::LOCAL_COMMIT . '...develop' =>
				self::json( [ 'ahead_by' => 0, 'commits' => [] ] ),
			'https://raw.githubusercontent.com/example/GTag/develop/extension.json' => [ 'code' => 404 ],
		], null, self::LOCAL_COMMIT, 'develop' );

		$this->assertArrayNotHasKey( self::RELEASE_URL, $this->sentRequests );
	}
}
