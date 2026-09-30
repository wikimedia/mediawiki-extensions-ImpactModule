<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ImpactModule\Aqs;

use InvalidArgumentException;
use LogicException;
use MediaWiki\Extension\ImpactModule\Http\BatchingHttpClient;
use MediaWiki\Extension\ImpactModule\Http\HttpRequestSpec;
use MediaWiki\Extension\ImpactModule\User\CentralUserIdResolver;
use MediaWiki\Json\FormatJson;
use MediaWiki\User\UserIdentity;
use Wikimedia\Timestamp\ConvertibleTimestamp;

class AqsClient {

	/**
	 * Number of days AQS may need to ingest new data.
	 *
	 * Requested date ranges end this many days before today, so that every
	 * day the client reports on is fully ingested: a zero in a result
	 * always means "no activity", never "not processed yet".
	 */
	public const INGESTION_LAG_DAYS = 2;

	private const SECONDS_PER_DAY = 86400;
	private const int AQS_TIMEOUT = 5;

	private readonly AqsResponseParser $responseParser;

	public function __construct(
		private readonly CentralUserIdResolver $centralUserIdResolver,
		private readonly BatchingHttpClient $httpClient,
		private readonly string $baseUrl
	) {
		$this->responseParser = new AqsResponseParser();
	}

	/**
	 * Compute the date range covering the $lastDays most recent fully
	 * ingested days (UTC), as inclusive epoch timestamps.
	 *
	 * Returned as epoch seconds (not formatted dates) so that the URL and
	 * the normalized series are guaranteed to be built from the same window,
	 * even if the computation happens to straddle a UTC midnight.
	 *
	 * @return array{int,int} [ start, end ]
	 */
	private function getDailyRange( int $lastDays ): array {
		if ( $lastDays < 1 ) {
			throw new InvalidArgumentException(
				'$lastDays must be at least 1, got ' . $lastDays
			);
		}

		$end = ConvertibleTimestamp::time() - self::INGESTION_LAG_DAYS * self::SECONDS_PER_DAY;
		$start = $end - ( $lastDays - 1 ) * self::SECONDS_PER_DAY;
		return [ $start, $end ];
	}

	/**
	 * The central user ID that AQS per-editor endpoints are keyed by.
	 *
	 * Callers are expected to have established that the subject has one, which
	 * is what IMetric::isAvailableForUser() is for; reaching here without one
	 * means the two disagree.
	 *
	 * @throws LogicException when the user has no central ID
	 */
	private function getCentralUserId( UserIdentity $user ): int {
		$centralUserId = $this->centralUserIdResolver->getCentralUserId( $user );
		if ( !$centralUserId ) {
			// No central ID, unable to compute
			// TODO: This also happens for suppressed users, figure out a better behaviour...
			throw new LogicException( 'No central ID was returned for user #' . $user->getId() );
		}
		return $centralUserId;
	}

	/**
	 * @throws AqsError when the body is not a JSON array
	 */
	private function parseResponseBody( string $body ): array {
		$jsonStatus = FormatJson::parse( $body, FormatJson::FORCE_ASSOC );
		if ( !$jsonStatus->isOK() ) {
			throw AqsError::newFromStatus( $jsonStatus );
		}

		$data = $jsonStatus->getValue();
		if ( !is_array( $data ) ) {
			throw AqsError::newFromMessage( 'AQS returned a non-array' );
		}
		return $data;
	}

	/**
	 * Build an AQS URL and ask the shared transport for it.
	 *
	 * What a response means is decided here rather than by the transport: to
	 * AQS an HTTP 404 says it holds no data for the range, which is not a
	 * failure. The same absence is reported while the transport is collecting,
	 * so a caller in a declaration pass completes without any I/O.
	 *
	 * @return array|null Decoded response, or null when AQS has no data
	 * @throws AqsError on transport failure or an unexpected response shape
	 */
	private function accessAqsEndpoint( array $params ): ?array {
		$url = implode( '/', array_merge( [ $this->baseUrl ], $params ) );
		$response = $this->httpClient->request(
			new HttpRequestSpec( $url, self::AQS_TIMEOUT )
		);

		if ( $response === null ) {
			// Registered for the next batch, nothing fetched yet
			return null;
		}
		if ( $response->getCode() === 404 ) {
			// No data in AQS
			return null;
		}
		if ( !$response->isSuccess() ) {
			$detail = $response->getFailureDetail();
			throw AqsError::newFromMessage(
				'AQS request failed with HTTP ' . $response->getCode()
					. ( $detail !== '' ? ': ' . $detail : '' )
			);
		}
		return $this->parseResponseBody( $response->getBody() );
	}

	/**
	 * Number of edits the user made per day, over the $lastDays most recent
	 * fully ingested days.
	 *
	 * @return array<string,int> 'Y-m-d' => edit count; dense (every day of
	 *   the window present), ascending. All-zero when AQS has no data.
	 * @throws AqsError on transport failure or an unexpected response shape
	 */
	public function getEditsPerDay(
		UserIdentity $user,
		AqsPageType $pageType,
		int $lastDays
	): array {
		[ $startEpoch, $endEpoch ] = $this->getDailyRange( $lastDays );

		$response = $this->accessAqsEndpoint( [
			'edits', 'v3', 'per_editor',
			$this->getCentralUserId( $user ),
			$pageType->value, 'daily',
			gmdate( 'Ymd', $startEpoch ), gmdate( 'Ymd', $endEpoch ),
		] );

		return $this->responseParser->normalizeDailySeries( $response, $startEpoch, $endEpoch );
	}
}
