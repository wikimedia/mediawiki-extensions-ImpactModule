<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ImpactModule\Tests\Integration\Metrics;

use MediaWiki\Extension\ImpactModule\ImpactModuleServices;
use MediaWiki\Extension\ImpactModule\Metrics\Metric\ExampleMetric;
use MediaWiki\Extension\ImpactModule\Metrics\MetricState;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;
use MockHttpTrait;
use Wikimedia\Http\MultiHttpClient;

/**
 * Coverage of the declaration pass against the real service graph.
 *
 * No metric that declares anything is registered yet, so this cannot show
 * several metrics sharing one batch; that coverage arrives with the first such
 * metric. What it does check is that MetricComputer is wired to a real
 * IPrefetcher - it cannot be constructed otherwise - and that a metric opting
 * out of the declaration pass is neither disturbed by it nor causes a request.
 *
 * The transport itself is covered by AqsClientPrefetchTest, and the
 * orchestration by the unit test, which drives both with mocks.
 *
 * @covers \MediaWiki\Extension\ImpactModule\Metrics\MetricComputer
 */
class MetricComputerPrefetchTest extends MediaWikiIntegrationTestCase {
	use MockHttpTrait;

	public function testMetricDeclaringNothingNeedsNoRequest() {
		$this->overrideConfigValues( [
			'ImpactModuleEnabledMetrics' => [ ExampleMetric::ID ],
			// Make any failure visible instead of turning into MetricState::Error
			'ImpactModuleThrowOnFailures' => true,
		] );
		// Installing a MultiHttpClient makes any call to create() fail the test,
		// and the mock itself refuses every call, so the assertions below only
		// hold if nothing reached the network at all.
		$this->installMockHttp( $this->createNoOpMock( MultiHttpClient::class ) );

		$computer = ImpactModuleServices::wrap( $this->getServiceContainer() )
			->getMetricComputer();
		$results = $computer->getMetricResults( new UserIdentityValue( 1, 'Admin' ) );

		$this->assertSame( [ ExampleMetric::ID ], array_keys( $results ) );
		$this->assertSame(
			MetricState::Ready,
			$results[ExampleMetric::ID]->getState()
		);
		$this->assertSame(
			'42',
			strval( $results[ExampleMetric::ID]->getValue() )
		);
	}
}
