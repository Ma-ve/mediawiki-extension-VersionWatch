<?php

namespace MediaWiki\Extension\VersionWatch\Tests\Unit;

use InvalidArgumentException;
use MediaWiki\Extension\VersionWatch\Component;
use MediaWiki\Extension\VersionWatch\InvalidSettingException;
use MediaWiki\Extension\VersionWatch\Repository;
use MediaWiki\Extension\VersionWatch\RepositoryResolver;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\VersionWatch\RepositoryResolver
 */
class RepositoryResolverTest extends MediaWikiUnitTestCase {

	public static function provideReleaseBranch() {
		yield 'patch release' => [ '1.43.12', 'REL1_43' ];
		yield 'pre-release' => [ '1.45.0-alpha', 'REL1_45' ];
	}

	/**
	 * @dataProvider provideReleaseBranch
	 */
	public function testReleaseBranchFor( string $version, string $expected ) {
		$this->assertSame( $expected, RepositoryResolver::releaseBranchFor( $version ) );
	}

	public function testReleaseBranchForInvalidVersion() {
		$this->expectException( InvalidArgumentException::class );
		RepositoryResolver::releaseBranchFor( 'master' );
	}

	public static function provideResolve() {
		yield 'extension defaults to Gerrit release branch' => [
			[],
			new Component( Component::EXTENSION, 'Echo' ),
			new Repository( Repository::GERRIT, 'mediawiki/extensions/Echo', 'REL1_43', 'master' ),
		];
		yield 'skin defaults to skins project' => [
			[],
			new Component( Component::SKIN, 'Vector' ),
			new Repository( Repository::GERRIT, 'mediawiki/skins/Vector', 'REL1_43', 'master' ),
		];
		yield 'a chosen release branch does not fall back to master' => [
			[ 'Echo' => [ 'branch' => 'REL1_43' ] ],
			new Component( Component::EXTENSION, 'Echo' ),
			new Repository( Repository::GERRIT, 'mediawiki/extensions/Echo', 'REL1_43' ),
		];
		yield 'branch override keeps default project' => [
			[ 'Echo' => [ 'branch' => 'master' ] ],
			new Component( Component::EXTENSION, 'Echo' ),
			new Repository( Repository::GERRIT, 'mediawiki/extensions/Echo', 'master' ),
		];
		yield 'GitHub defaults to the default branch' => [
			[ 'GTag' => [ 'github' => 'example/GTag' ] ],
			new Component( Component::EXTENSION, 'GTag' ),
			new Repository( Repository::GITHUB, 'example/GTag', 'HEAD' ),
		];
		yield 'VersionWatch defaults to GitHub' => [
			[],
			new Component( Component::EXTENSION, 'VersionWatch' ),
			new Repository( Repository::GITHUB, 'Ma-ve/mediawiki-extension-VersionWatch', 'HEAD' ),
		];
		yield 'branch override keeps a known repository' => [
			[ 'VersionWatch' => [ 'branch' => 'develop' ] ],
			new Component( Component::EXTENSION, 'VersionWatch' ),
			new Repository( Repository::GITHUB, 'Ma-ve/mediawiki-extension-VersionWatch', 'develop' ),
		];
		yield 'a setting replaces a known repository' => [
			[ 'VersionWatch' => [ 'gerrit' => 'mediawiki/extensions/VersionWatch' ] ],
			new Component( Component::EXTENSION, 'VersionWatch' ),
			new Repository( Repository::GERRIT, 'mediawiki/extensions/VersionWatch', 'REL1_43', 'master' ),
		];
		yield 'known skin' => [
			[],
			new Component( Component::SKIN, 'Citizen' ),
			new Repository( Repository::GITHUB, 'StarCitizenTools/mediawiki-skins-Citizen', 'HEAD' ),
		];
		yield 'known repositories are per type' => [
			[],
			new Component( Component::SKIN, 'VersionWatch' ),
			new Repository( Repository::GERRIT, 'mediawiki/skins/VersionWatch', 'REL1_43', 'master' ),
		];
		yield 'known extension on GitHub' => [
			[],
			new Component( Component::EXTENSION, 'TabberNeue' ),
			new Repository( Repository::GITHUB, 'StarCitizenTools/mediawiki-extensions-TabberNeue', 'HEAD' ),
		];
		yield 'module with a branch uses the project of its extension' => [
			[ 'ConfirmEdit/Turnstile' => [ 'branch' => 'master' ] ],
			new Component( Component::EXTENSION, 'ConfirmEdit/Turnstile', null, null, null, null, 'ConfirmEdit' ),
			new Repository( Repository::GERRIT, 'mediawiki/extensions/ConfirmEdit', 'master' ),
		];
		yield 'skipped' => [
			[ 'MaveVariables' => false ],
			new Component( Component::EXTENSION, 'MaveVariables' ),
			null,
		];
	}

	/**
	 * @dataProvider provideResolve
	 */
	public function testResolve( array $overrides, Component $component, ?Repository $expected ) {
		$resolver = new RepositoryResolver( $overrides, 'REL1_43' );
		$this->assertEquals( $expected, $resolver->resolve( $component ) );
	}

	public static function provideInvalidSetting() {
		yield 'not an object' => [ 'mediawiki/extensions/Echo' ];
		yield 'unknown key' => [ [ 'gitlab' => 'example/Echo' ] ];
		yield 'both hosts' => [ [ 'gerrit' => 'mediawiki/extensions/Echo', 'github' => 'example/Echo' ] ];
		yield 'not a string' => [ [ 'gerrit' => 12 ] ];
		yield 'empty string' => [ [ 'branch' => '' ] ];
	}

	/**
	 * @dataProvider provideInvalidSetting
	 */
	public function testInvalidSetting( $setting ) {
		$resolver = new RepositoryResolver( [ 'Echo' => $setting ], 'REL1_43' );
		$this->expectException( InvalidSettingException::class );
		$resolver->resolve( new Component( Component::EXTENSION, 'Echo' ) );
	}

	public function testDefault() {
		$resolver = new RepositoryResolver( [ 'Echo' => [ 'github' => 'example/Echo' ] ], 'REL1_43' );
		$this->assertEquals(
			new Repository( Repository::GERRIT, 'mediawiki/extensions/Echo', 'REL1_43', 'master' ),
			$resolver->getDefault( new Component( Component::EXTENSION, 'Echo' ) )
		);
	}

	public function testHasSetting() {
		$resolver = new RepositoryResolver(
			[ 'Tabber' => false, 'GTag' => [ 'github' => 'example/GTag' ] ],
			'REL1_43'
		);

		$this->assertTrue(
			$resolver->hasSetting( new Component( Component::EXTENSION, 'Tabber' ) ),
			'Including false'
		);
		$this->assertTrue( $resolver->hasSetting( new Component( Component::EXTENSION, 'GTag' ) ) );
		$this->assertFalse( $resolver->hasSetting( new Component( Component::EXTENSION, 'Echo' ) ) );
	}
}
