<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ImpactModule\Prefetch;

/**
 * A backend that can be asked what data is wanted before fetching any of it.
 *
 * Lets a caller with several independent consumers gather everything they need
 * and fetch it in one go, without the caller having to know which backend the
 * consumers talk to, or how it batches.
 */
interface IPrefetcher {

	/**
	 * Start registering requested data instead of fetching it.
	 *
	 * Between this call and flushCollected(), requests are recorded and
	 * callers get whatever the backend uses to mean "no data", so they run to
	 * completion without any I/O. Results obtained while collecting are not
	 * meaningful and must be discarded.
	 */
	public function startCollecting(): void;

	/**
	 * Fetch everything registered since startCollecting(), as few round trips
	 * as the backend can manage, and remember the results so that a
	 * subsequent ordinary request is served without I/O.
	 *
	 * Stops collecting. Implementations must not throw: a failed request is
	 * to be reported when a caller asks for that particular data, so that one
	 * failure does not take out everything collected alongside it.
	 */
	public function flushCollected(): void;
}
