<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ImpactModule\Metrics\Metric;

use MediaWiki\Extension\ImpactModule\Aqs\AqsClient;
use MediaWiki\Extension\ImpactModule\Aqs\AqsPageType;
use MediaWiki\Extension\ImpactModule\Computation\EditingStreak\ComputeEditingStreaks;
use MediaWiki\Extension\ImpactModule\Metrics\Cache\CachePolicy;
use MediaWiki\Extension\ImpactModule\Metrics\MetricResult;
use MediaWiki\Extension\ImpactModule\User\CentralUserIdResolver;
use MediaWiki\User\UserIdentity;

class LongestStreakMetric implements IPrefetchingMetric {

	public const string ID = 'longest-streak';
	private const int DAYS_AGO = 60;

	/**
	 * AQS reports whole days, and AqsClient::INGESTION_LAG_DAYS keeps the window
	 * two days behind, so this answer only changes at a UTC day boundary - and
	 * the data behind it is already two days old when it arrives. A few hours of
	 * staleness is therefore not noticeable, while still recomputing several
	 * times a day.
	 */
	private const int CACHE_TTL_SECONDS = 6 * 60 * 60;

	public function __construct(
		private readonly CentralUserIdResolver $centralUserIdResolver,
		private readonly AqsClient $aqsClient
	) {
	}

	public function getId(): string {
		return self::ID;
	}

	public function isAvailableForUser( UserIdentity $user ): bool {
		return $user->isRegistered() &&
			$this->centralUserIdResolver->getCentralUserId( $user ) !== 0;
	}

	public function getCachePolicy(): CachePolicy {
		$cachePolicy = CachePolicy::newCachePolicy( self::CACHE_TTL_SECONDS );
		// Bump when the computation changes in a way that makes results already
		// stored wrong rather than merely old
		$cachePolicy->setCacheVersion( 1 );
		// The window is part of what was computed, so a different one must not be
		// served answers worked out for this one
		$cachePolicy->setCacheKeyComponents( self::DAYS_AGO );
		return $cachePolicy;
	}

	/** @inheritDoc */
	public function prefetch( UserIdentity $user ): void {
		// The same call computeMetric() makes, so that the data it needs is
		// fetched alongside everything else rather than on its own
		$this->aqsClient->getEditsPerDay( $user, AqsPageType::Content, self::DAYS_AGO );
	}

	public function computeMetric( UserIdentity $user ): MetricResult {
		return MetricResult::ready(
			ComputeEditingStreaks::getLongestEditingStreak(
				$this->aqsClient->getEditsPerDay( $user, AqsPageType::Content, self::DAYS_AGO )
			)
		);
	}
}
