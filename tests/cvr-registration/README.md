# CVR registration suite

Isolated checks for `getCompanyRegistration()` of the `cvr` service, `\CitOmni\DanishPublicSectorData\Service\Cvr`, with `\CitOmni\DanishPublicSectorData\Support\CvrIndexClient` and `\CitOmni\DanishPublicSectorData\Util\CvrFiscalCalendar`: the fiscal periods that come of registered values, the search that is sent to the CVR index, and the record and the failures that come of the answer. No network request is made.

## Run

```
php tests/cvr-registration/run.php
```

Expected result:

```
50 passed, 0 failed
```

`PASS` lines go to stdout, `FAIL` lines to stderr. The last line holds the totals, and the exit code is 1 when a check fails.

The suite loads citomni/http, citomni/infrastructure, citomni/kernel and citomni/testing from the directory in `CITOMNI_TEST_VENDOR`, which holds packages as `<vendor>/<name>`: an app's `vendor/`, or a directory with a checkout of each package. Without one of the first three, it prints one `SKIP` line and ends with `0 passed, 0 failed, 1 skipped`. Without citomni/testing, it fails.

## How it works

The calendar is called directly, with dates that the cases choose. `CHANGED_TWICE`, `STARTED_EARLY` and `CALENDAR_YEAR` hold the values and the validities that the CVR index had for three real companies on 2026-12-27, without their numbers, so the cases follow the way CVR registers a change: The values of a new fiscal year, and of the period that leads to it, are valid from the first day of that period.

The lookup runs on the real `App` in a [`TestApp`](https://github.com/citomni/testing#testapp) with the real Registry baselines and the real secrets service. Only the curl service is a double, `\CitOmni\DanishPublicSectorData\Tests\Support\ScriptedCurl`, which keeps each request and answers it from a script. The answers have the shape that the index gives. The service reads the clock, so the cases of the lookup use dates relative to today in Denmark.

A table of failures and one of invalid answers give one case per row, named after the row, so a failure names the answer and the other rows still run.

## Checks

| Check | Covers |
|---|---|
| The periods of a company follow each other from the first one through every change of its fiscal year | `periodAfter()` from day to day through the first period, two transitions and ordinary years, and `periodOn()` on the first and the last day of each |
| The first period holds a date also when it starts before the company was registered | A first period that starts before its own validity; no period before that validity |
| The first period is the same before it starts, while it runs and after every change since | `firstPeriod()` on dates before, in and after the period |
| Between its registration and its first period, a company has no period and the first one comes next | A first period that starts after the registration |
| A change that is registered in advance leaves the current year as it is and comes next | Values that become valid with the transition |
| A year that ends with February ends on its last day, whichever day is registered | `--02-28` and `--02-29` in a common year and a leap year |
| Of several values that are valid on a date, the one whose validity starts last counts | Overlapping validities, an open start |
| A date without a registered fiscal year has no period | No values, a missing end, validities that have ended |
| A first period without both of its days, or with the last before the first, is no period | No values, a date before the registration, one day alone; a period of one day |
| Registered values that contradict each other give no period | A year of six months, a change or a first period inside the year, a year that starts on 29 February |
| A value that CVR has replaced contradicts nothing | A corrected end of the first period, before and after the correction |
| A date or a registered value that does not exist is rejected | `InvalidArgumentException` for dates and for days and months |
| getCompanyRegistration() sends one search for the number, with the login as Basic authentication | URL, method, login, timeouts of the baseline, no redirects, the fields asked for, a string and an int |
| getCompanyRegistration() returns what is registered today | Every key of the record, in order |
| getCompanyRegistration() returns null for a number that the index does not have | An answer without documents |
| A company with nothing registered has no names, dates, website or periods | Fields that are missing, null or empty |
| A name counts from the first to the last day of its validity, and once | Both ends of a validity, a repeated name |
| The website is the one registered last, and none that the company keeps secret | `hemmelig`, an entry without an address |
| Only the attributes of the fiscal year are read, and those without a value count as not registered | Other attribute types, a value of null |
| Invalid CVR numbers are rejected before any request | `InvalidArgumentException` for a wrong length, a leading zero, a non-digit, a line break and a negative number |
| ... fails the lookup, without the login in the exception | 401, 403, 429, 503, 404 and 302 with their exceptions and status, a search that timed out or that part of the index did not answer, a failed transfer |
| ... is rejected | `InvalidResponseException` for an answer that is no search answer, another company or two of them, and values that are malformed |
| A login that is missing or empty fails the lookup before any request | `AuthenticationException` for each part of the login |
| Invalid cfg of the CVR index stops this lookup alone, and before any request | A server without HTTPS, invalid timeouts; `getCompany()` goes on |

`php tests/run.php` runs every suite of the package.
