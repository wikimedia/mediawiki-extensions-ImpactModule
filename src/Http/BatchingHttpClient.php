<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ImpactModule\Http;

use MediaWiki\Extension\ImpactModule\Prefetch\IPrefetcher;
use MediaWiki\Http\HttpRequestFactory;
use Wikimedia\MapCacheLRU\MapCacheLRU;

/**
 * Makes the requests that several API clients want, together.
 *
 * Clients ask for what they need through request(). During a collecting pass
 * nothing is fetched: each request is registered and the caller is told there
 * is no response yet, so it runs to completion without any I/O. flushCollected()
 * then makes everything registered at once, and a client asking again afterwards
 * is answered from the results.
 *
 * Being shared is the point. One collecting pass covers every client, so their
 * requests go out together rather than one service's batch waiting on another's,
 * and a request that two clients both want is made once.
 *
 * Knows nothing about any particular API: it deals in requests and responses,
 * and leaves what a status code or a body means to whoever asked. Bodies are
 * handed back as they arrived, so a client that wants one decoded decodes it -
 * which also means a failing service's problem document survives intact.
 */
class BatchingHttpClient implements IPrefetcher {

	/**
	 * How many responses to remember. Bounded so that a client fanning out over
	 * many URLs cannot grow this without limit; one request is not expected to
	 * come anywhere near it.
	 */
	private const int MAX_MEMOIZED_RESPONSES = 1000;

	/**
	 * Responses obtained so far, by request cache key.
	 *
	 * In-process and request-scoped by design. Whatever is kept here must stay
	 * that way: a store that serialises would have to serialise these values,
	 * and unserialising something derived from an external response is not
	 * something to do lightly.
	 *
	 * @var MapCacheLRU
	 */
	private readonly MapCacheLRU $responses;
	private bool $collecting = false;
	/** @var array<string,HttpRequestSpec> Registered requests, by cache key */
	private array $pending = [];

	public function __construct(
		private readonly HttpRequestFactory $httpRequestFactory
	) {
		$this->responses = new MapCacheLRU( self::MAX_MEMOIZED_RESPONSES );
	}

	/**
	 * The response for a request, making it if it has not been made yet.
	 *
	 * @return HttpResponse|null Null while collecting, meaning "not fetched
	 *   yet". Callers must treat that as an absence of data rather than an
	 *   error: a collecting pass exists to find out what is wanted, and
	 *   discards whatever it is told.
	 */
	public function request( HttpRequestSpec $spec ): ?HttpResponse {
		$key = $spec->getCacheKey();
		if ( $this->responses->has( $key ) ) {
			return $this->responses->get( $key );
		}

		if ( $this->collecting ) {
			$this->pending[$key] = $spec;
			return null;
		}

		$response = $this->runBatch( [ $key => $spec ] )[$key];
		$this->responses->set( $key, $response );
		return $response;
	}

	/** @inheritDoc */
	public function startCollecting(): void {
		$this->collecting = true;
	}

	/**
	 * @inheritDoc
	 *
	 * Everything registered goes out in one batch, whatever budgets the
	 * requests asked for; see runBatch() for why that beats a batch per budget.
	 *
	 * Never throws. A request that failed is remembered as a failed response
	 * and handed to whoever asks for it, so one broken endpoint neither takes
	 * out the rest of the batch nor gets quietly retried afterwards.
	 */
	public function flushCollected(): void {
		$this->collecting = false;
		$pending = $this->pending;
		$this->pending = [];
		if ( !$pending ) {
			return;
		}

		foreach ( $this->runBatch( $pending ) as $key => $response ) {
			// Nothing already answered is ever registered, so this cannot
			// displace a response a caller has been given
			$this->responses->set( $key, $response );
		}
	}

	/**
	 * @param array<string,HttpRequestSpec> $specs Keyed by cache key
	 * @return array<string,HttpResponse> Keyed the same way
	 */
	private function runBatch( array $specs ): array {
		// MultiHttpClient applies one timeout to a whole batch, and runMulti()
		// does not return until every request in it has finished. The batch
		// therefore takes the longest budget asked for: the caller waits for
		// the slowest request either way, so this costs nothing, whereas a
		// batch per budget would make the caller wait for them in turn.
		//
		// The cost is that a request can outlive the budget it asked for. Curl
		// could enforce one per request - CURLOPT_TIMEOUT_MS is set per handle -
		// but MultiHttpClient reads it from the batch options rather than from
		// the request, so that is not available to ask for today.
		$timeout = max( array_map(
			static fn ( HttpRequestSpec $spec ) => $spec->getTimeout(),
			$specs
		) );

		$reqs = [];
		foreach ( $specs as $key => $spec ) {
			$reqs[$key] = $spec->toRequestMap();
		}

		$results = $this->httpRequestFactory
			->createMultiClient( [ 'reqTimeout' => $timeout ] )
			->runMulti( $reqs, [], __METHOD__ );

		$responses = [];
		foreach ( $results as $key => $req ) {
			$responses[$key] = HttpResponse::newFromMultiResponse( $req['response'] );
		}
		return $responses;
	}
}
