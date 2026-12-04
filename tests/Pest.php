<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Monolog\Handler\NullHandler;
use Tests\MySql\MySqlTestCase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->beforeEach(function () {
        // Keep ownership audit events out of the real storage/logs/audit log.
        // Tests that assert on audit events point the channel at a temp file.
        config(['logging.channels.audit' => ['driver' => 'monolog', 'handler' => NullHandler::class]]);
    })
    ->in('Feature');

// MySQL concurrency suite (phpunit.mysql.xml only): real commits, so the
// worker processes can see the data; tables are truncated between tests.
pest()->extend(MySqlTestCase::class)
    ->beforeEach(function () {
        config(['logging.channels.audit' => ['driver' => 'monolog', 'handler' => NullHandler::class]]);
    })
    ->in('MySql');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}
