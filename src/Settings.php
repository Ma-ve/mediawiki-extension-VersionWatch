<?php

namespace MediaWiki\Extension\VersionWatch;

use InvalidArgumentException;
use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\Content;
use MediaWiki\Content\JsonContent;
use MediaWiki\Json\FormatJson;
use MediaWiki\Page\WikiPageFactory;
use MediaWiki\Permissions\Authority;
use MediaWiki\Permissions\PermissionStatus;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleFactory;
use StatusValue;
use stdClass;

/**
 * The wiki's VersionWatch settings, such as where to look up each extension's upstream code.
 *
 * They are kept as JSON on MediaWiki:VersionWatch.json, so every change has page history,
 * shows up in recent changes and can be reverted. 'notifications' is 'all' or 'security'.
 * Under 'repositories', the page maps an extension or skin name to false (do not check it)
 * or to an object with 'gerrit' or 'github' and/or 'branch'.
 */
class Settings {

	public const PAGE_NAME = 'VersionWatch.json';

	/** Notify about everything that newly needs attention. */
	public const NOTIFY_ALL = 'all';
	/** Notify only about security updates. */
	public const NOTIFY_SECURITY = 'security';

	private const NOTIFICATIONS = 'notifications';
	private const REPOSITORIES = 'repositories';

	/** @var array<string,mixed>|null */
	private ?array $settings = null;

	/**
	 * @param RevisionLookup $revisionLookup
	 * @param WikiPageFactory $wikiPageFactory
	 * @param TitleFactory $titleFactory
	 * @param string $releaseBranch Branch to use for Gerrit projects without a setting
	 */
	public function __construct(
		private readonly RevisionLookup $revisionLookup,
		private readonly WikiPageFactory $wikiPageFactory,
		private readonly TitleFactory $titleFactory,
		private readonly string $releaseBranch,
	) {
	}

	public function getTitle(): Title {
		return $this->titleFactory->makeTitle( NS_MEDIAWIKI, self::PAGE_NAME );
	}

	/**
	 * @return array<string,mixed> Settings keyed by extension or skin name. Values are not
	 *  validated, since the page can be edited by hand; RepositoryResolver does that.
	 */
	public function getRepositories(): array {
		return $this->getAll()[self::REPOSITORIES];
	}

	/**
	 * @param string $name Extension or skin name
	 * @return mixed Null if there is no setting
	 */
	public function getRepository( string $name ) {
		return $this->getRepositories()[$name] ?? null;
	}

	public function getResolver(): RepositoryResolver {
		return new RepositoryResolver( $this->getRepositories(), $this->releaseBranch );
	}

	/**
	 * Which updates users are notified about, for the whole wiki.
	 *
	 * @return string Settings::NOTIFY_ALL or Settings::NOTIFY_SECURITY
	 */
	public function getNotifications(): string {
		return ( $this->getAll()[self::NOTIFICATIONS] ?? null ) === self::NOTIFY_SECURITY
			? self::NOTIFY_SECURITY
			: self::NOTIFY_ALL;
	}

	/**
	 * Change which updates users are notified about, by editing the settings page.
	 *
	 * @param string $notifications Settings::NOTIFY_ALL or Settings::NOTIFY_SECURITY
	 * @param Authority $performer
	 * @param string $summary Edit summary
	 * @return StatusValue
	 */
	public function setNotifications( string $notifications, Authority $performer, string $summary ): StatusValue {
		if ( !in_array( $notifications, [ self::NOTIFY_ALL, self::NOTIFY_SECURITY ], true ) ) {
			throw new InvalidArgumentException( "Unknown notification setting '$notifications'" );
		}
		return $this->update(
			$performer,
			$summary,
			// Kept first on the page, above the long list of repositories.
			static fn ( array $settings ) => [ self::NOTIFICATIONS => $notifications ] + $settings
		);
	}

	/**
	 * Change the setting for one extension or skin by editing the settings page.
	 *
	 * @param string $name Extension or skin name
	 * @param array|false|null $setting Null removes the setting, so the default applies
	 * @param Authority $performer
	 * @param string $summary Edit summary
	 * @return StatusValue
	 */
	public function setRepository( string $name, $setting, Authority $performer, string $summary ): StatusValue {
		return $this->update( $performer, $summary, static function ( array $settings ) use ( $name, $setting ) {
			$repositories = &$settings[self::REPOSITORIES];
			if ( $setting === null ) {
				unset( $repositories[$name] );
			} else {
				$repositories[$name] = $setting;
			}
			ksort( $repositories, SORT_STRING | SORT_FLAG_CASE );
			return $settings;
		} );
	}

	/**
	 * Edit the settings page.
	 *
	 * @param Authority $performer
	 * @param string $summary Edit summary
	 * @param callable(array):array $change Gets the stored settings and returns the new ones
	 * @return StatusValue
	 */
	private function update( Authority $performer, string $summary, callable $change ): StatusValue {
		$title = $this->getTitle();
		$permissionStatus = PermissionStatus::newEmpty();
		if ( !$performer->authorizeWrite( 'edit', $title, $permissionStatus ) ) {
			return $permissionStatus;
		}

		$updater = $this->wikiPageFactory->newFromTitle( $title )->newPageUpdater( $performer );
		// Start from the revision the update will be based on, so concurrent changes to
		// other settings are kept.
		$settings = $change( self::decode( $updater->grabParentRevision()?->getContent( SlotRecord::MAIN ) ) );

		// An empty list of repositories is still an object.
		$settings[self::REPOSITORIES] = $settings[self::REPOSITORIES] ?: new stdClass();
		$json = FormatJson::encode( $settings, "\t", FormatJson::ALL_OK );
		$updater->setContent( SlotRecord::MAIN, new JsonContent( $json ) );
		$updater->saveRevision( CommentStoreComment::newUnsavedComment( $summary ) );
		$this->settings = null;

		return $updater->getStatus();
	}

	/**
	 * @return array<string,mixed>
	 */
	private function getAll(): array {
		$this->settings ??= self::decode(
			$this->revisionLookup->getRevisionByTitle( $this->getTitle() )?->getContent( SlotRecord::MAIN )
		);
		return $this->settings;
	}

	/**
	 * @return array<string,mixed> The settings, with 'repositories' always an array
	 */
	private static function decode( ?Content $content ): array {
		$data = $content instanceof JsonContent ? json_decode( $content->getText(), true ) : null;
		if ( !is_array( $data ) ) {
			$data = [];
		}
		// Up to 0.5.1 the page held only the repositories, keyed by extension name.
		if ( !array_key_exists( self::REPOSITORIES, $data ) && !array_key_exists( self::NOTIFICATIONS, $data ) ) {
			$data = [ self::REPOSITORIES => $data ];
		}
		if ( !is_array( $data[self::REPOSITORIES] ?? null ) ) {
			$data[self::REPOSITORIES] = [];
		}
		return $data;
	}
}
