<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\ImpactModule\Tests\Structure;

use MediaWiki\Extension\ImpactModule\ImpactModuleServices;
use MediaWiki\Tests\ExtensionServicesTestBase;

/**
 * @covers \MediaWiki\Extension\ImpactModule\ImpactModuleServices
 */
class ImpactModuleServicesTest extends ExtensionServicesTestBase {
	/** @inheritDoc */
	protected static string $className = ImpactModuleServices::class;

	/** @inheritDoc */
	protected string $serviceNamePrefix = 'ImpactModule';

	/** @inheritDoc */
	protected static bool $wrapsServiceContainer = true;
}
