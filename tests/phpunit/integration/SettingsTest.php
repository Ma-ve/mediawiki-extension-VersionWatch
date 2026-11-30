<?php

namespace MediaWiki\Extension\VersionWatch\Tests\Integration;

use InvalidArgumentException;
use MediaWiki\Content\JsonContent;
use MediaWiki\Extension\VersionWatch\Settings;
use MediaWiki\Revision\SlotRecord;
use MediaWikiIntegrationTestCase;

/**
 * @group Database
 * @covers \MediaWiki\Extension\VersionWatch\Settings
 */
class SettingsTest extends MediaWikiIntegrationTestCase {

	/**
	 * A new instance for each read, since an instance keeps what it read.
	 */
	private function newSettings(): Settings {
		$services = $this->getServiceContainer();
		return new Settings(
			$services->getRevisionLookup(),
			$services->getWikiPageFactory(),
			$services->getTitleFactory(),
			'REL1_43'
		);
	}

	private function getPageText(): string {
		$revision = $this->getServiceContainer()->getRevisionLookup()
			->getRevisionByTitle( $this->newSettings()->getTitle() );
		return $revision->getContent( SlotRecord::MAIN )->getText();
	}

	public function testEmptyWithoutPage() {
		$this->assertSame( [], $this->newSettings()->getRepositories() );
		$this->assertNull( $this->newSettings()->getRepository( 'Echo' ) );
	}

	public function testSetAndRemove() {
		$sysop = $this->getTestSysop()->getAuthority();

		$this->assertStatusGood( $this->newSettings()->setRepository( 'Tabber', false, $sysop, 'Skip Tabber' ) );
		$this->assertStatusGood(
			$this->newSettings()->setRepository( 'GTag', [ 'github' => 'example/GTag' ], $sysop, 'Set GTag' )
		);

		$this->assertSame(
			[ 'GTag' => [ 'github' => 'example/GTag' ], 'Tabber' => false ],
			$this->newSettings()->getRepositories(),
			'Entries are kept and sorted by name'
		);
		$this->assertStringContainsString(
			"\t\"repositories\": {\n\t\t\"GTag\"",
			$this->getPageText(),
			'Stored as readable JSON'
		);

		$this->assertStatusGood( $this->newSettings()->setRepository( 'GTag', null, $sysop, 'Reset GTag' ) );
		$this->assertSame( [ 'Tabber' => false ], $this->newSettings()->getRepositories() );
	}

	public function testRemovingLastEntryLeavesEmptyObject() {
		$sysop = $this->getTestSysop()->getAuthority();
		$this->newSettings()->setRepository( 'Tabber', false, $sysop, 'Skip Tabber' );
		$this->newSettings()->setRepository( 'Tabber', null, $sysop, 'Reset Tabber' );

		$this->assertSame( "{\n\t\"repositories\": {}\n}", $this->getPageText() );
	}

	public function testReadsAndUpgradesPageWithOnlyRepositories() {
		$this->editPage(
			$this->newSettings()->getTitle(),
			new JsonContent( '{ "Tabber": false }' )
		);
		$this->assertSame( [ 'Tabber' => false ], $this->newSettings()->getRepositories() );

		$this->newSettings()->setRepository( 'GTag', false, $this->getTestSysop()->getAuthority(), 'Skip GTag' );
		$this->assertSame(
			[ 'repositories' => [ 'GTag' => false, 'Tabber' => false ] ],
			json_decode( $this->getPageText(), true ),
			'Saving moves the existing entries under "repositories"'
		);
	}

	public function testRequiresPermissionToEditThePage() {
		$status = $this->newSettings()->setRepository(
			'Tabber', false, $this->getTestUser()->getAuthority(), 'Skip Tabber'
		);

		$this->assertStatusNotOK( $status );
		$this->assertSame( [], $this->newSettings()->getRepositories() );
	}

	public function testIgnoresPageThatIsNotJson() {
		$this->editPage(
			$this->newSettings()->getTitle(),
			new JsonContent( '"just a string"' )
		);

		$this->assertSame( [], $this->newSettings()->getRepositories() );
	}

	public function testNotifications() {
		$sysop = $this->getTestSysop()->getAuthority();
		$this->assertSame( Settings::NOTIFY_ALL, $this->newSettings()->getNotifications(), 'All by default' );

		$this->newSettings()->setRepository( 'Tabber', false, $sysop, 'Skip Tabber' );
		$this->assertStatusGood(
			$this->newSettings()->setNotifications( Settings::NOTIFY_SECURITY, $sysop, 'Security only' )
		);

		$this->assertSame( Settings::NOTIFY_SECURITY, $this->newSettings()->getNotifications() );
		$this->assertSame( [ 'Tabber' => false ], $this->newSettings()->getRepositories(), 'Repositories are kept' );
		$this->assertStringStartsWith( "{\n\t\"notifications\": \"security\"", $this->getPageText() );
	}

	public function testUnknownNotificationsValueMeansAll() {
		$this->editPage(
			$this->newSettings()->getTitle(),
			new JsonContent( '{ "notifications": "sometimes" }' )
		);

		$this->assertSame( Settings::NOTIFY_ALL, $this->newSettings()->getNotifications() );
		$this->assertSame( [], $this->newSettings()->getRepositories() );
	}

	public function testRejectsUnknownNotificationsValue() {
		$this->expectException( InvalidArgumentException::class );
		$this->newSettings()->setNotifications( 'sometimes', $this->getTestSysop()->getAuthority(), 'Sometimes' );
	}
}
