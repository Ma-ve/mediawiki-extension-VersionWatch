<?php

namespace MediaWiki\Extension\VersionWatch\Upgrade;

use MediaWiki\Extension\VersionWatch\Component;
use MediaWiki\Extension\VersionWatch\Repository;
use MediaWiki\Extension\VersionWatch\RepositoryResolver;
use MediaWiki\Extension\VersionWatch\Requirements;
use MediaWiki\Extension\VersionWatch\Source\GerritSource;
use MediaWiki\Extension\VersionWatch\Source\GitHubSource;
use MediaWiki\Extension\VersionWatch\Source\LookupFailure;

/**
 * Works out whether the installed extensions and skins can be used with a newer MediaWiki
 * release, by looking at the branch each would be updated from.
 */
class UpgradeChecker {

	public function __construct(
		private readonly GerritSource $gerritSource,
		private readonly GitHubSource $gitHubSource,
		private readonly Requirements $requirements,
	) {
	}

	/**
	 * @param array{latest:string,eol:?string,lts:bool} $release Newest MediaWiki release
	 * @param string $installedBranch Release branch of the installed MediaWiki, such as "REL1_43"
	 * @param array<int,array{0:Component,1:Repository}> $targets Extensions and skins with a repository
	 * @param Component[] $skipped Extensions and skins that are not checked
	 * @param Component[] $modules Modules inside another extension
	 */
	public function check(
		array $release,
		string $installedBranch,
		array $targets,
		array $skipped,
		array $modules
	): UpgradeReport {
		$version = $release['latest'];
		$targetBranch = RepositoryResolver::releaseBranchFor( $version );
		$bundled = $this->gerritSource->getBundledCommits( $version );

		$results = [];
		$toFetch = [ Repository::GERRIT => [], Repository::GITHUB => [] ];
		foreach ( $targets as [ $component, $repository ] ) {
			if ( isset( $bundled[$component->type][$component->name] ) ) {
				$results[] = new UpgradeResult(
					$component, UpgradeResult::BUNDLED, 'versionwatch-upgrade-note-bundled', [ $version ]
				);
				continue;
			}
			// Follow the release branches along, keeping the fallback to master; anything else,
			// such as a branch set by hand, stays as set.
			if ( $repository->branch === $installedBranch ) {
				$repository = $repository->withBranch( $targetBranch );
			}
			$toFetch[$repository->host][] = [ $component, $repository ];
		}

		foreach ( [
			Repository::GERRIT => $this->gerritSource,
			Repository::GITHUB => $this->gitHubSource,
		] as $host => $source ) {
			$manifests = $source->getManifests( $toFetch[$host] );

			// Projects without the release branch are checked on the fallback branch instead.
			$fallbacks = [];
			foreach ( $toFetch[$host] as $i => [ $component, $repository ] ) {
				if ( $manifests[$i] === null && $repository->fallbackBranch !== null ) {
					$fallbacks[$i] = [ $component, $repository->withFallback() ];
				}
			}
			$fallbackManifests = $fallbacks
				? array_combine( array_keys( $fallbacks ), $source->getManifests( array_values( $fallbacks ) ) )
				: [];

			foreach ( $toFetch[$host] as $i => [ $component, $repository ] ) {
				// If the fallback branch has no manifest either, report the missing release branch.
				if ( ( $fallbackManifests[$i] ?? null ) !== null ) {
					$repository = $fallbacks[$i][1];
					$manifest = $fallbackManifests[$i];
				} else {
					$manifest = $manifests[$i] ?? null;
				}
				$results[] = $this->evaluate( $component, $repository, $manifest, $version, $targetBranch );
			}
		}

		foreach ( $skipped as $component ) {
			$results[] = new UpgradeResult( $component, UpgradeResult::SKIPPED );
		}
		$results = array_merge( $results, $this->followParents( $modules, $results ) );

		$phpRequirement = $this->gerritSource->getCorePhpRequirement( $version );
		return new UpgradeReport(
			$version,
			$release['eol'],
			$release['lts'],
			$phpRequirement,
			$phpRequirement === null || $this->requirements->isPhpSupported( $phpRequirement ),
			$results
		);
	}

	/**
	 * @param Component $component
	 * @param Repository $repository
	 * @param array|LookupFailure|null $manifest
	 * @param string $version
	 * @param string $targetBranch
	 */
	private function evaluate(
		Component $component,
		Repository $repository,
		$manifest,
		string $version,
		string $targetBranch
	): UpgradeResult {
		if ( $manifest instanceof LookupFailure ) {
			return new UpgradeResult(
				$component, UpgradeResult::UNKNOWN, $manifest->messageKey, $manifest->messageParams
			);
		}
		if ( $manifest === null ) {
			return $repository->branch === $targetBranch
				? new UpgradeResult(
					$component,
					UpgradeResult::NO_BRANCH,
					'versionwatch-upgrade-note-no-branch',
					[ $targetBranch, $version ]
				)
				: new UpgradeResult(
					$component,
					UpgradeResult::UNKNOWN,
					'versionwatch-upgrade-note-no-manifest',
					[ $component->getManifestFile(), $repository->branch ]
				);
		}

		$unmet = $this->requirements->getUnmet( $manifest['requires'] ?? null, $version );
		if ( $repository->missingBranch !== null ) {
			return new UpgradeResult(
				$component,
				$unmet ? UpgradeResult::INCOMPATIBLE : UpgradeResult::READY,
				'versionwatch-upgrade-note-fallback',
				[ $repository->missingBranch, $repository->branch ],
				$unmet
			);
		}
		if ( $unmet ) {
			return new UpgradeResult( $component, UpgradeResult::INCOMPATIBLE, null, [], $unmet );
		}
		return new UpgradeResult(
			$component,
			UpgradeResult::READY,
			match ( true ) {
				$repository->release !== null => 'versionwatch-upgrade-note-ready-release',
				$repository->isDefaultBranch() => 'versionwatch-upgrade-note-ready-default',
				default => 'versionwatch-upgrade-note-ready',
			},
			[ $repository->branch ]
		);
	}

	/**
	 * A module inside another extension is updated together with it.
	 *
	 * @param Component[] $modules
	 * @param UpgradeResult[] $results
	 * @return UpgradeResult[]
	 */
	private function followParents( array $modules, array $results ): array {
		$byName = [];
		foreach ( $results as $result ) {
			$byName[$result->component->type][$result->component->name] = $result;
		}
		return array_map( static function ( Component $module ) use ( $byName ) {
			$parent = $byName[$module->type][$module->partOf] ?? null;
			return new UpgradeResult(
				$module,
				$parent?->status ?? UpgradeResult::UNKNOWN,
				'versionwatch-note-part-of',
				[ $module->partOf ],
				$parent?->unmetRequirements ?? []
			);
		}, $modules );
	}

}
