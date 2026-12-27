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

namespace CitOmni\DanishPublicSectorData\Enum;


/**
 * CvrFiscalPeriodKind: Enum of the kinds of fiscal period that a company in CVR has.
 *
 * The one vocabulary for what sort of period it is, so lookups, stored values and host apps agree
 * on it. Which registered values make a period of each kind belongs to CvrFiscalCalendar.
 *
 * Rules:
 * - Never rename or remove a backing value: Host apps store and transmit them.
 */
enum CvrFiscalPeriodKind: string {

	/** The first fiscal period of a company (første regnskabsperiode), which can be shorter or longer than twelve months. */
	case First = 'first';

	/** A fiscal year of twelve months (regnskabsår). */
	case Ordinary = 'ordinary';

	/** The period that leads from one fiscal year to another when a company changes it (omlægningsperiode). */
	case Transition = 'transition';

}
