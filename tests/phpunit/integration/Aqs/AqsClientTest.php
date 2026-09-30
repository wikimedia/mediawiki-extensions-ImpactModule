<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ImpactModule\Tests\Integration\Aqs;

use MediaWiki\Extension\ImpactModule\Aqs\AqsClient;
use MediaWiki\Extension\ImpactModule\Aqs\AqsError;
use MediaWiki\Extension\ImpactModule\Aqs\AqsPageType;
use MediaWiki\Extension\ImpactModule\ImpactModuleServices;
use MediaWiki\Json\FormatJson;
use MediaWiki\User\UserIdentity;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;
use MockHttpTrait;
use Wikimedia\Http\MultiHttpClient;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @covers \MediaWiki\Extension\ImpactModule\Aqs\AqsClient
 * @covers \MediaWiki\Extension\ImpactModule\Aqs\AqsError
 * @covers \MediaWiki\Extension\ImpactModule\Aqs\AqsResponseParser
 */
class AqsClientTest extends MediaWikiIntegrationTestCase {
	use MockHttpTrait;

	private const CENTRAL_ID = 12345;

	private function getUser(): UserIdentity {
		return new UserIdentityValue( 1, 'Admin' );
	}

	/**
	 * AqsClient keys its endpoints by central user ID, but which ID a given
	 * local user has is not this class's concern, and the answer depends on
	 * which CentralIdLookup provider happens to be installed: the default one
	 * reports local user IDs, while CentralAuth reports 0 for any account that
	 * is not attached on this wiki. Pin it so these tests exercise AqsClient
	 * either way, and need no database.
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
	 * Answer every request in the batch with one response.
	 *
	 * The shared transport batches even a single request, so these tests mock
	 * MultiHttpClient rather than a lone MWHttpRequest. Installing it also
	 * makes any call to HttpRequestFactory::create() fail the test.
	 */
	private function installSingleResponse( array $response ): void {
		$multiClient = $this->createNoOpMock( MultiHttpClient::class, [ 'runMulti' ] );
		$multiClient->method( 'runMulti' )->willReturnCallback(
			static function ( array $reqs ) use ( $response ) {
				foreach ( $reqs as &$req ) {
					$req['response'] = $response + [
						'code' => 200, 'reason' => '', 'headers' => [],
						'body' => '', 'error' => '',
					];
				}
				return $reqs;
			}
		);
		$this->installMockHttp( $multiClient );
	}

	public function testHTTPNotFound() {
		ConvertibleTimestamp::setFakeTime( '20260116000000' );
		$this->installSingleResponse( [ 'code' => 404 ] );

		$client = $this->getClient();
		$data = $client->getEditsPerDay(
			$this->getUser(),
			AqsPageType::All,
			2
		);
		$this->assertSame( [
			'2026-01-13' => 0,
			'2026-01-14' => 0,
		], $data );
	}

	public function testHTTPError() {
		$this->installSingleResponse( [ 'code' => 500, 'reason' => 'Internal Server Error' ] );

		$client = $this->getClient();

		$this->expectException( AqsError::class );
		try {
			$client->getEditsPerDay(
				$this->getUser(),
				AqsPageType::All,
				2
			);
		} catch ( AqsError $e ) {
			$this->assertStringContainsString(
				'HTTP 500: Internal Server Error',
				$e->getMessage(),
				'the failure says what came back'
			);
			throw $e;
		}
	}

	public static function provideTestNonArray() {
		return [
			'integer' => [ '123' ],
			'string' => [ '"this is a JSON string"' ],
			'invalid JSON' => [ 'most definitely not JSON' ],
		];
	}

	/**
	 * @dataProvider provideTestNonArray
	 */
	public function testNonArray( string $data ) {
		// needs to be something FormatJson parses
		$this->installSingleResponse( [ 'code' => 200, 'body' => $data ] );

		$client = $this->getClient();

		$this->expectException( AqsError::class );
		$client->getEditsPerDay(
			$this->getUser(),
			AqsPageType::All,
			2
		);
	}

	public function testEditsPerDayOK() {
		ConvertibleTimestamp::setFakeTime( '20260116000000' );
		$this->installSingleResponse( [ 'code' => 200, 'body' => FormatJson::encode( [
				'context' => [
					'endpoint' => 'edits/v3/per_editor',
					'user_central_id' => 34722510,
					'page_type' => 'all',
					'granularity' => 'daily',
					'start' => '2026-01-01T00:00:00.000Z',
					'end' => '2026-12-01T00:00:00.000Z',
				],
				'items' => [
					[
						'timestamp' => '2026-01-01T00:00:00.000Z',
						'edit_count' => 23,
					],
					[
						'timestamp' => '2026-01-10T00:00:00.000Z',
						'edit_count' => 12,
					],
					[
						'timestamp' => '2026-02-01T00:00:00.000Z',
						'edit_count' => 4,
					],
				],
			] ) ] );

		$client = $this->getClient();

		$data = $client->getEditsPerDay(
			$this->getUser(),
			AqsPageType::All,
			15
		);
		$this->assertSame( [
			'2025-12-31' => 0,
			'2026-01-01' => 23,
			'2026-01-02' => 0,
			'2026-01-03' => 0,
			'2026-01-04' => 0,
			'2026-01-05' => 0,
			'2026-01-06' => 0,
			'2026-01-07' => 0,
			'2026-01-08' => 0,
			'2026-01-09' => 0,
			'2026-01-10' => 12,
			'2026-01-11' => 0,
			'2026-01-12' => 0,
			'2026-01-13' => 0,
			'2026-01-14' => 0,
		], $data );
	}
}
