<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ImpactModule\Tests\Unit\Metrics\Metric;

use LogicException;
use MediaWiki\Extension\ImpactModule\Metrics\Metric\EditCountMetric;
use MediaWiki\Extension\ImpactModule\Metrics\MetricResult;
use MediaWiki\User\UserEditTracker;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\ImpactModule\Metrics\Metric\EditCountMetric
 */
class EditCountMetricTest extends MediaWikiUnitTestCase {

	private function newMetric( ?int $editCount ): EditCountMetric {
		$userEditTracker = $this->createMock( UserEditTracker::class );
		$userEditTracker->method( 'getUserEditCount' )
			->willReturn( $editCount );
		return new EditCountMetric( $userEditTracker );
	}

	public static function provideComputeMetric(): iterable {
		yield 'no edits' => [ 0 ];
		yield 'some edits' => [ 42 ];
	}

	/**
	 * @dataProvider provideComputeMetric
	 */
	public function testComputeMetric( int $editCount ) {
		$this->assertEquals(
			MetricResult::ready( $editCount ),
			$this->newMetric( $editCount )->computeMetric( new UserIdentityValue( 1, 'Admin' ) )
		);
	}

	public function testComputeMetricForAnonymousUser() {
		$this->expectException( LogicException::class );
		$this->newMetric( null )->computeMetric( new UserIdentityValue( 0, '127.0.0.1' ) );
	}

	public function testIsAvailableForUser() {
		$metric = new EditCountMetric( $this->createNoOpMock( UserEditTracker::class ) );
		$this->assertTrue( $metric->isAvailableForUser( new UserIdentityValue( 1, 'Admin' ) ) );
		$this->assertFalse( $metric->isAvailableForUser( new UserIdentityValue( 0, '127.0.0.1' ) ) );
	}
}
