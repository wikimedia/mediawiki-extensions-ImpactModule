<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\ImpactModule\Metrics\Metric;

use LogicException;
use MediaWiki\Extension\ImpactModule\Metrics\Cache\CachePolicy;
use MediaWiki\Extension\ImpactModule\Metrics\MetricResult;
use MediaWiki\User\UserEditTracker;
use MediaWiki\User\UserIdentity;

class EditCountMetric implements IMetric {

	public const string ID = 'edit-count';

	public function __construct(
		private UserEditTracker $userEditTracker,
	) {
	}

	/** @inheritDoc */
	public function getId(): string {
		return self::ID;
	}

	/** @inheritDoc */
	public function isAvailableForUser( UserIdentity $user ): bool {
		return $user->isRegistered();
	}

	public function getCachePolicy(): CachePolicy {
		// No need to cache on our end, UserEditTracker has its own cache
		return CachePolicy::newNoCachePolicy();
	}

	/** @inheritDoc */
	public function computeMetric( UserIdentity $user ): MetricResult {
		$editCount = $this->userEditTracker->getUserEditCount( $user );
		if ( $editCount === null ) {
			throw new LogicException( __METHOD__ . ' called for anonymous user' );
		}
		return MetricResult::ready( $editCount );
	}
}
