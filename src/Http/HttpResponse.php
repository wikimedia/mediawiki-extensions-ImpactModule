<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ImpactModule\Http;

/**
 * What came back for one request, or what went wrong instead.
 *
 * Deliberately says nothing about content: whether a body is JSON, and what a
 * given status code means for a given API, is the calling client's business.
 * A 404 is "no data" to one service and an error to another.
 */
class HttpResponse {

	/**
	 * @param int $code HTTP status, or 0 when no response arrived
	 * @param string $body
	 * @param string $error Transport error, empty when there was none
	 * @param string $reason HTTP reason phrase
	 */
	public function __construct(
		private readonly int $code,
		private readonly string $body,
		private readonly string $error = '',
		private readonly string $reason = ''
	) {
	}

	/** Build from one entry of a MultiHttpClient::runMulti() result */
	public static function newFromMultiResponse( array $response ): self {
		return new self(
			(int)$response['code'],
			(string)( $response['body'] ?? '' ),
			(string)( $response['error'] ?? '' ),
			(string)( $response['reason'] ?? '' )
		);
	}

	public function getCode(): int {
		return $this->code;
	}

	public function getBody(): string {
		return $this->body;
	}

	public function getError(): string {
		return $this->error;
	}

	public function getReason(): string {
		return $this->reason;
	}

	/** Did an HTTP response arrive, and was it a success? */
	public function isSuccess(): bool {
		return $this->error === '' && $this->code >= 200 && $this->code <= 299;
	}

	/**
	 * Why this response is not usable, as far as can be said without knowing
	 * which service it came from: the reason phrase when there is one, and the
	 * transport error when nothing arrived at all.
	 */
	public function getFailureDetail(): string {
		return $this->reason !== '' ? $this->reason : $this->error;
	}
}
