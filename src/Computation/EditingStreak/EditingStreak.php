<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ImpactModule\Computation\EditingStreak;

use DatePeriod;
use LogicException;
use MediaWiki\Extension\ImpactModule\Metrics\Value\IMetricValue;
use Wikimedia\JsonCodec\JsonCodecableTrait;

/**
 * Value object representing an editing streak. It has a start date, an end date, and a count of the total number
 * of edits for this date range.
 *
 * @note Copied from extensions/GrowthExperiments/includes/UserImpact/EditingStreak.php
 * @todo Remove the GrowthExperiments version
 */
class EditingStreak implements IMetricValue {
	use JsonCodecableTrait;

	private ?DatePeriod $datePeriod;
	private int $totalEditCountForPeriod;

	/**
	 * @param DatePeriod|null $datePeriod
	 * @param int $totalEditCountForPeriod
	 */
	public function __construct(
		?DatePeriod $datePeriod = null,
		int $totalEditCountForPeriod = 0
	) {
		$this->datePeriod = $datePeriod;
		$this->totalEditCountForPeriod = $totalEditCountForPeriod;
	}

	/** @inheritDoc */
	public function __toString(): string {
		return strval( $this->getStreakNumberOfDays() );
	}

	public function toJsonArray(): array {
		return $this->datePeriod ?
			[
				'datePeriod' => [
					'start' => $this->datePeriod->getStartDate()->format( 'Y-m-d' ),
					'end' => $this->datePeriod->getEndDate()->format( 'Y-m-d' ),
					'days' => $this->getStreakNumberOfDays(),
				],
				'totalEditCountForPeriod' => $this->totalEditCountForPeriod,
			] : [];
	}

	public static function newFromJsonArray( array $json ): self {
		$datePeriodArr = $json['datePeriod'] ?? null;
		if ( $datePeriodArr === null ) {
			return new self( null );
		} elseif ( is_array( $datePeriodArr ) ) {
			return new self(
				ComputeEditingStreaks::makeDatePeriod( $datePeriodArr['start'], $datePeriodArr['end'] ),
				$json['totalEditCountForPeriod']
			);
		} else {
			throw new LogicException( 'Invalid parameter passed to ' . __METHOD__ );
		}
	}

	public function getStreakNumberOfDays(): int {
		return $this->datePeriod ?
			$this->datePeriod->getEndDate()->diff( $this->datePeriod->getStartDate() )->days + 1 :
			0;
	}

	public function getDatePeriod(): ?DatePeriod {
		return $this->datePeriod;
	}

	public function setDatePeriod( DatePeriod $datePeriod ): void {
		$this->datePeriod = $datePeriod;
	}

	public function getTotalEditCountForPeriod(): int {
		return $this->totalEditCountForPeriod;
	}

	public function setTotalEditCountForPeriod( int $totalEditCountForPeriod ): void {
		$this->totalEditCountForPeriod = $totalEditCountForPeriod;
	}
}
