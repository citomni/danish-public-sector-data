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
 * Bootstrap of the suites that run on doubles of citomni/kernel, not a suite of its own. A suite
 * installs its CLI guard and its error handler, then requires this file. New suites run on the
 * real kernel instead, with tests/autoload.php.
 *
 * Notes:
 * - A case that needs a real class of citomni/infrastructure, such as its CurlException, finds it
 *   in the directory in CITOMNI_TEST_VENDOR.
 * - Code under test that needs a kernel feature the doubles lack fails loudly.
 *   Extend the double, never the code under test.
 */


// -- 1. Autoloader -----------------------------------------------
// Composer's autoloader is never loaded: The suites replace citomni/kernel with the doubles
// in tests/Support/Kernel/, and Composer could load a real kernel class before its double
// is in place.

\spl_autoload_register(static function (string $class): void {
	// Longest prefix first: CitOmni\DanishPublicSectorData\Tests\ is also under CitOmni\DanishPublicSectorData\.
	static $roots = [
		'CitOmni\\DanishPublicSectorData\\Tests\\' => __DIR__ . '/',
		'CitOmni\\DanishPublicSectorData\\'        => __DIR__ . '/../src/',
		'CitOmni\\Infrastructure\\'                => \getenv('CITOMNI_TEST_VENDOR') . '/citomni/infrastructure/src/',
	];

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


// -- 2. Kernel doubles -------------------------------------------
// Code under test, and any instanceof check on a kernel class, must see the doubles under
// the citomni/kernel class names.

\class_alias(Support\Kernel\App::class, 'CitOmni\\Kernel\\App');
\class_alias(Support\Kernel\Cfg::class, 'CitOmni\\Kernel\\Cfg');
\class_alias(Support\Kernel\BaseService::class, 'CitOmni\\Kernel\\Service\\BaseService');


// -- 3. Case runner ----------------------------------------------

require __DIR__ . '/Support/cases.php';
