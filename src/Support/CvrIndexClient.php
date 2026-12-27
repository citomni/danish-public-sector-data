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

namespace CitOmni\DanishPublicSectorData\Support;

use CitOmni\DanishPublicSectorData\Exception\AuthenticationException;
use CitOmni\DanishPublicSectorData\Exception\InvalidResponseException;
use CitOmni\DanishPublicSectorData\Exception\RateLimitException;
use CitOmni\DanishPublicSectorData\Exception\RemoteServiceException;
use CitOmni\Infrastructure\Exception\CurlException;
use CitOmni\Kernel\App;


/**
 * CvrIndexClient: Support class that searches the CVR index of Erhvervsstyrelsen.
 *
 * Gives the CVR service one way to reach the index, an Elasticsearch server: It authenticates every
 * search with the app's login, sends it through the curl service, and turns missing credentials,
 * failed transfers, error answers and answers it cannot use into package exceptions. What to search
 * for, and what a document means, belong to the caller.
 *
 * Rules:
 * - Read the login from the secrets service, and only when a search needs it.
 * - Send the login only in the Authorization header, and only over HTTPS.
 * - Never return the documents of an incomplete search, so that a document that is not there means
 *   that the index has none.
 *
 * @internal
 */
class CvrIndexClient {

	/** Secret that holds the user name of the login. */
	private const string USERNAME_SECRET = 'cvr_index.username';

	/** Secret that holds the password of the login. */
	private const string PASSWORD_SECRET = 'cvr_index.password';

	/** Alias of the index that holds the companies and the production units. */
	private const string INDEX = 'cvr-permanent';

	/** App whose cfg, curl service and secrets service the client uses. */
	private App $app;

	/** Base URL of the server, without a trailing slash. */
	private string $baseUrl;

	/** Request timeout in seconds. */
	private int|float $timeout;

	/** Connect timeout in seconds. */
	private int|float $connectTimeout;


	/**
	 * Read and check the cfg of the CVR index.
	 *
	 * @param  App  $app
	 * @throws \UnexpectedValueException  When cfg danish_public_sector_data.cvr_index has a base_url that is not an HTTPS URL, or a timeout that is not a finite number of at least 0.
	 */
	public function __construct(App $app) {
		$this->app = $app;

		$cfg = $this->app->cfg->danish_public_sector_data->cvr_index;
		$baseUrl = \rtrim((string)$cfg->base_url, '/');

		if (!\str_starts_with($baseUrl, 'https://')) {
			throw new \UnexpectedValueException('CVR index base_url must be an HTTPS URL.');
		}

		$this->baseUrl        = $baseUrl;
		$this->timeout        = $this->normalizeTimeout($cfg->timeout, 'timeout');
		$this->connectTimeout = $this->normalizeTimeout($cfg->connect_timeout, 'connect_timeout');
	}


	/**
	 * Send one search and return the documents it finds.
	 *
	 * Behavior:
	 * - The documents come in the order of the answer, at most as many as the size of the search
	 *   body.
	 * - A search that the server ends early, or that part of the index did not answer, fails.
	 *
	 * Typical usage:
	 *   $documents = new CvrIndexClient($this->app)->search('virksomhed', $body);
	 *
	 * @param  string  $type  Document type, such as virksomhed for companies.
	 * @param  array<string,mixed>  $body  Search body of Elasticsearch 6: query, size and _source.
	 * @return list<array<string,mixed>>  _source of each document; empty when the search finds none.
	 * @throws \CitOmni\DanishPublicSectorData\Exception\AuthenticationException  When the user name or the password is missing, empty or rejected.
	 * @throws \CitOmni\DanishPublicSectorData\Exception\RateLimitException  When the server rate-limits the search.
	 * @throws \CitOmni\DanishPublicSectorData\Exception\RemoteServiceException  When the request fails, the server answers with another unsuccessful status, or the search is incomplete.
	 * @throws \CitOmni\DanishPublicSectorData\Exception\InvalidResponseException  When the answer is not a search answer with documents.
	 */
	public function search(string $type, array $body): array {
		$login = [
			'username' => $this->secret(self::USERNAME_SECRET, 'user name'),
			'password' => $this->secret(self::PASSWORD_SECRET, 'password'),
		];

		try {
			$response = $this->app->curl->execute([
				'url' => $this->baseUrl . '/' . self::INDEX . '/' . $type . '/_search',
				'method' => 'POST',
				'headers' => [
					'Accept: application/json',
					'Content-Type: application/json',
				],
				'basic_auth' => $login,
				'body' => \json_encode($body, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES),
				'timeout' => $this->timeout,
				'connect_timeout' => $this->connectTimeout,
				'follow_redirects' => false,
				'return_headers' => false,
				'capture_info' => false,
			]);
		} catch (CurlException) {
			throw new RemoteServiceException('CVR index transport failed.');
		}

		$statusCode = (int)$response['status_code'];
		if ($statusCode === 401 || $statusCode === 403) {
			throw new AuthenticationException('The CVR index rejected the configured login.', $statusCode);
		}
		if ($statusCode === 429) {
			throw new RateLimitException('CVR index rate limit exceeded.', $statusCode);
		}
		if (!$response['is_http_success']) {
			throw new RemoteServiceException('The CVR index returned an unsuccessful HTTP response.', $statusCode);
		}

		try {
			$decoded = \json_decode($response['body'], true, 512, \JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			throw new InvalidResponseException('The CVR index returned invalid JSON.');
		}

		if (!\is_array($decoded) || !\is_array($decoded['hits']['hits'] ?? null)) {
			throw new InvalidResponseException('The CVR index returned an answer without documents.');
		}

		// Elasticsearch answers 200 with the documents it found so far when the search timed out or a shard failed.
		if (($decoded['timed_out'] ?? false) !== false || ($decoded['_shards']['failed'] ?? 0) !== 0) {
			throw new RemoteServiceException('The CVR index returned an incomplete search.', $statusCode);
		}

		$documents = [];
		foreach ($decoded['hits']['hits'] as $hit) {
			if (!\is_array($hit) || !\is_array($hit['_source'] ?? null)) {
				throw new InvalidResponseException('The CVR index returned an invalid document.');
			}

			$documents[] = $hit['_source'];
		}

		return $documents;
	}


	/**
	 * Return one part of the login from the secrets service.
	 *
	 * @param  string  $key  Secret key.
	 * @param  string  $label  Name of the part in exception messages.
	 * @return string  Never empty.
	 * @throws \CitOmni\DanishPublicSectorData\Exception\AuthenticationException  When the secret is missing or empty.
	 */
	private function secret(string $key, string $label): string {
		try {
			$value = $this->app->secrets->get($key);
		} catch (\OutOfBoundsException) {
			throw new AuthenticationException('CVR index ' . $label . ' is not configured.');
		}

		if ($value === '') {
			throw new AuthenticationException('CVR index ' . $label . ' is empty.');
		}

		return $value;
	}


	/**
	 * Check one timeout from cfg.
	 *
	 * @param  mixed  $value  Timeout from cfg.
	 * @param  string  $key  Cfg key, for the exception message.
	 * @return int|float  Timeout in seconds.
	 * @throws \UnexpectedValueException  When the value is not a finite number of at least 0.
	 */
	private function normalizeTimeout(mixed $value, string $key): int|float {
		if ((!\is_int($value) && !\is_float($value)) || $value < 0 || !\is_finite($value)) {
			throw new \UnexpectedValueException('CVR index ' . $key . ' must be a finite int or float of at least 0.');
		}

		return $value;
	}


}
