<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ImpactModule\Http;

/**
 * One request a client wants made, in the form BatchingHttpClient accepts.
 *
 * Value object: two specs that describe the same request are interchangeable,
 * which is what lets the transport answer several callers from one response.
 */
class HttpRequestSpec {

	/**
	 * @param string $url
	 * @param float $timeout Seconds. A batch takes the longest budget asked
	 *   for by the requests in it, so this is an upper bound the client would
	 *   like rather than one it is guaranteed.
	 * @param string $method
	 * @param array<string,string> $headers
	 */
	public function __construct(
		private readonly string $url,
		private readonly float $timeout,
		private readonly string $method = 'GET',
		private readonly array $headers = []
	) {
	}

	public function getUrl(): string {
		return $this->url;
	}

	public function getTimeout(): float {
		return $this->timeout;
	}

	public function getMethod(): string {
		return $this->method;
	}

	/** @return array<string,string> */
	public function getHeaders(): array {
		return $this->headers;
	}

	/**
	 * Identity of the request, for memoizing its response.
	 *
	 * Everything that can change the response is part of it, so a client
	 * needing headers cannot collide with one that does not. The timeout is
	 * not, since it does not change what a request returns.
	 *
	 * Kept to one readable line, because this also keys the request map handed
	 * to MultiHttpClient::runMulti(), which passes those keys back out in its
	 * result.
	 */
	public function getCacheKey(): string {
		$key = $this->method . ' ' . $this->url;
		if ( $this->headers ) {
			$headers = $this->headers;
			ksort( $headers );
			$key .= ' ' . json_encode( $headers );
		}
		return $key;
	}

	/** The request as MultiHttpClient::runMulti() wants it */
	public function toRequestMap(): array {
		return [
			'method' => $this->method,
			'url' => $this->url,
			'headers' => $this->headers,
		];
	}
}
