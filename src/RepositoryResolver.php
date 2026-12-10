<?php

namespace MediaWiki\Extension\VersionWatch;

use InvalidArgumentException;

/**
 * Decides which repository and branch an extension or skin is compared against.
 * See Settings for the format of the settings.
 */
class RepositoryResolver {

	private const KEYS = [ Repository::GERRIT, Repository::GITHUB, 'branch' ];

	/**
	 * Compared instead when a Gerrit project has no release branch, as for extensions that
	 * are only developed on master.
	 */
	public const FALLBACK_BRANCH = 'master';

	/**
	 * Repositories of extensions and skins that are not on Wikimedia Gerrit, by component
	 * type and name, used when the settings name no repository for them.
	 */
	private const KNOWN = [
		Component::EXTENSION => [
			'LuaCache' => [ Repository::GITHUB => 'wiki-gg-oss/mediawiki-extensions-LuaCache' ],
			'Spoilers' => [ Repository::GITHUB => 'Telshin/Spoilers' ],
			'TabberNeue' => [ Repository::GITHUB => 'StarCitizenTools/mediawiki-extensions-TabberNeue' ],
			'VersionWatch' => [ Repository::GITHUB => 'Ma-ve/mediawiki-extension-VersionWatch' ],
		],
		Component::SKIN => [
			'Citizen' => [ Repository::GITHUB => 'StarCitizenTools/mediawiki-skins-Citizen' ],
		],
	];

	/**
	 * @param array<string,mixed> $settings Settings keyed by extension or skin name
	 * @param string $releaseBranch Branch to use for Gerrit projects without a setting
	 */
	public function __construct(
		private readonly array $settings,
		private readonly string $releaseBranch,
	) {
	}

	/**
	 * The Gerrit release branch for a MediaWiki version, such as "REL1_43" for "1.43.2".
	 */
	public static function releaseBranchFor( string $mwVersion ): string {
		if ( !preg_match( '/^(\d+)\.(\d+)/', $mwVersion, $m ) ) {
			throw new InvalidArgumentException( "Unrecognised MediaWiki version '$mwVersion'" );
		}
		return "REL{$m[1]}_{$m[2]}";
	}

	/**
	 * @param Component $component An extension or skin
	 * @return Repository|null Null if the component is set to be skipped
	 * @throws InvalidSettingException
	 */
	public function resolve( Component $component ): ?Repository {
		$setting = $this->settings[$component->name] ?? [];
		if ( $setting === false ) {
			return null;
		}
		self::validate( $setting );
		if ( !isset( $setting[Repository::GERRIT] ) && !isset( $setting[Repository::GITHUB] ) ) {
			$setting += $this->getKnown( $component );
		}

		if ( isset( $setting[Repository::GITHUB] ) ) {
			return new Repository( Repository::GITHUB, $setting[Repository::GITHUB], $setting['branch'] ?? 'HEAD' );
		}

		$default = $this->getDefault( $component );
		return isset( $setting['branch'] )
			? new Repository( Repository::GERRIT, $setting[Repository::GERRIT] ?? $default->path, $setting['branch'] )
			// Only a release branch that nobody chose falls back to master.
			: new Repository(
				Repository::GERRIT,
				$setting[Repository::GERRIT] ?? $default->path,
				$default->branch,
				$default->fallbackBranch
			);
	}

	/**
	 * Whether the settings say anything about an extension or skin, including not to check it.
	 */
	public function hasSetting( Component $component ): bool {
		return array_key_exists( $component->name, $this->settings );
	}

	/**
	 * The repository of an extension or skin known not to be on Wikimedia Gerrit.
	 *
	 * @return array<string,string> A setting, or an empty array if the extension or skin is not known
	 */
	public function getKnown( Component $component ): array {
		return self::KNOWN[$component->type][$component->name] ?? [];
	}

	/**
	 * Where on Wikimedia Gerrit an extension or skin is looked up when nothing is configured for it.
	 * A module inside another extension, such as ConfirmEdit/Turnstile, lives in that extension's
	 * project.
	 */
	public function getDefault( Component $component ): Repository {
		$name = $component->partOf ?? $component->name;
		$path = $component->type === Component::SKIN
			? "mediawiki/skins/$name"
			: "mediawiki/extensions/$name";
		return new Repository( Repository::GERRIT, $path, $this->releaseBranch, self::FALLBACK_BRANCH );
	}

	/**
	 * @param mixed $setting
	 * @throws InvalidSettingException
	 */
	private static function validate( $setting ): void {
		if ( !is_array( $setting ) ) {
			throw new InvalidSettingException( 'A setting must be false or an object' );
		}
		$unknown = array_diff( array_keys( $setting ), self::KEYS );
		if ( $unknown ) {
			throw new InvalidSettingException( 'Unknown keys: ' . implode( ', ', $unknown ) );
		}
		if ( isset( $setting[Repository::GERRIT] ) && isset( $setting[Repository::GITHUB] ) ) {
			throw new InvalidSettingException( 'A setting cannot have both a Gerrit and a GitHub repository' );
		}
		foreach ( $setting as $key => $value ) {
			if ( !is_string( $value ) || $value === '' ) {
				throw new InvalidSettingException( "'$key' must be a non-empty string" );
			}
		}
	}
}
