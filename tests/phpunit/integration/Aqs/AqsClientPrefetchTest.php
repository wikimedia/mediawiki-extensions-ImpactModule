<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ImpactModule\Tests\Integration\Aqs;

use MediaWiki\Extension\ImpactModule\Aqs\AqsClient;
use MediaWiki\Extension\ImpactModule\Aqs\AqsError;
use MediaWiki\Extension\ImpactModule\Aqs\AqsPageType;
use MediaWiki\Extension\ImpactModule\Http\BatchingHttpClient;
use MediaWiki\Extension\ImpactModule\Http\HttpRequestSpec;
use MediaWiki\Extension\ImpactModule\ImpactModuleServices;
use MediaWiki\Json\FormatJson;
use MediaWiki\User\UserIdentity;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;
use MockHttpTrait;
use Wikimedia\Http\MultiHttpClient;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * Tests of AqsClient over the shared transport: what it asks for, when, and
 * how it reads back what arrives.
 *
 * Each test installs a MultiHttpClient, which makes any call to
 * HttpRequestFactory::create() fail the test. That is the point: it proves
 * every request goes through the transport, and that nothing is quietly
 * fetched outside a batch.
 *
 * @covers \MediaWiki\Extension\ImpactModule\Http\BatchingHttpClient
 * @covers \MediaWiki\Extension\ImpactModule\Http\HttpRequestSpec
 * @covers \MediaWiki\Extension\ImpactModule\Http\HttpResponse
 * @covers \MediaWiki\Extension\ImpactModule\Aqs\AqsClient
 * @covers \MediaWiki\Extension\ImpactModule\Aqs\AqsError
 */
class AqsClientPrefetchTest extends MediaWikiIntegrationTestCase {
	use MockHttpTrait;

	private const BASE_URL = 'https://aqs.test/metrics';
	private const CENTRAL_ID = 12345;
	/** 2 days, ending INGESTION_LAG_DAYS before the faked today */
	private const LAST_DAYS = 2;
	private const EDITS_URL = self::BASE_URL
		. '/edits/v3/per_editor/12345/content/daily/20260113/20260114';
	private const EDITS_ALL_URL = self::BASE_URL
		. '/edits/v3/per_editor/12345/all_page_types/daily/20260113/20260114';

	protected function setUp(): void {
		parent::setUp();
		ConvertibleTimestamp::setFakeTime( '20260116000000' );
		$this->overrideConfigValue( 'ImpactModuleAqsBaseURL', self::BASE_URL );
	}

	private function getUser(): UserIdentity {
		return new UserIdentityValue( 1, 'Admin' );
	}

	/**
	 * Which central ID a local user has is not this class's concern, and the
	 * answer depends on which CentralIdLookup provider is installed, so pin it.
	 * These tests then exercise AqsClient either way and need no database.
	 *
	 * Pinned here rather than in setUp() because installMockHttp() goes through
	 * setService(), which resets every service instance that was not itself set
	 * that way - the resolver included, and with it anything pinned on it.
	 */
	private function getClient(): AqsClient {
		$imServices = ImpactModuleServices::wrap( $this->getServiceContainer() );
		$imServices->getCentralUserIdResolver()
			->setDebugCentralUserId( self::CENTRAL_ID );
		return $imServices->getAqsClient();
	}

	/**
	 * The key the transport uses for a GET of this URL, which is also how
	 * makeFakeHttpMultiClient() matches a response to a request.
	 *
	 * Derived rather than written out, so these tests do not care what the key
	 * looks like. The timeout is not part of it.
	 */
	private static function requestKey( string $url ): string {
		return ( new HttpRequestSpec( $url, 1 ) )->getCacheKey();
	}

	private function getHttpClient(): BatchingHttpClient {
		return ImpactModuleServices::wrap( $this->getServiceContainer() )
			->getBatchingHttpClient();
	}

	private static function dailySeries( string $countField, array $countByDate ): string {
		$items = [];
		foreach ( $countByDate as $date => $count ) {
			$items[] = [ 'timestamp' => $date . 'T00:00:00.000Z', $countField => $count ];
		}
		return FormatJson::encode( [ 'items' => $items ] );
	}

	public function testFlushCollectedFetchesEverythingAtOnce() {
		$this->installMockHttp( $this->makeFakeHttpMultiClient( [
			self::requestKey( self::EDITS_URL ) => self::dailySeries( 'edit_count', [ '2026-01-13' => 3 ] ),
			self::requestKey( self::EDITS_ALL_URL ) => self::dailySeries( 'edit_count', [ '2026-01-14' => 9 ] ),
		] ) );

		$client = $this->getClient();
		$user = $this->getUser();

		$this->getHttpClient()->startCollecting();
		$this->assertSame(
			[ '2026-01-13' => 0, '2026-01-14' => 0 ],
			$client->getEditsPerDay( $user, AqsPageType::Content, self::LAST_DAYS ),
			'a collecting call reports no data instead of fetching'
		);
		$client->getEditsPerDay( $user, AqsPageType::All, self::LAST_DAYS );
		$this->getHttpClient()->flushCollected();

		$this->assertSame(
			[ '2026-01-13' => 3, '2026-01-14' => 0 ],
			$client->getEditsPerDay( $user, AqsPageType::Content, self::LAST_DAYS ),
			'the edits series comes from the batch'
		);
		$this->assertSame(
			[ '2026-01-13' => 0, '2026-01-14' => 9 ],
			$client->getEditsPerDay( $user, AqsPageType::All, self::LAST_DAYS ),
			'the second series comes from the same batch'
		);
	}

	public function testFlushCollectedMakesOneRequestPerDistinctUrl() {
		$collectedReqs = [];
		$multiClient = $this->createNoOpMock( MultiHttpClient::class, [ 'runMulti' ] );
		$multiClient->method( 'runMulti' )->willReturnCallback(
			static function ( array $reqs ) use ( &$collectedReqs ) {
				$collectedReqs = array_column( $reqs, 'url' );
				foreach ( $reqs as &$req ) {
					$req['response'] = [
						'code' => 404, 'reason' => '', 'headers' => [], 'body' => '', 'error' => '',
					];
				}
				return $reqs;
			}
		);
		$this->installMockHttp( $multiClient );

		$client = $this->getClient();
		$user = $this->getUser();

		$this->getHttpClient()->startCollecting();
		// The same request declared twice, as two metrics reading one series would
		$client->getEditsPerDay( $user, AqsPageType::Content, self::LAST_DAYS );
		$client->getEditsPerDay( $user, AqsPageType::Content, self::LAST_DAYS );
		$client->getEditsPerDay( $user, AqsPageType::All, self::LAST_DAYS );
		$this->getHttpClient()->flushCollected();

		$this->assertSame(
			[ self::EDITS_URL, self::EDITS_ALL_URL ],
			$collectedReqs,
			'duplicate declarations collapse into a single request'
		);
	}

	public function testFlushCollectedHandlesNoData() {
		$this->installMockHttp( $this->makeFakeHttpMultiClient( [
			self::requestKey( self::EDITS_URL ) => [ 'code' => 404 ],
		] ) );

		$client = $this->getClient();
		$user = $this->getUser();

		$this->getHttpClient()->startCollecting();
		$client->getEditsPerDay( $user, AqsPageType::Content, self::LAST_DAYS );
		$this->getHttpClient()->flushCollected();

		$this->assertSame(
			[ '2026-01-13' => 0, '2026-01-14' => 0 ],
			$client->getEditsPerDay( $user, AqsPageType::Content, self::LAST_DAYS ),
			'an HTTP 404 in the batch is memoized as no activity'
		);
	}

	public function testFlushCollectedMemoizesFailures() {
		$this->installMockHttp( $this->makeFakeHttpMultiClient( [
			self::requestKey( self::EDITS_URL ) => [ 'code' => 500, 'reason' => 'Internal Server Error' ],
		] ) );

		$client = $this->getClient();
		$user = $this->getUser();

		$this->getHttpClient()->startCollecting();
		$client->getEditsPerDay( $user, AqsPageType::Content, self::LAST_DAYS );
		// A failing request must not make flushing itself throw
		$this->getHttpClient()->flushCollected();

		// Rethrown on access rather than retried one request at a time
		$this->expectException( AqsError::class );
		$this->expectExceptionMessage( 'AQS request failed with HTTP 500' );
		$client->getEditsPerDay( $user, AqsPageType::Content, self::LAST_DAYS );
	}

	public function testFlushCollectedReportsTransportFailures() {
		$this->installMockHttp( $this->makeFakeHttpMultiClient( [
			self::requestKey( self::EDITS_URL ) => [ 'code' => 0, 'error' => 'could not connect' ],
		] ) );

		$client = $this->getClient();
		$user = $this->getUser();

		$this->getHttpClient()->startCollecting();
		$client->getEditsPerDay( $user, AqsPageType::Content, self::LAST_DAYS );
		$this->getHttpClient()->flushCollected();

		// A response that never arrived is reported as a transport error
		$this->expectException( AqsError::class );
		$this->expectExceptionMessage( 'HTTP 0: could not connect' );
		$client->getEditsPerDay( $user, AqsPageType::Content, self::LAST_DAYS );
	}

	public function testFlushCollectedWithNothingCollected() {
		$this->installMockHttp( $this->createNoOpMock( MultiHttpClient::class ) );

		$client = $this->getClient();
		$this->getHttpClient()->startCollecting();
		// No endpoint accessed, so runMulti() must not be called either
		$this->getHttpClient()->flushCollected();
		$this->assertTrue( true );
	}

	/**
	 * A request outside a collecting pass still goes through the transport,
	 * which makes it on its own but remembers the outcome like any other.
	 */
	public function testAFailureOutsideABatchIsMemoizedToo() {
		$batches = 0;
		$multiClient = $this->createNoOpMock( MultiHttpClient::class, [ 'runMulti' ] );
		$multiClient->method( 'runMulti' )->willReturnCallback(
			static function ( array $reqs ) use ( &$batches ) {
				$batches++;
				foreach ( $reqs as &$req ) {
					$req['response'] = [
						'code' => 500, 'reason' => 'Internal Server Error',
						'headers' => [], 'body' => '', 'error' => '',
					];
				}
				return $reqs;
			}
		);
		$this->installMockHttp( $multiClient );

		$client = $this->getClient();
		$user = $this->getUser();

		// Two callers wanting the same URL, one request between them, and the
		// same error reported to both
		for ( $i = 0; $i < 2; $i++ ) {
			try {
				$client->getEditsPerDay( $user, AqsPageType::Content, self::LAST_DAYS );
				$this->fail( 'Expected AqsError on attempt ' . $i );
			} catch ( AqsError $e ) {
				$this->assertStringContainsString( 'HTTP 500', $e->getMessage() );
			}
		}
		$this->assertSame( 1, $batches, 'the second ask was answered without a request' );
	}

	public function testAlreadyMemoizedRequestsAreNotCollectedAgain() {
		$collectedReqs = [];
		$multiClient = $this->createNoOpMock( MultiHttpClient::class, [ 'runMulti' ] );
		$multiClient->method( 'runMulti' )->willReturnCallback(
			static function ( array $reqs ) use ( &$collectedReqs ) {
				$collectedReqs[] = array_column( $reqs, 'url' );
				foreach ( $reqs as &$req ) {
					$req['response'] = [
						'code' => 404, 'reason' => '', 'headers' => [], 'body' => '', 'error' => '',
					];
				}
				return $reqs;
			}
		);
		$this->installMockHttp( $multiClient );

		$client = $this->getClient();
		$user = $this->getUser();

		$this->getHttpClient()->startCollecting();
		$client->getEditsPerDay( $user, AqsPageType::Content, self::LAST_DAYS );
		$this->getHttpClient()->flushCollected();

		$this->getHttpClient()->startCollecting();
		$client->getEditsPerDay( $user, AqsPageType::Content, self::LAST_DAYS );
		$this->getHttpClient()->flushCollected();

		$this->assertSame(
			[ [ self::EDITS_URL ] ],
			$collectedReqs,
			'a second collecting pass does not re-request what is already memoized'
		);
	}
}
