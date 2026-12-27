<?php
declare(strict_types=1);
/*
 * This file is part of the CitOmni framework.
 * Low overhead, high performance, ready for anything.
 *
 * For more information, visit https://github.com/citomni
 *
 * Copyright (c) 2012-present Lars Grove Mortensen
 * SPDX-License-Identifier: MIT
 *
 * For full copyright, trademark, and license information,
 * please see the LICENSE file distributed with this source code.
 */

namespace CitOmni\DanishPublicSectorData\Util;

use CitOmni\DanishPublicSectorData\Enum\CvrFiscalPeriodKind;


/**
 * CvrFiscalCalendar: Util that finds a company's fiscal periods in the values CVR has registered.
 *
 * CVR keeps no list of fiscal periods. It registers the first period, each change of the fiscal
 * year, and the day and month on which an ordinary year starts and ends, as attribute values that
 * each have a validity of their own. This class turns them into single periods: The first one, the
 * one that a date falls in, and the one after it. Reading the values from an answer, and choosing
 * the date, belong to the caller.
 *
 * Rules:
 * - Pure: Every result depends only on the arguments.
 * - Return null rather than a period that a registered value contradicts.
 *
 * @phpstan-type CvrAttributeValue array{type:string,value:string,validFrom:?string,validTo:?string}
 * @phpstan-type CvrFiscalPeriod array{kind:string,startDate:string,endDate:string}
 */
class CvrFiscalCalendar {

	/** Attribute types of the first and the last day of the periods that CVR registers with full dates, by kind. */
	private const array DATED_PERIODS = [
		CvrFiscalPeriodKind::First->value      => ['FØRSTE_REGNSKABSPERIODE_START', 'FØRSTE_REGNSKABSPERIODE_SLUT'],
		CvrFiscalPeriodKind::Transition->value => ['OMLÆGNINGSPERIODE_START', 'OMLÆGNINGSPERIODE_SLUT'],
	];

	/** Attribute types of the day and month on which an ordinary year starts and ends. */
	private const array ORDINARY_YEAR = ['REGNSKABSÅR_START', 'REGNSKABSÅR_SLUT'];

	/** Every attribute type that the calendar reads. */
	public const array ATTRIBUTE_TYPES = [
		...self::DATED_PERIODS[CvrFiscalPeriodKind::First->value],
		...self::DATED_PERIODS[CvrFiscalPeriodKind::Transition->value],
		...self::ORDINARY_YEAR,
	];


	/**
	 * Return the first fiscal period of a company, as it is registered on a date.
	 *
	 * Behavior:
	 * - The period can lie before the date, around it or after it. The date only decides which
	 *   values count, because CVR can have replaced one.
	 * - Null when the first or the last day of the period is not registered on the date, and when
	 *   the last day lies before the first.
	 *
	 * Typical usage:
	 *   $first = CvrFiscalCalendar::firstPeriod($values, '2026-12-27');
	 *
	 * @param  list<CvrAttributeValue>  $values  As for periodOn().
	 * @param  string  $date  YYYY-MM-DD.
	 * @return CvrFiscalPeriod|null  As periodOn() returns it; kind is first.
	 * @throws \InvalidArgumentException  When the date does not exist, or a registered day of the period is not a date that exists.
	 */
	public static function firstPeriod(array $values, string $date): ?array {
		self::assertDate($date);

		return self::datedPeriod($values, CvrFiscalPeriodKind::First->value, $date);
	}


	/**
	 * Return the fiscal period that a date falls in.
	 *
	 * Behavior:
	 * - Reads every attribute type as it is valid on the date. When several values are, the one
	 *   whose validity starts last counts.
	 * - A first period or a transition that holds the date wins. Otherwise the period is the
	 *   ordinary year of twelve months that starts on the registered day and month.
	 * - Null when no fiscal year is registered for the date, and when the registered values
	 *   contradict the ordinary year: It would not start and end on the registered days, or it
	 *   would hold the first or the last day of a first period or a transition. A year registered
	 *   as ending on 28 or 29 February ends on the last day of that month.
	 *
	 * Typical usage:
	 *   $period = CvrFiscalCalendar::periodOn($values, '2026-12-27');
	 *
	 * @param  list<CvrAttributeValue>  $values  Attribute values of one company, in any order; those of other types than ATTRIBUTE_TYPES are ignored. validFrom and validTo are inclusive dates as YYYY-MM-DD; null leaves that end open.
	 * @param  string  $date  YYYY-MM-DD.
	 * @return CvrFiscalPeriod|null  kind is a CvrFiscalPeriodKind value; both dates are inclusive, as YYYY-MM-DD.
	 * @throws \InvalidArgumentException  When the date does not exist, or a value that decides the period is not a date that exists or a day and month written as --MM-DD.
	 */
	public static function periodOn(array $values, string $date): ?array {
		self::assertDate($date);

		// -- 1. A first period or a transition ---------------------------
		foreach (\array_keys(self::DATED_PERIODS) as $kind) {
			$period = self::datedPeriod($values, $kind, $date);
			if ($period !== null && $period['startDate'] <= $date && $date <= $period['endDate']) {
				return $period;
			}
		}

		// -- 2. The ordinary year ----------------------------------------
		$startDay = self::valueOn($values, self::ORDINARY_YEAR[0], $date);
		$endDay = self::valueOn($values, self::ORDINARY_YEAR[1], $date);
		if ($startDay === null || $endDay === null) {
			return null;
		}

		$startDay = self::monthDay($startDay);
		$endDay = self::monthDay($endDay);

		$year = (int)\substr($date, 0, 4) - ($startDay > \substr($date, 5) ? 1 : 0);
		$first = new \DateTimeImmutable(\sprintf('%04d-%s', $year, $startDay));
		$last = $first->modify('+1 year -1 day');

		// PHP reads a 29 February that the year lacks as 1 March, so the first day is compared too.
		$lastDay = $last->format('m-d') === '02-29' ? '02-28' : $last->format('m-d');
		if ($first->format('m-d') !== $startDay || $lastDay !== ($endDay === '02-29' ? '02-28' : $endDay)) {
			return null;
		}

		$start = $first->format('Y-m-d');
		$end = $last->format('Y-m-d');

		// Values that take effect after the date count too, unlike those whose validity has ended: CVR replaced them.
		foreach ($values as $value) {
			if ($value['validTo'] !== null && $value['validTo'] < $date) {
				continue;
			}
			foreach (self::DATED_PERIODS as $types) {
				if (\in_array($value['type'], $types, true) && $start <= $value['value'] && $value['value'] <= $end) {
					return null;
				}
			}
		}

		return ['kind' => CvrFiscalPeriodKind::Ordinary->value, 'startDate' => $start, 'endDate' => $end];
	}


	/**
	 * Return the fiscal period that comes after a date.
	 *
	 * Behavior:
	 * - The period after the one that the date falls in, read as it is registered for that period's
	 *   first day.
	 * - The first period, when the company is registered but that period has not started.
	 * - Null when neither exists, or when periodOn() has no period for the first day.
	 *
	 * Typical usage:
	 *   $next = CvrFiscalCalendar::periodAfter($values, '2026-12-27');
	 *
	 * @param  list<CvrAttributeValue>  $values  As for periodOn().
	 * @param  string  $date  YYYY-MM-DD.
	 * @return CvrFiscalPeriod|null  As periodOn() returns it.
	 * @throws \InvalidArgumentException  When the date does not exist, or a value that decides a period is malformed.
	 * @see \CitOmni\DanishPublicSectorData\Util\CvrFiscalCalendar::periodOn()  How a period is found.
	 */
	public static function periodAfter(array $values, string $date): ?array {
		$period = self::periodOn($values, $date);
		if ($period !== null) {
			return self::periodOn($values, new \DateTimeImmutable($period['endDate'])->modify('+1 day')->format('Y-m-d'));
		}

		$firstStart = self::valueOn($values, self::DATED_PERIODS[CvrFiscalPeriodKind::First->value][0], $date);

		return $firstStart !== null && $firstStart > $date ? self::periodOn($values, $firstStart) : null;
	}


	/**
	 * Return the first period or the transition that is registered on a date.
	 *
	 * @param  list<CvrAttributeValue>  $values
	 * @param  string  $kind  A key of DATED_PERIODS.
	 * @param  string  $date  YYYY-MM-DD.
	 * @return CvrFiscalPeriod|null  Null when one of its days is not registered on the date, or the last day lies before the first.
	 * @throws \InvalidArgumentException  When a registered day of the period is not a date that exists.
	 */
	private static function datedPeriod(array $values, string $kind, string $date): ?array {
		[$startType, $endType] = self::DATED_PERIODS[$kind];
		$start = self::valueOn($values, $startType, $date);
		$end = self::valueOn($values, $endType, $date);
		if ($start === null || $end === null) {
			return null;
		}

		self::assertDate($start);
		self::assertDate($end);

		return $start <= $end ? ['kind' => $kind, 'startDate' => $start, 'endDate' => $end] : null;
	}


	/**
	 * Return the value that an attribute type has on a date.
	 *
	 * @param  list<CvrAttributeValue>  $values
	 * @param  string  $type  Attribute type.
	 * @param  string  $date  YYYY-MM-DD.
	 * @return string|null  Null when no value of the type is valid on the date.
	 */
	private static function valueOn(array $values, string $type, string $date): ?string {
		$found = null;

		foreach ($values as $value) {
			if (
				$value['type'] === $type
				&& ($value['validFrom'] === null || $value['validFrom'] <= $date)
				&& ($value['validTo'] === null || $value['validTo'] >= $date)
				&& ($found === null || (string)$value['validFrom'] > (string)$found['validFrom'])
			) {
				$found = $value;
			}
		}

		return $found === null ? null : $found['value'];
	}


	/**
	 * Return the day and month of a value such as --12-31.
	 *
	 * @param  string  $value
	 * @return string  MM-DD.
	 * @throws \InvalidArgumentException  When the value has another form, or no year has the day.
	 */
	private static function monthDay(string $value): string {
		// 2028 is a leap year, so 29 February passes.
		if (\preg_match('/^--(\d{2})-(\d{2})$/D', $value, $match) !== 1 || !\checkdate((int)$match[1], (int)$match[2], 2028)) {
			throw new \InvalidArgumentException('A day and month of a fiscal year must exist and have the form --MM-DD.');
		}

		return $match[1] . '-' . $match[2];
	}


	/**
	 * Check that a value is a date.
	 *
	 * @param  string  $value
	 * @return void
	 * @throws \InvalidArgumentException  When the value is not YYYY-MM-DD, or the date does not exist.
	 */
	private static function assertDate(string $value): void {
		if (\preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $match) !== 1 || !\checkdate((int)$match[2], (int)$match[3], (int)$match[1])) {
			throw new \InvalidArgumentException('A date of a fiscal period must exist and have the form YYYY-MM-DD.');
		}
	}


}
