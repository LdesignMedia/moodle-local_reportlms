<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Tests for how the client treats the network.
 *
 * @package    local_reportlms
 * @copyright  2026 Luuk Verhoeven, ldesignmedia.nl <info@ldesignmedia.nl>
 * @author     Hamza Tamyachte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_reportlms;

use local_reportlms\local\api_client;

/**
 * Moodle's cURL security applies to every call, and no call follows a redirect.
 *
 * @covers \local_reportlms\local\api_client
 */
final class api_client_security_test extends \advanced_testcase {
    protected function setUp(): void {
        global $CFG;

        parent::setUp();
        $this->resetAfterTest();
        require_once($CFG->libdir . '/filelib.php');
    }

    /**
     * Every call the client can make.
     *
     * @return array<string, array{0: \Closure}>
     */
    public static function calls(): array {
        return [
            'connect' => [static fn(api_client $client) => $client->connect('https://lms.example.com', 'token')],
            'health' => [static fn(api_client $client) => $client->health('key')],
            'push' => [static fn(api_client $client) => $client->push('/api/v1/push/batch', '{}', 'key', 'secret', 'id')],
            'contact' => [static fn(api_client $client) => $client->contact('key', 'secret', 'admin@example.com')],
        ];
    }

    /**
     * An address the site blocks is refused, and the message says why.
     *
     * @dataProvider calls
     * @param \Closure $call
     */
    public function test_a_blocked_address_is_refused(\Closure $call): void {
        set_config('curlsecurityblockedhosts', '127.0.0.0/8');
        $events = $this->redirectEvents();

        $this->assert_blocked($call, 'https://127.0.0.1');

        $blocked = array_filter($events->get_events(), static fn($event) => $event instanceof \core\event\url_blocked);
        $this->assertCount(1, $blocked);
    }

    /**
     * A port the site does not allow is refused as well.
     */
    public function test_a_port_that_is_not_allowed_is_refused(): void {
        set_config('curlsecurityblockedhosts', '');
        set_config('curlsecurityallowedport', '443');

        $this->assert_blocked(static fn(api_client $client) => $client->health('key'), 'https://127.0.0.1:8443');
    }

    /**
     * The call stops with Moodle's own message, which Moodle also sends to the developer log.
     *
     * @param \Closure $call
     * @param string $url
     */
    private function assert_blocked(\Closure $call, string $url): void {
        $message = '';

        try {
            $call(new api_client($url));
        } catch (\moodle_exception $exception) {
            $message = $exception->getMessage();
        }

        $this->assertStringContainsString(get_string('curlsecurityurlblocked', 'admin'), $message);
        $this->assertDebuggingCalled();
    }

    /**
     * The client is told not to follow a redirect.
     */
    public function test_redirects_are_not_followed(): void {
        $client = new api_client('https://reportlms.example.com');
        $curl = (new \ReflectionMethod($client, 'curl'))->invoke($client);
        $options = (new \ReflectionProperty(\curl::class, 'options'))->getValue($curl);

        $this->assertSame(0, $options['CURLOPT_FOLLOWLOCATION']);
    }
}
