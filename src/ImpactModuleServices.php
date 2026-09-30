<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ImpactModule;

use MediaWiki\Extension\ImpactModule\Aqs\AqsClient;
use MediaWiki\Extension\ImpactModule\Http\BatchingHttpClient;
use MediaWiki\Extension\ImpactModule\Metrics\MetricComputer;
use MediaWiki\Extension\ImpactModule\Metrics\MetricFactory;
use MediaWiki\Extension\ImpactModule\User\CentralUserIdResolver;
use MediaWiki\MediaWikiServices;
use Psr\Log\LoggerInterface;

/**
 * A simple wrapper for MediaWikiServices, to support type safety when accessing
 * services defined by this extension.
 */
final class ImpactModuleServices {

	private MediaWikiServices $coreServices;

	public function __construct( MediaWikiServices $coreServices ) {
		$this->coreServices = $coreServices;
	}

	/**
	 * Static version of the constructor, for nicer syntax.
	 */
	public static function wrap( MediaWikiServices $coreServices ): self {
		return new self( $coreServices );
	}

	public function getAqsClient(): AqsClient {
		return $this->coreServices->getService( 'ImpactModuleAqsClient' );
	}

	public function getBatchingHttpClient(): BatchingHttpClient {
		return $this->coreServices->getService( 'ImpactModuleBatchingHttpClient' );
	}

	public function getCentralUserIdResolver(): CentralUserIdResolver {
		return $this->coreServices->getService( 'ImpactModuleCentralUserIdResolver' );
	}

	public function getMetricComputer(): MetricComputer {
		return $this->coreServices->getService( 'ImpactModuleMetricComputer' );
	}

	public function getMetricFactory(): MetricFactory {
		return $this->coreServices->getService( 'ImpactModuleMetricFactory' );
	}

	public function getLogger(): LoggerInterface {
		return $this->coreServices->getService( 'ImpactModuleLogger' );
	}
}
