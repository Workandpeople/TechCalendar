<?php

require_once dirname(__DIR__, 2).'/tools/deploy/diagnose-session-database.php';

it('extracts only technical SQL facts without session ids credentials SQL or customer details', function () {
    $log = <<<'LOG'
[2026-11-25 12:33:41] production.ERROR: SQLSTATE[HY000]: General error: 2006 MySQL server has gone away (Connection: mysql, SQL: select * from sessions where id = 'PRIVATE_SESSION') {"userId":42,"exception":"[object] (Illuminate\\Database\\QueryException(code: HY000): PRIVATE_EMAIL@example.test password=PRIVATE_SECRET
#0 /var/www/cofrac2/vendor/laravel/framework/src/Illuminate/Database/Connection.php(1024): tryAgainIfCausedByLostConnection()
#1 /var/www/cofrac2/vendor/laravel/framework/src/Illuminate/Session/DatabaseSessionHandler.php(117): read()
"}
[2026-11-25 12:34:00] production.ERROR: SQLSTATE[HY000] [1040] Too many connections Illuminate\Database\QueryException
#1 /var/www/cofrac2/vendor/Illuminate/Session/DatabaseSessionHandler.php(1)
[2026-11-24 12:33:41] production.ERROR: SQLSTATE[HY000] [1045] Wrong day QueryException PRIVATE
LOG;
    $facts = SessionDatabaseLogDiagnostic::inspect($log);
    expect($facts)->toHaveCount(2)->and($facts[0]['session_handler'])->toBeTrue()
        ->and($facts[0]['mysql_errno'])->toBe(2006)->and($facts[0]['category'])->toBe('server_gone_away')
        ->and($facts[0]['reconnect_attempted'])->toBeTrue()->and($facts[1]['mysql_errno'])->toBe(1040)
        ->and(json_encode($facts))->not->toContain('PRIVATE', 'password', 'userId', 'select *', 'SQL:');
});

it('handles connection errors and partial log entries without printing the original message', function () {
    $facts = SessionDatabaseLogDiagnostic::inspect("TRUNCATED PRIVATE\n[2026-11-25 11:33:41] production.ERROR: SQLSTATE[HY000] [2002] Connection refused Illuminate\\Database\\QueryException PRIVATE_HOST");
    expect($facts)->toHaveCount(1)->and($facts[0]['mysql_errno'])->toBe(2002)->and($facts[0]['category'])->toBe('connection_unavailable')
        ->and(json_encode($facts))->not->toContain('PRIVATE_HOST');
});
