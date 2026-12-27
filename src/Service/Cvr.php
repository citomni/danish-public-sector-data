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

namespace CitOmni\DanishPublicSectorData\Service;

use CitOmni\DanishPublicSectorData\Exception\InvalidResponseException;
use CitOmni\DanishPublicSectorData\Support\CvrIndexClient;
use CitOmni\DanishPublicSectorData\Support\DatafordelerClient;
use CitOmni\DanishPublicSectorData\Util\CvrFiscalCalendar;
use CitOmni\Kernel\Service\BaseService;

/**
 * Cvr: Service that reads companies and production units from the Danish CVR register.
 *
 * Gives host apps CVR data by CVR number or P-number as package-owned arrays: The GraphQL
 * relations of Datafordeler and the documents of the CVR index stay inside, and the result shapes
 * do not follow either schema. Authentication and transport belong to DatafordelerClient and
 * CvrIndexClient, and working out a fiscal period from the registered values to CvrFiscalCalendar.
 *
 * Rules:
 * - Query only CVR data that is not access-restricted.
 * - Name every field that a search of the CVR index returns, and never one about the participants
 *   of a company (deltagerRelation), who are persons.
 * - Ask the CVR index only for what the lookups in Datafordeler do not give, and create its client
 *   only in a lookup that needs it, so that every other lookup works without a login to the index.
 * - Return what CVR holds; never fill a value in from another register.
 *
 * @phpstan-import-type CvrAttributeValue from CvrFiscalCalendar
 * @phpstan-import-type CvrFiscalPeriod from CvrFiscalCalendar
 * @phpstan-type CvrAddress array{
 *     type:?string,
 *     formatted:?string,
 *     careOf:?string,
 *     street:?string,
 *     houseNumberFrom:?string,
 *     houseNumberTo:?string,
 *     floor:?string,
 *     door:?string,
 *     postalCode:?string,
 *     city:?string,
 *     supplementaryCity:?string,
 *     countryCode:?string,
 *     freeText:?string
 * }
 * @phpstan-type CvrIndustry array{code:string,name:string,sequence:int}
 * @phpstan-type CvrIndustries array{primary:CvrIndustry|null,secondary:list<CvrIndustry>}
 * @phpstan-type CvrContact array{email:?string,phone:?string,marketingProtected:?bool}
 * @phpstan-type CvrEntity array{
 *     name:?string,
 *     address:CvrAddress|null,
 *     postalAddress:CvrAddress|null,
 *     contact:CvrContact,
 *     industries:CvrIndustries
 * }
 * @phpstan-type CvrProductionUnit array{
 *     pNumber:string,
 *     cvrNumber:string,
 *     name:?string,
 *     status:?string,
 *     startDate:?string,
 *     endDate:?string,
 *     attachmentStartDate:?string,
 *     attachmentEndDate:?string,
 *     address:CvrAddress|null,
 *     postalAddress:CvrAddress|null,
 *     contact:CvrContact,
 *     industries:CvrIndustries
 * }
 * @phpstan-type CvrCompany array{
 *     cvrNumber:string,
 *     name:?string,
 *     status:?string,
 *     startDate:?string,
 *     endDate:?string,
 *     companyType:array{code:?string,name:?string}|null,
 *     address:CvrAddress|null,
 *     postalAddress:CvrAddress|null,
 *     contact:CvrContact,
 *     industries:CvrIndustries,
 *     productionUnits:list<CvrProductionUnit>|null
 * }
 * @phpstan-type CvrRegistration array{
 *     cvrNumber:string,
 *     secondaryNames:list<string>,
 *     foundingDate:?string,
 *     website:?string,
 *     firstFiscalPeriod:CvrFiscalPeriod|null,
 *     fiscalPeriod:CvrFiscalPeriod|null,
 *     nextFiscalPeriod:CvrFiscalPeriod|null
 * }
 * @phpstan-type CvrEmployees array{
 *     count:?int,
 *     intervalFrom:?int,
 *     intervalTo:?int,
 *     periodStart:string,
 *     periodEnd:string
 * }
 */
class Cvr extends BaseService {

	/** Maximum number of identifiers in one in filter, and the page size of a lookup by identifiers. */
	private const int IDENTIFIER_BATCH_SIZE = 100; // Datafordeler accepts at most 100 values in an in filter.

	/** Page size of the production units of a batch of companies, and of the employment figures of a batch of entities. */
	private const int PAGE_SIZE = 1000; // Largest page Datafordeler serves.

	/** CVR number accepted for lookup: eight digits, the first of them 1-9. */
	private const string CVR_NUMBER_PATTERN = '/^[1-9][0-9]{7}$/D'; // Numbers become GraphQL Long literals, which cannot start with 0.

	/** P-number accepted for lookup: ten digits, the first of them 1-9. */
	private const string P_NUMBER_PATTERN = '/^[1-9][0-9]{9}$/D'; // Numbers become GraphQL Long literals, which cannot start with 0.

	/** Part of the employment type of every figure that counts employees. */
	private const string EMPLOYEE_COUNT_TYPE = 'AntalAnsatte'; // Assumes that the types that count persons contain this, as AarsbeskaeftigelseAntalAnsatte does, and that the types that count full-time equivalents (AntalAarsvaerk) do not.

	/** Fields of a company in the CVR index that its registration is read from. */
	private const array REGISTRATION_FIELDS = [
		'Vrvirksomhed.cvrNummer',
		'Vrvirksomhed.virksomhedMetadata.stiftelsesDato', // Assumes that Vrvirksomhed.stiftelsesDato stays empty, as the index leaves it.
		'Vrvirksomhed.binavne',
		'Vrvirksomhed.hjemmeside',
		'Vrvirksomhed.attributter',
	];

	/** Timezone of the dates in CVR. */
	private const string TIMEZONE = 'Europe/Copenhagen';

	/** GraphQL selection of the name, address, industry, and contact relations of one CVR entity. */
	private const string ENTITY_SELECTION = <<<'GRAPHQL'
					id_CVR_Navn_CVREnhedsId_ref {
						vaerdi
					}
					id_CVR_Adressering_CVREnhedsId_ref(
						first: 10
						where: {
							AdresseringAnvendelse: {
								in: ["beliggenhedsadresse", "postadresse"]
							}
						}
					) {
						nodes {
							AdresseringAnvendelse
							coNavn
							CVRAdresse_vejnavn
							CVRAdresse_husnummerFra
							CVRAdresse_husnummerTil
							CVRAdresse_etagebetegnelse
							CVRAdresse_doerbetegnelse
							CVRAdresse_postnummer
							CVRAdresse_postdistrikt
							CVRAdresse_supplerendeBynavn
							CVRAdresse_landekode
							CVRAdresse_adresseFritekst
						}
					}
					id_CVR_Branche_CVREnhedsId_ref(
						first: 10
						where: { sekvens: { in: [0, 1, 2, 3] } }
					) {
						nodes {
							sekvens
							vaerdi
							vaerdiTekst
						}
					}
					id_CVR_e_mailadresse_CVREnhedsId_ref {
						vaerdi
					}
					id_CVR_Telefonnummer_CVREnhedsId_ref {
						vaerdi
					}
					id_CVR_Reklamebeskyttelse_CVREnhedsId_ref {
						vaerdi
					}
GRAPHQL;

	/** Datafordeler client that authenticates with the API key. */
	private DatafordelerClient $datafordeler;

	/** Datafordeler service that serves CVR. */
	private string $service;

	/** Version of that service. */
	private string $version;

	/**
	 * Read the CVR endpoint from cfg and create the Datafordeler client.
	 *
	 * @return void
	 * @throws \UnexpectedValueException  When cfg danish_public_sector_data.cvr.service or .version is empty, or the Datafordeler cfg is invalid.
	 * @see \CitOmni\Kernel\Service\BaseService::__construct()  Calls it once per instance.
	 */
	protected function init(): void {
		$cfg = $this->app->cfg->danish_public_sector_data->cvr;

		$this->service = (string)$cfg->service;
		$this->version = (string)$cfg->version;

		if ($this->service === '' || $this->version === '') {
			throw new \UnexpectedValueException('CVR Datafordeler service and version must be configured.');
		}

		$this->datafordeler = new DatafordelerClient($this->app);
	}

	// ----------------------------------------------------------------
	// Lookups
	// ----------------------------------------------------------------

	/**
	 * Return one company by CVR number.
	 *
	 * Typical usage:
	 *   $company = $this->app->cvr->getCompany('12345678');
	 *   $company = $this->app->cvr->getCompany('12345678', withProductionUnits: true);
	 *
	 * @param  int|string  $cvrNumber  Eight digits, the first of them 1-9.
	 * @param  bool  $withProductionUnits  True also loads the company's production units into productionUnits.
	 * @return CvrCompany|null  Null when Datafordeler has no company with the number.
	 * @throws \InvalidArgumentException  When the CVR number does not have eight digits or starts with 0.
	 * @throws \CitOmni\DanishPublicSectorData\Exception\PublicDataException  When the remote lookup fails or is malformed.
	 * @see \CitOmni\DanishPublicSectorData\Service\Cvr::getCompanies()  The requests behind the lookup and what the record holds.
	 */
	public function getCompany(int|string $cvrNumber, bool $withProductionUnits = false): ?array {
		return $this->getCompanies([$cvrNumber], $withProductionUnits)[(int)$cvrNumber];
	}

	/**
	 * Return the companies of many CVR numbers.
	 *
	 * Behavior:
	 * - Returns one entry per distinct CVR number, keyed by that number in the order the numbers
	 *   first occur. An entry is null when Datafordeler has no company with the number.
	 * - address is the location address (beliggenhedsadresse), or the postal address when CVR has
	 *   none; postalAddress is the postal address. address.formatted is built from the address
	 *   fields.
	 * - productionUnits holds the production units that Datafordeler attaches to the company,
	 *   unfiltered by status or end date and ordered by P-number. It is null when
	 *   $withProductionUnits is false.
	 * - Sends the numbers in batches of up to 100. A batch takes one request per page of up to
	 *   100 companies and, with production units and at least one company found, one request per
	 *   page of up to 1000 production units of the companies found.
	 * - Every request of one call uses the same effect time: the time of the call.
	 *
	 * Typical usage:
	 *   $companies = $this->app->cvr->getCompanies(['12345678', '87654321'], withProductionUnits: true);
	 *
	 * @param  array<array-key,int|string>  $cvrNumbers  CVR numbers of eight digits, the first of them 1-9. A repeated number is looked up once.
	 * @param  bool  $withProductionUnits  True also loads the production units of the companies into productionUnits.
	 * @return array<int,CvrCompany|null>  Companies keyed by CVR number.
	 * @throws \InvalidArgumentException  When a CVR number is not an int or string of eight digits starting with 1-9.
	 * @throws \CitOmni\DanishPublicSectorData\Exception\PublicDataException  When a remote lookup fails or is malformed.
	 */
	public function getCompanies(array $cvrNumbers, bool $withProductionUnits = false): array {
		$requested = self::lookupNumbers(
			$cvrNumbers,
			self::CVR_NUMBER_PATTERN,
			'CVR number must be an int or a string of exactly eight digits, the first of them 1-9.'
		);
		if ($requested === []) {
			return [];
		}

		$effectiveAt = \gmdate('Y-m-d\\TH:i:s\\Z');
		$companies = \array_fill_keys($requested, null);

		foreach (\array_chunk($requested, self::IDENTIFIER_BATCH_SIZE) as $batch) {
			$expected = \array_flip($batch);
			$found = [];

			$nodes = $this->connectionNodes(
				'CVR_Virksomhed',
				static fn(?string $after): string => self::companiesQuery($batch, $effectiveAt, $after)
			);
			foreach ($nodes as $node) {
				$company = $this->normalizeCompany($node);
				$cvrNumber = (int)$company['cvrNumber'];
				if (!isset($expected[$cvrNumber])) {
					throw new InvalidResponseException('CVR response contains an unexpected CVR number.');
				}

				// One row per company is expected at one effect time; the first row wins over a repeat.
				$found[$cvrNumber] ??= $company;
			}

			if ($withProductionUnits && $found !== []) {
				$foundNumbers = \array_keys($found);
				$units = [];

				$nodes = $this->connectionNodes(
					'CVR_Produktionsenhed',
					static fn(?string $after): string => self::productionUnitsQuery(
						'tilknyttetVirksomhedsCVRNummer',
						$foundNumbers,
						self::PAGE_SIZE,
						$effectiveAt,
						$after
					)
				);
				foreach ($nodes as $node) {
					$unit = $this->normalizeProductionUnit($node);
					$cvrNumber = (int)$unit['cvrNumber'];
					if (!isset($found[$cvrNumber])) {
						throw new InvalidResponseException('CVR response contains a production unit of an unexpected company.');
					}

					$units[$cvrNumber][(int)$unit['pNumber']] ??= $unit;
				}

				foreach ($foundNumbers as $cvrNumber) {
					$companyUnits = $units[$cvrNumber] ?? [];
					\ksort($companyUnits);
					$found[$cvrNumber]['productionUnits'] = \array_values($companyUnits);
				}
			}

			foreach ($found as $cvrNumber => $company) {
				$companies[$cvrNumber] = $company;
			}
		}

		return $companies;
	}

	/**
	 * Return one production unit by P-number.
	 *
	 * Typical usage:
	 *   $unit = $this->app->cvr->getProductionUnit('1234567890');
	 *
	 * @param  int|string  $pNumber  Ten digits, the first of them 1-9.
	 * @return CvrProductionUnit|null  Null when Datafordeler has no production unit with the number.
	 * @throws \InvalidArgumentException  When the P-number does not have ten digits or starts with 0.
	 * @throws \CitOmni\DanishPublicSectorData\Exception\PublicDataException  When the remote lookup fails or is malformed.
	 * @see \CitOmni\DanishPublicSectorData\Service\Cvr::getProductionUnits()  The requests behind the lookup and what the record holds.
	 */
	public function getProductionUnit(int|string $pNumber): ?array {
		return $this->getProductionUnits([$pNumber])[(int)$pNumber];
	}

	/**
	 * Return the production units of many P-numbers.
	 *
	 * Behavior:
	 * - Returns one entry per distinct P-number, keyed by that number in the order the numbers
	 *   first occur. An entry is null when Datafordeler has no production unit with the number.
	 * - cvrNumber of a record is the company that the production unit is attached to.
	 * - address is the location address (beliggenhedsadresse), or the postal address when CVR has
	 *   none; postalAddress is the postal address. address.formatted is built from the address
	 *   fields.
	 * - Sends the numbers in batches of up to 100. A batch takes one request per page of up to
	 *   100 production units.
	 * - Every request of one call uses the same effect time: the time of the call.
	 *
	 * Typical usage:
	 *   $units = $this->app->cvr->getProductionUnits(['1234567890', '1234567891']);
	 *
	 * @param  array<array-key,int|string>  $pNumbers  P-numbers of ten digits, the first of them 1-9. A repeated number is looked up once.
	 * @return array<int,CvrProductionUnit|null>  Production units keyed by P-number.
	 * @throws \InvalidArgumentException  When a P-number is not an int or string of ten digits starting with 1-9.
	 * @throws \CitOmni\DanishPublicSectorData\Exception\PublicDataException  When a remote lookup fails or is malformed.
	 */
	public function getProductionUnits(array $pNumbers): array {
		$requested = self::lookupNumbers(
			$pNumbers,
			self::P_NUMBER_PATTERN,
			'P-number must be an int or a string of exactly ten digits, the first of them 1-9.'
		);
		if ($requested === []) {
			return [];
		}

		$effectiveAt = \gmdate('Y-m-d\\TH:i:s\\Z');
		$units = \array_fill_keys($requested, null);

		foreach (\array_chunk($requested, self::IDENTIFIER_BATCH_SIZE) as $batch) {
			$expected = \array_flip($batch);

			$nodes = $this->connectionNodes(
				'CVR_Produktionsenhed',
				static fn(?string $after): string => self::productionUnitsQuery(
					'pNummer',
					$batch,
					self::IDENTIFIER_BATCH_SIZE,
					$effectiveAt,
					$after
				)
			);
			foreach ($nodes as $node) {
				$unit = $this->normalizeProductionUnit($node);
				$pNumber = (int)$unit['pNumber'];
				if (!isset($expected[$pNumber])) {
					throw new InvalidResponseException('CVR response contains an unexpected P-number.');
				}

				$units[$pNumber] ??= $unit;
			}
		}

		return $units;
	}

	/**
	 * Return the latest number of employees of many companies.
	 *
	 * Behavior:
	 * - Returns one entry per distinct CVR number, keyed by that number in the order the numbers
	 *   first occur. An entry is null when Datafordeler has no company with the number, or none
	 *   of the company's employment figures counts employees.
	 * - Sends the numbers in batches of up to 100. A batch takes one request per page of up to
	 *   100 companies and, with at least one company found, one request per page of up to 1000
	 *   employment figures of the companies found.
	 * - Every request of one call uses the same effect time: the time of the call.
	 *
	 * Typical usage:
	 *   $employees = $this->app->cvr->getCompanyEmployees(['12345678', '87654321']);
	 *
	 * @param  array<array-key,int|string>  $cvrNumbers  CVR numbers of eight digits, the first of them 1-9. A repeated number is looked up once.
	 * @return array<int,CvrEmployees|null>  Latest employee figure keyed by CVR number.
	 * @throws \InvalidArgumentException  When a CVR number is not an int or string of eight digits starting with 1-9.
	 * @throws \CitOmni\DanishPublicSectorData\Exception\PublicDataException  When a remote lookup fails or is malformed.
	 * @see \CitOmni\DanishPublicSectorData\Service\Cvr::getProductionUnitEmployees()  Which figure is the latest, and what it holds.
	 */
	public function getCompanyEmployees(array $cvrNumbers): array {
		return $this->employees(
			'CVR_Virksomhed',
			'CVRNummer',
			self::lookupNumbers(
				$cvrNumbers,
				self::CVR_NUMBER_PATTERN,
				'CVR number must be an int or a string of exactly eight digits, the first of them 1-9.'
			)
		);
	}

	/**
	 * Return the latest number of employees of many production units.
	 *
	 * Behavior:
	 * - Returns one entry per distinct P-number, keyed by that number in the order the numbers
	 *   first occur. An entry is null when Datafordeler has no production unit with the number,
	 *   or none of the unit's employment figures counts employees.
	 * - The entry is the latest figure that counts employees, as opposed to full-time
	 *   equivalents: The one whose period ends last. Of periods that end on the same day, the
	 *   shortest wins, then an exact count over an interval, then the latest registration.
	 * - count holds the exact number when Datafordeler has one. Otherwise count is null, and
	 *   intervalFrom and intervalTo hold the bounds that Datafordeler gives. periodStart and
	 *   periodEnd bound the period that the figure covers, as YYYY-MM-DD.
	 * - Sends the numbers in batches of up to 100. A batch takes one request per page of up to
	 *   100 production units and, with at least one unit found, one request per page of up to
	 *   1000 employment figures of the units found.
	 * - Every request of one call uses the same effect time: the time of the call.
	 *
	 * Notes:
	 * - Datafordeler cannot filter employment figures by type or period, so every figure of an
	 *   entity is requested, its whole history included, and the latest is chosen here.
	 *
	 * Typical usage:
	 *   $employees = $this->app->cvr->getProductionUnitEmployees(['1234567890', '1234567891']);
	 *
	 * @param  array<array-key,int|string>  $pNumbers  P-numbers of ten digits, the first of them 1-9. A repeated number is looked up once.
	 * @return array<int,CvrEmployees|null>  Latest employee figure keyed by P-number.
	 * @throws \InvalidArgumentException  When a P-number is not an int or string of ten digits starting with 1-9.
	 * @throws \CitOmni\DanishPublicSectorData\Exception\PublicDataException  When a remote lookup fails or is malformed.
	 */
	public function getProductionUnitEmployees(array $pNumbers): array {
		return $this->employees(
			'CVR_Produktionsenhed',
			'pNummer',
			self::lookupNumbers(
				$pNumbers,
				self::P_NUMBER_PATTERN,
				'P-number must be an int or a string of exactly ten digits, the first of them 1-9.'
			)
		);
	}

	/**
	 * Return what the CVR index holds about one company beyond its company record.
	 *
	 * Asks the CVR index of Erhvervsstyrelsen, which takes a login of its own, so an app that needs
	 * no more than getCompany() returns can do without one.
	 *
	 * Behavior:
	 * - secondaryNames holds the secondary names (binavne) that are registered today, each once and
	 *   in the order of the index.
	 * - website is the address as the company has registered it, often without a scheme, such as
	 *   www.example.com. It is null when none is registered today, and when the company keeps it
	 *   secret. Of several, the one registered last counts.
	 * - firstFiscalPeriod is the first fiscal period of the company, also when it has ended. It is
	 *   null when none is registered today.
	 * - fiscalPeriod is the fiscal period that today falls in, and nextFiscalPeriod the one after
	 *   it. Before the first period starts, fiscalPeriod is null and nextFiscalPeriod is the first
	 *   period. Either is null when no fiscal year is registered for it, and when the registered
	 *   values contradict each other.
	 * - Today is the date in Denmark at the time of the call.
	 * - Sends one request.
	 *
	 * Typical usage:
	 *   $registration = $this->app->cvr->getCompanyRegistration('12345678');
	 *
	 * @param  int|string  $cvrNumber  Eight digits, the first of them 1-9.
	 * @return CvrRegistration|null  Null when the index has no company with the number.
	 * @throws \InvalidArgumentException  When the CVR number does not have eight digits or starts with 0.
	 * @throws \UnexpectedValueException  When cfg danish_public_sector_data.cvr_index is invalid.
	 * @throws \CitOmni\DanishPublicSectorData\Exception\PublicDataException  When the remote lookup fails or is malformed, also for lack of a login.
	 * @see \CitOmni\DanishPublicSectorData\Util\CvrFiscalCalendar::periodOn()  How a fiscal period is found.
	 */
	public function getCompanyRegistration(int|string $cvrNumber): ?array {
		[$requested] = self::lookupNumbers(
			[$cvrNumber],
			self::CVR_NUMBER_PATTERN,
			'CVR number must be an int or a string of exactly eight digits, the first of them 1-9.'
		);

		$documents = new CvrIndexClient($this->app)->search('virksomhed', [
			'size' => 2, // One more than expected, so a second company with the number shows.
			'_source' => self::REGISTRATION_FIELDS,
			'query' => ['terms' => ['Vrvirksomhed.cvrNummer' => [$requested]]],
		]);
		if ($documents === []) {
			return null;
		}

		$company = $documents[0]['Vrvirksomhed'] ?? null;
		if (\count($documents) > 1 || !\is_array($company) || self::requiredInt($company['cvrNummer'] ?? null, 'CVR number') !== $requested) {
			throw new InvalidResponseException('CVR response does not hold the one company that was requested.');
		}

		$today = new \DateTimeImmutable('now', new \DateTimeZone(self::TIMEZONE))->format('Y-m-d');
		$foundingDate = $company['virksomhedMetadata']['stiftelsesDato'] ?? null;
		$fiscalValues = self::fiscalValues($company['attributter'] ?? null);

		// The date is a valid one, so an invalid argument is a value that CVR has registered.
		try {
			$firstFiscalPeriod = CvrFiscalCalendar::firstPeriod($fiscalValues, $today);
			$fiscalPeriod = CvrFiscalCalendar::periodOn($fiscalValues, $today);
			$nextFiscalPeriod = CvrFiscalCalendar::periodAfter($fiscalValues, $today);
		} catch (\InvalidArgumentException) {
			throw new InvalidResponseException('CVR response contains an invalid value of a fiscal period.');
		}

		return [
			'cvrNumber' => (string)$requested,
			'secondaryNames' => self::secondaryNames($company['binavne'] ?? null, $today),
			'foundingDate' => $foundingDate === null ? null : self::requiredDate($foundingDate, 'founding date'),
			'website' => self::website($company['hjemmeside'] ?? null, $today),
			'firstFiscalPeriod' => $firstFiscalPeriod,
			'fiscalPeriod' => $fiscalPeriod,
			'nextFiscalPeriod' => $nextFiscalPeriod,
		];
	}

	/**
	 * Return the latest employee figure of every requested company or production unit.
	 *
	 * @param  string  $root  CVR_Virksomhed or CVR_Produktionsenhed.
	 * @param  string  $numberField  CVRNummer or pNummer: The field of the root type that holds the requested numbers.
	 * @param  list<int>  $requested  Distinct, validated numbers.
	 * @return array<int,CvrEmployees|null>  Latest figure keyed by number, in the order of $requested.
	 * @throws \CitOmni\DanishPublicSectorData\Exception\PublicDataException  When a remote lookup fails or is malformed.
	 * @see \CitOmni\DanishPublicSectorData\Service\Cvr::getProductionUnitEmployees()  Which figure is the latest.
	 */
	private function employees(string $root, string $numberField, array $requested): array {
		if ($requested === []) {
			return [];
		}

		$effectiveAt = \gmdate('Y-m-d\\TH:i:s\\Z');
		$employees = \array_fill_keys($requested, null);

		foreach (\array_chunk($requested, self::IDENTIFIER_BATCH_SIZE) as $batch) {
			// -- 1. Find the CVR entity of every number ------------------------
			$expected = \array_flip($batch);
			$numbersById = [];

			$nodes = $this->connectionNodes(
				$root,
				static fn(?string $after): string => self::entityIdsQuery($root, $numberField, $batch, $effectiveAt, $after)
			);
			foreach ($nodes as $node) {
				$number = self::requiredInt($node[$numberField] ?? null, $numberField);
				if (!isset($expected[$number])) {
					throw new InvalidResponseException('CVR response contains an unexpected ' . $numberField . '.');
				}

				// One row per number is expected at one effect time; the first row wins over a repeat.
				$numbersById[self::requiredString($node['id'] ?? null, 'CVR entity id')] ??= $number;
			}

			if ($numbersById === []) {
				continue;
			}

			// -- 2. Keep the latest employee figure of each entity -------------
			// PHP turns numeric ids into int keys; the filter takes them as strings.
			$entityIds = \array_map('strval', \array_keys($numbersById));
			$latest = [];

			$nodes = $this->connectionNodes(
				'CVR_Beskaeftigelse',
				static fn(?string $after): string => self::employmentQuery($entityIds, $effectiveAt, $after)
			);
			foreach ($nodes as $node) {
				$entityId = self::requiredString($node['CVREnhedsId'] ?? null, 'employment entity id');
				$number = $numbersById[$entityId] ?? throw new InvalidResponseException('CVR response contains an employment figure of an unexpected entity.');

				$figure = self::employeeFigure($node);
				if ($figure !== null && (!isset($latest[$number]) || $figure['rank'] > $latest[$number]['rank'])) {
					$latest[$number] = $figure;
				}
			}

			foreach ($latest as $number => $figure) {
				$employees[$number] = $figure['employees'];
			}
		}

		return $employees;
	}

	// ----------------------------------------------------------------
	// Requests
	// ----------------------------------------------------------------

	/**
	 * Yield the nodes of every page of one root connection.
	 *
	 * Behavior:
	 * - Yields the nodes in response order, one page at a time.
	 * - Requests the next page only when the nodes of the current page have been consumed.
	 *
	 * @param  string  $root  Root field of the query documents.
	 * @param  callable(?string):string  $query  Builder of the query document for one page; its argument is the cursor of the previous page, null for the first.
	 * @return \Generator<int,array<string,mixed>,mixed,void>  Nodes of every page.
	 * @throws \CitOmni\DanishPublicSectorData\Exception\PublicDataException  When a request fails, or a page is malformed or announces a cursor that was already used.
	 */
	private function connectionNodes(string $root, callable $query): \Generator {
		$cursor = null;
		$usedCursors = [];

		do {
			$data = $this->datafordeler->query($this->service, $this->version, $query($cursor));

			$connection = $data[$root] ?? null;
			if (!\is_array($connection) || !\is_array($connection['nodes'] ?? null) || !\is_array($connection['pageInfo'] ?? null)) {
				throw new InvalidResponseException('CVR response does not contain a valid ' . $root . ' connection.');
			}

			$hasNextPage = $connection['pageInfo']['hasNextPage'] ?? null;
			if (!\is_bool($hasNextPage)) {
				throw new InvalidResponseException('CVR response contains invalid ' . $root . ' page information.');
			}

			$cursor = null;
			if ($hasNextPage) {
				$cursor = $connection['pageInfo']['endCursor'] ?? null;

				// A cursor that comes back would request the same pages forever.
				if (!\is_string($cursor) || $cursor === '' || isset($usedCursors[$cursor])) {
					throw new InvalidResponseException('CVR response does not advance the ' . $root . ' pagination.');
				}
				$usedCursors[$cursor] = true;
			}

			foreach ($connection['nodes'] as $node) {
				if (!\is_array($node)) {
					throw new InvalidResponseException('CVR response contains an invalid ' . $root . ' node.');
				}

				yield $node;
			}

			// Release the raw page before the next one is requested.
			unset($data, $connection);
		} while ($cursor !== null);
	}

	/**
	 * Build the query document for one page of companies.
	 *
	 * @param  list<int>  $cvrNumbers  At most 100 CVR numbers.
	 * @param  string  $effectiveAt  UTC effect time in the form 2026-01-31T12:00:00Z.
	 * @param  string|null  $after  Cursor of the previous page, or null for the first page.
	 * @return string  GraphQL query document.
	 */
	private static function companiesQuery(array $cvrNumbers, string $effectiveAt, ?string $after): string {
		$first = self::IDENTIFIER_BATCH_SIZE;
		$afterArgument = self::afterArgument($after);
		$numberList = \implode(', ', $cvrNumbers);
		$entity = self::ENTITY_SELECTION;

		return <<<GRAPHQL
query CvrCompanies {
	CVR_Virksomhed(
		first: {$first}{$afterArgument}
		virkningstid: "{$effectiveAt}"
		where: { CVRNummer: { in: [{$numberList}] } }
	) {
		nodes {
			status
			CVRNummer
			virksomhedStartdato
			virksomhedOphoersdato
			id_CVR_CVREnhed_id_ref(first: 1) {
				nodes {
{$entity}
				}
			}
			id_CVR_Virksomhedsform_CVREnhedsId_ref {
				vaerdi
				vaerdiTekst
			}
		}
		pageInfo {
			hasNextPage
			endCursor
		}
	}
}
GRAPHQL;
	}

	/**
	 * Build the query document for one page of production units.
	 *
	 * @param  string  $filterField  pNummer to select units by P-number, or tilknyttetVirksomhedsCVRNummer to select them by company.
	 * @param  list<int>  $numbers  At most 100 values of the filter field.
	 * @param  int  $first  Page size, 1 to 1000.
	 * @param  string  $effectiveAt  UTC effect time in the form 2026-01-31T12:00:00Z.
	 * @param  string|null  $after  Cursor of the previous page, or null for the first page.
	 * @return string  GraphQL query document.
	 */
	private static function productionUnitsQuery(string $filterField, array $numbers, int $first, string $effectiveAt, ?string $after): string {
		$afterArgument = self::afterArgument($after);
		$numberList = \implode(', ', $numbers);
		$entity = self::ENTITY_SELECTION;

		return <<<GRAPHQL
query CvrProductionUnits {
	CVR_Produktionsenhed(
		first: {$first}{$afterArgument}
		virkningstid: "{$effectiveAt}"
		where: { {$filterField}: { in: [{$numberList}] } }
	) {
		nodes {
			pNummer
			tilknyttetVirksomhedsCVRNummer
			status
			produktionsenhedStartdato
			produktionsenhedOphoersdato
			tilknyttetTilVirksomhedStartdato
			tilknyttetTilVirksomhedOphoersdato
			id_CVR_CVREnhed_id_ref(first: 1) {
				nodes {
{$entity}
				}
			}
		}
		pageInfo {
			hasNextPage
			endCursor
		}
	}
}
GRAPHQL;
	}

	/**
	 * Build the query document for one page of the CVR entity ids of companies or production units.
	 *
	 * @param  string  $root  CVR_Virksomhed or CVR_Produktionsenhed.
	 * @param  string  $numberField  CVRNummer or pNummer: The field of the root type that holds the numbers.
	 * @param  list<int>  $numbers  At most 100 numbers.
	 * @param  string  $effectiveAt  UTC effect time in the form 2026-01-31T12:00:00Z.
	 * @param  string|null  $after  Cursor of the previous page, or null for the first page.
	 * @return string  GraphQL query document.
	 */
	private static function entityIdsQuery(string $root, string $numberField, array $numbers, string $effectiveAt, ?string $after): string {
		$first = self::IDENTIFIER_BATCH_SIZE;
		$afterArgument = self::afterArgument($after);
		$numberList = \implode(', ', $numbers);

		return <<<GRAPHQL
query CvrEntityIds {
	{$root}(
		first: {$first}{$afterArgument}
		virkningstid: "{$effectiveAt}"
		where: { {$numberField}: { in: [{$numberList}] } }
	) {
		nodes {
			{$numberField}
			id
		}
		pageInfo {
			hasNextPage
			endCursor
		}
	}
}
GRAPHQL;
	}

	/**
	 * Build the query document for one page of the employment figures of CVR entities.
	 *
	 * @param  list<string>  $entityIds  At most 100 CVR entity ids.
	 * @param  string  $effectiveAt  UTC effect time in the form 2026-01-31T12:00:00Z.
	 * @param  string|null  $after  Cursor of the previous page, or null for the first page.
	 * @return string  GraphQL query document.
	 */
	private static function employmentQuery(array $entityIds, string $effectiveAt, ?string $after): string {
		$first = self::PAGE_SIZE;
		$afterArgument = self::afterArgument($after);

		// The ids come from Datafordeler. A JSON string literal is also a valid GraphQL string literal.
		$idList = \implode(', ', \array_map(
			static fn(string $entityId): string => \json_encode($entityId, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
			$entityIds
		));

		return <<<GRAPHQL
query CvrEmployment {
	CVR_Beskaeftigelse(
		first: {$first}{$afterArgument}
		virkningstid: "{$effectiveAt}"
		where: { CVREnhedsId: { in: [{$idList}] } }
	) {
		nodes {
			CVREnhedsId
			beskaeftigelsestalstype
			antal
			intervalFra
			intervalTil
			datoFra
			datoTil
			registreringsdato
		}
		pageInfo {
			hasNextPage
			endCursor
		}
	}
}
GRAPHQL;
	}

	/**
	 * Build the after argument of a page request.
	 *
	 * @param  string|null  $after  Cursor of the previous page, or null for the first page.
	 * @return string  Argument line with its leading line break, or an empty string for the first page.
	 */
	private static function afterArgument(?string $after): string {
		if ($after === null) {
			return '';
		}

		// A JSON string literal is also a valid GraphQL string literal.
		return "\n\t\tafter: " . \json_encode($after, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
	}

	/**
	 * Validate lookup numbers and drop repeats.
	 *
	 * @param  array<array-key,mixed>  $numbers  Requested numbers.
	 * @param  string  $pattern  Pattern that the decimal form of every number must match.
	 * @param  string  $message  Exception message for a number that does not match.
	 * @return list<int>  Distinct numbers in the order they first occur.
	 * @throws \InvalidArgumentException  When a number is neither an int nor a string, or its decimal form does not match the pattern.
	 */
	private static function lookupNumbers(array $numbers, string $pattern, string $message): array {
		$unique = [];
		foreach ($numbers as $number) {
			if (\is_int($number)) {
				$number = (string)$number;
			}
			if (!\is_string($number) || !\preg_match($pattern, $number)) {
				throw new \InvalidArgumentException($message);
			}

			$unique[(int)$number] = true;
		}

		return \array_keys($unique);
	}

	// ----------------------------------------------------------------
	// Normalization
	// ----------------------------------------------------------------

	/**
	 * Normalize one CVR_Virksomhed node.
	 *
	 * @param  array<string,mixed>  $node  Raw company node.
	 * @return CvrCompany  The company with productionUnits null.
	 * @throws \CitOmni\DanishPublicSectorData\Exception\InvalidResponseException  When the node shape or a value is invalid.
	 */
	private function normalizeCompany(array $node): array {
		$cvrNumber = self::requiredInt($node['CVRNummer'] ?? null, 'company CVR number');
		$entity = $this->normalizeEntity($node['id_CVR_CVREnhed_id_ref'] ?? null);

		return [
			'cvrNumber' => (string)$cvrNumber,
			'name' => $entity['name'],
			'status' => self::nullableString($node['status'] ?? null),
			'startDate' => self::nullableString($node['virksomhedStartdato'] ?? null),
			'endDate' => self::nullableString($node['virksomhedOphoersdato'] ?? null),
			'companyType' => $this->normalizeCompanyType($node['id_CVR_Virksomhedsform_CVREnhedsId_ref'] ?? null),
			'address' => $entity['address'],
			'postalAddress' => $entity['postalAddress'],
			'contact' => $entity['contact'],
			'industries' => $entity['industries'],
			'productionUnits' => null,
		];
	}

	/**
	 * Normalize one CVR_Produktionsenhed node.
	 *
	 * @param  array<string,mixed>  $node  Raw production-unit node.
	 * @return CvrProductionUnit
	 * @throws \CitOmni\DanishPublicSectorData\Exception\InvalidResponseException  When the node shape or a value is invalid.
	 */
	private function normalizeProductionUnit(array $node): array {
		$pNumber = self::requiredInt($node['pNummer'] ?? null, 'production unit P-number');
		$cvrNumber = self::requiredInt($node['tilknyttetVirksomhedsCVRNummer'] ?? null, 'production unit CVR number');
		$entity = $this->normalizeEntity($node['id_CVR_CVREnhed_id_ref'] ?? null);

		return [
			'pNumber' => (string)$pNumber,
			'cvrNumber' => (string)$cvrNumber,
			'name' => $entity['name'],
			'status' => self::nullableString($node['status'] ?? null),
			'startDate' => self::nullableString($node['produktionsenhedStartdato'] ?? null),
			'endDate' => self::nullableString($node['produktionsenhedOphoersdato'] ?? null),
			'attachmentStartDate' => self::nullableString($node['tilknyttetTilVirksomhedStartdato'] ?? null),
			'attachmentEndDate' => self::nullableString($node['tilknyttetTilVirksomhedOphoersdato'] ?? null),
			'address' => $entity['address'],
			'postalAddress' => $entity['postalAddress'],
			'contact' => $entity['contact'],
			'industries' => $entity['industries'],
		];
	}

	/**
	 * Normalize the name, addresses, contact data and industries of one CVR entity relation.
	 *
	 * @param  mixed  $relation  Raw CVR_CVREnhed connection.
	 * @return CvrEntity  Every value empty when the relation has no node.
	 * @throws \CitOmni\DanishPublicSectorData\Exception\InvalidResponseException  When the relation shape or a value is invalid.
	 */
	private function normalizeEntity(mixed $relation): array {
		$entity = $this->firstConnectionNode($relation, 'CVR entity relation');
		if ($entity === null) {
			return [
				'name' => null,
				'address' => null,
				'postalAddress' => null,
				'contact' => [
					'email' => null,
					'phone' => null,
					'marketingProtected' => null,
				],
				'industries' => [
					'primary' => null,
					'secondary' => [],
				],
			];
		}

		$nameRelation = $entity['id_CVR_Navn_CVREnhedsId_ref'] ?? null;
		if ($nameRelation !== null && !\is_array($nameRelation)) {
			throw new InvalidResponseException('CVR response contains an invalid name relation.');
		}

		$addresses = $this->normalizeAddresses($entity['id_CVR_Adressering_CVREnhedsId_ref'] ?? null);

		return [
			'name' => \is_array($nameRelation) ? self::nullableString($nameRelation['vaerdi'] ?? null) : null,
			'address' => $addresses['address'],
			'postalAddress' => $addresses['postalAddress'],
			'contact' => [
				'email' => $this->normalizeValueRelation($entity['id_CVR_e_mailadresse_CVREnhedsId_ref'] ?? null, 'email relation'),
				'phone' => $this->normalizeValueRelation($entity['id_CVR_Telefonnummer_CVREnhedsId_ref'] ?? null, 'phone relation'),
				'marketingProtected' => $this->normalizeBooleanValueRelation($entity['id_CVR_Reklamebeskyttelse_CVREnhedsId_ref'] ?? null),
			],
			'industries' => $this->normalizeIndustries($entity['id_CVR_Branche_CVREnhedsId_ref'] ?? null),
		];
	}

	/**
	 * Return the first node of a GraphQL connection relation.
	 *
	 * @param  mixed  $relation  Raw relation value.
	 * @param  string  $label  Safe relation label for diagnostics.
	 * @return array<string,mixed>|null  Null when the connection is absent or empty.
	 * @throws \CitOmni\DanishPublicSectorData\Exception\InvalidResponseException  When the relation shape is invalid.
	 */
	private function firstConnectionNode(mixed $relation, string $label): ?array {
		if ($relation === null) {
			return null;
		}
		if (!\is_array($relation)) {
			throw new InvalidResponseException($label . ' is invalid.');
		}

		$nodes = $relation['nodes'] ?? null;
		if (!\is_array($nodes)) {
			throw new InvalidResponseException($label . ' does not contain a valid node list.');
		}
		if ($nodes === []) {
			return null;
		}

		$node = $nodes[0] ?? null;
		if (!\is_array($node)) {
			throw new InvalidResponseException($label . ' contains an invalid node.');
		}

		return $node;
	}

	/**
	 * Normalize the location and postal addresses of one CVR address relation.
	 *
	 * Behavior:
	 * - address is the first location address (beliggenhedsadresse), or the first postal address
	 *   when there is none; postalAddress is the first postal address.
	 *
	 * @param  mixed  $relation  Raw address relation.
	 * @return array{address:CvrAddress|null,postalAddress:CvrAddress|null}
	 * @throws \CitOmni\DanishPublicSectorData\Exception\InvalidResponseException  When the relation shape or a value is invalid.
	 */
	private function normalizeAddresses(mixed $relation): array {
		if ($relation === null) {
			return [
				'address' => null,
				'postalAddress' => null,
			];
		}
		if (!\is_array($relation) || !\is_array($relation['nodes'] ?? null)) {
			throw new InvalidResponseException('CVR response contains an invalid address relation.');
		}

		$location = null;
		$postal = null;

		foreach ($relation['nodes'] as $node) {
			if (!\is_array($node)) {
				throw new InvalidResponseException('CVR response contains an invalid address node.');
			}

			$type = self::nullableString($node['AdresseringAnvendelse'] ?? null);
			if ($location === null && $type === 'beliggenhedsadresse') {
				$location = $this->normalizeAddressNode($node);
			}
			if ($postal === null && $type === 'postadresse') {
				$postal = $this->normalizeAddressNode($node);
			}
		}

		return [
			'address' => $location ?? $postal,
			'postalAddress' => $postal,
		];
	}

	/**
	 * Normalize one CVR address node.
	 *
	 * @param  array<string,mixed>  $node  Raw address node.
	 * @return CvrAddress
	 * @throws \CitOmni\DanishPublicSectorData\Exception\InvalidResponseException  When a value is not null, a string, an int or a float.
	 */
	private function normalizeAddressNode(array $node): array {
		$address = [
			'type' => self::nullableString($node['AdresseringAnvendelse'] ?? null),
			'formatted' => null,
			'careOf' => self::nullableString($node['coNavn'] ?? null),
			'street' => self::nullableString($node['CVRAdresse_vejnavn'] ?? null),
			'houseNumberFrom' => self::nullableString($node['CVRAdresse_husnummerFra'] ?? null),
			'houseNumberTo' => self::nullableString($node['CVRAdresse_husnummerTil'] ?? null),
			'floor' => self::nullableString($node['CVRAdresse_etagebetegnelse'] ?? null),
			'door' => self::nullableString($node['CVRAdresse_doerbetegnelse'] ?? null),
			'postalCode' => self::nullableString($node['CVRAdresse_postnummer'] ?? null),
			'city' => self::nullableString($node['CVRAdresse_postdistrikt'] ?? null),
			'supplementaryCity' => self::nullableString($node['CVRAdresse_supplerendeBynavn'] ?? null),
			'countryCode' => self::nullableString($node['CVRAdresse_landekode'] ?? null),
			'freeText' => self::nullableString($node['CVRAdresse_adresseFritekst'] ?? null),
		];

		$address['formatted'] = self::formatAddress($address);

		return $address;
	}

	/**
	 * Build a single-line display address from normalized CVR address fields.
	 *
	 * Behavior:
	 * - Uses freeText when CVR supplies an unstructured address.
	 * - Otherwise joins the street with the house number or range, the floor and door, the
	 *   supplementary city, and the postal code with the city, separated by commas.
	 * - Appends the country code unless it is DK.
	 *
	 * Notes:
	 * - CVR's own Adresse field is a DAR address reference, not display text, so the address is
	 *   built here without a lookup.
	 *
	 * @param  CvrAddress  $address  Normalized address; formatted is not read.
	 * @return string|null  Null when no address text can be built.
	 */
	private static function formatAddress(array $address): ?string {
		$countryCode = $address['countryCode'];

		if ($address['freeText'] !== null && $address['freeText'] !== '') {
			if ($countryCode !== null && $countryCode !== '' && \strcasecmp($countryCode, 'DK') !== 0) {
				return $address['freeText'] . ', ' . $countryCode;
			}

			return $address['freeText'];
		}

		$parts = [];

		$street = $address['street'];
		$houseNumber = $address['houseNumberFrom'];
		if ($address['houseNumberTo'] !== null && $address['houseNumberTo'] !== '' && $address['houseNumberTo'] !== $houseNumber) {
			$houseNumber = $houseNumber !== null && $houseNumber !== ''
				? $houseNumber . '-' . $address['houseNumberTo']
				: $address['houseNumberTo'];
		}

		$streetLine = $street ?? '';
		if ($houseNumber !== null && $houseNumber !== '') {
			$streetLine .= ($streetLine !== '' ? ' ' : '') . $houseNumber;
		}
		if ($streetLine !== '') {
			$parts[] = $streetLine;
		}

		$unitParts = [];
		if ($address['floor'] !== null && $address['floor'] !== '') {
			$unitParts[] = $address['floor'];
		}
		if ($address['door'] !== null && $address['door'] !== '') {
			$unitParts[] = $address['door'];
		}
		if ($unitParts !== []) {
			$parts[] = \implode(' ', $unitParts);
		}

		if ($address['supplementaryCity'] !== null && $address['supplementaryCity'] !== '') {
			$parts[] = $address['supplementaryCity'];
		}

		$postalLine = '';
		if ($address['postalCode'] !== null && $address['postalCode'] !== '') {
			$postalLine = $address['postalCode'];
		}
		if ($address['city'] !== null && $address['city'] !== '') {
			$postalLine .= ($postalLine !== '' ? ' ' : '') . $address['city'];
		}
		if ($postalLine !== '') {
			$parts[] = $postalLine;
		}

		if ($countryCode !== null && $countryCode !== '' && \strcasecmp($countryCode, 'DK') !== 0) {
			$parts[] = $countryCode;
		}

		return $parts !== [] ? \implode(', ', $parts) : null;
	}

	/**
	 * Normalize a to-one CVR relation that holds a string value.
	 *
	 * @param  mixed  $relation  Raw relation value.
	 * @param  string  $label  Safe relation label for diagnostics.
	 * @return string|null  Null when the relation is absent.
	 * @throws \CitOmni\DanishPublicSectorData\Exception\InvalidResponseException  When the relation shape is invalid or its value is missing.
	 */
	private function normalizeValueRelation(mixed $relation, string $label): ?string {
		if ($relation === null) {
			return null;
		}
		if (!\is_array($relation)) {
			throw new InvalidResponseException('CVR response contains an invalid ' . $label . '.');
		}

		return self::requiredString($relation['vaerdi'] ?? null, $label . ' value');
	}

	/**
	 * Normalize the CVR marketing-protection relation.
	 *
	 * @param  mixed  $relation  Raw relation value.
	 * @return bool|null  Null when the relation is absent.
	 * @throws \CitOmni\DanishPublicSectorData\Exception\InvalidResponseException  When the relation shape is invalid or its value is not a boolean.
	 */
	private function normalizeBooleanValueRelation(mixed $relation): ?bool {
		if ($relation === null) {
			return null;
		}
		if (!\is_array($relation)) {
			throw new InvalidResponseException('CVR response contains an invalid marketing protection relation.');
		}

		if (!\array_key_exists('vaerdi', $relation)) {
			throw new InvalidResponseException('CVR response contains a missing marketing protection value.');
		}

		$value = $relation['vaerdi'];
		if (!\is_bool($value)) {
			throw new InvalidResponseException('CVR response contains an invalid marketing protection value.');
		}

		return $value;
	}

	/**
	 * Normalize CVR industries into the primary industry and the secondary industries.
	 *
	 * Behavior:
	 * - Sequence 0 is the primary industry; sequences 1 to 3 are the secondary industries, ordered by
	 *   sequence.
	 *
	 * @param  mixed  $relation  Raw industry connection.
	 * @return CvrIndustries
	 * @throws \CitOmni\DanishPublicSectorData\Exception\InvalidResponseException  When the relation shape or a value is invalid, a sequence is outside 0 to 3, or a sequence repeats.
	 */
	private function normalizeIndustries(mixed $relation): array {
		if ($relation === null) {
			return [
				'primary' => null,
				'secondary' => [],
			];
		}
		if (!\is_array($relation) || !\is_array($relation['nodes'] ?? null)) {
			throw new InvalidResponseException('CVR response contains an invalid industry relation.');
		}

		$industries = [];
		$seenSequences = [];
		foreach ($relation['nodes'] as $node) {
			if (!\is_array($node)) {
				throw new InvalidResponseException('CVR response contains an invalid industry node.');
			}

			$sequence = self::requiredInt($node['sekvens'] ?? null, 'industry sequence');
			if ($sequence < 0 || $sequence > 3) {
				throw new InvalidResponseException('CVR response contains an unexpected industry sequence.');
			}
			if (isset($seenSequences[$sequence])) {
				throw new InvalidResponseException('CVR response contains a duplicate industry sequence.');
			}
			$seenSequences[$sequence] = true;

			$industries[] = [
				'code' => self::requiredString($node['vaerdi'] ?? null, 'industry code'),
				'name' => self::requiredString($node['vaerdiTekst'] ?? null, 'industry name'),
				'sequence' => $sequence,
			];
		}

		\usort($industries, static function(array $left, array $right): int {
			$sequenceOrder = $left['sequence'] <=> $right['sequence'];

			return $sequenceOrder !== 0 ? $sequenceOrder : $left['code'] <=> $right['code'];
		});

		$primary = null;
		$secondary = [];
		foreach ($industries as $industry) {
			if ($industry['sequence'] === 0) {
				if ($primary !== null) {
					throw new InvalidResponseException('CVR response contains multiple primary industries.');
				}
				$primary = $industry;
				continue;
			}

			$secondary[] = $industry;
		}

		return [
			'primary' => $primary,
			'secondary' => $secondary,
		];
	}

	/**
	 * Normalize the CVR company-form relation.
	 *
	 * @param  mixed  $relation  Raw company-form relation.
	 * @return array{code:?string,name:?string}|null  Null when the relation is absent.
	 * @throws \CitOmni\DanishPublicSectorData\Exception\InvalidResponseException  When the relation shape or a value is invalid.
	 */
	private function normalizeCompanyType(mixed $relation): ?array {
		if ($relation === null) {
			return null;
		}
		if (!\is_array($relation)) {
			throw new InvalidResponseException('CVR response contains an invalid company type relation.');
		}

		return [
			'code' => self::nullableString($relation['vaerdi'] ?? null),
			'name' => self::nullableString($relation['vaerdiTekst'] ?? null),
		];
	}

	/**
	 * Normalize one CVR_Beskaeftigelse node when it counts employees.
	 *
	 * Behavior:
	 * - rank orders two figures of one entity: The greater rank is the later figure, as
	 *   getProductionUnitEmployees() defines it. Figures that would tie are ordered by their
	 *   values, so the choice does not depend on the order of the response.
	 *
	 * @param  array<string,mixed>  $node  Raw employment node.
	 * @return array{rank:list<int|string>,employees:CvrEmployees}|null  Null when the figure counts something else, such as full-time equivalents, or holds no number.
	 * @throws \CitOmni\DanishPublicSectorData\Exception\InvalidResponseException  When the type is missing, or a value of a figure that counts employees is invalid.
	 */
	private static function employeeFigure(array $node): ?array {
		$type = self::requiredString($node['beskaeftigelsestalstype'] ?? null, 'employment type');
		if (!\str_contains($type, self::EMPLOYEE_COUNT_TYPE)) {
			return null;
		}

		$count = self::nullableCount($node['antal'] ?? null, 'employee count');
		$intervalFrom = self::nullableCount($node['intervalFra'] ?? null, 'employee interval start');
		$intervalTo = self::nullableCount($node['intervalTil'] ?? null, 'employee interval end');
		if ($count === null && $intervalFrom === null) {
			return null;
		}
		if ($intervalFrom !== null && $intervalTo !== null && $intervalFrom > $intervalTo) {
			throw new InvalidResponseException('CVR response contains an employee interval that ends before it starts.');
		}

		$periodStart = self::requiredDate($node['datoFra'] ?? null, 'employment period start');
		$periodEnd = self::requiredDate($node['datoTil'] ?? null, 'employment period end');
		if ($periodStart > $periodEnd) {
			throw new InvalidResponseException('CVR response contains an employment period that ends before it starts.');
		}

		return [
			'rank' => [
				$periodEnd,
				$periodStart,
				$count === null ? 0 : 1,
				self::utcTime($node['registreringsdato'] ?? null, 'employment registration time'),
				$count ?? -1,
				$intervalFrom ?? -1,
				$intervalTo ?? -1,
				$type,
			],
			'employees' => [
				'count' => $count,
				'intervalFrom' => $intervalFrom,
				'intervalTo' => $intervalTo,
				'periodStart' => $periodStart,
				'periodEnd' => $periodEnd,
			],
		];
	}

	/**
	 * Return the secondary names of a company in the CVR index that are registered on a date.
	 *
	 * @param  mixed  $entries  Raw binavne list.
	 * @param  string  $date  YYYY-MM-DD.
	 * @return list<string>  Each name once, in the order of the list.
	 * @throws \CitOmni\DanishPublicSectorData\Exception\InvalidResponseException  When the list, a validity or a name of that date is invalid.
	 */
	private static function secondaryNames(mixed $entries, string $date): array {
		$names = [];

		foreach (self::entriesOn($entries, $date, 'secondary name') as $entry) {
			$names[] = self::requiredString($entry['navn'] ?? null, 'secondary name');
		}

		return \array_values(\array_unique($names));
	}

	/**
	 * Return the website of a company in the CVR index that is registered on a date.
	 *
	 * @param  mixed  $entries  Raw hjemmeside list.
	 * @param  string  $date  YYYY-MM-DD.
	 * @return string|null  As registered; null when there is none that the company does not keep secret.
	 * @throws \CitOmni\DanishPublicSectorData\Exception\InvalidResponseException  When the list, a validity or a website of that date is invalid.
	 */
	private static function website(mixed $entries, string $date): ?string {
		$website = null;
		$latest = '';

		foreach (self::entriesOn($entries, $date, 'website') as $entry) {
			$address = \trim((string)self::nullableString($entry['kontaktoplysning'] ?? null));
			$validFrom = (string)self::validity($entry)['validFrom'];
			if (($entry['hemmelig'] ?? false) === false && $address !== '' && $validFrom >= $latest) {
				$website = $address;
				$latest = $validFrom;
			}
		}

		return $website;
	}

	/**
	 * Return the registered values that decide the fiscal periods of a company in the CVR index.
	 *
	 * @param  mixed  $attributes  Raw attributter list.
	 * @return list<CvrAttributeValue>  Values of the types that CvrFiscalCalendar reads, in the order of the list and without empty ones.
	 * @throws \CitOmni\DanishPublicSectorData\Exception\InvalidResponseException  When the list, or a value or validity of one of those types, is invalid.
	 */
	private static function fiscalValues(mixed $attributes): array {
		$values = [];

		foreach (self::entries($attributes, 'attribute') as $attribute) {
			$type = self::requiredString($attribute['type'] ?? null, 'attribute type');
			if (!\in_array($type, CvrFiscalCalendar::ATTRIBUTE_TYPES, true)) {
				continue;
			}

			foreach (self::entries($attribute['vaerdier'] ?? null, 'attribute value') as $entry) {
				$value = (string)self::nullableString($entry['vaerdi'] ?? null);
				if ($value !== '') {
					$values[] = ['type' => $type, 'value' => $value] + self::validity($entry);
				}
			}
		}

		return $values;
	}

	/**
	 * Return the entries of a list in the CVR index that are valid on a date.
	 *
	 * @param  mixed  $entries  Raw list; null is an empty one.
	 * @param  string  $date  YYYY-MM-DD.
	 * @param  string  $label  Safe entry label for diagnostics.
	 * @return list<array<string,mixed>>
	 * @throws \CitOmni\DanishPublicSectorData\Exception\InvalidResponseException  When the list, an entry or a validity is invalid.
	 */
	private static function entriesOn(mixed $entries, string $date, string $label): array {
		$valid = [];

		foreach (self::entries($entries, $label) as $entry) {
			['validFrom' => $from, 'validTo' => $to] = self::validity($entry);
			if (($from === null || $from <= $date) && ($to === null || $to >= $date)) {
				$valid[] = $entry;
			}
		}

		return $valid;
	}

	/**
	 * Check that a value of the CVR index is a list of objects.
	 *
	 * @param  mixed  $entries  Raw list; null is an empty one.
	 * @param  string  $label  Safe entry label for diagnostics.
	 * @return list<array<string,mixed>>
	 * @throws \CitOmni\DanishPublicSectorData\Exception\InvalidResponseException  When it is not.
	 */
	private static function entries(mixed $entries, string $label): array {
		$entries ??= [];
		if (!\is_array($entries) || !\array_is_list($entries) || \array_any($entries, static fn(mixed $entry): bool => !\is_array($entry))) {
			throw new InvalidResponseException('CVR response contains an invalid ' . $label . ' list.');
		}

		return $entries;
	}

	/**
	 * Return the validity of an entry in the CVR index.
	 *
	 * @param  array<string,mixed>  $entry  Raw entry with a periode.
	 * @return array{validFrom:?string,validTo:?string}  Inclusive dates as YYYY-MM-DD; null leaves that end open.
	 * @throws \CitOmni\DanishPublicSectorData\Exception\InvalidResponseException  When the periode is missing or one of its dates is invalid.
	 */
	private static function validity(array $entry): array {
		$period = $entry['periode'] ?? null;
		if (!\is_array($period)) {
			throw new InvalidResponseException('CVR response contains an entry without a validity.');
		}

		$from = $period['gyldigFra'] ?? null;
		$to = $period['gyldigTil'] ?? null;

		return [
			'validFrom' => $from === null ? null : self::requiredDate($from, 'validity start'),
			'validTo' => $to === null ? null : self::requiredDate($to, 'validity end'),
		];
	}

	// ----------------------------------------------------------------
	// Scalar values
	// ----------------------------------------------------------------

	/**
	 * Normalize a required upstream scalar to a non-empty string.
	 *
	 * @param  mixed  $value  Raw upstream value.
	 * @param  string  $label  Safe value label for diagnostics.
	 * @return string  Never empty.
	 * @throws \CitOmni\DanishPublicSectorData\Exception\InvalidResponseException  When the value is missing, empty, or not a string, int or float.
	 */
	private static function requiredString(mixed $value, string $label): string {
		$normalized = self::nullableString($value);
		if ($normalized === null || $normalized === '') {
			throw new InvalidResponseException('CVR response contains a missing ' . $label . '.');
		}

		return $normalized;
	}

	/**
	 * Normalize a required upstream integer.
	 *
	 * @param  mixed  $value  Raw upstream value: An int, or a string of an integer in the int range.
	 * @param  string  $label  Safe value label for diagnostics.
	 * @return int
	 * @throws \CitOmni\DanishPublicSectorData\Exception\InvalidResponseException  When the value is missing or not an integer.
	 */
	private static function requiredInt(mixed $value, string $label): int {
		if (\is_int($value)) {
			return $value;
		}
		if (\is_string($value) && \preg_match('/^-?[0-9]+$/D', $value) && (string)(int)$value === $value) {
			return (int)$value;
		}

		throw new InvalidResponseException('CVR response contains an invalid ' . $label . '.');
	}

	/**
	 * Normalize an upstream scalar to a string, or null.
	 *
	 * @param  mixed  $value  Raw upstream value.
	 * @return string|null  Null for null.
	 * @throws \CitOmni\DanishPublicSectorData\Exception\InvalidResponseException  When the value is neither null nor a string, int or float.
	 */
	private static function nullableString(mixed $value): ?string {
		if ($value === null) {
			return null;
		}
		if (!\is_string($value) && !\is_int($value) && !\is_float($value)) {
			throw new InvalidResponseException('CVR response contains an unexpected scalar value.');
		}

		return (string)$value;
	}

	/**
	 * Normalize a nullable upstream count.
	 *
	 * @param  mixed  $value  Raw upstream value.
	 * @param  string  $label  Safe value label for diagnostics.
	 * @return int|null  Count of at least 0, or null for null.
	 * @throws \CitOmni\DanishPublicSectorData\Exception\InvalidResponseException  When the value is neither null nor an integer of at least 0.
	 */
	private static function nullableCount(mixed $value, string $label): ?int {
		if ($value === null) {
			return null;
		}

		$count = self::requiredInt($value, $label);
		if ($count < 0) {
			throw new InvalidResponseException('CVR response contains a negative ' . $label . '.');
		}

		return $count;
	}

	/**
	 * Normalize a required upstream date.
	 *
	 * @param  mixed  $value  Raw upstream value.
	 * @param  string  $label  Safe value label for diagnostics.
	 * @return string  Date that exists, as YYYY-MM-DD.
	 * @throws \CitOmni\DanishPublicSectorData\Exception\InvalidResponseException  When the value is not a date that exists, written as YYYY-MM-DD.
	 */
	private static function requiredDate(mixed $value, string $label): string {
		if (
			!\is_string($value)
			|| \preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $match) !== 1
			|| !\checkdate((int)$match[2], (int)$match[3], (int)$match[1])
		) {
			throw new InvalidResponseException('CVR response contains an invalid ' . $label . '.');
		}

		return $value;
	}

	/**
	 * Normalize a required upstream timestamp to UTC text that sorts in time order.
	 *
	 * @param  mixed  $value  Raw upstream value, such as 2026-03-31T09:23:30.000000+02:00.
	 * @param  string  $label  Safe value label for diagnostics.
	 * @return string  The time in UTC, as Y-m-d H:i:s.u.
	 * @throws \CitOmni\DanishPublicSectorData\Exception\InvalidResponseException  When the value is missing or not a time.
	 */
	private static function utcTime(mixed $value, string $label): string {
		if (!\is_string($value) || $value === '') {
			throw new InvalidResponseException('CVR response contains a missing ' . $label . '.');
		}

		try {
			$time = new \DateTimeImmutable($value);
		} catch (\DateMalformedStringException) {
			throw new InvalidResponseException('CVR response contains an invalid ' . $label . '.');
		}

		// Offsets differ across daylight saving time, so only UTC text sorts in time order.
		return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
	}
}
