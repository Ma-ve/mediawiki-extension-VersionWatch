<?php

namespace MediaWiki\Extension\VersionWatch\Specials;

use MediaWiki\Extension\VersionWatch\CheckResult;
use MediaWiki\Extension\VersionWatch\CheckRunner;
use MediaWiki\Extension\VersionWatch\Component;
use MediaWiki\Extension\VersionWatch\InstalledComponents;
use MediaWiki\Extension\VersionWatch\InvalidSettingException;
use MediaWiki\Extension\VersionWatch\Report;
use MediaWiki\Extension\VersionWatch\ReportStore;
use MediaWiki\Extension\VersionWatch\Repository;
use MediaWiki\Extension\VersionWatch\RepositoryResolver;
use MediaWiki\Extension\VersionWatch\Settings;
use MediaWiki\Extension\VersionWatch\Upgrade\UpgradeReport;
use MediaWiki\Extension\VersionWatch\Upgrade\UpgradeResult;
use MediaWiki\Html\Html;
use MediaWiki\HTMLForm\HTMLForm;
use MediaWiki\MediaWikiServices;
use MediaWiki\Message\Message;
use MediaWiki\Permissions\PermissionStatus;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Status\Status;
use MediaWiki\User\User;
use PermissionsError;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * Shows the latest report and lets administrators run a new check, and choose which updates
 * they are notified about. Special:VersionWatch/<name> changes where an extension or skin is
 * looked up.
 */
class SpecialVersionWatch extends SpecialPage {

	/** A report older than this means the scheduled check has stopped running. */
	private const STALE_AFTER = 8 * 24 * 3600;

	private const SECTIONS = [
		'versionwatch-section-platform' => [ Component::CORE, Component::PHP, Component::DATABASE ],
		'versionwatch-section-extensions' => [ Component::EXTENSION ],
		'versionwatch-section-skins' => [ Component::SKIN ],
	];

	/** Form value for "do not check"; the other choices are Repository hosts. */
	private const SOURCE_NONE = 'none';

	/** Repository paths and branch names: slash-separated segments of safe characters. */
	private const PATH_PATTERN = '#^[\w.-]+(/[\w.-]+)*$#';
	private const GITHUB_PATH_PATTERN = '#^[\w.-]+/[\w.-]+$#';

	/** Set when this request ran a check, so we do not read it back from the stash. */
	private ?Report $freshReport = null;

	public function __construct(
		private readonly CheckRunner $checkRunner,
		private readonly ReportStore $reportStore,
		private readonly InstalledComponents $installedComponents,
		private readonly Settings $settings,
	) {
		parent::__construct( 'VersionWatch' );
	}

	/**
	 * The right needed to use this page. MediaWiki 1.46 deprecated passing it to the
	 * constructor in favour of overriding this method.
	 */
	public function getRestriction(): string {
		return 'versionwatch';
	}

	/**
	 * Before MediaWiki 1.46, these three methods read the right from a property that only the
	 * constructor sets. Overriding them keeps the page restricted on those versions too.
	 *
	 * @inheritDoc
	 */
	public function isRestricted() {
		return !MediaWikiServices::getInstance()->getGroupPermissionsLookup()
			->groupHasPermission( '*', $this->getRestriction() );
	}

	/** @inheritDoc */
	public function userCanExecute( User $user ) {
		return MediaWikiServices::getInstance()->getPermissionManager()
			->userHasRight( $user, $this->getRestriction() );
	}

	/** @inheritDoc */
	protected function displayRestrictionError() {
		throw new PermissionsError( $this->getRestriction() );
	}

	/** @inheritDoc */
	public function execute( $subPage ) {
		parent::execute( $subPage );
		$this->getOutput()->addModuleStyles( 'ext.versionWatch.styles' );

		if ( $subPage !== null && $subPage !== '' ) {
			$this->showSettingsForm( $subPage );
		} else {
			$this->showReportPage();
		}
	}

	private function showReportPage(): void {
		$out = $this->getOutput();

		HTMLForm::factory( 'ooui', [], $this->getContext() )
			->setFormIdentifier( 'check' )
			->setWrapperLegend( false )
			->setSubmitTextMsg( 'versionwatch-check-now' )
			->setSubmitCallback( function () {
				$this->freshReport = $this->checkRunner->run();
				return true;
			} )
			->show();

		$report = $this->freshReport ?? $this->reportStore->get();
		if ( $report === null ) {
			$out->addWikiMsg( 'versionwatch-no-report' );
		} else {
			$this->showReport( $report );
		}

		if (
			ExtensionRegistry::getInstance()->isLoaded( 'Echo' ) &&
			$this->getAuthority()->probablyCan( 'edit', $this->settings->getTitle() )
		) {
			$this->showNotificationsForm();
		}
	}

	private function showNotificationsForm(): void {
		$out = $this->getOutput();
		$out->addHTML( Html::element( 'h2', [], $this->msg( 'versionwatch-notifications-heading' )->text() ) );
		$out->addWikiMsg( 'versionwatch-notifications-intro' );

		$form = HTMLForm::factory( 'ooui', [
			'notifications' => [
				'type' => 'radio',
				'label-message' => 'versionwatch-notifications-label',
				'help-message' => 'versionwatch-notifications-help',
				'options-messages' => [
					'versionwatch-notifications-all' => Settings::NOTIFY_ALL,
					'versionwatch-notifications-security' => Settings::NOTIFY_SECURITY,
				],
				'default' => $this->settings->getNotifications(),
			],
		], $this->getContext() );

		$form->setFormIdentifier( 'notifications' )
			->setWrapperLegend( false )
			->setSubmitTextMsg( 'versionwatch-notifications-save' )
			->setSubmitCallback( function ( array $data ) {
				$notifications = $data['notifications'];
				// Messages used: versionwatch-notifications-summary-all,
				// versionwatch-notifications-summary-security
				$status = $this->settings->setNotifications(
					$notifications,
					$this->getAuthority(),
					$this->msg( "versionwatch-notifications-summary-$notifications" )->inContentLanguage()->text()
				);
				// Saving an unchanged setting gives a "no change" warning, which is fine.
				return $status->isOK() ? true : Status::wrap( $status );
			} );

		if ( $form->show() ) {
			$out->redirect( $this->getPageTitle()->getLocalURL() );
		}
	}

	private function showReport( Report $report ): void {
		$out = $this->getOutput();

		// Not dateTimeParams(), which ignores the user's timezone.
		$out->addHTML( Html::element( 'p', [],
			$this->msg( 'versionwatch-last-checked' )
				->plaintextParams( $this->getLanguage()->userTimeAndDate( $report->timestamp, $this->getUser() ) )
				->text()
		) );

		$checkedAt = (int)ConvertibleTimestamp::convert( TS_UNIX, $report->timestamp );
		if ( ConvertibleTimestamp::time() - $checkedAt > self::STALE_AFTER ) {
			$out->addHTML( Html::warningBox( $this->msg( 'versionwatch-stale' )->parse() ) );
		}

		$results = $report->getSortedResults();
		$attention = count( array_filter( $results, static fn ( CheckResult $r ) => $r->needsAttention() ) );
		$security = count( array_filter(
			$results,
			static fn ( CheckResult $r ) => $r->status === CheckResult::SECURITY
		) );
		if ( $security ) {
			$summary = $this->msg( 'versionwatch-attention-security' )->numParams( $attention, $security );
		} else {
			$summary = $this->msg( $attention ? 'versionwatch-attention' : 'versionwatch-attention-none' )
				->numParams( $attention );
		}
		$out->addHTML( Html::rawElement( 'p', [], $summary->parse() ) );

		$resolver = $this->settings->getResolver();
		foreach ( self::SECTIONS as $heading => $types ) {
			$rows = array_filter(
				$results,
				static fn ( CheckResult $r ) => in_array( $r->component->type, $types, true )
			);
			if ( $rows ) {
				// Messages used: versionwatch-section-platform, versionwatch-section-extensions,
				// versionwatch-section-skins
				$out->addHTML( Html::element( 'h2', [], $this->msg( $heading )->text() ) );
				$out->addHTML( $this->buildTable(
					$rows,
					$heading === 'versionwatch-section-platform' ? null : $resolver
				) );
			}
		}

		if ( $report->upgrade !== null ) {
			$core = array_values( array_filter(
				$results,
				static fn ( CheckResult $r ) => $r->component->type === Component::CORE
			) )[0] ?? null;
			$this->showUpgrade( $report->upgrade, $core?->eol );
		}
	}

	/**
	 * @param UpgradeReport $upgrade
	 * @param string|null $installedEol End of support date (Y-m-d) of the installed release
	 */
	private function showUpgrade( UpgradeReport $upgrade, ?string $installedEol ): void {
		$out = $this->getOutput();
		$out->addHTML( Html::element( 'h2', [],
			$this->msg( 'versionwatch-upgrade-heading', $upgrade->version )->text()
		) );

		$intro = [ $this->msg( 'versionwatch-upgrade-intro', $upgrade->version )->escaped() ];
		if ( $upgrade->eol !== null ) {
			$intro[] = $this->msg( $upgrade->lts ? 'versionwatch-upgrade-lts-until' : 'versionwatch-upgrade-until' )
				->plaintextParams( $this->formatDay( $upgrade->eol ) )
				->escaped();
			// Moving from a long-term support release to a newer short-term one can shorten support.
			if ( $installedEol !== null && $installedEol > $upgrade->eol ) {
				$intro[] = $this->msg( 'versionwatch-upgrade-shorter-support' )
					->plaintextParams( $this->formatDay( $installedEol ) )
					->escaped();
			}
		}
		if ( $upgrade->phpRequirement !== null ) {
			$intro[] = Html::rawElement( 'span',
				[ 'class' => $upgrade->phpSupported ? [] : [ 'ext-versionwatch-requirement' ] ],
				$this->msg( $upgrade->phpSupported
					? 'versionwatch-upgrade-php-ok'
					: 'versionwatch-upgrade-php-missing'
				)->plaintextParams( $upgrade->phpRequirement, PHP_VERSION )
					->escaped()
			);
		}
		$out->addHTML( Html::rawElement( 'p', [], implode( ' ', $intro ) ) );

		$results = $upgrade->getSortedResults();
		$blocking = count( array_filter( $results, static fn ( UpgradeResult $r ) => $r->needsAttention() ) );
		$out->addHTML( Html::rawElement( 'p', [],
			$this->msg( $blocking ? 'versionwatch-upgrade-blocking' : 'versionwatch-upgrade-none-blocking' )
				->numParams( $blocking )
				->params( $upgrade->version )
				->parse()
		) );

		$rows = '';
		foreach ( $results as $result ) {
			$details = $result->note === null ? '' : $this->formatMessage( $result->note, $result->noteParams );
			foreach ( $result->unmetRequirements as $requirement ) {
				$details .= Html::rawElement( 'p', [ 'class' => 'ext-versionwatch-requirement' ],
					$this->msg( 'versionwatch-upgrade-note-requires' )
						->plaintextParams( $requirement['name'], $requirement['constraint'], $requirement['installed'] )
						->parse()
				);
			}
			// Messages used: versionwatch-upgrade-status-ready, versionwatch-upgrade-status-bundled,
			// versionwatch-upgrade-status-no-branch, versionwatch-upgrade-status-incompatible,
			// versionwatch-upgrade-status-unknown, versionwatch-upgrade-status-skipped
			// Classes used: ext-versionwatch-upgrade-ready, ext-versionwatch-upgrade-bundled,
			// ext-versionwatch-upgrade-no-branch, ext-versionwatch-upgrade-incompatible,
			// ext-versionwatch-upgrade-unknown, ext-versionwatch-upgrade-skipped
			$rows .= Html::rawElement( 'tr', [],
				Html::element( 'td', [], $result->component->name ) .
				Html::rawElement( 'td', [], Html::element( 'span',
					[ 'class' => [ 'ext-versionwatch-status', "ext-versionwatch-upgrade-{$result->status}" ] ],
					$this->msg( "versionwatch-upgrade-status-{$result->status}" )->text()
				) ) .
				Html::rawElement( 'td', [], $details )
			);
		}
		$header = '';
		foreach ( [ 'name', 'status', 'note' ] as $column ) {
			$header .= Html::element( 'th', [], $this->msg( "versionwatch-column-$column" )->text() );
		}
		$out->addHTML( Html::rawElement( 'table', [ 'class' => 'wikitable ext-versionwatch-table' ],
			Html::rawElement( 'thead', [], Html::rawElement( 'tr', [], $header ) ) .
			Html::rawElement( 'tbody', [], $rows )
		) );
	}

	/**
	 * @param CheckResult[] $results
	 * @param RepositoryResolver|null $resolver To add a repository column, for extensions and skins
	 * @return string HTML
	 */
	private function buildTable( array $results, ?RepositoryResolver $resolver ): string {
		$columns = [ 'name', 'installed', 'latest', 'status', 'note' ];
		if ( $resolver ) {
			$columns[] = 'repository';
		}
		$header = '';
		foreach ( $columns as $column ) {
			// Messages used: versionwatch-column-name, versionwatch-column-installed,
			// versionwatch-column-latest, versionwatch-column-status, versionwatch-column-note,
			// versionwatch-column-repository
			$header .= Html::element( 'th', [], $this->msg( "versionwatch-column-$column" )->text() );
		}

		$body = '';
		foreach ( $results as $result ) {
			$component = $result->component;
			$cells = Html::element( 'td', [], $component->name ) .
				Html::element( 'td', [], $this->formatRevision(
					$component->version, $component->commit, $component->commitDate, $component->bundledWith
				) ) .
				Html::element( 'td', [], $this->formatRevision(
					$result->latest, $result->latestCommit, $result->latestDate
				) ) .
				Html::rawElement( 'td', [], $this->formatStatus( $result->status ) ) .
				Html::rawElement( 'td', [], $this->formatDetails( $result ) );
			if ( $resolver ) {
				$cells .= Html::rawElement( 'td', [], $this->formatRepository( $result, $resolver ) );
			}
			$body .= Html::rawElement( 'tr', [], $cells );
		}

		return Html::rawElement( 'table', [ 'class' => 'wikitable ext-versionwatch-table' ],
			Html::rawElement( 'thead', [], Html::rawElement( 'tr', [], $header ) ) .
			Html::rawElement( 'tbody', [], $body )
		);
	}

	/**
	 * Format a version and/or commit like Special:Version does: "1.8.1 (ced83f8, 23 September 2019)".
	 */
	private function formatRevision(
		?string $version,
		?string $commit,
		?string $date,
		?string $bundledWith = null
	): string {
		$details = [];
		if ( $commit !== null ) {
			$details[] = substr( $commit, 0, 7 );
		}
		if ( $date !== null ) {
			$details[] = $this->getLanguage()->userDate( $date, $this->getUser() );
		}
		if ( $bundledWith !== null ) {
			$details[] = $this->msg( 'versionwatch-bundled-with', $bundledWith )->text();
		}

		if ( $version === null && !$details ) {
			return '–';
		}
		if ( $version === null ) {
			return implode( ', ', $details );
		}
		return $details
			? $version . ' ' . $this->msg( 'parentheses', implode( ', ', $details ) )->text()
			: $version;
	}

	private function formatStatus( string $status ): string {
		// Messages used: versionwatch-status-security, versionwatch-status-current,
		// versionwatch-status-outdated, versionwatch-status-unsupported,
		// versionwatch-status-unknown, versionwatch-status-skipped
		// Classes used: ext-versionwatch-status-security, ext-versionwatch-status-current,
		// ext-versionwatch-status-outdated, ext-versionwatch-status-unsupported,
		// ext-versionwatch-status-unknown, ext-versionwatch-status-skipped
		return Html::element( 'span',
			[ 'class' => [ 'ext-versionwatch-status', "ext-versionwatch-status-$status" ] ],
			$this->msg( "versionwatch-status-$status" )->text()
		);
	}

	/**
	 * @return string HTML
	 */
	private function formatDetails( CheckResult $result ): string {
		$html = $this->formatNote( $result );
		if ( $result->missingBranch !== null ) {
			$html .= Html::rawElement( 'p', [],
				$this->msg( 'versionwatch-note-fallback' )
					->plaintextParams( $result->missingBranch, RepositoryResolver::FALLBACK_BRANCH )
					->parse()
			);
		}
		foreach ( $result->unmetRequirements as $requirement ) {
			$html .= Html::rawElement( 'p', [ 'class' => 'ext-versionwatch-requirement' ],
				$this->msg( 'versionwatch-note-requires' )
					->plaintextParams( $requirement['name'], $requirement['constraint'], $requirement['installed'] )
					->parse()
			);
		}
		if ( $result->changes ) {
			$html .= $this->formatChanges( $result );
		}
		if ( $result->downloadUrl !== null && $result->needsAttention() ) {
			$label = $result->component->type === Component::CORE
				? $this->msg( 'versionwatch-download-mediawiki', $result->latest )
				: $this->msg( 'versionwatch-download' );
			// A new tab keeps the report open while downloading the update.
			$html .= Html::rawElement( 'p', [],
				Html::element( 'a',
					[
						'href' => $result->downloadUrl,
						'class' => 'external',
						'rel' => 'nofollow noopener',
						'target' => '_blank',
					],
					$label->text()
				)
			);
		}
		return $html;
	}

	/**
	 * A collapsed list of the newer upstream changes, linked to the hosting service.
	 *
	 * @return string HTML
	 */
	private function formatChanges( CheckResult $result ): string {
		$items = '';
		foreach ( $result->changes as $change ) {
			$items .= Html::rawElement( 'li', [],
				Html::element( 'a',
					[ 'href' => $change['url'], 'class' => 'external', 'rel' => 'nofollow' ],
					substr( $change['sha'], 0, 7 )
				) . ' ' . htmlspecialchars( $change['subject'] )
			);
		}
		$all = $result->changesUrl === null ? '' : Html::rawElement( 'p', [],
			Html::element( 'a',
				[ 'href' => $result->changesUrl, 'class' => 'external', 'rel' => 'nofollow' ],
				$this->msg( 'versionwatch-changes-all' )->text()
			)
		);
		return Html::rawElement( 'details', [ 'class' => 'ext-versionwatch-changes' ],
			Html::element( 'summary', [], $this->msg( 'versionwatch-changes-show' )->text() ) .
			Html::rawElement( 'ul', [], $items ) .
			$all
		);
	}

	private function formatNote( CheckResult $result ): string {
		return $result->note === null ? '' : $this->formatMessage( $result->note, $result->noteParams );
	}

	/**
	 * @param string $date Y-m-d
	 */
	private function formatDay( string $date ): string {
		return $this->getLanguage()->userDate(
			ConvertibleTimestamp::convert( TS_MW, $date . 'T00:00:00Z' ),
			$this->getUser()
		);
	}

	/**
	 * @param string $key
	 * @param array $params Scalar parameters from remote responses or settings
	 * @return string HTML
	 */
	private function formatMessage( string $key, array $params ): string {
		// Never parse parameters as wikitext.
		return $this->msg( $key, ...array_map(
			static fn ( $param ) => is_int( $param )
				? Message::numParam( $param )
				: Message::plaintextParam( (string)$param ),
			$params
		) )->parse();
	}

	/**
	 * The repository an extension or skin is looked up in, with a link to change it.
	 *
	 * @return string HTML
	 */
	private function formatRepository( CheckResult $result, RepositoryResolver $resolver ): string {
		$component = $result->component;
		if ( $component->partOf !== null && !$resolver->hasSetting( $component ) ) {
			return $this->msg( 'versionwatch-repository-part-of' )->plaintextParams( $component->partOf )->escaped();
		}
		try {
			$repository = $resolver->resolve( $component );
			// Show the branch that was compared, when the release branch does not exist.
			if ( $repository?->fallbackBranch !== null && $result->missingBranch === $repository->branch ) {
				$repository = $repository->withFallback();
			}
			if ( $repository === null ) {
				$html = $this->msg( 'versionwatch-repository-not-checked' )->escaped();
			} else {
				$branch = match ( true ) {
					$result->release !== null =>
						$this->msg( 'versionwatch-repository-release' )->plaintextParams( $result->release )->text(),
					$repository->isDefaultBranch() => $this->msg( 'versionwatch-repository-default-branch' )->text(),
					default => $repository->branch,
				};
				$html = Html::element( 'a',
						[ 'href' => $repository->getWebUrl(), 'class' => 'external', 'rel' => 'nofollow' ],
						$repository->path
					) . ' ' . $this->msg( 'parentheses', $branch )->escaped();
			}
		} catch ( InvalidSettingException ) {
			$html = $this->msg( 'versionwatch-repository-invalid' )->escaped();
		}

		if ( $this->getAuthority()->probablyCan( 'edit', $this->settings->getTitle() ) ) {
			$link = $this->getLinkRenderer()->makeKnownLink(
				$this->getPageTitle( $component->name ),
				$this->msg( 'versionwatch-repository-change' )->text()
			);
			$html .= ' ' . $this->msg( 'parentheses' )->rawParams( $link )->escaped();
		}
		return $html;
	}

	private function showSettingsForm( string $name ): void {
		$out = $this->getOutput();
		$out->addBacklinkSubtitle( $this->getPageTitle() );

		$component = $this->findComponent( $name );
		if ( $component === null ) {
			$out->addHTML( Html::errorBox(
				$this->msg( 'versionwatch-settings-not-installed' )->plaintextParams( $name )->parse()
			) );
			return;
		}
		// A module follows its extension, but a setting it already has can be changed or removed.
		if ( $component->partOf !== null && !$this->settings->getResolver()->hasSetting( $component ) ) {
			$out->addHTML( Html::errorBox(
				$this->msg( 'versionwatch-settings-part-of' )
					->plaintextParams( $component->name, $component->partOf )
					->parse()
			) );
			return;
		}

		$settingsTitle = $this->settings->getTitle();
		$permissionStatus = PermissionStatus::newEmpty();
		if ( !$this->getAuthority()->definitelyCan( 'edit', $settingsTitle, $permissionStatus ) ) {
			throw new PermissionsError( 'edit', $permissionStatus );
		}
		$this->checkReadOnly();

		$out->setPageTitleMsg( $this->msg( 'versionwatch-settings-title' )->plaintextParams( $component->name ) );
		$out->addWikiMsg( 'versionwatch-settings-intro', wfEscapeWikiText( $component->name ) );

		$resolver = $this->settings->getResolver();
		try {
			$resolver->resolve( $component );
		} catch ( InvalidSettingException ) {
			$out->addHTML( Html::warningBox( $this->msg( 'versionwatch-settings-invalid' )->parse() ) );
		}
		$default = $resolver->getDefault( $component );
		[ $source, $path, $branch ] = $this->getFormDefaults(
			$this->settings->getRepository( $component->name ) ?? $resolver->getKnown( $component )
		);

		$form = HTMLForm::factory( 'ooui', [
			'source' => [
				'type' => 'radio',
				'label-message' => 'versionwatch-settings-source',
				'options-messages' => [
					'versionwatch-settings-source-gerrit' => Repository::GERRIT,
					'versionwatch-settings-source-github' => Repository::GITHUB,
					'versionwatch-settings-source-none' => self::SOURCE_NONE,
				],
				'default' => $source,
			],
			'path' => [
				'type' => 'text',
				'label-message' => 'versionwatch-settings-path',
				'help-message' => [ 'versionwatch-settings-path-help', $default->path ],
				'default' => $path,
				'hide-if' => [ '===', 'source', self::SOURCE_NONE ],
				'validation-callback' => fn ( $value, array $data ) => $this->validatePath( (string)$value, $data ),
			],
			'branch' => [
				'type' => 'text',
				'label-message' => 'versionwatch-settings-branch',
				'help-message' => [ 'versionwatch-settings-branch-help', $default->branch ],
				'default' => $branch,
				'hide-if' => [ '===', 'source', self::SOURCE_NONE ],
				'validation-callback' => fn ( $value ) => $this->validateBranch( (string)$value ),
			],
		], $this->getContext() );

		$form->setWrapperLegend( false )
			->setSubmitTextMsg( 'versionwatch-settings-save' )
			->setSubmitCallback( fn ( array $data ) => $this->saveSettings( $component, $default, $data ) );

		if ( $form->show() ) {
			$out->redirect( $this->getPageTitle()->getLocalURL() );
		}
	}

	private function findComponent( string $name ): ?Component {
		foreach ( $this->installedComponents->get() as $component ) {
			if ( !$component->isPlatform() && $component->name === $name ) {
				return $component;
			}
		}
		return null;
	}

	/**
	 * @param mixed $setting The stored setting, possibly invalid
	 * @return string[] Source, path and branch to show in the form
	 */
	private function getFormDefaults( $setting ): array {
		if ( $setting === false ) {
			return [ self::SOURCE_NONE, '', '' ];
		}
		$setting = is_array( $setting ) ? array_filter( $setting, 'is_string' ) : [];
		$source = isset( $setting[Repository::GITHUB] ) ? Repository::GITHUB : Repository::GERRIT;
		return [ $source, $setting[$source] ?? '', $setting['branch'] ?? '' ];
	}

	/**
	 * @return bool|Message
	 */
	private function validatePath( string $value, array $data ) {
		$value = trim( $value );
		if ( $data['source'] === Repository::GITHUB ) {
			if ( !preg_match( self::GITHUB_PATH_PATTERN, $value ) ) {
				return $this->msg( 'versionwatch-settings-github-required' );
			}
		} elseif ( $value !== '' && !preg_match( self::PATH_PATTERN, $value ) ) {
			return $this->msg( 'versionwatch-settings-invalid-path' );
		}
		return true;
	}

	/**
	 * @return bool|Message
	 */
	private function validateBranch( string $value ) {
		$value = trim( $value );
		if ( $value !== '' && ( !preg_match( self::PATH_PATTERN, $value ) || str_contains( $value, '..' ) ) ) {
			return $this->msg( 'versionwatch-settings-invalid-branch' );
		}
		return true;
	}

	/**
	 * @return Status|true
	 */
	private function saveSettings( Component $component, Repository $default, array $data ) {
		$path = trim( $data['path'] ?? '' );
		$branch = trim( $data['branch'] ?? '' );

		if ( $data['source'] === self::SOURCE_NONE ) {
			$setting = false;
		} elseif ( $data['source'] === Repository::GITHUB ) {
			$setting = array_filter( [ Repository::GITHUB => $path, 'branch' => $branch ], 'strlen' );
		} else {
			// Only store what differs from the default, so a later change of the default
			// (such as a new release branch after upgrading MediaWiki) still applies.
			$setting = array_filter( [
				Repository::GERRIT => $path === $default->path ? '' : $path,
				'branch' => $branch === $default->branch ? '' : $branch,
			], 'strlen' ) ?: null;
		}

		$status = $this->settings->setRepository(
			$component->name,
			$setting,
			$this->getAuthority(),
			$this->msg( 'versionwatch-settings-summary' )
				->plaintextParams( $component->name )
				->inContentLanguage()
				->text()
		);
		if ( !$status->isOK() ) {
			return Status::wrap( $status );
		}
		// Saving an unchanged setting gives a "no change" warning, which the form would
		// otherwise show as a failure.
		$this->checkRunner->run();
		return true;
	}

	/** @inheritDoc */
	public function doesWrites() {
		return true;
	}

	/** @inheritDoc */
	protected function getGroupName() {
		return 'wiki';
	}
}
