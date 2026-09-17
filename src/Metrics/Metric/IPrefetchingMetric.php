<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ImpactModule\Metrics\Metric;

use MediaWiki\Extension\ImpactModule\Metrics\MetricComputer;
use MediaWiki\User\UserIdentity;

/**
 * An IMetric that can declare the external data it needs before computing.
 *
 * Implementing this is optional. MetricComputer asks every metric that does to
 * declare its needs first, fetches all of them together, and only then
 * computes. A metric that does not implement it still works, and so does one
 * whose declaration is incomplete - the data it did not declare is simply
 * fetched on its own when computeMetric() asks for it, which is slower rather
 * than wrong.
 *
 * @see MetricComputer::getMetricResults()
 */
interface IPrefetchingMetric extends IMetric {

	/**
	 * Declare the external data computeMetric() is going to need.
	 *
	 * Implementations should make the same calls computeMetric() makes, and
	 * ignore what comes back: while a declaration pass is running, those calls
	 * register what they want rather than fetching it, and the values they
	 * return are meaningless.
	 *
	 * @param UserIdentity $user Subject of the metric
	 */
	public function prefetch( UserIdentity $user ): void;
}
