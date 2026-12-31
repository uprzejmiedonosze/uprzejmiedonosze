<?php

namespace UprzejmieDonosze\Tests;

use PHPUnit\Framework\TestCase;

/**
 * _log_syslog_datagram() is pure formatting (no socket I/O), split out of
 * Logger.php specifically to be unit-testable — see AGENTS.md § Logging.
 */
class LoggerTest extends TestCase
{
    public function testIdentIsPrefixedVerbatim(): void
    {
        $this->assertSame(
            '<30>some-ident: multi word message',
            \_log_syslog_datagram(LOG_INFO, 'some-ident', 'multi word message')
        );
    }
}
