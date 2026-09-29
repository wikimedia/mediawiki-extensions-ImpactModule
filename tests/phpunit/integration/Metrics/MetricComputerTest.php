<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ImpactModule\Tests\Integration\Metrics;

use MediaWiki\Extension\ImpactModule\ImpactModuleServices;
use MediaWikiIntegrationTestCase;
use MockHttpTrait;

/**
 * @covers \MediaWiki\Extension\ImpactModule\Metrics\MetricComputer
 * @group Database
 */
class MetricComputerTest extends MediaWikiIntegrationTestCase {
	use MockHttpTrait;

	public function testComputeNoMetrics() {
		$this->overrideConfigValue( 'ImpactModuleEnabledMetrics', [] );

		$computer = ImpactModuleServices::wrap( $this->getServiceContainer() )
			->getMetricComputer();
		$this->assertSame(
			[],
			$computer->getMetricResults( $this->getTestUser()->getUserIdentity() )
		);
	}

	public function testComputeEnabledMetrics() {
		// Enabled metrics may declare data they need, and the declaration pass
		// fetches it before anything is computed. This test is about which keys
		// come back rather than about their values, so answer every request with
		// the same failure: the result is then MetricState::Error throughout,
		// which the assertion below does not care about.
		$this->installMockHttp( $this->makeFakeHttpMultiClient( [] ) );

		$imServices = ImpactModuleServices::wrap( $this->getServiceContainer() );
		$computer = $imServices->getMetricComputer();
		$factory = $imServices->getMetricFactory();

		$data = $computer->getMetricResults( $this->getTestUser()->getUserIdentity() );
		$this->assertSame(
			$factory->getEnabledIds(),
			array_keys( $data )
		);
	}
}
