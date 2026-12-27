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

namespace CitOmni\DanishPublicSectorData\Tests;

/*
 * Class loading for the suites that run on the real classes of citomni/kernel. Not a suite of its
 * own.
 *
 * Notes:
 * - Never load it in one process with tests/bootstrap.php, whose doubles have the names of classes
 *   of citomni/kernel.
 */

\spl_autoload_register(static function (string $class): void {
	static $roots = null;
	if ($roots === null) {
		// Longest prefix first: CitOmni\DanishPublicSectorData\Tests\ is also under CitOmni\DanishPublicSectorData\.
		$roots = [
			'CitOmni\\DanishPublicSectorData\\Tests\\' => __DIR__ . '/',
			'CitOmni\\DanishPublicSectorData\\'        => __DIR__ . '/../src/',
		];

		// Other packages load only from CITOMNI_TEST_VENDOR, which holds them as <vendor>/<name>.
		$vendor = (string)\getenv('CITOMNI_TEST_VENDOR');
		if ($vendor !== '') {
			$roots += [
				'CitOmni\\Http\\'           => $vendor . '/citomni/http/src/',
				'CitOmni\\Infrastructure\\' => $vendor . '/citomni/infrastructure/src/',
				'CitOmni\\Kernel\\'         => $vendor . '/citomni/kernel/src/',
				'CitOmni\\Testing\\'        => $vendor . '/citomni/testing/src/',
			];
		}
	}

	foreach ($roots as $prefix => $dir) {
		if (\str_starts_with($class, $prefix)) {
			$file = $dir . \str_replace('\\', '/', \substr($class, \strlen($prefix))) . '.php';
			if (\is_file($file)) {
				require $file;
			}
			return;
		}
	}
});
