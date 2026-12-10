<?php

namespace MediaWiki\Extension\VersionWatch\Tests\Integration;

use MediaWiki\Extension\VersionWatch\CheckResult;
use MediaWiki\Extension\VersionWatch\Component;
use MediaWiki\Extension\VersionWatch\Report;
use MediaWiki\Extension\VersionWatch\Settings;
use MediaWiki\Request\FauxRequest;
use PermissionsError;
use SpecialPageTestBase;
use Wikimedia\ObjectCache\HashBagOStuff;

/**
 * @group Database
 * @covers \MediaWiki\Extension\VersionWatch\Specials\SpecialVersionWatch
 */
class SpecialVersionWatchTest extends SpecialPageTestBase {

	protected function setUp(): void {
		parent::setUp();
		$this->setService( 'MainObjectStash', new HashBagOStuff() );
	}

	/** @inheritDoc */
	protected function newSpecialPage() {
		return $this->getServiceContainer()->getSpecialPageFactory()->getPage( 'VersionWatch' );
	}

	public function testRestrictedToTheRight() {
		$page = $this->newSpecialPage();

		$this->assertSame( 'versionwatch', $page->getRestriction() );
		$this->assertTrue( $page->isRestricted() );
		$this->assertFalse( $page->userCanExecute( $this->getTestUser()->getUser() ) );
		$this->assertTrue( $page->userCanExecute( $this->getTestSysop()->getUser() ) );
	}

	public function testRefusesUsersWithoutTheRight() {
		$this->expectException( PermissionsError::class );
		$this->executeSpecialPage( '', null, 'qqx', $this->getTestUser()->getAuthority() );
	}

	public function testWithoutReport() {
		[ $html ] = $this->executeSpecialPage( '', null, 'qqx', $this->getTestSysop()->getAuthority() );

		$this->assertStringContainsString( '(versionwatch-no-report)', $html );
	}

	public function testShowsReport() {
		$this->getServiceContainer()->get( 'VersionWatch.ReportStore' )->save( new Report( '20261127100000', [
			new CheckResult(
				component: new Component( Component::EXTENSION, 'ConfirmEdit', '1.6.0', sha1( 'installed' ) ),
				status: CheckResult::SECURITY,
				note: 'versionwatch-note-security-changes',
				noteParams: [ 3, 'REL1_43', 1 ],
				changes: [ [
					'sha' => sha1( 'fix' ),
					'subject' => 'SECURITY: Fix <script>',
					'url' => 'https://example.org/fix',
					'security' => true,
				] ],
				downloadUrl: 'https://example.org/download'
			),
		] ) );

		[ $html ] = $this->executeSpecialPage( '', null, 'qqx', $this->getTestSysop()->getAuthority() );

		$this->assertStringContainsString( '(versionwatch-attention-security', $html );
		$this->assertStringContainsString( '(versionwatch-status-security)', $html );
		$this->assertStringContainsString( 'SECURITY: Fix &lt;script&gt;', $html, 'Commit subjects are escaped' );
		$this->assertStringContainsString( 'target="_blank"', $html );
	}

	public function testNotificationSetting() {
		$this->markTestSkippedIfExtensionNotLoaded( 'Echo' );
		$sysop = $this->getTestSysop()->getAuthority();

		[ $html ] = $this->executeSpecialPage( '', null, 'qqx', $sysop );
		$this->assertStringContainsString( '(versionwatch-notifications-heading)', $html );

		$request = new FauxRequest( [
			'wpFormIdentifier' => 'notifications',
			'wpnotifications' => Settings::NOTIFY_SECURITY,
		], true );
		// The edit token is added by executeSpecialPage().
		$this->executeSpecialPage( '', $request, 'qqx', $sysop );

		$this->assertSame(
			Settings::NOTIFY_SECURITY,
			$this->getServiceContainer()->get( 'VersionWatch.Settings' )->getNotifications()
		);
	}

	public function testSaysWhenMasterWasCompared() {
		$this->getServiceContainer()->get( 'VersionWatch.ReportStore' )->save( new Report( '20261127100000', [
			new CheckResult(
				component: new Component( Component::EXTENSION, 'Cargo', '3.8.6' ),
				status: CheckResult::CURRENT,
				latest: '3.8.6',
				missingBranch: 'REL1_43'
			),
		] ) );

		[ $html ] = $this->executeSpecialPage( '', null, 'qqx', $this->getTestSysop()->getAuthority() );

		$this->assertStringContainsString( '(versionwatch-note-fallback: REL1_43, master)', $html );
	}

	public function testShowsTheReleaseThatWasCompared() {
		$this->getServiceContainer()->get( 'VersionWatch.ReportStore' )->save( new Report( '20261127100000', [
			new CheckResult(
				component: new Component( Component::EXTENSION, 'TabberNeue', '2.7.1' ),
				status: CheckResult::OUTDATED,
				latest: '4.1.1',
				release: 'v4.1.1'
			),
		] ) );

		[ $html ] = $this->executeSpecialPage( '', null, 'qqx', $this->getTestSysop()->getAuthority() );

		$this->assertStringContainsString( '(versionwatch-repository-release: v4.1.1)', $html );
	}
}
