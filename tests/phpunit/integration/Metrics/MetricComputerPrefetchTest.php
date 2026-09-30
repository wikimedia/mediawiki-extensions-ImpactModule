<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ImpactModule\Tests\Integration\Metrics;

use MediaWiki\Extension\ImpactModule\Http\HttpRequestSpec;
use MediaWiki\Extension\ImpactModule\ImpactModuleServices;
use MediaWiki\Extension\ImpactModule\Metrics\Metric\ExampleMetric;
use MediaWiki\Extension\ImpactModule\Metrics\Metric\LongestStreakMetric;
use MediaWiki\Extension\ImpactModule\Metrics\MetricComputer;
use MediaWiki\Extension\ImpactModule\Metrics\MetricState;
use MediaWiki\Json\FormatJson;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;
use MockHttpTrait;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * End-to-end coverage of the declaration pass against the real service graph.
 *
 * Installing a MultiHttpClient makes any call to HttpRequestFactory::create()
 * fail the test, so these tests prove that whatever a metric needs comes from
 * the batch, and that nothing is fetched one request at a time afterwards.
 *
 * @covers \MediaWiki\Extension\ImpactModule\Metrics\MetricComputer
 * @covers \MediaWiki\Extension\ImpactModule\Metrics\Metric\LongestStreakMetric
 */
class MetricComputerPrefetchTest extends MediaWikiIntegrationTestCase {
	use MockHttpTrait;

	private const BASE_URL = 'https://aqs.test/metrics';
	private const CENTRAL_ID = 12345;
	/** LongestStreakMetric looks back 60 days, ending INGESTION_LAG_DAYS before the faked today */
	private const EDITS_URL = self::BASE_URL
		. '/edits/v3/per_editor/12345/content/daily/20251116/20260114';

	/**
	 * Which central ID the subject has is not this class's concern, and the
	 * answer depends on which CentralIdLookup provider is installed, so pin it.
	 * These tests then run the same way either way and need no database.
	 *
	 * Pinned here rather than in setUp() because installMockHttp() goes through
	 * setService(), which resets every service instance that was not itself set
	 * that way - the resolver included, and with it anything pinned on it.
	 */
	private function getComputer(): MetricComputer {
		$imServices = ImpactModuleServices::wrap( $this->getServiceContainer() );
		$imServices->getCentralUserIdResolver()
			->setDebugCentralUserId( self::CENTRAL_ID );
		return $imServices->getMetricComputer();
	}

	/**
	 * The key the transport uses for a GET of this URL, which is also how
	 * makeFakeHttpMultiClient() matches a response to a request.
	 */
	private static function requestKey( string $url ): string {
		return ( new HttpRequestSpec( $url, 1 ) )->getCacheKey();
	}

	protected function setUp(): void {
		parent::setUp();
		ConvertibleTimestamp::setFakeTime( '20260116000000' );
		$this->overrideConfigValues( [
			'ImpactModuleAqsBaseURL' => self::BASE_URL,
			'ImpactModuleEnabledMetrics' => [
				// ExampleMetric declares nothing and needs no HTTP, so it also
				// covers a metric that opts out of the declaration pass
				ExampleMetric::ID,
				LongestStreakMetric::ID,
			],
			// Make any failure visible instead of turning into MetricState::Error
			'ImpactModuleThrowOnFailures' => true,
		] );
	}

	public function testDeclaredDataIsServedFromTheBatch() {
		$this->installMockHttp( $this->makeFakeHttpMultiClient( [
			self::requestKey( self::EDITS_URL ) => FormatJson::encode( [ 'items' => [
				// Three consecutive days, so the longest streak is 3
				[ 'timestamp' => '2026-01-10T00:00:00.000Z', 'edit_count' => 1 ],
				[ 'timestamp' => '2026-01-11T00:00:00.000Z', 'edit_count' => 2 ],
				[ 'timestamp' => '2026-01-12T00:00:00.000Z', 'edit_count' => 4 ],
				// A later, shorter one that must not win
				[ 'timestamp' => '2026-01-14T00:00:00.000Z', 'edit_count' => 9 ],
			] ] ),
		] ) );

		$computer = $this->getComputer();
		$results = $computer->getMetricResults( new UserIdentityValue( 1, 'Admin' ) );

		$this->assertSame(
			[ ExampleMetric::ID, LongestStreakMetric::ID ],
			array_keys( $results )
		);
		foreach ( $results as $metricId => $result ) {
			$this->assertSame(
				MetricState::Ready,
				$result->getState(),
				$metricId . ' should have been computed'
			);
		}
		$this->assertSame(
			'3',
			strval( $results[LongestStreakMetric::ID]->getValue() ),
			'the declaring metric is served from the batch'
		);
		$this->assertSame(
			'42',
			strval( $results[ExampleMetric::ID]->getValue() ),
			'a metric that declares nothing is unaffected'
		);
	}

	public function testMetricsSurviveAFailedBatch() {
		$this->overrideConfigValue( 'ImpactModuleThrowOnFailures', false );
		$this->installMockHttp( $this->makeFakeHttpMultiClient( [
			self::requestKey( self::EDITS_URL ) => [ 'code' => 500, 'reason' => 'Internal Server Error' ],
		] ) );

		$computer = $this->getComputer();
		$results = $computer->getMetricResults( new UserIdentityValue( 1, 'Admin' ) );

		// The failure is confined to the metric that asked for that URL, and is
		// reported rather than retried one request at a time
		$this->assertSame(
			MetricState::Error,
			$results[LongestStreakMetric::ID]->getState()
		);
		$this->assertSame(
			MetricState::Ready,
			$results[ExampleMetric::ID]->getState(),
			'a failing backend degrades one metric, not the page'
		);
	}

	public function testNoDataIsAnEmptyStreakRatherThanAFailure() {
		$this->installMockHttp( $this->makeFakeHttpMultiClient( [
			self::requestKey( self::EDITS_URL ) => [ 'code' => 404 ],
		] ) );

		$computer = $this->getComputer();
		$results = $computer->getMetricResults( new UserIdentityValue( 1, 'Admin' ) );

		$this->assertSame(
			MetricState::Ready,
			$results[LongestStreakMetric::ID]->getState()
		);
		$this->assertSame(
			'0',
			strval( $results[LongestStreakMetric::ID]->getValue() )
		);
	}
}
