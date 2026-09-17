<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ImpactModule\Metrics;

use LogicException;
use MediaWiki\Config\Config;
use MediaWiki\Extension\ImpactModule\Metrics\Cache\NoCachePolicy;
use MediaWiki\Extension\ImpactModule\Metrics\Cache\TtlCachePolicy;
use MediaWiki\Extension\ImpactModule\Metrics\Metric\IMetric;
use MediaWiki\Extension\ImpactModule\Metrics\Metric\IPrefetchingMetric;
use MediaWiki\Extension\ImpactModule\Prefetch\IPrefetcher;
use MediaWiki\User\UserIdentity;
use Psr\Log\LoggerInterface;
use Throwable;
use Wikimedia\Assert\Assert;
use Wikimedia\JsonCodec\JsonCodecInterface;
use Wikimedia\ObjectCache\WANObjectCache;

/**
 * Compute registered metrics
 *
 * This is the main entrypoint to metric data.
 */
class MetricComputer {

	public function __construct(
		private readonly Config $config,
		private readonly JsonCodecInterface $jsonCodec,
		private readonly WANObjectCache $cache,
		private readonly LoggerInterface $logger,
		private readonly MetricFactory $metricFactory,
		private readonly IPrefetcher $prefetcher
	) {
	}

	/**
	 * @return array<string, MetricResult>
	 */
	public function getMetricResults( UserIdentity $user ): array {
		$metricIds = $this->metricFactory->getEnabledIds();
		$this->prefetchMetrics( $metricIds, $user );

		$result = [];
		foreach ( $metricIds as $metricId ) {
			$result[$metricId] = $this->getMetricResult( $metricId, $user );
		}
		return $result;
	}

	/**
	 * Let every metric that can declare the external data it needs do so, then
	 * fetch all of it in one go.
	 *
	 * Without this, each metric fetches its own data while the next one waits,
	 * so the cost of a page grows with the number of metrics.
	 *
	 * Metrics whose result is already cached are left out. Their data would be
	 * fetched only for getMetricResult() to serve the cached value and never look
	 * at it, which would make a warm render more expensive than not declaring at all.
	 *
	 * @param string[] $metricIds
	 */
	private function prefetchMetrics( array $metricIds, UserIdentity $user ): void {
		/** @var array<string,IPrefetchingMetric> $candidates */
		$candidates = [];
		/** @var array<string,array{key:string,version:?int}> $lookups */
		$lookups = [];
		foreach ( $metricIds as $metricId ) {
			$metric = $this->metricFactory->getMetric( $metricId );
			if ( !$metric instanceof IPrefetchingMetric ) {
				continue;
			}
			$candidates[$metricId] = $metric;

			$cachePolicy = $this->getTtlCachePolicy( $metric );
			if ( $cachePolicy !== null ) {
				$lookups[$metricId] = [
					'key' => $this->makeMetricCacheKey( $metricId, $user, $cachePolicy ),
					'version' => $cachePolicy->getCacheVersion(),
				];
			}
		}

		$cachedIds = $this->findCachedMetricIds( $lookups );

		$metrics = [];
		foreach ( $candidates as $metricId => $metric ) {
			if ( isset( $cachedIds[$metricId] ) ) {
				continue;
			}
			// Only worth asking once we know the metric will actually be computed
			if ( $metric->isAvailableForUser( $user ) ) {
				$metrics[] = $metric;
			}
		}
		if ( !$metrics ) {
			return;
		}

		$this->prefetcher->startCollecting();
		try {
			foreach ( $metrics as $metric ) {
				try {
					$metric->prefetch( $user );
				} catch ( Throwable $e ) {
					// A metric that cannot declare its needs is not fatal: it falls back to
					// fetching them itself, which is slower rather than wrong.
					$this->logger->warning(
						'Failed to prefetch metric {metric} due to {errorName}',
						[
							'exception' => $e,
							'errorName' => $e->getMessage(),
							'metric' => $metric->getId(),
						]
					);
				}
			}
		} finally {
			$this->prefetcher->flushCollected();
		}
	}

	private function makeMetricCacheKey(
		string $metricId, UserIdentity $user, TtlCachePolicy $cachePolicy
	): string {
		return $this->cache->makeKey(
			'ImpactModule-getMetric',
			$metricId, $user->getId(),
			MetricResult::CACHE_VERSION,
			...$cachePolicy->getCacheKeyComponents(),
		);
	}

	/**
	 * Which of the given metrics getWithSetCallback() would serve from the cache
	 * without regenerating.
	 *
	 * Anything uncertain counts as not cached, so the metric declares its data and
	 * joins the batch: fetching something that turns out cached costs one wasted
	 * request, whereas skipping something that turns out uncached puts a request
	 * back on the critical path, one at a time.
	 *
	 * @param array<string,array{key:string,version:?int}> $lookupsByMetricId The
	 *   metrics to look up, keyed by metric ID
	 * @return array<string,true> Set of metric IDs
	 */
	private function findCachedMetricIds( array $lookupsByMetricId ): array {
		if ( !$lookupsByMetricId ) {
			return [];
		}

		$curTTLs = [];
		$info = WANObjectCache::PASS_BY_REF;
		$values = $this->cache->getMulti(
			array_column( $lookupsByMetricId, 'key' ), $curTTLs, [], $info
		);

		$cached = [];
		foreach ( $lookupsByMetricId as $metricId => $lookup ) {
			$key = $lookup['key'];
			if ( !array_key_exists( $key, $values ) ) {
				// A miss, or a tombstone. Must stay ahead of the checks below,
				// which read metadata that only a key holding a value has
				continue;
			}
			if ( ( $info[$key][WANObjectCache::KEY_VERSION] ?? null ) !== $lookup['version'] ) {
				// Another version holds this key; getWithSetCallback() will
				// regenerate under its variant key
				continue;
			}
			if ( $curTTLs[$key] <= 0 ) {
				// Guard; mirrors WANObjectCache::isAcceptablyFreshValue()
				continue;
			}
			$cached[$metricId] = true;
		}
		return $cached;
	}

	/**
	 * The TTL policy of a metric, or null when the metric is not cached.
	 *
	 * @throws LogicException on a cache policy this class does not know
	 */
	private function getTtlCachePolicy( IMetric $metric ): ?TtlCachePolicy {
		$cachePolicy = $metric->getCachePolicy();
		if ( $cachePolicy instanceof TtlCachePolicy ) {
			return $cachePolicy;
		}
		if ( $cachePolicy instanceof NoCachePolicy ) {
			return null;
		}
		throw new LogicException(
			'No other cache policy than TtlCachePolicy and NoCachePolicy recognised'
		);
	}

	private function getMetricUncached( IMetric $metric, UserIdentity $user ): MetricResult {
		if ( !$metric->isAvailableForUser( $user ) ) {
			return MetricResult::disabled();
		}

		try {
			return $metric->computeMetric( $user );
		} catch ( Throwable $e ) {
			$this->logger->error( 'Failed to compute metric {metric} due to {errorName}', [
				'exception' => $e,
				'errorName' => $e->getMessage(),
				'metric' => $metric->getId(),
			] );
			if ( $this->config->get( 'ImpactModuleThrowOnFailures' ) ) {
				throw $e;
			}
			return MetricResult::error();
		}
	}

	public function getMetricResult( string $metricId, UserIdentity $user ): MetricResult {
		Assert::precondition( $user->isRegistered(), 'Metrics only support registered users' );

		$metric = $this->metricFactory->getMetric( $metricId );
		$cachePolicy = $this->getTtlCachePolicy( $metric );
		if ( $cachePolicy === null ) {
			return $this->getMetricUncached( $metric, $user );
		}

		$cacheOptions = [];
		$cacheVersion = $cachePolicy->getCacheVersion();
		if ( $cacheVersion !== null ) {
			$cacheOptions['version'] = $cacheVersion;
		}
		$serialisedResult = $this->cache->getWithSetCallback(
			$this->makeMetricCacheKey( $metricId, $user, $cachePolicy ),
			$cachePolicy->getTTLInSeconds(),
			function ( $oldValue, &$ttl ) use ( $metric, $user ) {
				$metricResult = $this->getMetricUncached( $metric, $user );
				if ( $metricResult->getState() !== MetricState::Ready ) {
					// errors should not be cached
					$ttl = WANObjectCache::TTL_UNCACHEABLE;
				}
				return $this->jsonCodec->toJsonArray( $metricResult, MetricResult::class );
			},
			$cacheOptions
		);
		return $this->jsonCodec->newFromJsonArray( $serialisedResult, MetricResult::class );
	}
}
