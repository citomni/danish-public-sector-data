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

namespace CitOmni\DanishPublicSectorData\Tests\Support;

use CitOmni\Kernel\Service\BaseService;


/**
 * ScriptedCurl: Double of the curl service that answers each request from a script.
 *
 * Lets a suite run a lookup on the real App without a network request, and see what the lookup
 * sent. What a request and an answer hold belongs to the case.
 */
class ScriptedCurl extends BaseService {

	/** @var list<array<string,mixed>> Requests received, in order. */
	public array $requests = [];

	/** @var list<array{status:int,body:string}|\Throwable> Answers of the coming requests, in order; a throwable is thrown. */
	public array $answers = [];


	/**
	 * Keep the request and answer it with the next answer of the script.
	 *
	 * @param  array<string,mixed>  $request  Request of the curl service.
	 * @return array{status_code:int,is_http_success:bool,body:string}  The parts of a curl response that the package reads.
	 * @throws \CitOmni\DanishPublicSectorData\Tests\Support\CheckFailed  When the script has no answer left.
	 */
	public function execute(array $request): array {
		$this->requests[] = $request;

		$answer = \array_shift($this->answers) ?? throw new CheckFailed('Unexpected request to ' . $request['url']);
		if ($answer instanceof \Throwable) {
			throw $answer;
		}

		return [
			'status_code'     => $answer['status'],
			'is_http_success' => $answer['status'] >= 200 && $answer['status'] < 300,
			'body'            => $answer['body'],
		];
	}


}
