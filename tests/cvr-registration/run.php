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

namespace CitOmni\DanishPublicSectorData\Tests\CvrRegistration;

use CitOmni\DanishPublicSectorData\Boot\Registry;
use CitOmni\DanishPublicSectorData\Exception\AuthenticationException;
use CitOmni\DanishPublicSectorData\Exception\InvalidResponseException;
use CitOmni\DanishPublicSectorData\Exception\RateLimitException;
use CitOmni\DanishPublicSectorData\Exception\RemoteServiceException;
use CitOmni\DanishPublicSectorData\Tests\Support\ScriptedCurl;
use CitOmni\DanishPublicSectorData\Util\CvrFiscalCalendar;
use CitOmni\Infrastructure\Boot\Registry as InfrastructureRegistry;
use CitOmni\Infrastructure\Exception\CurlException;
use CitOmni\Kernel\App;
use CitOmni\Kernel\Mode;
use CitOmni\Testing\TempDir;
use CitOmni\Testing\TestApp;
use function CitOmni\DanishPublicSectorData\Tests\check;
use function CitOmni\DanishPublicSectorData\Tests\done;
use function CitOmni\DanishPublicSectorData\Tests\failWithout;
use function CitOmni\DanishPublicSectorData\Tests\skipWithout;
use function CitOmni\DanishPublicSectorData\Tests\test;
use function CitOmni\DanishPublicSectorData\Tests\throws;

/*
 * Isolated suite for the registration of a company in the CVR index: the fiscal periods that
 * CvrFiscalCalendar finds in registered values, the search that the cvr service sends, and the
 * record and the failures that come of the answer. No network request is made.
 *
 * Usage:
 *   php tests/cvr-registration/run.php
 *
 * Notes:
 * - Needs citomni/http, citomni/infrastructure, citomni/kernel and citomni/testing in
 *   CITOMNI_TEST_VENDOR. It is skipped without any of the first three and fails without the last.
 * - The service runs on the real App with the Registry baselines. Only the curl service is a
 *   double.
 */

if (\PHP_SAPI !== 'cli') {
	throw new \RuntimeException('CLI only.');
}

\set_error_handler(static function (int $errno, string $errstr, string $errfile, int $errline): bool {
	if ((\error_reporting() & $errno) === 0) {
		return false;
	}

	throw new \ErrorException($errstr, 0, $errno, $errfile, $errline);
});

require \dirname(__DIR__) . '/autoload.php';
require \dirname(__DIR__) . '/Support/cases.php';

skipWithout('citomni/http', 'citomni/infrastructure', 'citomni/kernel');
failWithout('citomni/testing');


/** Login of the test app, which opens nothing. */
const LOGIN = ['cvr_index.username' => 'test-user', 'cvr_index.password' => 'test-password'];

/** CVR number of the company that the cases look up. */
const CVR_NUMBER = 12345678;

/** Values of a company that has changed its fiscal year twice, as [type, value, valid from, valid to]. */
const CHANGED_TWICE = [
	['REGNSKABSÅR_START', '--01-01', '2019-02-11', '2019-12-31'],
	['REGNSKABSÅR_START', '--07-01', '2020-01-01', '2024-06-30'],
	['REGNSKABSÅR_START', '--01-01', '2024-07-01', null],
	['REGNSKABSÅR_SLUT', '--12-31', '2019-02-11', '2019-12-31'],
	['REGNSKABSÅR_SLUT', '--06-30', '2020-01-01', '2024-06-30'],
	['REGNSKABSÅR_SLUT', '--12-31', '2024-07-01', null],
	['FØRSTE_REGNSKABSPERIODE_START', '2019-02-15', '2019-02-11', null],
	['FØRSTE_REGNSKABSPERIODE_SLUT', '2019-12-31', '2019-02-11', null],
	['OMLÆGNINGSPERIODE_START', '2020-01-01', '2020-01-01', '2024-06-30'],
	['OMLÆGNINGSPERIODE_START', '2024-07-01', '2024-07-01', null],
	['OMLÆGNINGSPERIODE_SLUT', '2020-06-30', '2020-01-01', '2024-06-30'],
	['OMLÆGNINGSPERIODE_SLUT', '2024-12-31', '2024-07-01', null],
];

/** Values of a company whose first period starts before the company was registered. */
const STARTED_EARLY = [
	['REGNSKABSÅR_START', '--05-01', '2016-10-11', '2017-04-30'],
	['REGNSKABSÅR_START', '--01-01', '2017-05-01', null],
	['REGNSKABSÅR_SLUT', '--04-30', '2016-10-11', '2017-04-30'],
	['REGNSKABSÅR_SLUT', '--12-31', '2017-05-01', null],
	['FØRSTE_REGNSKABSPERIODE_START', '2016-05-01', '2016-10-11', null],
	['FØRSTE_REGNSKABSPERIODE_SLUT', '2017-04-30', '2016-10-11', null],
	['OMLÆGNINGSPERIODE_START', '2017-05-01', '2017-05-01', null],
	['OMLÆGNINGSPERIODE_SLUT', '2017-12-31', '2017-05-01', null],
];

/** Values of a company whose fiscal year has been the calendar year from the start. */
const CALENDAR_YEAR = [
	['REGNSKABSÅR_START', '--01-01', '2019-03-28', null],
	['REGNSKABSÅR_SLUT', '--12-31', '2019-03-28', null],
	['FØRSTE_REGNSKABSPERIODE_START', '2019-03-28', '2019-03-28', null],
	['FØRSTE_REGNSKABSPERIODE_SLUT', '2019-12-31', '2019-03-28', null],
];


// ----------------------------------------------------------------
// Fiscal periods
// ----------------------------------------------------------------

/**
 * Return the fiscal period of a date as text.
 *
 * @param  list<array{0:string,1:string,2:?string,3:?string}>  $registered  Values as [type, value, valid from, valid to].
 * @param  string  $date
 * @return string|null  Such as "first 2019-03-28 2019-12-31".
 */
function periodOn(array $registered, string $date): ?string {
	$period = CvrFiscalCalendar::periodOn(values($registered), $date);

	return $period === null ? null : \implode(' ', $period);
}


/**
 * Return the fiscal period after a date as text.
 *
 * @param  list<array{0:string,1:string,2:?string,3:?string}>  $registered  Values as [type, value, valid from, valid to].
 * @param  string  $date
 * @return string|null  Such as "ordinary 2027-01-01 2027-12-31".
 */
function periodAfter(array $registered, string $date): ?string {
	$period = CvrFiscalCalendar::periodAfter(values($registered), $date);

	return $period === null ? null : \implode(' ', $period);
}


/**
 * Return the first fiscal period, as it is registered on a date, as text.
 *
 * @param  list<array{0:string,1:string,2:?string,3:?string}>  $registered  Values as [type, value, valid from, valid to].
 * @param  string  $date
 * @return string|null  Such as "first 2019-03-28 2019-12-31".
 */
function firstPeriod(array $registered, string $date): ?string {
	$period = CvrFiscalCalendar::firstPeriod(values($registered), $date);

	return $period === null ? null : \implode(' ', $period);
}


/**
 * Turn values as the suite writes them into those the calendar takes.
 *
 * @param  list<array{0:string,1:string,2:?string,3:?string}>  $registered
 * @return list<array{type:string,value:string,validFrom:?string,validTo:?string}>
 */
function values(array $registered): array {
	return \array_map(static fn(array $value): array => \array_combine(['type', 'value', 'validFrom', 'validTo'], $value), $registered);
}


/**
 * Fail the current case unless a value is the expected one.
 *
 * @param  mixed  $actual
 * @param  mixed  $expected
 * @param  string  $what  What the value is, for the report.
 * @return void
 * @throws \CitOmni\DanishPublicSectorData\Tests\Support\CheckFailed  When it is not.
 */
function same(mixed $actual, mixed $expected, string $what): void {
	check($actual === $expected, $what . ': Expected ' . \json_encode($expected, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) . ', got ' . \json_encode($actual, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
}


test('The periods of a company follow each other from the first one through every change of its fiscal year', function (): void {
	foreach ([
		[CHANGED_TWICE, '2019-02-11', [
			'first 2019-02-15 2019-12-31',
			'transition 2020-01-01 2020-06-30',
			'ordinary 2020-07-01 2021-06-30',
			'ordinary 2021-07-01 2022-06-30',
			'ordinary 2022-07-01 2023-06-30',
			'ordinary 2023-07-01 2024-06-30',
			'transition 2024-07-01 2024-12-31',
			'ordinary 2025-01-01 2025-12-31',
			'ordinary 2026-01-01 2026-12-31',
			'ordinary 2027-01-01 2027-12-31',
		]],
		[STARTED_EARLY, '2017-04-30', [
			'transition 2017-05-01 2017-12-31',
			'ordinary 2018-01-01 2018-12-31',
		]],
		[CALENDAR_YEAR, '2019-03-28', [
			'ordinary 2020-01-01 2020-12-31',
			'ordinary 2021-01-01 2021-12-31',
		]],
	] as [$registered, $date, $periods]) {
		foreach ($periods as $period) {
			same(periodAfter($registered, $date), $period, 'After ' . $date);

			[, $start, $end] = \explode(' ', $period);
			same(periodOn($registered, $start), $period, 'On ' . $start);
			same(periodOn($registered, $end), $period, 'On ' . $end);
			$date = $end;
		}
	}
});

test('The first period holds a date also when it starts before the company was registered', function (): void {
	same(periodOn(STARTED_EARLY, '2016-10-11'), 'first 2016-05-01 2017-04-30', 'On the day of registration');
	same(periodOn(STARTED_EARLY, '2016-10-10'), null, 'Before the registration');
	same(periodAfter(STARTED_EARLY, '2016-10-10'), null, 'After a day before the registration');
});

test('The first period is the same before it starts, while it runs and after every change since', function (): void {
	foreach (['2019-02-11', '2019-06-30', '2020-01-01', '2026-12-27'] as $date) {
		same(firstPeriod(CHANGED_TWICE, $date), 'first 2019-02-15 2019-12-31', 'On ' . $date);
	}
	same(firstPeriod(STARTED_EARLY, '2026-12-27'), 'first 2016-05-01 2017-04-30', 'Of a company whose first period starts early');
});

test('Between its registration and its first period, a company has no period and the first one comes next', function (): void {
	same(periodOn(CHANGED_TWICE, '2019-02-14'), null, 'On the day before the first period');
	same(periodAfter(CHANGED_TWICE, '2019-02-14'), 'first 2019-02-15 2019-12-31', 'After that day');
});

test('A change that is registered in advance leaves the current year as it is and comes next', function (): void {
	$registered = [
		['REGNSKABSÅR_START', '--01-01', '2019-03-28', '2026-12-31'],
		['REGNSKABSÅR_START', '--07-01', '2027-01-01', null],
		['REGNSKABSÅR_SLUT', '--12-31', '2019-03-28', '2026-12-31'],
		['REGNSKABSÅR_SLUT', '--06-30', '2027-01-01', null],
		['OMLÆGNINGSPERIODE_START', '2027-01-01', '2027-01-01', null],
		['OMLÆGNINGSPERIODE_SLUT', '2027-06-30', '2027-01-01', null],
	];

	same(periodOn($registered, '2026-12-27'), 'ordinary 2026-01-01 2026-12-31', 'On 2026-12-27');
	same(periodAfter($registered, '2026-12-27'), 'transition 2027-01-01 2027-06-30', 'After it');
	same(periodAfter($registered, '2027-02-01'), 'ordinary 2027-07-01 2028-06-30', 'After the transition');
});

test('A year that ends with February ends on its last day, whichever day is registered', function (): void {
	foreach (['--02-28', '--02-29'] as $end) {
		$registered = [['REGNSKABSÅR_START', '--03-01', '2020-01-01', null], ['REGNSKABSÅR_SLUT', $end, '2020-01-01', null]];

		same(periodOn($registered, '2027-02-28'), 'ordinary 2026-03-01 2027-02-28', $end . ', on 2027-02-28');
		same(periodOn($registered, '2028-02-29'), 'ordinary 2027-03-01 2028-02-29', $end . ', on 2028-02-29');
	}
});

test('Of several values that are valid on a date, the one whose validity starts last counts', function (): void {
	$registered = [
		['REGNSKABSÅR_START', '--07-01', '2024-01-01', null],
		['REGNSKABSÅR_START', '--01-01', null, null],
		['REGNSKABSÅR_SLUT', '--12-31', null, null],
		['REGNSKABSÅR_SLUT', '--06-30', '2024-01-01', null],
	];

	same(periodOn($registered, '2023-12-31'), 'ordinary 2023-01-01 2023-12-31', 'Before the second value');
	same(periodOn($registered, '2026-12-27'), 'ordinary 2026-07-01 2027-06-30', 'After it');
});

test('A date without a registered fiscal year has no period', function (): void {
	same(periodOn([], '2026-12-27'), null, 'Without any value');
	same(periodAfter([], '2026-12-27'), null, 'After a date without any value');
	same(periodOn([['REGNSKABSÅR_START', '--01-01', '2019-03-28', null]], '2026-12-27'), null, 'Without the end of the year');
	same(periodOn([['REGNSKABSÅR_START', '--01-01', '2019-03-28', '2026-12-26'], ['REGNSKABSÅR_SLUT', '--12-31', '2019-03-28', '2026-12-26']], '2026-12-27'), null, 'After the validity of both');
});

test('A first period without both of its days, or with the last before the first, is no period', function (): void {
	$start = ['FØRSTE_REGNSKABSPERIODE_START', '2019-03-28', '2019-03-28', null];

	same(firstPeriod([], '2026-12-27'), null, 'Without any value');
	same(firstPeriod(CHANGED_TWICE, '2019-02-10'), null, 'Before the registration');
	same(firstPeriod([$start], '2026-12-27'), null, 'Without the last day');
	same(firstPeriod([['FØRSTE_REGNSKABSPERIODE_SLUT', '2019-12-31', '2019-03-28', null]], '2026-12-27'), null, 'Without the first day');
	same(firstPeriod([$start, ['FØRSTE_REGNSKABSPERIODE_SLUT', '2019-03-27', '2019-03-28', null]], '2026-12-27'), null, 'With the last day before the first');
	same(firstPeriod([$start, ['FØRSTE_REGNSKABSPERIODE_SLUT', '2019-03-28', '2019-03-28', null]], '2026-12-27'), 'first 2019-03-28 2019-03-28', 'Of one day');
});

test('Registered values that contradict each other give no period', function (): void {
	$start = ['REGNSKABSÅR_START', '--01-01', '2019-03-28', null];
	$end = ['REGNSKABSÅR_SLUT', '--12-31', '2019-03-28', null];

	same(periodOn([$start, ['REGNSKABSÅR_SLUT', '--06-30', '2019-03-28', null]], '2026-12-27'), null, 'A year of six months');
	same(periodOn([$start, $end, ['OMLÆGNINGSPERIODE_START', '2026-10-01', '2027-01-01', null]], '2026-09-01'), null, 'A change that starts in the year and takes effect after it');
	same(periodOn([$start, $end, ['FØRSTE_REGNSKABSPERIODE_SLUT', '2026-06-30', '2025-03-01', null]], '2026-12-27'), null, 'A first period that ends in the year');
	same(periodOn([['REGNSKABSÅR_START', '--02-29', '2019-03-28', null], ['REGNSKABSÅR_SLUT', '--02-28', '2019-03-28', null]], '2026-12-27'), null, 'A year that starts on a day it lacks');
});

test('A value that CVR has replaced contradicts nothing', function (): void {
	$registered = [
		['REGNSKABSÅR_START', '--01-01', '2025-03-01', null],
		['REGNSKABSÅR_SLUT', '--12-31', '2025-03-01', null],
		['FØRSTE_REGNSKABSPERIODE_START', '2025-03-01', '2025-03-01', null],
		['FØRSTE_REGNSKABSPERIODE_SLUT', '2026-06-30', '2025-03-01', '2025-08-14'],
		['FØRSTE_REGNSKABSPERIODE_SLUT', '2025-12-31', '2025-08-15', null],
	];

	same(firstPeriod($registered, '2025-08-14'), 'first 2025-03-01 2026-06-30', 'First period before the correction');
	same(firstPeriod($registered, '2025-08-15'), 'first 2025-03-01 2025-12-31', 'First period after it');
	same(periodOn($registered, '2025-10-01'), 'first 2025-03-01 2025-12-31', 'In the first period');
	same(periodOn($registered, '2026-12-27'), 'ordinary 2026-01-01 2026-12-31', 'In the year after it');
});

test('A date or a registered value that does not exist is rejected', function (): void {
	foreach (['2026-02-29', '2026-1-1', '27-12-2026', '2026-12-27 ', ''] as $date) {
		throws(\InvalidArgumentException::class, static fn() => CvrFiscalCalendar::periodOn([], $date));
		throws(\InvalidArgumentException::class, static fn() => CvrFiscalCalendar::firstPeriod([], $date));
	}
	foreach ([
		['REGNSKABSÅR_START', '01-01'],
		['REGNSKABSÅR_START', '--13-01'],
		['REGNSKABSÅR_SLUT', '--02-30'],
		['FØRSTE_REGNSKABSPERIODE_START', '2019-02-30'],
		['OMLÆGNINGSPERIODE_SLUT', '2020-06-30T00:00:00'],
	] as [$type, $invalid]) {
		$registered = \array_map(static fn(array $value): array => $value[0] === $type ? [$type, $invalid, null, null] : $value, CHANGED_TWICE);
		throws(\InvalidArgumentException::class, static fn() => CvrFiscalCalendar::periodOn(values($registered), '2026-12-27'));
	}
	foreach (['FØRSTE_REGNSKABSPERIODE_START', 'FØRSTE_REGNSKABSPERIODE_SLUT'] as $type) {
		$registered = \array_map(static fn(array $value): array => $value[0] === $type ? [$type, '2019-02-30', null, null] : $value, CALENDAR_YEAR);
		throws(\InvalidArgumentException::class, static fn() => CvrFiscalCalendar::firstPeriod(values($registered), '2026-12-27'));
	}
});


// ----------------------------------------------------------------
// The lookup
// ----------------------------------------------------------------

/**
 * Write the secrets of an app, before its secrets service has read them.
 *
 * @param  TestApp  $testApp
 * @param  array<string,string>  $secrets
 * @return void
 */
function secrets(TestApp $testApp, array $secrets): void {
	$file = $testApp->root . '/var/secrets/app.secret.dev.php';
	if (!\is_dir(\dirname($file))) {
		\mkdir(\dirname($file), 0700);
	}

	\file_put_contents($file, "<?php\nreturn " . \var_export($secrets, true) . ";\n");
	if (\function_exists('opcache_invalidate')) {
		\opcache_invalidate($file, true);
	}
}


/**
 * Return the Danish date some days from today.
 *
 * @param  int  $days
 * @return string  YYYY-MM-DD.
 */
function day(int $days): string {
	return new \DateTimeImmutable('today', new \DateTimeZone('Europe/Copenhagen'))->modify($days . ' days')->format('Y-m-d');
}


/**
 * Return an entry of the CVR index with its validity.
 *
 * @param  array<string,mixed>  $entry
 * @param  string|null  $from  First day; null leaves that end open.
 * @param  string|null  $to  Last day; null leaves that end open.
 * @return array<string,mixed>
 */
function entry(array $entry, ?string $from, ?string $to = null): array {
	return ['sidstOpdateret' => '2026-03-09T14:35:17.000+01:00', 'periode' => ['gyldigFra' => $from, 'gyldigTil' => $to]] + $entry;
}


/**
 * Return a document of the CVR index as a search returns it.
 *
 * @param  array<string,mixed>  $company  Fields in place of those of an ordinary company.
 * @return array<string,mixed>
 */
function company(array $company = []): array {
	$attributes = [];
	foreach (CALENDAR_YEAR as [$type, $value, $from, $to]) {
		$attributes[$type] ??= ['sekvensnr' => 0, 'type' => $type, 'vaerditype' => 'string', 'vaerdier' => []];
		$attributes[$type]['vaerdier'][] = entry(['vaerdi' => $value], $from, $to);
	}

	return ['Vrvirksomhed' => $company + [
		'cvrNummer' => CVR_NUMBER,
		'virksomhedMetadata' => ['stiftelsesDato' => '2019-03-28'],
		'binavne' => [
			entry(['navn' => 'Eksempel Test ApS'], '2019-03-28', '2021-05-04'),
			entry(['navn' => 'Eksempelbureauet ApS'], '2019-03-28'),
			entry(['navn' => 'Aarhus Eksempler ApS'], '2021-05-05'),
		],
		'hjemmeside' => [
			entry(['hemmelig' => false, 'kontaktoplysning' => 'www.old.example.com'], '2019-03-28', '2026-03-08'),
			entry(['hemmelig' => false, 'kontaktoplysning' => 'www.example.com'], '2026-03-09'),
		],
		'attributter' => \array_values($attributes),
	]];
}


/**
 * Return an answer of the CVR index.
 *
 * @param  list<array<string,mixed>>  $documents
 * @param  array<string,mixed>  $answer  Keys in place of those of a complete search.
 * @return array{status:int,body:string}
 */
function answer(array $documents, array $answer = []): array {
	$hits = \array_map(static fn(array $document): array => ['_index' => 'cvr-v-20220630', '_type' => '_doc', '_id' => '4000000001', '_score' => 1.0, '_source' => $document], $documents);

	return ['status' => 200, 'body' => \json_encode($answer + [
		'took'      => 4,
		'timed_out' => false,
		'_shards'   => ['total' => 6, 'successful' => 6, 'skipped' => 0, 'failed' => 0],
		'hits'      => ['total' => \count($hits), 'max_score' => 1.0, 'hits' => $hits],
	], \JSON_THROW_ON_ERROR)];
}


/**
 * Look the company of the cases up in a new App.
 *
 * @param  TestApp  $testApp
 * @param  array{status:int,body:string}|\Throwable  $answer  What the CVR index answers.
 * @return array<string,mixed>|null  What the lookup returns.
 */
function lookup(TestApp $testApp, array|\Throwable $answer): ?array {
	$app = $testApp->app();
	$app->curl->answers = [$answer];

	return $app->cvr->getCompanyRegistration(CVR_NUMBER);
}


$testApp = new TestApp(TempDir::create('cvr_registration') . '/app', [InfrastructureRegistry::class, Registry::class], services: ['curl' => ScriptedCurl::class]);
secrets($testApp, LOGIN);


test('getCompanyRegistration() sends one search for the number, with the login as Basic authentication', function () use ($testApp): void {
	foreach ([CVR_NUMBER, (string)CVR_NUMBER] as $cvrNumber) {
		$app = $testApp->app();
		$app->curl->answers = [answer([company()])];
		$app->cvr->getCompanyRegistration($cvrNumber);

		same(\count($app->curl->requests), 1, 'Requests');
		$request = $app->curl->requests[0];
		same($request['url'], 'https://distribution.virk.dk:8443/cvr-permanent/virksomhed/_search', 'URL');
		same($request['method'], 'POST', 'Method');
		same($request['basic_auth'], ['username' => LOGIN['cvr_index.username'], 'password' => LOGIN['cvr_index.password']], 'Login');
		same($request['follow_redirects'], false, 'Redirects');
		same([$request['timeout'], $request['connect_timeout']], [15, 5], 'Timeouts');
		same(\json_decode($request['body'], true), [
			'size' => 2,
			'_source' => [
				'Vrvirksomhed.cvrNummer',
				'Vrvirksomhed.virksomhedMetadata.stiftelsesDato',
				'Vrvirksomhed.binavne',
				'Vrvirksomhed.hjemmeside',
				'Vrvirksomhed.attributter',
			],
			'query' => ['terms' => ['Vrvirksomhed.cvrNummer' => [CVR_NUMBER]]],
		], 'Body');
	}
});

test('getCompanyRegistration() returns what is registered today', function () use ($testApp): void {
	$year = (int)\substr(day(0), 0, 4);

	same(lookup($testApp, answer([company()])), [
		'cvrNumber' => (string)CVR_NUMBER,
		'secondaryNames' => ['Eksempelbureauet ApS', 'Aarhus Eksempler ApS'],
		'foundingDate' => '2019-03-28',
		'website' => 'www.example.com',
		'firstFiscalPeriod' => ['kind' => 'first', 'startDate' => '2019-03-28', 'endDate' => '2019-12-31'],
		'fiscalPeriod' => ['kind' => 'ordinary', 'startDate' => $year . '-01-01', 'endDate' => $year . '-12-31'],
		'nextFiscalPeriod' => ['kind' => 'ordinary', 'startDate' => ($year + 1) . '-01-01', 'endDate' => ($year + 1) . '-12-31'],
	], 'Registration');
});

test('getCompanyRegistration() returns null for a number that the index does not have', function () use ($testApp): void {
	same(lookup($testApp, answer([])), null, 'Registration');
});

test('A company with nothing registered has no names, dates, website or periods', function () use ($testApp): void {
	$nothing = ['cvrNumber' => (string)CVR_NUMBER, 'secondaryNames' => [], 'foundingDate' => null, 'website' => null, 'firstFiscalPeriod' => null, 'fiscalPeriod' => null, 'nextFiscalPeriod' => null];

	same(lookup($testApp, answer([['Vrvirksomhed' => ['cvrNummer' => CVR_NUMBER]]])), $nothing, 'Without the fields');
	same(lookup($testApp, answer([company(['virksomhedMetadata' => ['stiftelsesDato' => null], 'binavne' => [], 'hjemmeside' => [], 'attributter' => []])])), $nothing, 'With empty fields');
});

test('A name counts from the first to the last day of its validity, and once', function () use ($testApp): void {
	$names = [
		entry(['navn' => 'Ended yesterday'], '2019-03-28', day(-1)),
		entry(['navn' => 'Ends today'], '2019-03-28', day(0)),
		entry(['navn' => 'Starts today'], day(0)),
		entry(['navn' => 'Starts tomorrow'], day(1)),
		entry(['navn' => 'Always'], null),
		entry(['navn' => 'Ends today'], null),
	];

	same(lookup($testApp, answer([company(['binavne' => $names])]))['secondaryNames'], ['Ends today', 'Starts today', 'Always'], 'Names');
});

test('The website is the one registered last, and none that the company keeps secret', function () use ($testApp): void {
	$first = entry(['hemmelig' => false, 'kontaktoplysning' => 'www.first.example.com'], '2020-01-01');
	$last = entry(['hemmelig' => false, 'kontaktoplysning' => ' https://last.example.com/ '], '2024-01-01');
	$secret = entry(['hemmelig' => true, 'kontaktoplysning' => 'www.secret.example.com'], '2025-01-01');
	$empty = entry(['hemmelig' => false, 'kontaktoplysning' => null], '2026-01-01');

	same(lookup($testApp, answer([company(['hjemmeside' => [$last, $first, $secret, $empty]])]))['website'], 'https://last.example.com/', 'Website');
	same(lookup($testApp, answer([company(['hjemmeside' => [$secret, $empty]])]))['website'], null, 'Website without a public one');
});

test('Only the attributes of the fiscal year are read, and those without a value count as not registered', function () use ($testApp): void {
	$attributes = [
		['type' => 'KAPITAL', 'vaerdier' => 'not read'],
		['type' => 'REGNSKABSÅR_START', 'vaerdier' => [entry(['vaerdi' => '--01-01'], null), entry(['vaerdi' => null], '2024-01-01')]],
		['type' => 'REGNSKABSÅR_SLUT', 'vaerdier' => [entry(['vaerdi' => '--12-31'], null)]],
	];

	same(lookup($testApp, answer([company(['attributter' => $attributes])]))['fiscalPeriod']['kind'] ?? null, 'ordinary', 'Kind of the period');
});

test('Invalid CVR numbers are rejected before any request', function () use ($testApp): void {
	$app = $testApp->app();
	foreach (['1234567', '123456789', '02345678', '1234567a', "12345678\n", '', -12345678] as $cvrNumber) {
		throws(\InvalidArgumentException::class, static fn() => $app->cvr->getCompanyRegistration($cvrNumber));
	}

	same($app->curl->requests, [], 'Requests');
});


// ----------------------------------------------------------------
// Failures
// ----------------------------------------------------------------

foreach ([
	'A rejected login'                              => [['status' => 401, 'body' => ''], AuthenticationException::class, 401],
	'A login without access'                        => [['status' => 403, 'body' => ''], AuthenticationException::class, 403],
	'A rate limit'                                  => [['status' => 429, 'body' => ''], RateLimitException::class, 429],
	'A server error'                                => [['status' => 503, 'body' => '<html></html>'], RemoteServiceException::class, 503],
	'An index that is not there'                    => [['status' => 404, 'body' => '{"error":"index_not_found_exception"}'], RemoteServiceException::class, 404],
	'A redirect'                                    => [['status' => 302, 'body' => ''], RemoteServiceException::class, 302],
	'A search that timed out'                       => [answer([company()], ['timed_out' => true]), RemoteServiceException::class, 200],
	'A search that found nothing before it timed out' => [answer([], ['timed_out' => true]), RemoteServiceException::class, 200],
	'A search that part of the index did not answer' => [answer([], ['_shards' => ['total' => 6, 'successful' => 5, 'skipped' => 0, 'failed' => 1]]), RemoteServiceException::class, 200],
	'A failed transfer'                             => [new CurlException('Timeout for test-user:test-password.'), RemoteServiceException::class, null],
] as $failure => [$answer, $class, $status]) {
	test($failure . ' fails the lookup, without the login in the exception', function () use ($testApp, $answer, $class, $status): void {
		$error = throws($class, static fn() => lookup($testApp, $answer));

		same($error::class, $class, 'Exception');
		same($error->getStatusCode(), $status, 'Status');
		same($error->getPrevious(), null, 'Previous exception');
		check(!\str_contains($error->getMessage(), 'test-'), 'The message holds a part of the login: ' . $error->getMessage());
	});
}

foreach ([
	'An answer that is not JSON'                       => ['status' => 200, 'body' => '<html></html>'],
	'An answer that is no object'                      => ['status' => 200, 'body' => '"text"'],
	'An answer without hits'                           => ['status' => 200, 'body' => '{"took":1,"timed_out":false}'],
	'A document without a source'                      => ['status' => 200, 'body' => '{"timed_out":false,"hits":{"total":1,"hits":[{"_id":"1"}]}}'],
	'A document that is no company'                    => answer([['VrproduktionsEnhed' => ['pNummer' => 1234567890]]]),
	'Another company than the one requested'           => answer([company(['cvrNummer' => 87654321])]),
	'A company without a number'                       => answer([company(['cvrNummer' => null])]),
	'A second company with the number'                 => answer([company(), company()]),
	'A founding date that does not exist'              => answer([company(['virksomhedMetadata' => ['stiftelsesDato' => '2019-02-30']])]),
	'A list of names that is an object'                => answer([company(['binavne' => ['navn' => 'Eksempel ApS']])]),
	'A name that is no object'                         => answer([company(['binavne' => ['Eksempel ApS']])]),
	'A name without a validity'                        => answer([company(['binavne' => [['navn' => 'Eksempel ApS']]])]),
	'A name without its text'                          => answer([company(['binavne' => [entry(['navn' => null], '2019-03-28')]])]),
	'A validity that starts on a day that does not exist' => answer([company(['hjemmeside' => [entry(['kontaktoplysning' => 'www.example.com'], '2019-02-30')]])]),
	'A website that is no text'                        => answer([company(['hjemmeside' => [entry(['hemmelig' => false, 'kontaktoplysning' => ['www.example.com']], '2019-03-28')]])]),
	'An attribute without a type'                      => answer([company(['attributter' => [['vaerdier' => []]]])]),
	'A fiscal year that starts on a day that does not exist' => answer([company(['attributter' => [
		['type' => 'REGNSKABSÅR_START', 'vaerdier' => [entry(['vaerdi' => '--02-30'], '2019-03-28')]],
		['type' => 'REGNSKABSÅR_SLUT', 'vaerdier' => [entry(['vaerdi' => '--12-31'], '2019-03-28')]],
	]])]),
	'A first period that ends on a day that does not exist' => answer([company(['attributter' => [
		['type' => 'FØRSTE_REGNSKABSPERIODE_START', 'vaerdier' => [entry(['vaerdi' => '2019-03-28'], '2019-03-28')]],
		['type' => 'FØRSTE_REGNSKABSPERIODE_SLUT', 'vaerdier' => [entry(['vaerdi' => '2019-11-31'], '2019-03-28')]],
	]])]),
] as $failure => $answer) {
	test($failure . ' is rejected', function () use ($testApp, $answer): void {
		$error = throws(InvalidResponseException::class, static fn() => lookup($testApp, $answer));

		same($error->getPrevious(), null, 'Previous exception');
	});
}

test('A login that is missing or empty fails the lookup before any request', function () use ($testApp): void {
	foreach ([[], ['cvr_index.username' => 'test-user'], ['cvr_index.password' => ''] + LOGIN, ['cvr_index.username' => ''] + LOGIN] as $secrets) {
		secrets($testApp, $secrets);
		$app = $testApp->app();

		try {
			throws(AuthenticationException::class, static fn() => $app->cvr->getCompanyRegistration(CVR_NUMBER));
		} finally {
			secrets($testApp, LOGIN);
		}
		same($app->curl->requests, [], 'Requests');
	}
});

test('Invalid cfg of the CVR index stops this lookup alone, and before any request', function () use ($testApp): void {
	secrets($testApp, ['datafordeler.api_key' => 'test-key'] + LOGIN);

	foreach ([['base_url' => 'http://distribution.virk.dk'], ['base_url' => ''], ['timeout' => -1], ['connect_timeout' => '5']] as $index => $cfg) {
		// The process belongs to the first app, whose config directory is the only thing that differs here.
		$other = new TestApp(TempDir::create('cvr_registration_cfg') . '/app', [InfrastructureRegistry::class, Registry::class], ['danish_public_sector_data' => ['cvr_index' => $cfg]], ['curl' => ScriptedCurl::class]);
		$app = new App($other->root . '/config', Mode::HTTP);
		$what = \json_encode($cfg, \JSON_UNESCAPED_SLASHES);

		throws(\UnexpectedValueException::class, static fn() => $app->cvr->getCompanyRegistration(CVR_NUMBER));
		same($app->curl->requests, [], 'Requests with ' . $what);

		$app->curl->answers = [['status' => 200, 'body' => '{"data":{"CVR_Virksomhed":{"nodes":[],"pageInfo":{"hasNextPage":false,"endCursor":null}}}}']];
		same($app->cvr->getCompany(CVR_NUMBER), null, 'getCompany() with ' . $what);
		same(\count($app->curl->requests), 1, 'Requests of getCompany() with ' . $what);
	}
});

done();
